<?php

namespace App\Billing;

use App\Models\BillingCycle;
use App\Models\Invoice;
use App\Models\InvoiceAdjustment;
use App\Models\PlanChange;
use App\Models\Subscription;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class InvoiceCalculator
{
    public function __construct(private PriceList $prices) {}

    /** Calculate the same line snapshots for a live quote or a frozen cycle. */
    public function calculate(BillingCycle $cycle, bool $final = false): array
    {
        $owner = $cycle->only(['merchant_id', 'customer_id']);
        $segments = Subscription::where($owner)
            ->where('starts_at', '<', $cycle->ends_at->format('Y-m-d H:i:s.u'))
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $cycle->starts_at->format('Y-m-d H:i:s.u')))
            ->orderBy('starts_at')->get();
        $this->prices->attach($cycle->merchant_id, $segments);
        $usage = $final
            ? $cycle->dailyUsageAggregates()->where($owner)->selectRaw('subscription_id, SUM(total_units) as used')
                ->groupBy('subscription_id')->toBase()->pluck('used', 'subscription_id')
            : $this->acceptedUnits($cycle);
        $changes = PlanChange::where($owner)->where('status', 'approved')
            ->where('decided_at', '>=', $cycle->starts_at->format('Y-m-d H:i:s.u'))
            ->where('decided_at', '<=', $cycle->ends_at->format('Y-m-d H:i:s.u'))->get();
        $lines = [];
        $adjustments = [];
        $cursor = $cycle->starts_at;
        foreach ($segments as $segment) {
            $start = $segment->starts_at->max($cycle->starts_at);
            $end = $cycle->ends_at->min($segment->ends_at ?? $cycle->ends_at);
            abort_unless($start->equalTo($cursor) && $end->gt($start), 409, 'Subscription periods overlap or have a gap.');
            $cursor = $end;
            $price = $segment->planVersion;
            $line = Charges::line($price, $cycle, $start, $end, (int) $usage->get($segment->id, 0));
            $line['subscription_id'] = $segment->id;
            $line['plan'] = $price->plan->name.' v'.$price->version;
            $line['upgrade_eligible_paise'] = 0;
            $incoming = $changes->firstWhere('new_subscription_id', $segment->id);
            $outgoing = $changes->firstWhere('subscription_id', $segment->id);
            $previous = $segments->get(count($lines) - 1);
            if ($previous && $incoming && $previous->id === $incoming->subscription_id) {
                $oldPrice = Charges::prorate($previous->planVersion->base_price_paise, $start, $end, $cycle, true);
                $line['upgrade_eligible_paise'] = max(0, $line['prorated_base_paise'] - $oldPrice);
            }
            $waivers = [
                'upgrade' => $incoming?->waive_upgrade ? $incoming : null,
                'overage' => $outgoing?->waive_overage ? $outgoing : ($incoming?->waive_new_overage ? $incoming : null),
            ];
            foreach ($waivers as $kind => $decision) {
                $amount = $kind === 'upgrade' ? $line['upgrade_eligible_paise'] : $line['overage_amount_paise'];
                if ($decision && $amount > 0) {
                    $adjustments[] = ['subscription_id' => $segment->id, 'kind' => $kind, 'amount_paise' => $amount,
                        'source' => 'waiver', 'reason' => $decision->reason, 'actor' => $decision->decided_by];
                }
            }
            $lines[] = $line;
        }
        abort_unless($cursor->equalTo($cycle->ends_at) && $usage->diffKeys(collect($segments->modelKeys())->flip())->isEmpty(), 409, 'Incomplete cycle coverage.');
        $base = array_sum(array_column($lines, 'prorated_base_paise'));
        $overage = array_sum(array_column($lines, 'overage_amount_paise'));
        $discount = array_sum(array_column($adjustments, 'amount_paise'));

        return ['items' => $lines, 'adjustments' => $adjustments, 'base_total_paise' => $base, 'overage_total_paise' => $overage,
            'waived_paise' => $discount, 'total_paise' => $base + $overage - $discount];
    }

    /** Read the counters updated inside ingestion, falling back to raw events for legacy segments. */
    private function acceptedUnits(BillingCycle $cycle): Collection
    {
        $owner = $cycle->only(['merchant_id', 'customer_id']) + ['billing_cycle_id' => $cycle->id];
        $counters = DB::table('usage_meters')->where($owner)->whereNotNull('units')->pluck('units', 'subscription_id');
        $history = $cycle->usageEvents()->where($owner)->whereNotIn('subscription_id', $counters->keys())
            ->selectRaw('subscription_id, SUM(units) as used')->groupBy('subscription_id')->toBase()->pluck('used', 'subscription_id');

        return $counters->union($history);
    }

    /** Read immutable issued amounts and apply subsequent credit notes separately. */
    public function statement(Invoice $invoice): array
    {
        $items = $invoice->items()->with('subscription')->orderBy('period_starts_at')->get();
        $this->prices->attach($invoice->merchant_id, $items->pluck('subscription'));
        $adjustments = InvoiceAdjustment::where($invoice->only(['merchant_id', 'customer_id']))->where('invoice_id', $invoice->id)->get();
        $credits = $adjustments->where('source', 'credit')->sum('amount_paise');

        return $invoice->only(['id', 'customer_id', 'billing_cycle_id', 'base_total_paise', 'overage_total_paise', 'total_paise', 'issued_at']) + [
            'items' => $items->map(function ($item) {
                $price = $item->subscription->planVersion;

                return $item->attributesToArray() + ['plan' => $price->plan->name.' v'.$price->version];
            })->all(),
            'adjustments' => $adjustments, 'waived_paise' => $adjustments->where('source', 'waiver')->sum('amount_paise'),
            'credited_paise' => $credits, 'due_paise' => $invoice->total_paise - $credits,
        ];
    }

    /** Serialize credit notes against the locked invoice and the unique segment/charge key. */
    public function credit(Invoice $invoice, int $subscriptionId, string $kind, string $reason, string $actor): array
    {
        $owner = $invoice->only(['merchant_id', 'customer_id']);
        $invoice = Invoice::where($owner)->lockForUpdate()->findOrFail($invoice->id);
        $item = $invoice->items()->where($owner)->where('subscription_id', $subscriptionId)->firstOrFail();
        $key = $owner + ['invoice_id' => $invoice->id, 'subscription_id' => $subscriptionId, 'kind' => $kind];
        $amount = $kind === 'upgrade' ? $item->upgrade_eligible_paise : $item->overage_amount_paise;
        abort_if($amount <= 0 || InvoiceAdjustment::where($key)->exists(), 409, 'This charge has no remaining credit available.');
        $credit = InvoiceAdjustment::create($key + ['source' => 'credit', 'reason' => $reason, 'actor' => $actor, 'amount_paise' => $amount]);

        return ['credit_id' => $credit->id, 'amount_paise' => $amount, 'invoice_id' => $invoice->id];
    }
}
