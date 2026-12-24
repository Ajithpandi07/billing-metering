<?php

namespace App\Billing;

use App\Models\BillingCycle;
use App\Models\PlanChange;
use App\Models\Subscription;
use Brick\Math\BigInteger;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/** Merchant metrics, read from daily totals and never from raw events. */
class Dashboard
{
    public function __construct(private PriceList $prices) {}

    public function build(int $merchant, CarbonImmutable $now): array
    {
        $cycles = $this->cycles($merchant, $now);

        return [
            'merchant_id' => $merchant,
            'merchant' => DB::table('merchants')->where('id', $merchant)->value('name'),
            'as_of' => $now,
            'usage_updated_at' => $this->updatedAt($merchant, $now),
            'current_cycle' => ['units' => $cycles['units'], 'allowance' => $cycles['allowance']],
            'projected_overage' => $cycles['projected'],
            'overage_customers' => $this->overageCustomers($merchant, $cycles),
            'plans' => $cycles['plans'],
            'top_customers' => $this->topCustomers($merchant, $now, $cycles['customers']),
            'churn_risk' => $this->churnRisk($merchant, $now),
            'daily_usage' => self::dailyUsage($merchant, $now),
        ];
    }

    /** Add up daily rows per customer first, so names and account status are looked up once per customer. */
    private function perCustomer(int $merchant, Builder $totals): Builder
    {
        return DB::query()->fromSub($totals->where('merchant_id', $merchant)->groupBy('customer_id'), 't')
            ->join('customers as c', 'c.id', '=', 't.customer_id')
            ->where('c.merchant_id', $merchant)->where('c.active', true)->select('t.*', 'c.name');
    }

    private function updatedAt(int $merchant, CarbonImmutable $now): ?CarbonImmutable
    {
        $latest = DB::table('daily_usage_aggregates')->where('merchant_id', $merchant)
            ->where('usage_date', '>=', $now->startOfMonth()->subMonth()->toDateString())->max('aggregated_at');

        return $latest === null ? null : CarbonImmutable::parse($latest, 'UTC');
    }

    /** The largest contributors to the projected amount. */
    private function overageCustomers(int $merchant, array $cycles): array
    {
        $amounts = collect($cycles['overage'])->sortDesc()->take(5);
        $names = DB::table('customers')->where('merchant_id', $merchant)->whereIn('id', $amounts->keys())->pluck('name', 'id');

        return $amounts->map(function (int $amount, int $id) use ($names, $cycles) {
            [$used, $allowance] = $cycles['customers'][$id];

            return ['customer_id' => $id, 'name' => $names[$id], 'projected_paise' => $amount,
                'allowance_used_percent' => $allowance > 0 ? round(100 * $used / $allowance, 1) : null];
        })->values()->all();
    }

    /** Calendar month to date, with the share of the current cycle's allowance already used. */
    private function topCustomers(int $merchant, CarbonImmutable $now, array $customers): array
    {
        $rows = $this->perCustomer($merchant, DB::table('daily_usage_aggregates')
            ->whereBetween('usage_date', [$now->startOfMonth()->toDateString(), $now->toDateString()])
            ->selectRaw('customer_id, SUM(total_units) AS units'))
            ->orderByDesc('t.units')->orderBy('t.customer_id')->limit(5)->get();
        $comparison = $this->comparison($merchant, $now, $rows->pluck('customer_id')->all())?->get()->keyBy('customer_id');

        return $rows->map(function ($row) use ($customers, $comparison) {
            [$used, $allowance] = $customers[$row->customer_id] ?? [0, 0];

            return ['customer_id' => (int) $row->customer_id, 'name' => $row->name, 'units' => (int) $row->units,
                'allowance_used_percent' => $allowance > 0 ? round(100 * $used / $allowance, 1) : null,
                'usage_status' => $this->usageStatus($allowance > 0 && $used > $allowance, $comparison?->get($row->customer_id))];
        })->all();
    }

