@extends('billing.layout')
@section('title', 'Dashboard')
@section('content')
@php
    $money = fn($value) => '₹'.number_format($value / 100, 2);
    $days = collect($data['daily_usage']);
    $churn = $data['churn_risk'];
    $cycle = $data['current_cycle'];
    $usedPercent = $cycle['allowance'] > 0 ? round(100 * $cycle['units'] / $cycle['allowance']) : null;
    $overage = $data['projected_overage'];
    $waived = $overage['waived_paise'] ? $money($overage['waived_paise']).' already waived is not included.' : '';
    $people = fn($count) => $count.' '.($count === 1 ? 'customer' : 'customers');
    $average = (int) round($days->slice(-8, 7)->avg('units'));
    $labels = [
        'heavy' => ['Heavy', 'over', 'Used more than their allowance'],
        'growing' => ['Growing', 'ok', 'Up 20% or more on last month'],
        'steady' => ['Steady', 'ok', 'Similar to last month'],
        'dropping' => ['Dropping', 'near', 'Less than half of last month'],
        'new' => ['New', 'info', 'No usage in the same days last month'],
        '' => ['Too early', 'info', 'Available after the first full day of the month'],
    ];
    $tone = fn($percent) => $percent > 100 ? 'over' : ($percent >= 80 ? 'near' : 'ok');
