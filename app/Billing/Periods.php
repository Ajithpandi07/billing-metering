<?php

namespace App\Billing;

use App\Models\BillingCycle;
use App\Models\Customer;
use App\Models\Subscription;
use Carbon\CarbonImmutable;

final class Periods
{
    public static function entitlement(Customer $customer, CarbonImmutable $at): Subscription
    {
        $instant = $at->format('Y-m-d H:i:s.u');
        $matches = $customer->subscriptions()->where('starts_at', '<=', $instant)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $instant))
            ->limit(2)->get();
        abort_unless($matches->count() === 1, 409, 'Expected exactly one active subscription.');

        app(PriceList::class)->attach($customer->merchant_id, $matches);

        return $matches->first();
    }

    /** The caller holds the exclusive customer lock when populating a missing period. */
    public static function open(Subscription $subscription, CarbonImmutable $instant, bool $renewal = false): BillingCycle
    {
        $period = Charges::period($instant, $subscription->planVersion->billing_interval);
        $start = $period['starts_at'] = $period['nominal_starts_at']->max($subscription->starts_at);
        $end = $period['ends_at'];
        abort_if(! $renewal && BillingCycle::graceCutoff()->gte($end), 409, 'No open billing cycle for the usage timestamp.');
        if (! $renewal) {
            self::fillBefore($subscription, $start);
        }

        $overlap = BillingCycle::forMerchant($subscription->merchant_id)
            ->where('customer_id', $subscription->customer_id)
            ->where('starts_at', '<', $end->format('Y-m-d H:i:s.u'))
            ->where('ends_at', '>', $start->format('Y-m-d H:i:s.u'))->sharedLock()->first();
        abort_if($overlap !== null, 409, 'The requested period conflicts with an existing cycle.');

        return BillingCycle::create($period + $subscription->only(['merchant_id', 'customer_id']));
    }

    /** Once the current cycle exists the scheduler no longer sees earlier gaps, so create missed periods first. */
    private static function fillBefore(Subscription $subscription, CarbonImmutable $start): void
    {
        $latest = BillingCycle::forMerchant($subscription->merchant_id)
            ->where('customer_id', $subscription->customer_id)
            ->where('starts_at', '<', $start->format('Y-m-d H:i:s.u'))
            ->latest('ends_at')->first();
        $cursor = $subscription->starts_at->max($latest?->ends_at ?? $subscription->starts_at);
        while ($cursor->lt($start)) {
            $cursor = self::open($subscription, $cursor, true)->ends_at;
        }
    }

    /** Serialize changes and renewals against all accepted usage for this customer. */
    public static function current(Customer $customer, CarbonImmutable $now, bool $create = false): ?BillingCycle
    {
        $instant = $now->format('Y-m-d H:i:s.u');
        $cycle = $customer->billingCycles()->where('starts_at', '<=', $instant)->where('ends_at', '>', $instant)
            ->when($create, fn ($q) => $q->lockForUpdate())->first();
        if (! $cycle && $create) {
            return self::open(self::entitlement($customer, $now), $now);
        }

        return $cycle;
    }
}