    /** One label per customer. Going over the allowance matters more than the trend. Null means too early to tell. */
    private function usageStatus(bool $over, ?object $compared): ?string
    {
        if ($over) {
            return 'heavy';
        }
        if ($compared === null) {
            return null;
        }
        [$before, $current] = [(int) $compared->previous_units, (int) $compared->current_units];

        return match (true) {
            $before === 0 => 'new',
            $current * 2 < $before => 'dropping',
            $current * 5 >= $before * 6 => 'growing',
            default => 'steady',
        };
    }

    /** The same number of complete days from the start of this month and the previous one. */
    private function comparedDays(CarbonImmutable $now): int
    {
        return min($now->day - 1, $now->startOfMonth()->subMonth()->daysInMonth);
    }

    private function comparison(int $merchant, CarbonImmutable $now, ?array $customers = null): ?Builder
    {
        $days = $this->comparedDays($now);
        if ($days === 0) {
            return null;
        }
        $month = $now->startOfMonth();
        $previous = $month->subMonth();
        $current = [$month->toDateString(), $month->addDays($days - 1)->toDateString()];
        $before = [$previous->toDateString(), $previous->addDays($days - 1)->toDateString()];

        return $this->perCustomer($merchant, DB::table('daily_usage_aggregates')
            ->when($customers !== null, fn ($q) => $q->whereIn('customer_id', $customers))
            ->where(fn ($q) => $q->whereBetween('usage_date', $before)->orWhereBetween('usage_date', $current))
            ->selectRaw('customer_id, SUM(IF(usage_date < ?, total_units, 0)) AS previous_units, SUM(IF(usage_date >= ?, total_units, 0)) AS current_units', [$current[0], $current[0]]));
    }

    private function churnRisk(int $merchant, CarbonImmutable $now): array
    {
        $rows = $this->comparison($merchant, $now)?->whereRaw('t.previous_units > 0 AND t.current_units * 2 < t.previous_units')
            ->orderBy('t.customer_id')->get()
            ->sortBy(fn ($row) => $row->current_units / $row->previous_units)->values() ?? collect();

        return ['compared_days' => $this->comparedDays($now), 'customers' => $rows->map(fn ($row) => [
            'customer_id' => (int) $row->customer_id, 'name' => $row->name,
            'previous_units' => (int) $row->previous_units, 'current_units' => (int) $row->current_units,
            'drop_percent' => round(100 - 100 * $row->current_units / $row->previous_units, 1),
        ])->all()];
    }

    /** The last 30 days for the merchant's active customers, or for one customer. */
    public static function dailyUsage(int $merchant, CarbonImmutable $now, ?int $customer = null): array
    {
        $first = $now->startOfDay()->subDays(29);
        $units = DB::table('daily_usage_aggregates')->where('merchant_id', $merchant)
            ->when($customer !== null, fn ($q) => $q->where('customer_id', $customer),
                fn ($q) => $q->whereNotIn('customer_id', DB::table('customers')->where('merchant_id', $merchant)->where('active', false)->select('id')))
            ->whereBetween('usage_date', [$first->toDateString(), $now->toDateString()])
            ->selectRaw('usage_date, SUM(total_units) AS units')->groupBy('usage_date')->pluck('units', 'usage_date');

        return array_map(function (int $offset) use ($first, $units) {
            $date = $first->addDays($offset)->toDateString();

            return ['date' => $date, 'units' => (int) $units->get($date, 0)];
        }, range(0, 29));
    }

