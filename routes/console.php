<?php

use App\Billing\Renewals;
use App\Jobs\AggregateUsageDay;
use App\Jobs\IssueInvoice;
use App\Models\BillingCycle;
use App\Models\Plan;
use App\Models\PlanVersion;
use App\Models\UsageEvent;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('usage:reconcile {--date= : Restrict reconciliation to one UTC date}', function () {
    $date = $this->option('date');
    $today = CarbonImmutable::today('UTC');

    if ($date !== null && (! preg_match('/\A\d{4}-\d{2}-\d{2}\z/', $date)
        || ! checkdate((int) substr($date, 5, 2), (int) substr($date, 8, 2), (int) substr($date, 0, 4))
        || $date > $today->toDateString())) {
        $this->error('Use a valid UTC date (YYYY-MM-DD) no later than today.');

        return 1;
    }

    BillingCycle::where('status', BillingCycle::OPEN)->chunkById(100, function ($cycles) use ($date, $today): void {
        foreach ($cycles as $cycle) {
            $first = $cycle->starts_at->utc()->startOfDay();
            $last = $cycle->ends_at->utc()->subMicrosecond()->startOfDay()->min($today);
            if ($date !== null) {
                $requested = CarbonImmutable::parse($date, 'UTC');
                $first = $first->max($requested);
                $last = $last->min($requested);
            }

            // Only enqueue dates that have raw usage, even for annual cycles.
            $days = UsageEvent::forMerchant($cycle->merchant_id)
                ->where('customer_id', $cycle->customer_id)
                ->where('billing_cycle_id', $cycle->id)
                ->whereBetween('usage_date', [$first->toDateString(), $last->toDateString()])
                ->distinct()
                ->toBase()
                ->pluck('usage_date');

            foreach ($days as $day) {
                AggregateUsageDay::dispatch($cycle->merchant_id, $cycle->customer_id, $cycle->id, $day);
            }
        }
    });

    $this->info('Open cycle reconciliation jobs dispatched.');

    return 0;
})->purpose('Rebuild daily usage totals for open cycles');

Schedule::command('usage:reconcile')->dailyAt('02:00')->timezone('UTC')->withoutOverlapping();

Artisan::command('billing:dispatch', function (Renewals $renewals) {
    $instant = CarbonImmutable::now('UTC');
    $stamp = $instant->format('Y-m-d H:i:s.u');
    $cutoff = BillingCycle::graceCutoff()->format('Y-m-d H:i:s.u');

    // Invoices first, so a large month-end renewal does not delay them. One commit per page of queued jobs.
    BillingCycle::where(fn ($q) => $q
        ->where(fn ($open) => $open->where('status', BillingCycle::OPEN)->where('ends_at', '<=', $cutoff))
        ->orWhere(fn ($closing) => $closing->where('status', BillingCycle::CLOSING)->where('ends_at', '<=', $stamp)))
        ->chunkById(100, fn ($cycles) => DB::transaction(function () use ($cycles) {
            foreach ($cycles as $cycle) {
                IssueInvoice::dispatch($cycle->merchant_id, $cycle->customer_id, $cycle->id);
            }
        }));
    $failed = $renewals->run($instant);

    $this->info('Dispatched due and interrupted billing cycles.');
    if ($failed > 0) {
        $this->error("{$failed} customer renewals failed; see the application log.");

        return 1;
    }

    return 0;
})->purpose('Renew subscriptions and queue invoices for due cycles');

Artisan::command('plans:price {plan : Plan ID} {--base= : Base price in paise} {--included= : Included units} {--rate= : Overage rate in paise}', function () {
    $input = array_filter(['base_price_paise' => $this->option('base'), 'included_units' => $this->option('included'),
        'overage_rate_paise' => $this->option('rate')], fn ($value) => $value !== null);
    foreach ($input as $value) {
        if (! preg_match('/\A\d{1,12}\z/', $value)) {
            $this->error('Use whole numbers of paise and units.');

            return 1;
        }
    }
    $price = DB::transaction(function () use ($input) {
        $plan = Plan::lockForUpdate()->findOrFail((int) $this->argument('plan'));
        $latest = $plan->versions()->orderByDesc('version')->firstOrFail();

        return PlanVersion::create(array_map('intval', $input) + ['version' => $latest->version + 1, 'effective_from' => CarbonImmutable::now('UTC')]
            + $latest->only(['merchant_id', 'plan_id', 'base_price_paise', 'included_units', 'overage_rate_paise', 'billing_interval']));
    });
    $this->info("Version {$price->version} (id {$price->id}) is now offered. Existing subscribers keep their price.");

    return 0;
})->purpose('Offer a new price version of a plan');

Schedule::command('billing:dispatch')->everyMinute()->withoutOverlapping();
