@extends('billing.layout')
@section('title','Invoice #'.$data['id'])
@section('content')
@php($money = fn ($value) => '₹'.number_format($value/100,2))
@php($when = fn ($value) => \Carbon\CarbonImmutable::parse($value)->utc()->format('j M Y, H:i'))
<div class="row no-print"><a href="/portal?customer_id={{ $customer->id }}">← Back to {{ $customer->name }}</a>
    <button class="secondary" onclick="print()">Print or save as PDF</button></div>
<section>
    <div class="row">
        <div><h1>Invoice #{{ $data['id'] }}</h1><p>{{ $customer->merchant->name }} · {{ $customer->name }} · Issued {{ $data['issued_at']->format('d M Y H:i') }} UTC</p></div>
        <div><small>Amount due</small><strong class="amount">{{ $money($data['due_paise']) }}</strong></div>
    </div>
    @foreach ($data['items'] as $item)
        <h3>{{ $item['plan'] }}</h3>
        <p>{{ $when($item['period_starts_at']) }} to {{ $when($item['period_ends_at']) }} UTC</p>
        <div class="scroll"><table>
            <thead><tr><th>Full base</th><th>Prorated base</th><th>Included (full → prorated)</th><th>Used</th><th>Overage</th><th>Gross</th></tr></thead>
            <tbody><tr>
                <td>{{ $money($item['base_price_paise']) }}</td><td>{{ $money($item['prorated_base_paise']) }}</td>
                <td>{{ number_format($item['included_units']) }} → {{ number_format($item['prorated_included_units']) }}</td>
                <td>{{ number_format($item['actual_units']) }}</td>
                <td>{{ number_format($item['overage_units']) }} × {{ $money($item['overage_rate_paise']) }} = {{ $money($item['overage_amount_paise']) }}</td>
                <td>{{ $money($item['line_total_paise']) }}</td>
            </tr></tbody>
        </table></div>
        @if ($actor->customerId === null)
            @foreach (['upgrade'=>$item['upgrade_eligible_paise'],'overage'=>$item['overage_amount_paise']] as $kind=>$amount)
                @if ($amount && !$data['adjustments']->where('subscription_id',$item['subscription_id'])->where('kind',$kind)->count())
                    <details><summary>Credit {{ $kind }} · {{ $money($amount) }}</summary>
                    <form method="post" action="/portal/invoices/{{ $data['id'] }}/credits">
                        @include('billing.command')
                        <input type="hidden" name="subscription_id" value="{{ $item['subscription_id'] }}">
                        <input type="hidden" name="kind" value="{{ $kind }}">
                        <label>Credit reason<input name="reason" required maxlength="500"></label>
                        <button>Issue credit note for {{ $money($amount) }}</button>
                    </form></details>
                @endif
            @endforeach
        @endif
    @endforeach
</section>
<section>
    <h2>Invoice breakdown</h2>
    <p class="row">Base charges <strong>{{ $money($data['base_total_paise']) }}</strong></p>
    <p class="row">Overage <strong>{{ $money($data['overage_total_paise']) }}</strong></p>
    @foreach ($data['adjustments']->where('source','waiver') as $entry)
        <p class="row break">{{ ucfirst($entry->kind) }} waiver · {{ $entry->reason }} <strong>−{{ $money($entry->amount_paise) }}</strong></p>
    @endforeach
    <hr>
    <p class="row">Original amount issued <strong>{{ $money($data['total_paise']) }}</strong></p>
    @foreach ($data['adjustments']->where('source','credit') as $entry)
        <p class="row break">Credit note #{{ $entry->id }} · {{ $entry->kind }} · {{ $entry->reason }} <strong>−{{ $money($entry->amount_paise) }}</strong></p>
    @endforeach
    <h3 class="row">Amount due <strong>{{ $money($data['due_paise']) }}</strong></h3>
</section>
@endsection
