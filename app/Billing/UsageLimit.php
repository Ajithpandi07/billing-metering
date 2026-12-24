<?php

namespace App\Billing;

use App\Models\BillingCycle;
use App\Models\Subscription;
use App\Models\UsageEvent;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;

class UsageLimit
{
    /** Under the event transaction, serialize just this cycle's subscription counter. */
    public function accept(UsageEvent $event, BillingCycle $cycle, Subscription $subscription): void
    {
        $key = $event->only(['merchant_id', 'customer_id', 'billing_cycle_id', 'subscription_id']);
        DB::table('usage_meters')->upsert([$key], array_keys($key), ['subscription_id']);
        $meter = DB::table('usage_meters')->where($key)->lockForUpdate()->first();

        // First use includes pre-migration events and the caller's own uncommitted insert.
        $before = $meter->units === null
            ? (int) DB::table('usage_events')->where($key)->sum('units') - $event->units
            : (int) $meter->units;
        $after = $before + $event->units;
        $price = $subscription->planVersion;
        if ($price->included_units > 0) {
            $allowance = Charges::prorate($price->included_units, $subscription->starts_at->max($cycle->starts_at),
                $cycle->ends_at->min($subscription->ends_at ?? $cycle->ends_at), $cycle);
            $limit = Charges::limit($allowance);
            if ($after > $limit) {
                $remaining = max(0, $limit - $before);
                throw new HttpException(409, "Usage limit exceeded. {$remaining} units remaining.", null, ['X-Usage-Remaining' => (string) $remaining]);
            }
            self::warn($key, $after, $allowance);
        }
        DB::table('usage_meters')->where('id', $meter->id)->update(['units' => $after]);
    }

    /** Persist each warning once, including thresholds already reached by historical usage. */
    public static function warn(array $key, int $used, int $allowance): void
    {
        if ($allowance <= 0) {
            return;
        }
        foreach ([80, 100, 110] as $threshold) {
            $trigger = match ($threshold) {
                80 => $allowance - intdiv($allowance, 5),
                100 => $allowance,
                110 => Charges::limit($allowance),
            };
            if ($used >= $trigger) {
                DB::table('usage_warnings')->insertOrIgnore($key + [
                    'threshold' => $threshold, 'units' => $used, 'allowance' => $allowance,
                    'created_at' => CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u'),
                ]);
            }
        }
    }
}
