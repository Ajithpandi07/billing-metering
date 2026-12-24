<?php

namespace App\Services;

use App\Billing\Periods;
use App\Billing\PriceList;
use App\Billing\UsageLimit;
use App\Jobs\AggregateUsageDay;
use App\Models\BillingCycle;
use App\Models\Customer;
use App\Models\Subscription;
use App\Models\UsageEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class RecordUsage
{
    /** Insert one immutable event; a matching retry returns the original record. */
    public function record(int $merchantId, int $customerId, int $units, string $key, CarbonImmutable $occurredAt): UsageEvent
    {
        $occurredAt = $occurredAt->utc();
        $hash = UsageEvent::hashPayload($customerId, $units, $occurredAt);

        $existing = $this->findReplay($merchantId, $key, $hash);
        if ($existing !== null) {
            return $existing;
        }

        try {
            // Normal ingestion takes shared locks, permitting concurrent writes to distinct events.
            $event = DB::transaction(fn () => $this->store($merchantId, $customerId, $units, $key, $hash, $occurredAt, false), 3);

            // Only an uninitialized current cycle needs an exclusive customer lock.
            return $event ?? DB::transaction(fn () => $this->store($merchantId, $customerId, $units, $key, $hash, $occurredAt, true), 3);
        } catch (QueryException $exception) {
            // Concurrent inserts can race on the unique merchant/key index. Read the winner after rollback.
            if ((int) ($exception->errorInfo[1] ?? 0) === 1062) {
                $existing = $this->findReplay($merchantId, $key, $hash);
                if ($existing !== null) {
                    return $existing;
                }
            }

            throw $exception;
        } catch (HttpException $exception) {
            // If a cycle closed while this retry was waiting, an already accepted event still wins.
            return $this->findReplay($merchantId, $key, $hash) ?? throw $exception;
        }
    }

    private function findReplay(int $merchantId, string $key, string $hash): ?UsageEvent
    {
        $event = UsageEvent::forMerchant($merchantId)->where('idempotency_key', $key)->first();
        if ($event !== null && ! hash_equals($event->payload_hash, $hash)) {
            throw new HttpException(409, 'The idempotency key has already been used with different usage data.');
        }

        return $event;
    }

    private function store(int $merchantId, int $customerId, int $units, string $key, string $hash, CarbonImmutable $occurredAt, bool $createCycle): ?UsageEvent
    {
        $customerQuery = Customer::forMerchant($merchantId)->whereKey($customerId)->where('active', true);
        $customer = ($createCycle ? $customerQuery->lockForUpdate() : $customerQuery->sharedLock())->first();
        if ($customer === null) {
            throw new HttpException(404, 'Customer not found.');
        }

        $instant = $occurredAt->format('Y-m-d H:i:s.u');
        $subscription = Subscription::forMerchant($merchantId)
            ->where('customer_id', $customerId)
            ->where('starts_at', '<=', $instant)
            ->where(fn ($query) => $query->whereNull('ends_at')->orWhere('ends_at', '>', $instant))
            ->orderByDesc('starts_at')
            ->sharedLock()
            ->first();
        if ($subscription === null) {
            throw new HttpException(409, 'No active subscription for the usage timestamp.');
        }

        app(PriceList::class)->attach($merchantId, [$subscription]);

        $cycle = BillingCycle::forMerchant($merchantId)
            ->where('customer_id', $customerId)
            ->where('starts_at', '<=', $instant)
            ->where('ends_at', '>', $instant)
            ->orderByDesc('starts_at')
            ->sharedLock()
            ->first();

        if ($cycle === null) {
            if (! $createCycle) {
                return null;
            }
            $cycle = Periods::open($subscription, $occurredAt);
        }
        if ($cycle->status !== BillingCycle::OPEN) {
            throw new HttpException(409, 'The billing cycle is no longer open for new usage.');
        }

        $event = UsageEvent::create([
            'merchant_id' => $merchantId,
            'customer_id' => $customerId,
            'subscription_id' => $subscription->id,
            'billing_cycle_id' => $cycle->id,
            'idempotency_key' => $key,
            'payload_hash' => $hash,
            'occurred_at' => $occurredAt,
            'usage_date' => $occurredAt->toDateString(),
            'units' => $units,
        ]);

        app(UsageLimit::class)->accept($event, $cycle, $subscription);

        DB::afterCommit(function () use ($merchantId, $customerId, $cycle, $occurredAt): void {
            try {
                AggregateUsageDay::dispatch($merchantId, $customerId, $cycle->id, $occurredAt->toDateString());
            } catch (Throwable $exception) {
                // The raw event is committed. The scheduled reconciliation can recover the bucket.
                report($exception);
            }
        });

        return $event;
    }
}
