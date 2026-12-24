<?php

namespace App\Billing;

use App\Jobs\IssueInvoice;
use App\Models\BillingCycle;
use App\Models\Customer;
use App\Models\PlanChange;
use App\Models\PlanVersion;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class PlanChanges
{
    public function __construct(private PriceList $prices) {}

    /** Each choice identifies an exact effective price version for an active merchant plan. */
    public function prices(int $merchant, CarbonImmutable $now, bool $fresh = false): Collection
    {
        return $this->prices->offered($merchant, $now, $fresh);
    }

    /** Compare the cost of ending the old segment now with the proposed replacement. */
    public function quote(Subscription $source, BillingCycle $cycle, PlanVersion $target, CarbonImmutable $now): array
    {
        $old = $source->planVersion;
        $key = ['merchant_id' => $source->merchant_id, 'customer_id' => $source->customer_id,
            'billing_cycle_id' => $cycle->id, 'subscription_id' => $source->id];
        $used = (int) (DB::table('usage_meters')->where($key)->value('units')
            ?? DB::table('usage_events')->where($key)->sum('units'));
        $before = Charges::line($old, $cycle, $source->starts_at->max($cycle->starts_at), $now, $used);
        $same = $target->billing_interval === $cycle->billing_interval;
        $next = $same ? $cycle : new BillingCycle(Charges::period($now, $target->billing_interval));
        $after = Charges::line($target, $next, $now, $next->ends_at, 0);
        $difference = $same ? max(0, $after['prorated_base_paise'] - Charges::prorate($old->base_price_paise, $now, $cycle->ends_at, $cycle, true)) : 0;

        return [
            'as_of' => $now, 'new_cycle' => ! $same, 'old_segment' => $before,
            'new_segment' => $after, 'upgrade_eligible_paise' => $difference,
            'new_limit' => $target->included_units ? Charges::limit($after['prorated_included_units']) : null,
        ];
    }

    /** Called after locking the customer and resolving any matching command replay. */
    public function change(Customer $customer, string $action, array $input, string $actor, ?int $requestId): array
    {
        $owner = $customer->only(['merchant_id']) + ['customer_id' => $customer->id];
        $pending = PlanChange::where($owner)->where('status', 'pending')->lockForUpdate()->first();
        $now = CarbonImmutable::now('UTC');
        if (in_array($action, ['approve', 'reject'], true)) {
            abort_unless($pending && $pending->id === $requestId, 409, 'This request has already been decided.');
            if ($action === 'reject') {
                $pending->update(['status' => 'rejected', 'pending_slot' => null, 'decided_at' => $now, 'decided_by' => $actor, 'reason' => $input['reason']]);

                return $pending->toArray();
            }
        }
        $current = Periods::entitlement($customer, $now);
        abort_if($current->ends_at !== null || $current->starts_at->gte($now), 409, 'A new period cannot start at this instant.');
        if (isset($input['expected_subscription_id'])) {
            abort_unless((int) $input['expected_subscription_id'] === $current->id, 409, 'The plan has changed. Refresh the quote before continuing.');
        }
        if ($action === 'approve') {
            abort_unless($pending->subscription_id === $current->id, 409, 'The subscription changed. Review the current plan.');
        }
        $versionId = $action === 'approve' ? $pending->plan_version_id : (int) $input['plan_version_id'];
        // Commit to a price only after checking the database, not the cached list.
        $target = $this->prices($customer->merchant_id, $now, true)->firstWhere('id', $versionId);
        abort_if(! $target || $current->plan_version_id === $target->id, 409, 'Choose a different, currently offered price version.');
        $assignment = $owner + ['subscription_id' => $current->id, 'plan_version_id' => $target->id,
            'requested_by' => $actor, 'requested_at' => $now];

        if ($action === 'request') {
            abort_if($pending !== null, 409, 'A plan change is already pending.');

            return PlanChange::create($assignment + ['status' => 'pending', 'pending_slot' => true])->toArray();
        }

        $cycle = Periods::current($customer, $now, true);
        abort_unless($cycle->status === BillingCycle::OPEN && $cycle->starts_at->lte($now), 409, 'An open billing cycle is required.');
        $quote = $this->quote($current, $cycle, $target, $now);
        abort_if(! empty($input['waive_upgrade']) && ! $quote['upgrade_eligible_paise'], 422, 'No same-interval upgrade fee is eligible.');
        if ($action === 'direct' && $pending) {
            $pending->update(['status' => 'superseded', 'pending_slot' => null, 'decided_at' => $now, 'decided_by' => $actor,
                'reason' => 'Superseded by a direct merchant change.']);
        }
        $current->update(['ends_at' => $now]);
        $next = Subscription::create($owner + ['plan_version_id' => $target->id, 'starts_at' => $now]);
        $decision = $action === 'approve' ? $pending : new PlanChange($assignment);
        $decision->fill([
            'new_subscription_id' => $next->id, 'status' => 'approved', 'pending_slot' => null,
            'decided_at' => $now, 'decided_by' => $actor, 'reason' => $input['reason'] ?? null,
            'waive_upgrade' => $input['waive_upgrade'] ?? false,
            'waive_overage' => $input['waive_overage'] ?? false,
            'waive_new_overage' => $input['waive_new_overage'] ?? false,
        ])->save();

        UsageLimit::warn($owner + ['subscription_id' => $current->id, 'billing_cycle_id' => $cycle->id],
            $quote['old_segment']['actual_units'], $quote['old_segment']['prorated_included_units']);
        if ($quote['new_cycle'] && $cycle->starts_at->equalTo($now)) {
            // At an exact renewal boundary there is no old service in the new period.
            $cycle->update(Charges::period($now, $target->billing_interval));
        } elseif ($quote['new_cycle']) {
            $cycle->update(['ends_at' => $now, 'status' => BillingCycle::CLOSING]);
            Periods::open($next, $now);
            IssueInvoice::dispatch($customer->merchant_id, $customer->id, $cycle->id)->afterCommit();
        }

        return $decision->toArray();
    }
}