@endphp
<style>
.cards{display:grid;grid-template-columns:repeat(3,1fr);gap:18px}
.wide-left{display:grid;grid-template-columns:2fr 1fr;gap:18px;align-items:start}
.wide-left>div{min-width:0}
section p+p{margin-top:8px}
.cards h2{font-size:15px;color:var(--muted);margin-bottom:4px}
.state{display:inline-block;border-radius:20px;padding:2px 10px;font-size:13px;white-space:nowrap;background:#e1f2eb;color:#195847}
.state.near{background:#fff1d2;color:#754606}
.state.info{background:#e6eef7;color:#274b73}
.state.over{background:#ffe8e4;color:#942519}
.meter{display:flex;align-items:center;justify-content:flex-end;gap:10px;min-width:130px}
.meter .track{flex:1;margin:0;height:8px}
.near .track span{background:#b7791f}
.over .track span{background:#c0392b}
.items{list-style:none;margin:0;padding:0}
.items li{display:flex;justify-content:space-between;gap:14px;align-items:center;padding:11px 0;border-top:1px solid #e6eded}
.items li:first-child{border-top:0}
.items strong{white-space:nowrap;font-variant-numeric:tabular-nums}
.foot{margin-top:18px}
@media(max-width:760px){.cards,.wide-left{display:block}td .meter{min-width:0}td .meter .track{display:none}.scroll table{white-space:normal}}
</style>
<h1>{{ $data['merchant'] }}</h1>
<p class="muted">{{ $data['as_of']->format('j F Y') }} · Select a customer to see their usage or change their plan.</p>
@if($waiting->isNotEmpty())
<section>
    <h2>Plan requests waiting for you ({{ $waiting->count() }})</h2>
    <ul class="items">
    @foreach($waiting->take(5) as $change)
        <li><span><a href="/portal?customer_id={{ $change->customer_id }}">{{ $change->customer->name }}</a> wants to move to {{ $change->planVersion->plan->name }}<br>
            <small>Requested {{ $change->requested_at->format('j M, H:i') }} UTC</small></span>
            <a href="/portal?customer_id={{ $change->customer_id }}#changes">Review</a></li>
    @endforeach
    </ul>
    @if($waiting->count() > 5)<p><a href="/portal">See all {{ $waiting->count() }}</a></p>@endif
</section>
@endif
<div class="cards">
    <section><h2>Expected extra charges</h2>
        <strong class="amount">{{ $money($overage['amount_paise']) }}</strong>
        <p class="muted">{{ $overage['customers'] ? 'From '.$people($overage['customers']).' going over their allowance, if usage continues at this pace.' : 'No customer is on course to go over their allowance.' }} {{ $waived }}</p></section>
    <section><h2>Included units used</h2>
        <strong class="amount">{{ $usedPercent === null ? number_format($cycle['units']) : $usedPercent.'%' }}</strong>
        <div class="track"><span style="width:{{ min(100, $usedPercent ?? 0) }}%"></span></div>
        <p class="muted">{{ number_format($cycle['units']) }} of {{ number_format($cycle['allowance']) }} units, all customers this billing cycle</p></section>
    <section><h2>Active customers</h2>
        <strong class="amount">{{ number_format(array_sum(array_column($data['plans'], 'customers'))) }}</strong>
        <p class="muted">@forelse($data['plans'] as $plan){{ $loop->first ? '' : ' · ' }}{{ number_format($plan['customers']) }} on {{ \Illuminate\Support\Str::before($plan['plan'], ' — ') }}@empty No active subscriptions @endforelse</p></section>
</div>
<div class="grid">
<section>
    <h2>Going over their allowance</h2>
    <p class="muted">Expected extra charge by the end of the cycle. A larger plan may suit them better.</p>
    <ul class="items">
    @forelse($data['overage_customers'] as $row)
        <li><span><a href="/portal?customer_id={{ $row['customer_id'] }}">{{ $row['name'] }}</a><br>
            <small>{{ $row['allowance_used_percent'] === null ? 'Pays for every unit' : ($row['allowance_used_percent'] > 100 ? 'Already over: '.$row['allowance_used_percent'].'% used' : 'Not over yet: '.$row['allowance_used_percent'].'% used') }}</small></span>
            <strong>{{ $money($row['projected_paise']) }}</strong></li>
    @empty <li>Nobody is on course to go over.</li> @endforelse
    </ul>
    @if($overage['customers'] > 5)<p class="muted">Showing the 5 largest of {{ $overage['customers'] }}.</p>@endif
</section>
<section>
    <h2>Using much less than last month</h2>
    <p class="muted">{{ $churn['compared_days'] ? 'Usage has more than halved, so they may be about to leave (churn risk).' : 'Available after the first full day of the month.' }}</p>
    <ul class="items">
    @foreach($churn['customers'] as $row)
        <li><span><a href="/portal?customer_id={{ $row['customer_id'] }}">{{ $row['name'] }}</a><br>
            <small>{{ $row['current_units'] ? number_format($row['previous_units']).' units down to '.number_format($row['current_units']) : 'Stopped: '.number_format($row['previous_units']).' units last month, none now' }}</small></span>
            <strong>↓ {{ $row['drop_percent'] }}%</strong></li>
    @endforeach
    @if($churn['compared_days'] && ! $churn['customers'])<li>No customer has dropped by more than half.</li>@endif
    </ul>
</section>
</div>
<section>
    <h2>Top 5 customers by usage this month</h2>
    <div class="scroll"><table><thead><tr><th>Customer</th><th>Status</th><th>Units this month</th><th>Allowance used this cycle</th></tr></thead>
    <tbody>@forelse($data['top_customers'] as $row)
        @php([$label, $color, $meaning] = $labels[$row['usage_status'] ?? ''])
        <tr><td><a href="/portal?customer_id={{ $row['customer_id'] }}">{{ $row['name'] }}</a></td>
        <td><span class="state {{ $color }}" title="{{ $meaning }}">{{ $label }}</span></td>
        <td>{{ number_format($row['units']) }}</td>
        <td>@if($row['allowance_used_percent'] !== null)<div class="meter {{ $tone($row['allowance_used_percent']) }}"><div class="track"><span style="width:{{ min(100, $row['allowance_used_percent']) }}%"></span></div>{{ $row['allowance_used_percent'] }}%</div>@else Pay as you go @endif</td></tr>
    @empty <tr><td colspan="4">No usage this month.</td></tr> @endforelse</tbody></table></div>
</section>
<section>
    <h2>Daily usage, last 30 days</h2>
    <p class="muted">Units per day, all customers. Average over the last 7 full days: {{ number_format($average) }}. The dashed part is today, which is not finished.</p>
    @include('billing.trend')
</section>
<details class="foot"><summary>How these numbers are worked out</summary>
    <section>
    <p><strong>Expected extra charges</strong> (projected overage revenue): each customer's average daily usage so far, continued to the end of their billing cycle. Units above the allowance are charged at the plan's rate. Usage stops at 110% of the allowance, so the estimate does too.</p>
    <p><strong>Using much less than last month</strong> (churn risk): {{ $churn['compared_days'] ? 'compares the first '.$churn['compared_days'].' days of this month with the same days last month.' : 'compares the same number of full days in this month and last month.' }}</p>
    <p><strong>Status:</strong> Heavy means over the allowance. Otherwise usage is compared with the same days last month: Growing is up 20% or more, Dropping is down by more than half, Steady is in between, and New had no usage then.</p>
    <p><strong>Dates:</strong> months and days follow UTC. Monthly and annual customers have different billing cycles.</p>
    <p><strong>System:</strong> this page was calculated at {{ $data['as_of']->format('H:i:s') }} UTC and refreshes at most once a minute. Usage totals last updated {{ $data['usage_updated_at']?->format('j M H:i') ?? 'never' }} UTC. Plan prices are cached for up to {{ intdiv(config('billing.price_cache_seconds'), 60) }} minutes and refresh when a price changes. Usage can be sent up to 120 times a minute per API key.</p>
    </section>
</details>
@endsection
