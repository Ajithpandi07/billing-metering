@php
    $outlook = $overview['outlook'];
    $plans = collect($outlook['plans'] ?? []);
    $best = $plans->first();
    $now = $plans->firstWhere('current', true);
    [$who, $their] = $merchant ? ['This customer', 'their'] : ['You', 'your'];
    $soon = fn ($date) => $date->isSameDay($overview['as_of']) ? 'today' : 'around '.$date->format('j M Y');
@endphp
<section>
    <h2>What to expect</h2>
    @if(! $outlook)
        <p class="muted">Available after the first full day on this plan.</p>
    @else
        <small>Likely bill for this period</small>
        <strong class="amount">{{ $money($outlook['projected_total_paise']) }}</strong>
        <p>Average {{ number_format($outlook['daily_average']) }} units a day, so about {{ number_format($outlook['projected_units']) }} by {{ $cycle->ends_at->format('j M Y') }}.</p>
        @if($outlook['limit_reached_at'])
            <p class="warning">At this pace {{ $their }} usage will be blocked {{ $soon($outlook['limit_reached_at']) }}.{{ $outlook['allowance_reached_at'] ? ' Extra charges start '.$soon($outlook['allowance_reached_at']).'.' : '' }}</p>
        @elseif($outlook['allowance_reached_at'])
            <p class="warning">At this pace {{ $their }} included units run out {{ $soon($outlook['allowance_reached_at']) }}. After that each unit costs {{ $money($price->overage_rate_paise) }}.</p>
        @elseif($overview['limit'] !== null && $overview['used'] < $overview['allowance'])
            <p class="notice">{{ $who }} should stay within the included units.</p>
        @endif
        @if($outlook['daily_average'] > 0)
        <h3>Which plan suits this usage?</h3>
        @if(! $best['covers_usage'])
            <p>No plan covers this much usage. {{ $merchant ? 'They may need a larger plan than you offer today.' : 'Ask '.$customer->merchant->name.' about a larger plan.' }}</p>
        @elseif($best['current'])
            <p>{{ $merchant ? 'Their' : 'Your' }} current plan is the cheapest one that covers this usage.</p>
        @else
            <p><strong>{{ $best['plan'] }}</strong> {{ $now['covers_usage'] ? 'would cost about '.$money($now['monthly_cost_paise'] - $best['monthly_cost_paise']).' less a month.' : 'is the cheapest plan that covers this usage. The current plan reaches its limit before the month ends.' }}
                @if(! $pending)<a href="/portal?customer_id={{ $customer->id }}&amp;plan_version_id={{ $best['plan_version_id'] }}{{ $direct ? '&amp;direct=1' : '' }}#changes">Preview this plan</a>@endif</p>
        @endif
        <div class="scroll"><table><thead><tr><th>Plan</th><th>Average month</th></tr></thead><tbody>
        @foreach($plans as $row)
            <tr><td>{{ $row['plan'] }}@if($row['current']) <span class="pill">Current</span>@endif
                @if($row['billing_interval'] === 'annual')<br><small>Billed yearly: {{ $money($row['base_price_paise']) }}</small>@endif</td>
            <td>{{ $row['covers_usage'] ? $money($row['monthly_cost_paise']) : 'Limit too low' }}</td></tr>
        @endforeach
        </tbody></table></div>
        <p class="muted">Based on average daily usage on the current plan. {{ $overview['remaining'] === 0 ? 'Real demand may be higher, because usage is blocked at the limit.' : 'Actual bills depend on actual usage.' }}</p>
        @endif
    @endif
</section>
