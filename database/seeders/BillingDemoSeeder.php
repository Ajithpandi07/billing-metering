<?php

namespace Database\Seeders;

use App\Models\BillingCycle;
use App\Models\Customer;
use App\Models\DailyUsageAggregate;
use App\Models\Invoice;
use App\Models\InvoiceItem;
use App\Models\Merchant;
use App\Models\Plan;
use App\Models\PlanVersion;
use App\Models\Subscription;
use App\Models\UsageEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use LogicException;

/** Repeatable local fixtures with known billing and dashboard outcomes. */
class BillingDemoSeeder extends Seeder
{
    /** Fictional businesses. The external reference records which usage scenario each one demonstrates. */
    private const NAMES = [
        'Alpha API Services' => [
            'steady' => 'Lakeview Dental Care', 'heavy' => 'Kaveri Logistics', 'churn-risk' => 'Sunrise Bakery',
            'dormant' => 'Oakridge Interiors', 'mid-cycle' => 'Pixel Print Studio', 'upgrade' => 'Meridian Travels',
            'annual' => 'Bluestone Academy',
        ],
        'Beta Cloud Tools' => [
            'steady' => 'Marigold Florists', 'heavy' => 'Vertex Couriers', 'churn-risk' => 'Copperpot Kitchens',
            'dormant' => 'Hilltop Furniture', 'mid-cycle' => 'Juniper Wellness', 'upgrade' => 'Anchor Textiles',
            'annual' => 'Cedar Grove School',
        ],
    ];

    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new LogicException('Billing demo fixtures are restricted to local and testing environments.');
        }

        DB::transaction(function (): void {
            foreach (['alpha' => 'Alpha API Services', 'beta' => 'Beta Cloud Tools'] as $code => $name) {
                $merchant = Merchant::firstOrCreate(
                    ['api_key_hash' => hash('sha256', "billing-demo-{$code}-local-only-2026")],
                    ['name' => $name, 'active' => true],
                );
                // Anchor to the original seed date so a repeated seed does not create overlapping subscriptions.
                $anchor = CarbonImmutable::parse($merchant->created_at)->utc();
                $month = $anchor->startOfMonth();
                $previous = $month->subMonth();
                $cutoff = $anchor->startOfDay();

                $basic = $this->price($merchant, 'Basic', 1, 100000, 10000, 10, $previous);
                $this->price($merchant, 'Basic', 2, 120000, 12000, 10, $month);
                $pro = $this->price($merchant, 'Pro', 1, 200000, 30000, 5, $previous);
                $annual = $this->price($merchant, 'Annual', 1, 1000000, 120000, 8, $month, PlanVersion::ANNUAL);

                $profiles = [
                    'steady' => [200, 200],
                    'heavy' => [900, 1100],
                    'churn-risk' => [500, 100],
                    'dormant' => [400, 0],
                    'mid-cycle' => [700, 500],
                    'upgrade' => [600, 850],
                ];

                foreach ($profiles as $reference => [$previousDaily, $currentDaily]) {
                    $customer = $this->customer($merchant, $reference);
                    $start = $reference === 'mid-cycle' ? $previous->addDays(14) : $previous;
                    $change = $reference === 'upgrade' ? $previous->addDays(14)->addHours(12) : null;
                    $old = $this->subscription($customer, $basic, $start, $change);
                    $segments = [$old];
                    if ($change !== null) {
                        $segments[] = $this->subscription($customer, $pro, $change, null);
                    }

                    $closed = $this->cycle($customer, $start, $month, $previous, $month, PlanVersion::MONTHLY, true);
                    $this->seedCycleUsage($closed, $segments, $previousDaily, $month);
                    $this->seedHistoricalInvoice($closed, $segments);

                    $open = $this->cycle($customer, $month, $month->addMonth(), $month, $month->addMonth(), PlanVersion::MONTHLY, false);
                    $this->seedCycleUsage($open, $segments, $currentDaily, $cutoff);
                }

                $customer = $this->customer($merchant, 'annual');
                $annualSubscription = $this->subscription($customer, $annual, $month, null);
                $annualCycle = $this->cycle($customer, $month, $month->startOfYear()->addYear(), $month->startOfYear(), $month->startOfYear()->addYear(), PlanVersion::ANNUAL, false);
                $this->seedCycleUsage($annualCycle, [$annualSubscription], 300, $cutoff);
            }
        });
    }

    private function customer(Merchant $merchant, string $reference): Customer
    {
        return Customer::firstOrCreate([
            'merchant_id' => $merchant->id,
            'external_reference' => $reference,
        ], ['name' => self::NAMES[$merchant->name][$reference], 'active' => true]);
    }

    private function price(Merchant $merchant, string $name, int $version, int $base, int $included, int $rate, CarbonImmutable $effective, string $interval = PlanVersion::MONTHLY): PlanVersion
    {
        $plan = Plan::firstOrCreate(['merchant_id' => $merchant->id, 'name' => $name], ['active' => true]);

        return PlanVersion::firstOrCreate([
            'merchant_id' => $merchant->id,
            'plan_id' => $plan->id,
            'version' => $version,
        ], [
            'base_price_paise' => $base,
            'included_units' => $included,
            'overage_rate_paise' => $rate,
            'billing_interval' => $interval,
            'effective_from' => $effective,
        ]);
    }

    private function subscription(Customer $customer, PlanVersion $price, CarbonImmutable $start, ?CarbonImmutable $end): Subscription
    {
        return Subscription::firstOrCreate([
            'merchant_id' => $customer->merchant_id,
            'customer_id' => $customer->id,
            'starts_at' => $start,
        ], ['plan_version_id' => $price->id, 'ends_at' => $end]);
    }

    private function cycle(Customer $customer, CarbonImmutable $start, CarbonImmutable $end, CarbonImmutable $nominalStart, CarbonImmutable $nominalEnd, string $interval, bool $closed): BillingCycle
    {
        return BillingCycle::firstOrCreate([
            'merchant_id' => $customer->merchant_id,
            'customer_id' => $customer->id,
            'starts_at' => $start,
        ], [
            'ends_at' => $end,
            'nominal_starts_at' => $nominalStart,
            'nominal_ends_at' => $nominalEnd,
            'billing_interval' => $interval,
            'status' => $closed ? BillingCycle::INVOICED : BillingCycle::OPEN,
            'closed_at' => $closed ? $end : null,
        ]);
    }

    /** Seed two events per active UTC day and segment, with matching daily aggregates. */
    private function seedCycleUsage(BillingCycle $cycle, array $segments, int $dailyUnits, CarbonImmutable $cutoff): void
    {
        if ($dailyUnits === 0) {
            return;
        }

        foreach ($segments as $segment) {
            $start = $cycle->starts_at->max($segment->starts_at);
            $end = $cycle->ends_at->min($segment->ends_at ?? $cycle->ends_at)->min($cutoff);

            for ($day = $start->startOfDay(); $day->lt($end); $day = $day->addDay()) {
                $first = $day->max($start);
                $last = $day->addDay()->min($end);
                if ($first->gte($last)) {
                    continue;
                }

                $midpoint = $first->addSeconds(intdiv($last->getTimestamp() - $first->getTimestamp(), 2));
                $firstUnits = intdiv($dailyUnits, 2);
                $secondUnits = $dailyUnits - $firstUnits;
                foreach ([[$first, $firstUnits], [$midpoint, $secondUnits]] as $index => [$occurred, $units]) {
                    UsageEvent::firstOrCreate([
                        'merchant_id' => $cycle->merchant_id,
                        'idempotency_key' => "demo-{$cycle->id}-{$segment->id}-{$day->toDateString()}-{$index}",
                    ], [
                        'customer_id' => $cycle->customer_id,
                        'subscription_id' => $segment->id,
                        'billing_cycle_id' => $cycle->id,
                        'occurred_at' => $occurred,
                        'usage_date' => $day->toDateString(),
                        'units' => $units,
                        'payload_hash' => UsageEvent::hashPayload($cycle->customer_id, $units, $occurred),
                    ]);
                }
                DailyUsageAggregate::firstOrCreate([
                    'merchant_id' => $cycle->merchant_id,
                    'customer_id' => $cycle->customer_id,
                    'billing_cycle_id' => $cycle->id,
                    'subscription_id' => $segment->id,
                    'usage_date' => $day->toDateString(),
                ], ['total_units' => $dailyUnits, 'event_count' => 2, 'aggregated_at' => $cutoff]);
            }
        }
    }

    /** Historical fixture calculations use exact integer arithmetic, separate from the future billing service. */
    private function seedHistoricalInvoice(BillingCycle $cycle, array $segments): void
    {
        $items = [];
        $nominalSeconds = $cycle->nominal_ends_at->getTimestamp() - $cycle->nominal_starts_at->getTimestamp();
        foreach ($segments as $segment) {
            $start = $cycle->starts_at->max($segment->starts_at);
            $end = $cycle->ends_at->min($segment->ends_at ?? $cycle->ends_at);
            if ($start->gte($end)) {
                continue;
            }
            $seconds = $end->getTimestamp() - $start->getTimestamp();
            $price = $segment->planVersion;
            $base = intdiv(2 * $price->base_price_paise * $seconds + $nominalSeconds, 2 * $nominalSeconds);
            $included = intdiv($price->included_units * $seconds, $nominalSeconds);
            $actual = (int) $cycle->dailyUsageAggregates()->where('subscription_id', $segment->id)->sum('total_units');
            $overage = max(0, $actual - $included);
            $overageAmount = $overage * $price->overage_rate_paise;
            $items[] = [
                'merchant_id' => $cycle->merchant_id,
                'customer_id' => $cycle->customer_id,
                'subscription_id' => $segment->id,
                'period_starts_at' => $start,
                'period_ends_at' => $end,
                'base_price_paise' => $price->base_price_paise,
                'included_units' => $price->included_units,
                'overage_rate_paise' => $price->overage_rate_paise,
                'prorated_base_paise' => $base,
                'prorated_included_units' => $included,
                'actual_units' => $actual,
                'overage_units' => $overage,
                'overage_amount_paise' => $overageAmount,
                'line_total_paise' => $base + $overageAmount,
            ];
        }
        $invoice = Invoice::firstOrCreate([
            'merchant_id' => $cycle->merchant_id,
            'customer_id' => $cycle->customer_id,
            'billing_cycle_id' => $cycle->id,
        ], [
            'base_total_paise' => array_sum(array_column($items, 'prorated_base_paise')),
            'overage_total_paise' => array_sum(array_column($items, 'overage_amount_paise')),
            'total_paise' => array_sum(array_column($items, 'line_total_paise')),
            'issued_at' => $cycle->ends_at,
        ]);
        foreach ($items as $item) {
            InvoiceItem::firstOrCreate([
                'merchant_id' => $item['merchant_id'],
                'customer_id' => $item['customer_id'],
                'invoice_id' => $invoice->id,
                'subscription_id' => $item['subscription_id'],
            ], $item);
        }
    }
}
