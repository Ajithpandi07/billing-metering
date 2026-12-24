<?php

namespace Tests\Feature;

use App\Billing\Periods;
use App\Billing\PriceList;
use App\Models\Customer;
use App\Models\DailyUsageAggregate;
use App\Models\Merchant;
use App\Models\Plan;
use App\Models\PlanVersion;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class DashboardTest extends TestCase
{
    private const KEY = 'dashboard-test-merchant-key-2028';

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDisposableDatabase();
        Queue::fake();
        CarbonImmutable::setTestNow('2028-04-16 12:00:00 UTC');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    private function merchant(): Merchant
    {
        return Merchant::create(['name' => 'Dashboard fixture', 'api_key_hash' => hash('sha256', self::KEY), 'active' => true]);
    }

    private function price(Merchant $merchant, string $name, int $included = 10000): PlanVersion
    {
        $plan = Plan::create(['merchant_id' => $merchant->id, 'name' => $name, 'active' => true]);

        return PlanVersion::create(['merchant_id' => $merchant->id, 'plan_id' => $plan->id, 'version' => 1, 'base_price_paise' => 100000,
            'included_units' => $included, 'overage_rate_paise' => 10, 'billing_interval' => 'monthly', 'effective_from' => CarbonImmutable::parse('2028-01-01 UTC')]);
    }

    /** Daily units for the first 15 days of March and April. */
    private function customer(PlanVersion $price, string $name, int $march, int $april): Customer
    {
        $customer = Customer::create(['merchant_id' => $price->merchant_id, 'external_reference' => $name, 'name' => $name, 'active' => true]);
        $segment = Subscription::create(['merchant_id' => $price->merchant_id, 'customer_id' => $customer->id,
            'plan_version_id' => $price->id, 'starts_at' => CarbonImmutable::parse('2028-03-01 UTC')]);
        Periods::open($segment, CarbonImmutable::now('UTC'));
        foreach (['2028-03' => $march, '2028-04' => $april] as $month => $units) {
            for ($day = 1; $units > 0 && $day <= 15; $day++) {
                $this->day($customer, sprintf('%s-%02d', $month, $day), $units);
            }
        }

        return $customer;
    }

    private function day(Customer $customer, string $date, int $units): void
    {
        $cycle = $customer->billingCycles()->where('starts_at', '<=', $date.' 00:00:00')->where('ends_at', '>', $date.' 00:00:00')->sole();
        DailyUsageAggregate::create(['merchant_id' => $customer->merchant_id, 'customer_id' => $customer->id, 'billing_cycle_id' => $cycle->id,
            'subscription_id' => $customer->subscriptions()->sole()->id, 'usage_date' => $date, 'total_units' => $units, 'event_count' => 1,
            'aggregated_at' => CarbonImmutable::now('UTC')]);
    }

    private function dashboard(int $merchant)
    {
        Cache::forget("billing:dashboard:{$merchant}");

        return $this->getJson("/merchants/{$merchant}/dashboard", ['X-API-Key' => self::KEY]);
    }

    public function test_metrics_match_hand_calculated_values(): void
    {
        $merchant = $this->merchant();
        $basic = $this->price($merchant, 'Basic');
        $this->price($merchant, 'Pro', 30000);
        $capped = $this->customer($basic, 'capped', 0, 400);
        $this->day($capped, '2028-04-16', 50);
        $this->customer($basic, 'over', 0, 350);
        $risk = $this->customer($basic, 'risk', 300, 100);
        $half = $this->customer($basic, 'exactly-half', 200, 100);
        $this->day($half, '2028-03-20', 9000);
        $gone = $this->customer($basic, 'gone', 100, 0);
        $closed = $this->customer($basic, 'closed-account', 500, 700);
        $closed->update(['active' => false]);

        $data = $this->dashboard($merchant->id)->assertOk()->json('data');

        $this->assertSame(['capped', 'over', 'risk', 'exactly-half'], array_column($data['top_customers'], 'name'));
        $this->assertSame([6050, 5250, 1500, 1500], array_column($data['top_customers'], 'units'));
        $this->assertSame(['new', 'new', 'dropping', 'steady'], array_column($data['top_customers'], 'usage_status'));
        $this->assertSame(60.5, $data['top_customers'][0]['allowance_used_percent']);
        // capped: 12,000 projected, stopped at 11,000 -> 1,000 x 10. over: 10,500 -> 500 x 10.
        $this->assertSame(['amount_paise' => 15000, 'waived_paise' => 0, 'customers' => 2], $data['projected_overage']);
        $this->assertSame([['capped', 10000], ['over', 5000]], array_map(fn ($row) => [$row['name'], $row['projected_paise']], $data['overage_customers']));
        $this->assertSame(15, $data['churn_risk']['compared_days']);
        $this->assertSame([$gone->id, $risk->id], array_column($data['churn_risk']['customers'], 'customer_id'));
        $this->assertEquals([100, 66.7], array_column($data['churn_risk']['customers'], 'drop_percent'));
        $this->assertSame(['units' => 14300, 'allowance' => 50000], $data['current_cycle']);
        $this->assertSame([['plan' => 'Basic — monthly', 'customers' => 5]], $data['plans']);
        $this->assertCount(30, $data['daily_usage']);
        $this->assertSame(['date' => '2028-04-16', 'units' => 50], $data['daily_usage'][29]);

        $target = PlanVersion::forMerchant($merchant->id)->where('included_units', 30000)->sole();
        $this->postJson("/customers/{$capped->id}/plan-changes", ['plan_version_id' => $target->id, 'waive_overage' => true, 'reason' => 'Retention'],
            ['X-API-Key' => self::KEY, 'Idempotency-Key' => 'dash-change'])->assertOk();
        // The old segment ran 15.5 of 30 days: 5,166 included, 884 over, all waived. The new one has no complete day yet.
        $this->assertSame(['amount_paise' => 5000, 'waived_paise' => 8840, 'customers' => 1], $this->dashboard($merchant->id)->json('data.projected_overage'));
    }

    public function test_usage_status_prefers_heavy_over_the_monthly_trend(): void
    {
        $merchant = $this->merchant();
        $basic = $this->price($merchant, 'Basic');
        $this->customer($basic, 'heavy', 700, 700);
        $this->customer($basic, 'growing', 500, 600);
        $this->customer($basic, 'steady', 500, 599);
        $this->assertSame(['heavy' => 'heavy', 'growing' => 'growing', 'steady' => 'steady'],
            array_column($this->dashboard($merchant->id)->json('data.top_customers'), 'usage_status', 'name'));
    }

    public function test_first_of_the_month_has_no_comparison_or_projection(): void
    {
        CarbonImmutable::setTestNow('2028-04-01 06:00:00 UTC');
        $merchant = $this->merchant();
        $this->customer($this->price($merchant, 'Basic'), 'new-month', 500, 0);
        $this->dashboard($merchant->id)->assertOk()->assertJsonPath('data.churn_risk', ['compared_days' => 0, 'customers' => []])
            ->assertJsonPath('data.projected_overage.amount_paise', 0);
    }

    public function test_only_the_owning_merchant_can_read_the_dashboard(): void
    {
        $this->getJson('/merchants/1/dashboard')->assertUnauthorized();
        $this->getJson('/merchants/2/dashboard', ['X-API-Key' => 'billing-demo-alpha-local-only-2026'])->assertNotFound();
        $this->getJson('/merchants/1/dashboard', ['Authorization' => 'Bearer customer-demo-alpha-steady-local-only-2026'])->assertForbidden();
    }

    public function test_query_count_does_not_grow_with_customers(): void
    {
        $merchant = $this->merchant();
        $price = $this->price($merchant, 'Basic');
        $count = function () use ($merchant): int {
            DB::flushQueryLog();
            DB::enableQueryLog();
            $this->dashboard($merchant->id)->assertOk();
            DB::disableQueryLog();

            return count(DB::getQueryLog());
        };
        $this->customer($price, 'first', 100, 100);
        $count();
        $one = $count();
        foreach (range(1, 8) as $number) {
            $this->customer($price, "extra-{$number}", 100, 100);
        }
        $this->assertSame($one, $count());
    }

    public function test_price_list_is_cached_and_replaced_after_a_committed_change(): void
    {
        // Invalidation waits for a real commit, so this test commits and then removes its own rows.
        DB::rollBack();
        $merchant = $this->merchant();
        try {
            $price = $this->price($merchant, 'Basic');
            $prices = app(PriceList::class);
            $now = CarbonImmutable::now('UTC');
            $prices->offered($merchant->id, $now);
            DB::enableQueryLog();
            $this->assertSame([$price->id], $prices->offered($merchant->id, $now)->pluck('id')->all());
            $this->assertCount(0, DB::getQueryLog());

            DB::beginTransaction();
            $next = PlanVersion::create(['version' => 2, 'base_price_paise' => 120000, 'effective_from' => $now]
                + $price->only(['merchant_id', 'plan_id', 'included_units', 'overage_rate_paise', 'billing_interval']));
            $this->assertSame([$price->id], $prices->offered($merchant->id, $now)->pluck('id')->all());
            $this->assertSame([$next->id], $prices->offered($merchant->id, $now, true)->pluck('id')->all());
            DB::commit();
            $this->assertSame([$next->id], $prices->offered($merchant->id, $now)->pluck('id')->all());

            $held = new Subscription(['merchant_id' => $merchant->id, 'plan_version_id' => $price->id]);
            $prices->attach($merchant->id, [$held]);
            $this->assertSame(100000, $held->planVersion->base_price_paise);

            $price->plan->update(['active' => false]);
            $this->assertCount(0, $prices->offered($merchant->id, $now));
        } finally {
            foreach (['plan_versions', 'plans'] as $table) {
                DB::table($table)->where('merchant_id', $merchant->id)->delete();
            }
            DB::table('merchants')->where('id', $merchant->id)->delete();
        }
    }
}
