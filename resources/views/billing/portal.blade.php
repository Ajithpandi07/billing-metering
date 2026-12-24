@extends('billing.layout')
@section('title', 'Subscription')
@section('content')
@php
    $money = fn($value) => '₹'.number_format($value / 100, 2);
    $merchant = $actor->customerId === null;
    $cycle = $overview['cycle'];
    $price = $overview['price'];
    $quote = $overview['quote'];
    $targetPrice = $prices->firstWhere('id', $target);
    $currentWarnings = $overview['warnings']->where('billing_cycle_id',$cycle->id)->where('subscription_id',$overview['subscription_id']);
@endphp
<div class="row">
    <div><small>{{ $merchant ? 'Merchant workspace' : 'My subscription' }} · {{ $customer->merchant->name }}</small>
        <h1>{{ $customer->name }}</h1></div>
    @if($merchant)
        <form method="get" action="/portal">
            <label>Customer
                <select name="customer_id">
                    @foreach ($customers as $option)
                        <option value="{{ $option->id }}" @selected($customer->id === $option->id)>{{ $option->name }} · #{{ $option->id }}</option>
                    @endforeach
                </select>
                <button class="secondary">View</button>
            </label>
        </form>
    @endif
</div>
@if($inbox->isNotEmpty())
    <section>
        <h2>Requests awaiting review ({{ $inbox->count() }})</h2>
        @foreach($inbox as $requestRow)
            <p><a href="/portal?customer_id={{ $requestRow->customer_id }}">{{ $requestRow->customer->name }} → {{ $requestRow->planVersion->plan->name }} v{{ $requestRow->planVersion->version }}</a>
            · {{ $requestRow->requested_at->format('d M H:i') }} UTC</p>
        @endforeach
    </section>
@endif
<div class="grid">
<div>
<section>
    <div class="row"><h2>{{ $overview['plan'] }} v{{ $price->version }}</h2><span class="pill">{{ ucfirst($price->billing_interval) }}</span></div>
    <p class="muted">{{ $cycle->starts_at->format('d M Y H:i') }} until {{ $cycle->ends_at->format('d M Y H:i') }} UTC</p>
    <strong class="amount">{{ number_format($overview['used']) }} units</strong>
    @if($overview['limit'] !== null)
        <p>Included this period: {{ number_format($overview['allowance']) }} · Limit: {{ number_format($overview['limit']) }}</p>
        <div class="track"><span style="width:{{ min(100,100*$overview['used']/max(1,$overview['limit'])) }}%"></span></div>
        <p>{{ number_format($overview['remaining']) }} units remaining before the hard limit</p>
        @if(!$overview['remaining'])<p class="warning">Usage is blocked until {{ $merchant ? 'the' : 'your' }} plan changes or the cycle renews.</p>@endif
    @else
        <p>Pay as you go · No percentage limit</p>
    @endif
    @foreach ($currentWarnings as $warning)
        <p class="warning">{{ $warning->threshold }}% warning · {{ number_format($warning->units) }} units used · {{ substr($warning->created_at,0,16) }} UTC</p>
    @endforeach
    <p class="muted">Usage as of {{ $overview['as_of']->format('H:i:s') }} UTC · <a href="{{ request()->fullUrl() }}">Refresh</a></p>
    <details><summary>Warning history</summary>
        @forelse ($overview['warnings'] as $warning)
            <p>{{ substr($warning->created_at,0,16) }} · {{ $warning->threshold }}% · Segment #{{ $warning->subscription_id }} · {{ $warning->units }} units</p>
        @empty <p>No warnings yet.</p> @endforelse
    </details>
</section>
@include('billing.outlook')
<section>
    <h2>Current estimate</h2>
    <strong class="amount">{{ $money($overview['estimate']['total_paise']) }}</strong>
    <p class="muted">Assumes no further usage or plan changes through cycle end.</p>
    @foreach ($overview['estimate']['items'] as $line)
        <h3>{{ $line['plan'] ?? $overview['plan'] }}</h3>
        <p>Base {{ $money($line['prorated_base_paise']) }} · {{ number_format($line['actual_units']) }} units · Overage {{ $money($line['overage_amount_paise']) }}</p>
    @endforeach
    @foreach ($overview['estimate']['adjustments'] ?? [] as $adjustment)
        <p>Waived {{ $adjustment['kind'] }} −{{ $money($adjustment['amount_paise']) }}</p>
    @endforeach
</section>
<section>
    <h2>Plan change history</h2>
    @forelse ($history as $entry)
        <p><strong>{{ $entry->planVersion->plan->name }} v{{ $entry->planVersion->version }}</strong> · {{ $entry->status }} · {{ $entry->requested_at->format('d M H:i') }}</p>
        @if ($entry->reason)<p class="muted break">{{ $entry->reason }}</p>@endif
        @foreach (['waive_upgrade'=>'Upgrade fee','waive_overage'=>'Previous overage','waive_new_overage'=>'New overage'] as $flag=>$label)
            @if($entry->$flag)<small>{{ $label }} waived. </small>@endif
        @endforeach
    @empty <p>No change requests yet.</p> @endforelse
