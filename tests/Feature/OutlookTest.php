<?php

namespace Tests\Feature;

use App\Billing\Periods;
use App\Models\Customer;
use App\Models\DailyUsageAggregate;
use App\Models\Merchant;
use App\Models\Plan;
use App\Models\PlanVersion;
use App\Models\Subscription;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class OutlookTest extends TestCase
{
    private Merchant $merchant;

    private PlanVersion $basic;

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDisposableDatabase();
        Queue::fake();
        CarbonImmutable::setTestNow('2028-04-16 12:00:00 UTC');
        $this->merchant = Merchant::create(['name' => 'Outlook fixture', 'api_key_hash' => hash('sha256', 'outlook-test-merchant-key-2028'), 'active' => true]);
        $this->basic = $this->price('Basic', 100000, 10000, 10);
        $this->price('Pro', 200000, 30000, 5);
        $this->price('Annual', 1000000, 120000, 8, 'annual');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    private function price(string $name, int $base, int $included, int $rate, string $interval = 'monthly'): PlanVersion
    {
        $plan = Plan::create(['merchant_id' => $this->merchant->id, 'name' => $name, 'active' => true]);

        return PlanVersion::create(['merchant_id' => $this->merchant->id, 'plan_id' => $plan->id, 'version' => 1, 'base_price_paise' => $base,
            'included_units' => $included, 'overage_rate_paise' => $rate, 'billing_interval' => $interval, 'effective_from' => CarbonImmutable::parse('2028-01-01 UTC')]);
    }

    /** The same units on each of the 15 full days of April. */
    private function customer(int $daily, string $start = '2028-04-01', ?PlanVersion $price = null): Customer
    {
        $owner = ['merchant_id' => $this->merchant->id];
        $customer = Customer::create($owner + ['external_reference' => 'c'.$daily.$start, 'name' => 'Customer '.$daily, 'active' => true]);
        $segment = Subscription::create($owner + ['customer_id' => $customer->id, 'plan_version_id' => ($price ?? $this->basic)->id, 'starts_at' => CarbonImmutable::parse($start.' UTC')]);
        $cycle = Periods::open($segment, CarbonImmutable::now('UTC'));
        for ($day = $segment->starts_at; $daily && $day->lt(CarbonImmutable::now('UTC')->startOfDay()); $day = $day->addDay()) {
            DailyUsageAggregate::create($owner + ['customer_id' => $customer->id, 'billing_cycle_id' => $cycle->id, 'subscription_id' => $segment->id,
                'usage_date' => $day->toDateString(), 'total_units' => $daily, 'event_count' => 1, 'aggregated_at' => $day]);
        }

        return $customer;
    }

    private function outlook(Customer $customer): ?array
    {
        return $this->getJson("/customers/{$customer->id}/usage", ['X-API-Key' => 'outlook-test-merchant-key-2028'])->assertOk()->json('data.outlook');
    }

    public function test_run_out_dates_and_bill_match_hand_calculated_values(): void
    {
        $data = $this->outlook($this->customer(400));

        // 400 a day passes 10,000 after 25 days and the 11,000 limit after 27.5 days.
        $this->assertSame(400, $data['daily_average']);
        $this->assertStringStartsWith('2028-04-26T00:00:00', $data['allowance_reached_at']);
        $this->assertStringStartsWith('2028-04-28T12:00:00', $data['limit_reached_at']);
        // Base 100,000 plus 1,000 extra units at 10 paise.
        $this->assertSame([11000, 110000], [$data['projected_units'], $data['projected_total_paise']]);
    }

    public function test_plans_are_compared_on_the_same_average_month(): void
    {
        // 300 a day is 9,125 a month and 109,500 a year.
        $plans = $this->outlook($this->customer(300))['plans'];
        $this->assertSame(['Annual v1', 'Basic v1', 'Pro v1'], array_column($plans, 'plan'));
        $this->assertSame([83333, 100000, 200000], array_column($plans, 'monthly_cost_paise'));
        $this->assertSame([false, true, false], array_column($plans, 'current'));

        // 350 a day is 10,646 a month (646 extra) and 127,750 a year (7,750 extra).
        $this->assertSame([88500, 106460, 200000], array_column($this->outlook($this->customer(350))['plans'], 'monthly_cost_paise'));

        // 400 a day is over both the Basic and Annual limits, so the cheaper plans must not be suggested.
        $plans = $this->outlook($this->customer(400))['plans'];
        $this->assertSame('Pro v1', $plans[0]['plan']);
        $this->assertSame([true, false, false], array_column($plans, 'covers_usage'));
    }

    public function test_no_dates_when_usage_fits_and_no_outlook_before_a_full_day(): void
    {
        $data = $this->outlook($this->customer(100));
        $this->assertSame([3000, 100000, null, null], [$data['projected_units'], $data['projected_total_paise'], $data['allowance_reached_at'], $data['limit_reached_at']]);

        $this->assertNull($this->outlook($this->customer(0, '2028-04-16')));
        $this->assertSame(0, $this->outlook($this->customer(0))['daily_average']);
    }

    public function test_waived_extra_usage_is_left_out_of_the_expected_bill(): void
    {
        $customer = $this->customer(400);
        $segment = $customer->subscriptions()->sole();
        DB::table('plan_changes')->insert($this->approvedWaiver($segment));

        $this->assertSame(100000, $this->outlook($customer)['projected_total_paise']);
    }

    private function approvedWaiver(Subscription $segment): array
    {
        $now = '2028-04-01 00:00:00';
        $row = ['merchant_id' => $segment->merchant_id, 'customer_id' => $segment->customer_id, 'subscription_id' => $segment->id,
            'new_subscription_id' => $segment->id, 'plan_version_id' => $segment->plan_version_id, 'status' => 'approved',
            'waive_new_overage' => true, 'reason' => 'Goodwill', 'requested_by' => 'test', 'decided_by' => 'test', 'requested_at' => $now, 'decided_at' => $now];

        return array_intersect_key($row, array_flip(DB::getSchemaBuilder()->getColumnListing('plan_changes')));
    }

    public function test_customer_page_shows_the_advice_and_only_their_own_usage(): void
    {
        $customer = $this->customer(400);
        $this->customer(77777, '2028-04-02');
        $user = User::factory()->create(['merchant_id' => $customer->merchant_id, 'customer_id' => $customer->id]);

        $this->actingAs($user)->get('/portal')->assertOk()
            ->assertSee('usage will be blocked around 28 Apr 2028')->assertSee('Extra charges start around 26 Apr 2028')
            ->assertSee('is the cheapest plan that covers this usage')->assertSee('Preview this plan')
            ->assertDontSee('77,777');
    }
}
