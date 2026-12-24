<!DOCTYPE html>
<html lang="en">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <title>Billing sample data</title>
    <style>
        :root { color-scheme: light; font-family: system-ui, sans-serif; color: #19283d; background: #f3f6fa; }
        * { box-sizing: border-box; }
        body { margin: 0; }
        header { background: #17283e; color: white; padding: 24px max(24px, calc((100% - 1200px)/2)); }
        header h1 { margin: 0 0 6px; font-size: 24px; }
        header p { margin: 0; color: #d0dbea; }
        main { max-width: 1200px; margin: auto; padding: 24px; }
        nav { display: flex; flex-wrap: wrap; gap: 8px; margin-bottom: 24px; }
        nav a, .pagination a { text-decoration: none; padding: 10px 14px; border-radius: 6px; background: white; color: #254666; border: 1px solid #d8e1eb; }
        nav a[aria-current="page"] { background: #1d5b87; color: white; border-color: #1d5b87; }
        .stats { display: grid; grid-template-columns: repeat(auto-fit, minmax(140px, 1fr)); gap: 12px; margin-bottom: 24px; }
        .stat { background: white; border: 1px solid #dbe3ec; border-radius: 9px; padding: 16px; }
        .stat strong { display: block; font-size: 26px; margin-bottom: 4px; }
        section { background: white; border: 1px solid #dbe3ec; border-radius: 9px; padding: 18px; margin-bottom: 20px; }
        h2 { margin: 0 0 14px; font-size: 19px; }
        .table-scroll { overflow-x: auto; }
        table { width: 100%; border-collapse: collapse; font-size: 14px; white-space: nowrap; }
        th, td { padding: 11px 12px; text-align: left; border-bottom: 1px solid #e5ebf1; }
        th { color: #496078; background: #f4f7fa; font-weight: 600; }
        td.number, th.number { text-align: right; font-variant-numeric: tabular-nums; }
        .status { display: inline-block; padding: 3px 9px; border-radius: 20px; background: #e4f2e7; color: #225f39; font-size: 12px; }
        .muted { color: #69798b; }
        details summary { cursor: pointer; color: #1d5b87; font-weight: 600; }
        details table { margin-top: 10px; }
        .pagination { display: flex; align-items: center; gap: 12px; margin-top: 15px; }
    </style>
</head>
<body>
<header>
    <h1>Billing sample data</h1>
    <p>Local review · {{ $merchant->name }} · all dates in UTC · amounts in INR</p>
</header>
<main>
    <nav aria-label="Select merchant">
        @foreach ($merchants as $option)
            <a href="{{ route('demo-data', $option->id) }}" @if ($option->id === $merchant->id) aria-current="page" @endif>{{ $option->name }}</a>
        @endforeach
    </nav>
    <div class="stats">
        @foreach (['Customers' => $customerCount, 'Plans' => $planCount, 'Usage events' => $eventCount, 'Daily totals' => $aggregateCount, 'Historical invoices' => $invoiceCount] as $label => $count)
            <div class="stat"><strong>{{ number_format($count) }}</strong>{{ $label }}</div>
        @endforeach
    </div>
    <section>
        <h2>Plan pricing history</h2>
        <div class="table-scroll"><table>
            <thead><tr><th>Plan</th><th>Version</th><th>Cycle</th><th>Effective from</th><th class="number">Base price</th><th class="number">Included units</th><th class="number">Overage per unit</th></tr></thead>
            <tbody>@foreach ($prices as $price)
                <tr><td>{{ $price->plan->name }}</td><td>{{ $price->version }}</td><td>{{ ucfirst($price->billing_interval) }}</td><td>{{ $price->effective_from->format('d M Y') }}</td><td class="number">₹{{ number_format($price->base_price_paise / 100, 2) }}</td><td class="number">{{ number_format($price->included_units) }}</td><td class="number">₹{{ number_format($price->overage_rate_paise / 100, 2) }}</td></tr>
            @endforeach</tbody>
        </table></div>
    </section>
    <section>
        <h2>Subscription history</h2>
        <div class="table-scroll"><table>
            <thead><tr><th>Customer</th><th>Plan</th><th>Starts at</th><th>Ends at</th></tr></thead>
            <tbody>@foreach ($subscriptions as $subscription)
                <tr><td>{{ $subscription->customer->name }}</td><td>{{ $subscription->planVersion->plan->name }} v{{ $subscription->planVersion->version }}</td><td>{{ $subscription->starts_at->format('d M Y H:i') }}</td><td>{{ $subscription->ends_at?->format('d M Y H:i') ?? 'Active' }}</td></tr>
            @endforeach</tbody>
        </table></div>
    </section>
    <section>
        <h2>Billing cycles</h2>
        <div class="table-scroll"><table>
            <thead><tr><th>Customer</th><th>Cycle</th><th>Starts at</th><th>Ends at (exclusive)</th><th>Status</th></tr></thead>
            <tbody>@foreach ($cycles as $cycle)
                <tr><td>{{ $cycle->customer->name }}</td><td>{{ ucfirst($cycle->billing_interval) }}</td><td>{{ $cycle->starts_at->format('d M Y H:i') }}</td><td>{{ $cycle->ends_at->format('d M Y H:i') }}</td><td><span class="status">{{ ucfirst($cycle->status) }}</span></td></tr>
            @endforeach</tbody>
        </table></div>
    </section>
    <section>
        <h2>Historical invoice fixtures</h2>
        <div class="table-scroll"><table>
            <thead><tr><th>Customer</th><th>Issued</th><th class="number">Base</th><th class="number">Overage</th><th class="number">Total</th><th>Details</th></tr></thead>
            <tbody>@foreach ($invoices as $invoice)
                <tr><td>{{ $invoice->customer->name }}</td><td>{{ $invoice->issued_at->format('d M Y') }}</td><td class="number">₹{{ number_format($invoice->base_total_paise / 100, 2) }}</td><td class="number">₹{{ number_format($invoice->overage_total_paise / 100, 2) }}</td><td class="number"><strong>₹{{ number_format($invoice->total_paise / 100, 2) }}</strong></td><td><details><summary>{{ $invoice->items->count() }} segment(s)</summary><table><thead><tr><th>Plan</th><th>Units</th><th>Allowance</th><th>Overage units</th><th>Amount</th></tr></thead><tbody>@foreach ($invoice->items as $item)<tr><td>{{ $item->subscription->planVersion->plan->name }}</td><td>{{ number_format($item->actual_units) }}</td><td>{{ number_format($item->prorated_included_units) }}</td><td>{{ number_format($item->overage_units) }}</td><td>₹{{ number_format($item->line_total_paise / 100, 2) }}</td></tr>@endforeach</tbody></table></details></td></tr>
            @endforeach</tbody>
        </table></div>
    </section>
    @include('partials.daily-usage')
    <section>
        <h2>Raw usage events</h2>
        <div class="table-scroll"><table>
            <thead><tr><th>ID</th><th>Customer</th><th>Occurred at</th><th>Subscription ID</th><th class="number">Units</th></tr></thead>
            <tbody>@foreach ($events as $event)
                <tr><td>{{ $event->id }}</td><td>{{ $event->customer->name }}</td><td>{{ $event->occurred_at->format('d M Y H:i:s') }}</td><td>{{ $event->subscription_id }}</td><td class="number">{{ number_format($event->units) }}</td></tr>
            @endforeach</tbody>
        </table></div>
        <div class="pagination">@if ($events->previousPageUrl())<a href="{{ $events->appends(['aggregates_page' => $aggregates->currentPage()])->previousPageUrl() }}">Previous</a>@endif<span class="muted">Page {{ $events->currentPage() }} of {{ $events->lastPage() }}</span>@if ($events->hasMorePages())<a href="{{ $events->appends(['aggregates_page' => $aggregates->currentPage()])->nextPageUrl() }}">Next</a>@endif</div>
    </section>
</main>
<script>
    let refreshingUsage = false;

    async function refreshUsage() {
        if (document.hidden || refreshingUsage) return;

        refreshingUsage = true;
        try {
            const url = new URL(window.location.href);
            url.searchParams.set('usage_fragment', '1');
            const response = await fetch(url, {cache: 'no-store'});
            if (!response.ok) return;

            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            const updated = page.querySelector('#daily-usage');
            if (updated) document.querySelector('#daily-usage').replaceWith(updated);
        } catch {
            // Keep the latest displayed snapshot if the connection drops.
        } finally {
            refreshingUsage = false;
        }
    }

    setInterval(refreshUsage, 5000);
    document.addEventListener('visibilitychange', refreshUsage);
</script>
</body>
</html>
