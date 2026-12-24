<?php

namespace App\Billing;

use App\Models\BillingCycle;
use App\Models\PlanVersion;
use Brick\Math\BigInteger;
use Brick\Math\RoundingMode;
use Carbon\CarbonImmutable;

final class Charges
{
    /** Calendar bounds and the actual first service instant, all in UTC. */
    public static function period(CarbonImmutable $start, string $interval): array
    {
        [$nominal, $end] = match ($interval) {
            PlanVersion::MONTHLY => [$start->startOfMonth(), $start->startOfMonth()->addMonth()],
            PlanVersion::ANNUAL => [$start->startOfYear(), $start->startOfYear()->addYear()],
            default => abort(409, 'Unsupported billing interval.'),
        };

        return ['starts_at' => $start, 'ends_at' => $end, 'nominal_starts_at' => $nominal, 'nominal_ends_at' => $end,
            'billing_interval' => $interval, 'status' => BillingCycle::OPEN];
    }

    /** Use exact microseconds, even for a fractional day in a leap year. */
    public static function prorate(int $value, CarbonImmutable $start, CarbonImmutable $end, BillingCycle $cycle, bool $round = false): int
    {
        $duration = (int) $end->format('Uu') - (int) $start->format('Uu');
        $denominator = (int) $cycle->nominal_ends_at->format('Uu') - (int) $cycle->nominal_starts_at->format('Uu');
        abort_if($duration < 0 || $duration > $denominator || $denominator <= 0, 409, 'Invalid service period.');

        return BigInteger::of($value)->multipliedBy($duration)
            ->dividedBy($denominator, $round ? RoundingMode::HalfUp : RoundingMode::Down)->toInt();
    }

    public static function limit(int $allowance): int
    {
        return BigInteger::of($allowance)->multipliedBy(11)->dividedBy(10, RoundingMode::Down)->toInt();
    }

    /** Price a half-open segment. Stored price and usage are independent of any waivers. */
    public static function line(PlanVersion $price, BillingCycle $cycle, CarbonImmutable $start, CarbonImmutable $end, int $units): array
    {
        $base = self::prorate($price->base_price_paise, $start, $end, $cycle, true);
        $included = self::prorate($price->included_units, $start, $end, $cycle);
        $extra = max(0, $units - $included);
        $charge = BigInteger::of($extra)->multipliedBy($price->overage_rate_paise)->toInt();

        return [
            'period_starts_at' => $start, 'period_ends_at' => $end,
            'base_price_paise' => $price->base_price_paise, 'included_units' => $price->included_units,
            'overage_rate_paise' => $price->overage_rate_paise,
            'prorated_base_paise' => $base, 'prorated_included_units' => $included,
            'actual_units' => $units, 'overage_units' => $extra, 'overage_amount_paise' => $charge,
            'line_total_paise' => BigInteger::of($base)->plus($charge)->toInt(),
        ];
    }

    /**
     * Extend the average of complete days to the end of the segment. New usage stops at the hard limit,
     * so the estimate does too, but never drops below what has already been accepted.
     */
    public static function project(int $units, int $complete, CarbonImmutable $start, CarbonImmutable $end, CarbonImmutable $today, ?int $limit): int
    {
        $observed = (int) $today->format('Uu') - (int) $start->format('Uu');
        if ($observed <= 0) {
            return $units;
        }
        $length = (int) $end->format('Uu') - (int) $start->format('Uu');
        $estimate = BigInteger::of($complete)->multipliedBy($length)->dividedBy($observed, RoundingMode::Down);
        if ($limit !== null && $estimate->isGreaterThan($limit)) {
            $estimate = BigInteger::of($limit);
        }

        return max($units, $estimate->toInt());
    }
}
