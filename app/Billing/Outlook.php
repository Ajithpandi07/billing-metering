<?php

namespace App\Billing;

use App\Models\BillingCycle;
use App\Models\PlanChange;
use App\Models\PlanVersion;
use App\Models\Subscription;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** What one customer can expect at their average pace so far: run-out dates, the next bill and plan costs. */
class Outlook
{
    private const DAY = 86_400_000_000;

    /** Null until one full day has been measured, because a few hours say little about a month. */
    public function build(BillingCycle $cycle, Subscription $segment, array $line, int $estimate, Collection $offered, CarbonImmutable $now): ?array
    {
        [$start, $end, $today] = [$line['period_starts_at'], $line['period_ends_at'], $now->startOfDay()];
        $observed = (int) $today->format('Uu') - (int) $start->format('Uu');
        if ($observed < self::DAY) {
            return null;
        }
        $complete = (int) DB::table('daily_usage_aggregates')->where($segment->only(['merchant_id', 'customer_id']))
            ->where('billing_cycle_id', $cycle->id)->where('subscription_id', $segment->id)
            ->where('usage_date', '<', $today->toDateString())->sum('total_units');

        $price = $segment->planVersion;
        [$used, $included] = [$line['actual_units'], $line['prorated_included_units']];
        $limit = $price->included_units > 0 ? Charges::limit($included) : null;
        $units = Charges::project($used, $complete, $start, $end, $today, $limit);
        $waived = PlanChange::where($segment->only(['merchant_id', 'customer_id']))->where('status', 'approved')
            ->where('new_subscription_id', $segment->id)->where('waive_new_overage', true)->exists();
        $extra = $waived ? 0 : (max(0, $units - $included) - $line['overage_units']) * $price->overage_rate_paise;

        // The date the same straight line used for the projection crosses a threshold.
        $reaches = function (?int $target) use ($used, $complete, $observed, $start, $end, $now): ?CarbonImmutable {
            if (! $target || $used >= $target || $complete === 0) {
                return null;
            }
            $date = $start->addMicroseconds(BigInteger::of($target)->multipliedBy($observed)->dividedBy($complete, RoundingMode::Up)->toInt());

            return $date->lt($end) ? $date->max($now) : null;
        };

        return ['daily_average' => intdiv($complete * self::DAY, $observed), 'projected_units' => $units,
            'projected_total_paise' => $estimate + $extra,
            'allowance_reached_at' => $reaches($included), 'limit_reached_at' => $reaches($limit),
            'plans' => $this->compare($price, $offered, $complete, $observed)];
    }

    /** Cost of an average month (a twelfth of 365 days) on each plan, cheapest suitable plan first. */
    private function compare(PlanVersion $current, Collection $offered, int $complete, int $observed): array
    {
        $year = BigInteger::of($complete)->multipliedBy(365 * self::DAY)->dividedBy($observed, RoundingMode::Up)->toInt();

        return $offered->reject(fn ($price) => $price->id === $current->id)->prepend($current)->map(function ($price) use ($current, $year) {
            $months = $price->billing_interval === PlanVersion::ANNUAL ? 12 : 1;
            $units = (int) ceil($year * $months / 12);
            $cost = $price->base_price_paise + max(0, $units - $price->included_units) * $price->overage_rate_paise;

            return ['plan_version_id' => $price->id, 'plan' => $price->plan->name.' v'.$price->version, 'billing_interval' => $price->billing_interval,
                'base_price_paise' => $price->base_price_paise, 'monthly_cost_paise' => (int) round($cost / $months),
                'covers_usage' => $price->included_units === 0 || $units <= Charges::limit($price->included_units),
                'current' => $price->id === $current->id];
        })->sortBy([['covers_usage', 'desc'], ['monthly_cost_paise', 'asc'], ['current', 'desc']])->values()->all();
    }
}
