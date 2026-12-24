<?php

namespace App\Jobs;

use App\Models\BillingCycle;
use App\Models\Customer;
use App\Models\DailyUsageAggregate;
use App\Models\UsageEvent;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\Middleware\WithoutOverlapping;
use Illuminate\Support\Facades\DB;

class AggregateUsageDay implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $timeout = 30;

    public int $tries = 15;

    public int $uniqueFor = 300;

    public function __construct(
        public readonly int $merchantId,
        public readonly int $customerId,
        public readonly int $cycleId,
        public readonly string $day,
    ) {
        $this->onQueue('usage-aggregation');
    }

    /** Coalesce waiting work for the same cycle and day. New events can enqueue once processing begins. */
    public function uniqueId(): string
    {
        return "{$this->merchantId}:{$this->customerId}:{$this->cycleId}:{$this->day}";
    }

    public function middleware(): array
    {
        return [(new WithoutOverlapping($this->uniqueId()))->releaseAfter(3)->expireAfter(90)];
    }

    /** Replace each plan segment's bucket with its authoritative totals for this UTC day. */
    public function handle(): void
    {
        DB::transaction(function (): void {
            $customer = Customer::forMerchant($this->merchantId)->whereKey($this->customerId)->sharedLock()->first(['id']);
            if ($customer === null) {
                return;
            }

            $cycle = BillingCycle::forMerchant($this->merchantId)
                ->where('customer_id', $this->customerId)
                ->whereKey($this->cycleId)
                ->sharedLock()
                ->first();

            // Finalization will own reconciliation once the cycle enters closing.
            if ($cycle?->status !== BillingCycle::OPEN) {
                return;
            }

            $startedAt = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
            $totals = UsageEvent::forMerchant($this->merchantId)
                ->where('customer_id', $this->customerId)
                ->where('usage_date', $this->day)
                ->where('billing_cycle_id', $this->cycleId)
                ->selectRaw('subscription_id, COUNT(*) AS event_count, SUM(units) AS total_units')
                ->groupBy('subscription_id')
                ->toBase()
                ->get();

            $rows = $totals->map(fn ($total): array => [
                'merchant_id' => $this->merchantId,
                'customer_id' => $this->customerId,
                'billing_cycle_id' => $this->cycleId,
                'subscription_id' => $total->subscription_id,
                'usage_date' => $this->day,
                'event_count' => $total->event_count,
                'total_units' => $total->total_units,
                'aggregated_at' => $startedAt,
            ])->all();

            DailyUsageAggregate::upsert(
                $rows,
                ['merchant_id', 'customer_id', 'billing_cycle_id', 'subscription_id', 'usage_date'],
                ['event_count', 'total_units', 'aggregated_at'],
            );
        }, 3);
    }
}
