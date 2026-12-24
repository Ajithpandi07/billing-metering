<?php

namespace Tests\Feature;

use App\Billing\Charges;
use App\Billing\InvoiceCalculator;
use App\Billing\Periods;
use App\Jobs\AggregateUsageDay;
use App\Jobs\IssueInvoice;
use App\Models\BillingCycle;
use App\Models\Customer;
use App\Models\PlanVersion;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class BillingWorkflowTest extends TestCase
{
    private array $merchant = ['X-API-Key' => 'billing-demo-alpha-local-only-2026'];

    private array $customer = ['Authorization' => 'Bearer customer-demo-alpha-steady-local-only-2026'];

    protected function setUp(): void
    {
        parent::setUp();
        $this->useDisposableDatabase();
        Queue::fake();
        CarbonImmutable::setTestNow('2028-04-16 00:00:00 UTC');
    }

    protected function tearDown(): void
    {
        CarbonImmutable::setTestNow();
        if (DB::transactionLevel() > 0) {
            DB::rollBack();
        }
        parent::tearDown();
    }

    private function fixture(): Customer
    {
        $customer = Customer::factory()->create(['merchant_id' => 1]);
        $start = CarbonImmutable::parse('2028-04-01 00:00:00 UTC');
        $subscription = Subscription::create(['merchant_id' => 1, 'customer_id' => $customer->id, 'plan_version_id' => 1, 'starts_at' => $start]);
        Periods::open($subscription, $start);

        return $customer;
    }

    private function event(int $id, int $units, string $key, string $time = '2028-04-15T12:00:00Z')
    {
        return $this->postJson('/usage', ['customer_id' => $id, 'units' => $units, 'occurred_at' => $time],
            $this->merchant + ['Idempotency-Key' => $key]);
    }

    public function test_usage_thresholds_retry_and_batch_rollback(): void
    {
        $c = $this->fixture();
        $this->event($c->id, 8000, 'at-80')->assertCreated();
        $this->event($c->id, 3001, 'too-high')->assertStatus(409)->assertHeader('X-Usage-Remaining', '3000');
        $this->assertSame(1, DB::table('usage_warnings')->where('customer_id', $c->id)->count());
        $accepted = $this->event($c->id, 3000, 'at-110')->assertCreated();
        $this->event($c->id, 3000, 'at-110')->assertExactJson($accepted->json());
        $this->event($c->id, 1, 'blocked')->assertStatus(409);
        $this->assertSame([80, 100, 110], DB::table('usage_warnings')->where('customer_id', $c->id)->orderBy('threshold')->pluck('threshold')->all());
        $this->assertSame(2, $c->usageEvents()->count());
        $this->postJson('/customers/'.$c->id.'/plan-changes', ['plan_version_id' => 3], $this->merchant + ['Idempotency-Key' => 'after-limit'])->assertOk();
        $this->event($c->id, 10, 'new-period', '2028-04-16T00:00:00Z')->assertCreated();
        $this->event($c->id, 2, 'old-late')->assertStatus(409);
    }

    public function test_merchant_decisions_replay_scope_and_rejection(): void
    {
        $header = $this->customer + ['Idempotency-Key' => 'first-request'];
        $path = '/me/plan-change-requests';
        $this->getJson('/me/usage')->assertUnauthorized();
        $this->getJson('/customers/8/usage', $this->merchant)->assertNotFound();
        $this->getJson('/invoices/2', $this->customer)->assertNotFound();
        $this->getJson('/invoices/7', $this->merchant)->assertNotFound();
        $this->postJson($path, ['plan_version_id' => 7], $header)->assertStatus(409);
        $this->postJson($path, ['plan_version_id' => 4], $header)->assertOk()->assertJsonPath('data.status', 'pending');
        $id = DB::table('plan_changes')->where('customer_id', 1)->where('status', 'pending')->value('id');
        $this->postJson($path, ['plan_version_id' => 4], $header)->assertJsonPath('data.id', $id);
        $this->postJson($path, ['plan_version_id' => 3], $header)->assertStatus(409);
        $this->postJson('/plan-change-requests/'.$id.'/approve', ['reason' => 'Approve'], $header)->assertForbidden();
        $this->postJson('/plan-change-requests/'.$id.'/approve', ['reason' => 'Approve'], ['X-API-Key' => 'billing-demo-beta-local-only-2026', 'Idempotency-Key' => 'x'])->assertNotFound();
        $this->postJson('/plan-change-requests/'.$id.'/reject', ['reason' => 'Keep monthly pricing'], $this->merchant + ['Idempotency-Key' => 'review-1'])->assertJsonPath('data.status', 'rejected');
        $this->postJson('/plan-change-requests/'.$id.'/approve', ['reason' => 'Approve'], $this->merchant + ['Idempotency-Key' => 'review-2'])->assertStatus(409);
        $this->getJson('/me/plan-change-requests', $this->customer)->assertJsonPath('data.0.reason', 'Keep monthly pricing');
    }

    public function test_finalization_fills_missing_daily_totals_prices_segments_and_retries(): void
    {
        $c = $this->fixture();
        $cycle = $c->billingCycles()->firstOrFail();
        $this->event($c->id, 6000, 'before')->assertCreated();
        $change = $this->postJson('/customers/'.$c->id.'/plan-changes', [
            'plan_version_id' => 3, 'waive_upgrade' => true, 'waive_overage' => true, 'reason' => 'Account retention',
        ], $this->merchant + ['Idempotency-Key' => 'direct'])->assertOk()->json('data');
        $this->event($c->id, 16000, 'after', '2028-04-16T00:00:00Z')->assertCreated()
            ->assertJsonPath('data.subscription_id', $change['new_subscription_id']);
        $this->assertCount(0, $cycle->dailyUsageAggregates()->get());
        CarbonImmutable::setTestNow('2028-05-01 01:00:01 UTC');
        $job = new IssueInvoice(1, $c->id, $cycle->id);
        $job->handle(app(InvoiceCalculator::class));
        $job->handle(app(InvoiceCalculator::class));
        $this->assertSame(1, $c->invoices()->count());
        $bill = $c->invoices()->firstOrFail();
        $this->assertSame(150000, $bill->base_total_paise);
        $this->assertSame(15000, $bill->overage_total_paise);
        $this->assertSame(105000, $bill->total_paise);
        $this->assertSame(2, $bill->items()->count());
        $this->assertSame(22000, (int) $cycle->dailyUsageAggregates()->sum('total_units'));
        $this->event($c->id, 6000, 'before')->assertCreated();
        $this->event($c->id, 1, 'late')->assertStatus(409);
        $url = '/invoices/'.$bill->id.'/credits';
        $payload = ['kind' => 'overage', 'subscription_id' => $change['new_subscription_id'], 'reason' => 'Goodwill'];
        $headers = $this->merchant + ['Idempotency-Key' => 'credit-1'];
        $credit = $this->postJson($url, $payload, $headers)->assertOk()->json();
        $this->postJson($url, $payload, $headers)->assertExactJson($credit);
        $this->postJson($url, $payload, $this->merchant + ['Idempotency-Key' => 'credit-2'])->assertStatus(409);
        $this->getJson('/invoices/'.$bill->id, $this->merchant)->assertJsonPath('data.due_paise', 100000)->assertJsonPath('data.waived_paise', 60000);
        $this->assertSame(105000, $bill->refresh()->total_paise);
    }

    public function test_annual_switch_closes_month_and_creates_a_prorated_annual_cycle(): void
    {
        $c = $this->fixture();
        $cycle = $c->billingCycles()->firstOrFail();
        $this->postJson('/customers/'.$c->id.'/plan-changes', ['plan_version_id' => 4], $this->merchant + ['Idempotency-Key' => 'annual'])->assertOk();
        $this->assertSame('closing', $cycle->refresh()->status);
        $new = $c->billingCycles()->where('status', 'open')->firstOrFail();
        $this->assertTrue($new->starts_at->equalTo($cycle->ends_at));
        $this->assertSame('2029-01-01', $new->ends_at->toDateString());
        (new IssueInvoice(1, $c->id, $cycle->id))->handle(app(InvoiceCalculator::class));
        $this->assertSame(50000, $cycle->invoice->total_paise);
        $this->assertSame(intdiv(120000 * 260, 366), app(InvoiceCalculator::class)->calculate($new)['items'][0]['prorated_included_units']);
    }

    public function test_integer_proration_with_exact_allowance_zero_and_extra_units(): void
    {
        $cycle = new BillingCycle(Charges::period(CarbonImmutable::parse('2028-04-01 UTC'), 'monthly'));
        $price = PlanVersion::findOrFail(1);
        foreach ([0 => 50000, 5000 => 50000, 5001 => 50010, 7000 => 70000] as $units => $expected) {
            $line = Charges::line($price, $cycle, $cycle->starts_at->addDays(15), $cycle->ends_at, $units);
            $this->assertSame($expected, $line['line_total_paise']);
        }
        $this->assertSame(100000, Charges::prorate(100000, $cycle->starts_at, $cycle->ends_at, $cycle, true));
        $this->assertSame(1, Charges::prorate(1, $cycle->starts_at->addDays(15), $cycle->ends_at, $cycle, true));
        $this->assertSame(0, Charges::prorate(1, $cycle->starts_at->addDays(15), $cycle->ends_at, $cycle));
    }

    public function test_customer_approval_scope_and_stale_decision_prevention(): void
    {
        $body = ['plan_version_id' => 3];
        $result = $this->postJson('/me/plan-change-requests', $body, $this->customer + ['Idempotency-Key' => 'customer-test'])->assertOk()->json('data');
        $path = '/plan-change-requests/'.$result['id'].'/approve';
        $this->postJson($path, ['waive_upgrade' => true], $this->merchant + ['Idempotency-Key' => 'no-reason'])->assertUnprocessable();
        $this->postJson($path, ['expected_subscription_id' => 999999], $this->merchant + ['Idempotency-Key' => 'stale-preview'])->assertStatus(409);
        $params = ['waive_upgrade' => true, 'reason' => 'Reference customer'];
        $head = $this->merchant + ['Idempotency-Key' => 'grant'];
        $decision = $this->postJson($path, $params, $head)->assertOk()->assertJsonPath('data.status', 'approved')->json();
        $this->postJson($path, $params, $head)->assertExactJson($decision);
        $this->postJson($path, $params, $this->merchant + ['Idempotency-Key' => 'another-grant'])->assertStatus(409);
        $this->assertSame(1, Subscription::where('customer_id', 1)->whereNull('ends_at')->count());
        $this->getJson('/me/usage', $this->customer)->assertJsonPath('data.price.id', 3);
        $this->getJson('/me/usage', ['Authorization' => 'Bearer customer-demo-beta-steady-local-only-2026'])->assertJsonPath('data.customer_id', 8);
    }

    public function test_schedule_bills_inactive_usage_and_renews_once(): void
    {
        $customer = Customer::findOrFail(4);
        $period = $customer->billingCycles()->where('status', BillingCycle::OPEN)->firstOrFail();
        CarbonImmutable::setTestNow($period->ends_at->addHour()->addSecond());
        $this->artisan('billing:dispatch')->assertSuccessful();
        $this->artisan('billing:dispatch')->assertSuccessful();
        $this->assertSame(1, $customer->billingCycles()->where('starts_at', $period->ends_at)->count());
        Queue::assertPushed(IssueInvoice::class, fn ($job) => $job->cycleId === $period->id);
        $job = new IssueInvoice($customer->merchant_id, $customer->id, $period->id);
        $job->handle(app(InvoiceCalculator::class));
        $this->assertSame(100000, $period->invoice->total_paise);
        $this->assertSame(0, $period->invoice->items()->sum('actual_units'));
    }

    public function test_same_day_upgrade_followed_by_downgrade_preserves_all_segments(): void
    {
        $customer = $this->fixture();
        $period = $customer->billingCycles()->firstOrFail();
        $url = '/customers/'.$customer->id.'/plan-changes';
        $this->postJson($url, ['plan_version_id' => 3], $this->merchant + ['Idempotency-Key' => 'up'])->assertOk();
        CarbonImmutable::setTestNow('2028-04-16 12:00:00 UTC');
        $this->postJson($url, ['plan_version_id' => 2], $this->merchant + ['Idempotency-Key' => 'down'])->assertOk();
        $bill = app(InvoiceCalculator::class)->calculate($period);
        $this->assertSame(3, count($bill['items']));
        $this->assertSame([50000, 3333, 58000], array_column($bill['items'], 'prorated_base_paise'));
        $this->assertSame([5000, 500, 5800], array_column($bill['items'], 'prorated_included_units'));
        $this->assertSame(111333, $bill['total_paise']);
    }

    public function test_zero_allowance_is_metered_and_does_not_generate_percentage_warnings(): void
    {
        $customer = Customer::factory()->create(['merchant_id' => 1]);
        $price = PlanVersion::factory()->create([
            'merchant_id' => 1, 'plan_id' => 1, 'version' => 99, 'included_units' => 0, 'overage_rate_paise' => 3,
            'effective_from' => CarbonImmutable::parse('2028-04-01 UTC'),
        ]);
        $start = CarbonImmutable::parse('2028-04-01 UTC');
        $segment = Subscription::create(['merchant_id' => 1, 'customer_id' => $customer->id, 'plan_version_id' => $price->id, 'starts_at' => $start]);
        $cycle = Periods::open($segment, $start);
        $this->event($customer->id, 37, 'metered-only')->assertCreated();
        $item = app(InvoiceCalculator::class)->calculate($cycle)['items'][0];
        $this->assertSame(37, $item['overage_units']);
        $this->assertSame(111, $item['overage_amount_paise']);
        $this->assertSame(0, DB::table('usage_warnings')->where('customer_id', $customer->id)->count());
    }

    public function test_aggregation_job_is_retry_safe_and_late_events_refresh_its_bucket(): void
    {
        $c = $this->fixture();
        $cycle = $c->billingCycles()->firstOrFail();
        $job = new AggregateUsageDay(1, $c->id, $cycle->id, '2028-04-15');
        $this->event($c->id, 33, 'bucket-first')->assertCreated();
        $job->handle();
        $job->handle();
        $this->assertSame(33, $cycle->dailyUsageAggregates()->sole()->total_units);
        $this->event($c->id, 9, 'bucket-late')->assertCreated();
        $job->handle();
        $row = $cycle->dailyUsageAggregates()->sole();
        $this->assertSame(42, $row->total_units);
        $this->assertSame(2, $row->event_count);
        $cycle->update(['status' => BillingCycle::CLOSING]);
        $this->event($c->id, 5, 'frozen')->assertStatus(409);
    }

    public function test_usage_after_a_scheduler_outage_does_not_skip_an_unbilled_period(): void
    {
        $customer = $this->fixture();
        CarbonImmutable::setTestNow('2028-06-10 00:00:00 UTC');
        $this->event($customer->id, 5, 'after-outage', '2028-06-09T00:00:00Z')->assertCreated();
        $this->artisan('billing:dispatch')->assertSuccessful();

        $starts = $customer->billingCycles()->orderBy('starts_at')->get()->map(fn ($cycle) => $cycle->starts_at->toDateString())->all();
        $this->assertSame(['2028-04-01', '2028-05-01', '2028-06-01'], $starts);
        $may = $customer->billingCycles()->where('starts_at', '2028-05-01 00:00:00')->sole();
        Queue::assertPushed(IssueInvoice::class, fn ($job) => $job->cycleId === $may->id);
    }

    public function test_one_inconsistent_customer_does_not_block_other_renewals_or_invoices(): void
    {
        $broken = $this->fixture();
        Subscription::create(['merchant_id' => 1, 'customer_id' => $broken->id, 'plan_version_id' => 3, 'starts_at' => CarbonImmutable::parse('2028-04-02 UTC')]);
        $healthy = $this->fixture();
        $due = $healthy->billingCycles()->sole();
        CarbonImmutable::setTestNow('2028-05-01 01:00:01 UTC');

        $this->artisan('billing:dispatch')->assertFailed();
        $this->assertSame(1, $broken->billingCycles()->count());
        $this->assertSame(2, $healthy->billingCycles()->count());
        Queue::assertPushed(IssueInvoice::class, fn ($job) => $job->cycleId === $due->id);
    }

    public function test_repeated_dispatch_keeps_one_waiting_invoice_job_per_cycle(): void
    {
        $cycle = $this->fixture()->billingCycles()->sole();
        CarbonImmutable::setTestNow('2028-05-01 01:00:01 UTC');
        $this->artisan('billing:dispatch')->assertSuccessful();
        $this->artisan('billing:dispatch')->assertSuccessful();

        $this->assertCount(1, Queue::pushed(IssueInvoice::class, fn ($job) => $job->cycleId === $cycle->id));
    }

    public function test_late_usage_is_billed_during_the_grace_hour_and_refused_after(): void
    {
        $customer = $this->fixture();
        $cycle = $customer->billingCycles()->sole();
        CarbonImmutable::setTestNow('2028-05-01 00:59:59 UTC');
        $this->event($customer->id, 40, 'grace', '2028-04-30T23:59:59Z')->assertCreated()->assertJsonPath('data.billing_cycle_id', $cycle->id);
        $this->artisan('billing:dispatch')->assertSuccessful();
        Queue::assertNotPushed(IssueInvoice::class, fn ($queued) => $queued->cycleId === $cycle->id);
        $job = new IssueInvoice(1, $customer->id, $cycle->id);
        $job->handle(app(InvoiceCalculator::class));
        $this->assertSame('open', $cycle->refresh()->status);

        CarbonImmutable::setTestNow('2028-05-01 01:00:00 UTC');
        $this->artisan('billing:dispatch')->assertSuccessful();
        Queue::assertPushed(IssueInvoice::class, fn ($queued) => $queued->cycleId === $cycle->id);
        $job->handle(app(InvoiceCalculator::class));
        $this->assertSame(40, (int) $cycle->refresh()->invoice->items()->sum('actual_units'));
        $this->event($customer->id, 1, 'after-grace', '2028-04-30T23:59:59Z')->assertStatus(409);
    }
}