    /** Walk current cycles in bounded pages, with a fixed number of queries per page. */
    private function cycles(int $merchant, CarbonImmutable $now): array
    {
        $stamp = $now->format('Y-m-d H:i:s.u');
        $result = ['units' => 0, 'allowance' => 0, 'customers' => [], 'overage' => [], 'plans' => [],
            'projected' => ['amount_paise' => 0, 'waived_paise' => 0, 'customers' => 0]];

        BillingCycle::forMerchant($merchant)->whereHas('customer', fn ($q) => $q->where('active', true))
            ->where('starts_at', '<=', $stamp)->where('ends_at', '>', $stamp)
            ->chunkById(500, function (Collection $page) use ($merchant, $now, &$result): void {
                $owners = $page->pluck('customer_id');
                $segments = Subscription::forMerchant($merchant)->whereIn('customer_id', $owners)
                    ->where('starts_at', '<=', $now->format('Y-m-d H:i:s.u'))
                    ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $page->min('starts_at')->format('Y-m-d H:i:s.u')))
                    ->orderBy('starts_at')->get();
                $this->prices->attach($merchant, $segments);
                $segments = $segments->groupBy('customer_id');
                $usage = DB::table('daily_usage_aggregates')->where('merchant_id', $merchant)
                    ->whereIn('customer_id', $owners)->whereIn('billing_cycle_id', $page->modelKeys())
                    ->selectRaw('billing_cycle_id, subscription_id, SUM(total_units) AS units, SUM(IF(usage_date < ?, total_units, 0)) AS complete', [$now->toDateString()])
                    ->groupBy('billing_cycle_id', 'subscription_id')->get()
                    ->keyBy(fn ($row) => $row->billing_cycle_id.':'.$row->subscription_id);
                $changes = PlanChange::forMerchant($merchant)->whereIn('customer_id', $owners)->where('status', 'approved')
                    ->where('decided_at', '>=', $page->min('starts_at')->format('Y-m-d H:i:s.u'))
                    ->where(fn ($q) => $q->where('waive_overage', true)->orWhere('waive_new_overage', true))->get();

                foreach ($page as $cycle) {
                    $this->addCycle($cycle, $segments->get($cycle->customer_id, collect()), $usage, $changes, $now->startOfDay(), $result);
                }
            });
        $result['plans'] = collect($result['plans'])->map(fn ($count, $plan) => ['plan' => $plan, 'customers' => $count])
            ->sortByDesc('customers')->values()->all();

        return $result;
    }

    private function addCycle(BillingCycle $cycle, Collection $segments, Collection $usage, Collection $changes, CarbonImmutable $today, array &$result): void
    {
        $used = $allowance = $amount = 0;
        [$cycleStart, $cycleEnd] = [$cycle->starts_at, $cycle->ends_at];
        foreach ($segments as $segment) {
            $closes = $segment->ends_at;
            $start = $segment->starts_at->max($cycleStart);
            $end = $closes === null ? $cycleEnd : $cycleEnd->min($closes);
            if ($end->lte($start)) {
                continue;
            }
            $price = $segment->planVersion;
            $row = $usage->get($cycle->id.':'.$segment->id);
            $units = (int) ($row->units ?? 0);
            $included = Charges::prorate($price->included_units, $start, $end, $cycle);
            $projected = $units;
            if ($closes === null) {
                $projected = Charges::project($units, (int) ($row->complete ?? 0), $start, $end, $today,
                    $price->included_units > 0 ? Charges::limit($included) : null);
                $label = $price->plan->name.' — '.$price->billing_interval;
                $result['plans'][$label] = ($result['plans'][$label] ?? 0) + 1;
            }
            $overage = BigInteger::of(max(0, $projected - $included))->multipliedBy($price->overage_rate_paise)->toInt();
            $waived = $changes->contains(fn ($change) => $change->decided_at->gte($cycleStart)
                && (($change->subscription_id === $segment->id && $change->waive_overage)
                    || ($change->new_subscription_id === $segment->id && $change->waive_new_overage)));
            if ($waived) {
                $result['projected']['waived_paise'] += $overage;
            } else {
                $amount += $overage;
            }
            $used += $units;
            $allowance += $included;
        }
        $result['units'] += $used;
        $result['allowance'] += $allowance;
        $result['customers'][$cycle->customer_id] = [$used, $allowance];
        $result['projected']['amount_paise'] += $amount;
        if ($amount > 0) {
            $result['projected']['customers']++;
            $result['overage'][$cycle->customer_id] = $amount;
        }
    }
}