</section>
</div>
<div>
<section id="changes">
    <h2>{{ $merchant && $pending ? 'Review request #'.$pending->id : 'Change plan' }}</h2>
    @if ($pending && !$merchant)
        <p class="notice">Waiting for approval: {{ $pending->planVersion->plan->name }} v{{ $pending->planVersion->version }}. Your current plan is still active.</p>
    @endif
    @if ($direct)
        <p class="warning">Applying another plan will supersede the pending request.</p>
    @endif
    @unless ($pending)
        <form action="/portal" method="get">
            <input type="hidden" name="customer_id" value="{{ $customer->id }}">
            @if($direct)<input type="hidden" name="direct" value="1">@endif
            <select name="plan_version_id" class="wide" aria-label="New plan" required>
                <option value="">Select a plan</option>
                @foreach ($prices as $choice)
                    @if($choice->id !== $price->id)
                        <option value="{{ $choice->id }}" @selected($target == $choice->id)>{{ $choice->plan->name }} v{{ $choice->version }} · {{ $money($choice->base_price_paise) }} {{ $choice->billing_interval === 'annual' ? 'per year' : 'per month' }}</option>
                    @endif
                @endforeach
            </select>
            <button class="wide secondary">Preview change</button>
        </form>
    @endunless
    @if ($quote && $targetPrice && (!$pending || $merchant))
        <h3>{{ $targetPrice->plan->name }} v{{ $targetPrice->version }} · {{ $money($targetPrice->base_price_paise) }} {{ $targetPrice->billing_interval === 'annual' ? 'per year' : 'per month' }}</h3>
        <p>{{ number_format($targetPrice->included_units) }} included units · {{ $money($targetPrice->overage_rate_paise) }} per extra unit</p>
        <p class="muted">Estimated if changed now. The change takes effect on approval. {{ $quote['new_cycle'] ? 'The current invoice closes immediately and a new cycle begins.' : 'Both plan periods appear on one invoice.' }}</p>
        <p class="warning">Current plan until now: {{ $money($quote['old_segment']['prorated_base_paise']) }} base price + {{ $money($quote['old_segment']['overage_amount_paise']) }} for extra usage. The allowance is reduced to match the shorter period.</p>
        <p>New plan until the cycle ends: {{ $money($quote['new_segment']['prorated_base_paise']) }} base price · {{ number_format($quote['new_segment']['prorated_included_units']) }} units included · {{ $quote['new_limit'] === null ? 'no usage limit' : 'limit '.number_format($quote['new_limit']) }}.</p>
        <form method="post" action="/portal/{{ $merchant ? ($pending ? 'plan-change-requests/'.$pending->id.'/approve' : 'customers/'.$customer->id.'/plan-changes') : 'me/plan-change-requests' }}">
            @include('billing.command')
            @if(!$pending)<input type="hidden" name="plan_version_id" value="{{ $targetPrice->id }}">@endif
            @if ($merchant)
                <input type="hidden" name="expected_subscription_id" value="{{ $overview['subscription_id'] }}">
                @include('billing.waivers')
            @endif
            <button class="wide">{{ $merchant ? ($pending ? 'Approve change' : 'Apply plan directly') : 'Request plan change' }}</button>
        </form>
    @endif
    @if ($merchant && $pending)
        <form method="post" action="/portal/plan-change-requests/{{ $pending->id }}/reject">
            @include('billing.command')
            <label>Reason for rejection<input name="reason" maxlength="500" required></label>
            <button class="secondary">Reject request</button>
        </form>
        <p class="muted"><a href="/portal?customer_id={{ $customer->id }}&amp;direct=1">Choose another plan directly</a></p>
    @endif
</section>
<section>
    <h2>Invoice history</h2>
    <div class="scroll"><table><thead><tr><th>Issued (UTC)</th><th>Invoice</th><th>Issued amount</th></tr></thead>
    <tbody>@forelse ($invoices as $invoice)
        <tr><td>{{ $invoice->issued_at->format('d M Y') }}</td>
        <td><a href="/portal/invoices/{{ $invoice->id }}">View #{{ $invoice->id }}</a></td>
        <td>{{ $money($invoice->total_paise) }}</td></tr>
    @empty <tr><td colspan="3">No invoices issued yet.</td></tr> @endforelse</tbody></table></div>
    <div class="row">
        @if($invoices->previousPageUrl())<a href="{{ $invoices->previousPageUrl() }}">Previous</a>@endif
        @if($invoices->nextPageUrl())<a href="{{ $invoices->nextPageUrl() }}">Next</a>@endif
    </div>
</section>
@if(!$merchant)
<section>
    <details><summary>Customer API access</summary>
        <p>Creating a new token revokes your previous token immediately. Copy it now. It appears once.</p>
        <form method="post" action="/portal/token">@csrf<button>Rotate API token</button></form>
    </details>
    @if(session('new_token'))<p class="break"><code>{{ session('new_token') }}</code></p>@endif
</section>
@endif
</div>
</div>
<section>
    <h2>Daily usage, last 30 days</h2>
    <p class="muted">Units per day in UTC. The dashed part is today, which is not finished.</p>
    @include('billing.trend')
</section>
@endsection
