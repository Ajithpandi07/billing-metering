<?php

namespace App\Http\Controllers;

use App\Models\Merchant;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

/** Local, read-only review of sample billing records. */
class DemoDataController extends Controller
{
    public function __invoke(Request $request, ?int $merchant = null): View
    {
        abort_unless(app()->isLocal() && in_array($request->ip(), ['127.0.0.1', '::1'], true), 404);

        $merchants = Merchant::query()->orderBy('id')->get(['id', 'name']);
        $selected = $merchant === null ? $merchants->first() : $merchants->firstWhere('id', $merchant);
        abort_if($selected === null, 404);

        $dailyUsage = [
            'aggregates' => $selected->dailyUsageAggregates()->with('customer')
                ->orderByDesc('usage_date')->orderByDesc('id')->paginate(15, ['*'], 'aggregates_page'),
            'todayUnits' => $selected->dailyUsageAggregates()
                ->where('usage_date', CarbonImmutable::today('UTC')->toDateString())->sum('total_units'),
            'eventsPage' => max(1, $request->integer('events_page', 1)),
        ];

        if ($request->boolean('usage_fragment')) {
            return view('partials.daily-usage', $dailyUsage);
        }

        return view('demo-data', $dailyUsage + [
            'merchants' => $merchants,
            'merchant' => $selected,
            'customerCount' => $selected->customers()->count(),
            'planCount' => $selected->plans()->count(),
            'eventCount' => $selected->usageEvents()->count(),
            'aggregateCount' => $selected->dailyUsageAggregates()->count(),
            'invoiceCount' => $selected->invoices()->count(),
            'prices' => $selected->planVersions()->with('plan')->orderBy('plan_id')->orderBy('version')->get(),
            'subscriptions' => $selected->subscriptions()->with(['customer', 'planVersion.plan'])->orderBy('customer_id')->orderBy('starts_at')->get(),
            'cycles' => $selected->billingCycles()->with('customer')->orderBy('customer_id')->orderBy('starts_at')->get(),
            'invoices' => $selected->invoices()->with(['customer', 'items.subscription.planVersion.plan'])->orderBy('customer_id')->get(),
            'events' => $selected->usageEvents()->with('customer')->orderByDesc('occurred_at')->orderByDesc('id')->paginate(15, ['*'], 'events_page'),
        ]);
    }
}
