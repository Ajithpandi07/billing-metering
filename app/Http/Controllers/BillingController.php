<?php

namespace App\Http\Controllers;

use App\Billing\BillingActor;
use App\Billing\BillingCommand;
use App\Billing\Charges;
use App\Billing\Dashboard;
use App\Billing\InvoiceCalculator;
use App\Billing\Outlook;
use App\Billing\Periods;
use App\Billing\PlanChanges;
use App\Models\BillingCycle;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\PlanVersion;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\View\View;

class BillingController extends Controller
{
    public function __construct(
        private PlanChanges $changes,
        private InvoiceCalculator $calculator,
        private BillingCommand $commands,
        private Outlook $outlook,
    ) {}

    /** The requested merchant must be the authenticated one. */
    public function dashboard(Request $request, Dashboard $dashboard, ?int $merchant = null): array|View
    {
        $actor = $this->actor($request);
        $actor->merchantOnly();
        abort_if($merchant !== null && $merchant !== $actor->merchantId, 404, 'Merchant not found.');
        // Large merchants take seconds to calculate. The response states when it was calculated.
        $data = Cache::remember("billing:dashboard:{$actor->merchantId}", config('billing.dashboard_cache_seconds'),
            fn () => $dashboard->build($actor->merchantId, CarbonImmutable::now('UTC')));

        if (! $request->is('portal/*')) {
            return ['data' => $data];
        }
        // Not cached with the figures, so a decision or a new request shows immediately.
        $waiting = $actor->changes()->where('status', 'pending')->with(['customer', 'planVersion.plan'])->oldest('id')->get();

        return view('billing.dashboard', compact('data', 'waiting'));
    }

    private function actor(Request $request): BillingActor
    {
        return $request->attributes->get(BillingActor::class);
    }

    public function plans(Request $request): array
    {
        return ['data' => $this->changes->prices($this->actor($request)->merchantId, CarbonImmutable::now('UTC'))];
    }

    public function customers(Request $request): array
    {
        $actor = $this->actor($request);
        $actor->merchantOnly();

        return $actor->customers()->orderBy('id')->paginate(50)->toArray();
    }

    public function history(Request $request): array
    {
        $actor = $this->actor($request);
        $request->is('me/*', 'portal/me/*') ? $actor->customerOnly() : $actor->merchantOnly();

        return $actor->changes()->with(['customer', 'planVersion.plan'])->latest('id')->paginate(50)->toArray();
    }

    public function invoices(Request $request): array
    {
        $actor = $this->actor($request);
        $query = $actor->invoices();
        if ($request->has('customer_id')) {
            $customer = $actor->customers()->findOrFail($request->validate(['customer_id' => 'required|integer|min:1'])['customer_id']);
            $query->where('customer_id', $customer->id);
        }

        return $query->latest('id')->paginate(50)->toArray();
    }

    /** Use the same scoped record and itemized statement for API and browser. */
    public function invoice(Request $request, int $invoice): array|View
    {
        $actor = $this->actor($request);
        $row = $actor->invoices()->findOrFail($invoice);
        $customer = $actor->customers()->findOrFail($row->customer_id);
        $data = $this->calculator->statement($row);

        return $request->is('portal/*') ? view('billing.invoice', compact('actor', 'customer', 'data')) : ['data' => $data];
    }

    public function usage(Request $request, ?int $customer = null): array
    {
        $actor = $this->actor($request);
        if ($customer === null) {
            $actor->customerOnly();
        } else {
            $actor->merchantOnly();
        }
        $owner = $actor->customers()->findOrFail($customer ?? $actor->customerId);
        $target = $request->validate(['plan_version_id' => 'sometimes|integer|min:1']);

        return ['data' => $this->overview($owner, $target['plan_version_id'] ?? null)];
    }

    /** Only use the selected customer's records, even if plan or invoice IDs are supplied manually. */
    public function portal(Request $request): View
    {
        $actor = $this->actor($request);
        $params = $request->validate(['customer_id' => 'sometimes|integer|min:1', 'plan_version_id' => 'sometimes|integer|min:1']);
        $customers = $actor->customers()->orderBy('id')->get(['id', 'merchant_id', 'name']);
        $customer = isset($params['customer_id']) ? $customers->firstWhere('id', (int) $params['customer_id']) : $customers->first();
        abort_unless($customer, 404);
        $history = $actor->changes()->where('customer_id', $customer->id)->with('planVersion.plan')->latest('id')->limit(20)->get();
        $pending = $history->firstWhere('status', 'pending');
        $direct = $actor->customerId === null && $pending && $request->boolean('direct');
        if ($direct) {
            $pending = null;
        }
        $target = $pending && $actor->customerId === null ? $pending->plan_version_id : ($params['plan_version_id'] ?? null);
        $overview = $this->overview($customer, $target);
        $prices = $this->changes->prices($actor->merchantId, CarbonImmutable::now('UTC'));
        $days = Dashboard::dailyUsage($actor->merchantId, CarbonImmutable::now('UTC'), $customer->id);
        $invoices = $actor->invoices()->where('customer_id', $customer->id)->latest('id')->paginate(10)->withQueryString();
        $inbox = $actor->customerId === null ? $actor->changes()->where('status', 'pending')->with(['customer', 'planVersion.plan'])->latest('id')->get() : collect();

        return view('billing.portal', compact('direct', 'actor', 'customers', 'customer', 'history', 'pending', 'target', 'overview', 'prices', 'invoices', 'inbox', 'days'));
    }

    /** Provide current exposure from accepted events, even while the reporting queue is behind. */
    private function overview(Customer $customer, ?int $target): array
    {
        return DB::transaction(function () use ($customer, $target) {
            $customer = Customer::forMerchant($customer->merchant_id)->whereKey($customer->id)->sharedLock()->firstOrFail();
            $now = CarbonImmutable::now('UTC');
            $segment = Periods::entitlement($customer, $now);
            $price = $segment->planVersion;
            $cycle = Periods::current($customer, $now) ?? new BillingCycle(Charges::period(
                $price->billing_interval === PlanVersion::MONTHLY ? $now->startOfMonth() : $now->startOfYear(), $price->billing_interval
            ));
            if (! $cycle->exists) {
                $cycle->starts_at = $cycle->starts_at->max($segment->starts_at);
            }
            $owner = ['merchant_id' => $customer->merchant_id, 'customer_id' => $customer->id];
            $estimate = $cycle->exists ? $this->calculator->calculate($cycle) : [
                'items' => [Charges::line($price, $cycle, $cycle->starts_at, $cycle->ends_at, 0) + ['subscription_id' => $segment->id]],
                'total_paise' => Charges::prorate($price->base_price_paise, $cycle->starts_at, $cycle->ends_at, $cycle, true),
            ];
            $line = collect($estimate['items'])->firstWhere('subscription_id', $segment->id);
            $included = $line['prorated_included_units'];
            $limit = $price->included_units > 0 ? Charges::limit($included) : null;
            $warnings = DB::table('usage_warnings')->where($owner)->orderByDesc('id')->limit(30)->get();
            $offered = $this->changes->prices($customer->merchant_id, $now);
            $outlook = $this->outlook->build($cycle, $segment, $line, $estimate['total_paise'], $offered, $now);
            $selected = $target ? $offered->firstWhere('id', $target) : null;
            $quote = $selected && $selected->id !== $price->id ? $this->changes->quote($segment, $cycle, $selected, $now) : null;

            return ['customer_id' => $customer->id, 'plan' => $price->plan->name, 'price' => $price, 'as_of' => $now,
                'cycle' => $cycle, 'subscription_id' => $segment->id, 'used' => $line['actual_units'], 'allowance' => $included,
                'limit' => $limit, 'remaining' => $limit === null ? null : max(0, $limit - $line['actual_units']),
                'warnings' => $warnings, 'estimate' => $estimate, 'outlook' => $outlook, 'quote' => $quote];
        });
    }

    public function requestChange(Request $request): mixed
    {
        $actor = $this->actor($request);
        $actor->customerOnly();

        return $this->change($request, $actor->customers()->firstOrFail(), 'request');
    }

    public function direct(Request $request, int $customer): mixed
    {
        $actor = $this->actor($request);
        $actor->merchantOnly();

        return $this->change($request, $actor->customers()->findOrFail($customer), 'direct');
    }

    public function decide(Request $request, int $change, string $action): mixed
    {
        $actor = $this->actor($request);
        $actor->merchantOnly();
        $row = $actor->changes()->findOrFail($change);

        return $this->change($request, $actor->customers()->findOrFail($row->customer_id), $action, $change);
    }

    private function change(Request $request, Customer $customer, string $action, ?int $id = null): mixed
    {
        $actor = $this->actor($request);
        $rules = match ($action) {
            'request' => ['plan_version_id' => 'required|integer|min:1'],
            'reject' => ['reason' => 'required|string|max:500'],
            'approve','direct' => [
                'reason' => 'nullable|string|max:500|required_if:waive_upgrade,1,true|required_if:waive_overage,1,true|required_if:waive_new_overage,1,true',
                'waive_upgrade' => 'sometimes|boolean', 'waive_overage' => 'sometimes|boolean', 'waive_new_overage' => 'sometimes|boolean',
            ],
        };
        if ($action === 'direct' || $action === 'approve') {
            $rules['expected_subscription_id'] = 'sometimes|integer|min:1';
        }
        if ($action === 'direct') {
            $rules['plan_version_id'] = 'required|integer|min:1';
        }

        return $this->command($request, $customer, $action.':'.$id, $rules,
            fn ($locked, $input) => $this->changes->change($locked, $action, $input, $actor->reference, $id));
    }

    public function credit(Request $request, int $invoice): mixed
    {
        $actor = $this->actor($request);
        $actor->merchantOnly();
        $row = $actor->invoices()->findOrFail($invoice);
        $customer = $actor->customers()->findOrFail($row->customer_id);

        return $this->command($request, $customer, 'credit:'.$invoice, [
            'subscription_id' => 'required|integer|min:1', 'kind' => 'required|in:upgrade,overage', 'reason' => 'required|string|max:500',
        ], fn ($locked, $data) => $this->calculator->credit($row, (int) $data['subscription_id'], $data['kind'], $data['reason'], $actor->reference));
    }

    /** Browser forms use a per-form key. The API requires the Idempotency-Key header. */
    private function command(Request $request, Customer $customer, string $action, array $rules, callable $execute): mixed
    {
        $actor = $this->actor($request);
        $web = $request->is('portal/*');
        if (! $web) {
            abort_unless($request->isJson(), 415, 'Send a JSON object.');
            $decoded = json_decode($request->getContent());
            abort_unless(is_object($decoded), 422, 'Expected a valid JSON object.');
        }
        $data = $web ? $request->except(['_token', '_key']) : $request->json()->all();
        abort_if(array_diff(array_keys($data), array_keys($rules)), 422, 'Unexpected billing fields.');
        $key = $web ? $request->input('_key') : $request->header('Idempotency-Key');
        $validated = Validator::make(['command_key' => $key] + $data, [
            'command_key' => ['required', 'string', 'regex:/\A[A-Za-z0-9._:-]{1,100}\z/'],
        ] + $rules, [
            'reason.required_if' => 'Enter a reason for the waiver.',
            'reason.required' => 'Enter a reason.',
        ])->validate();
        unset($validated['command_key']);
        if (array_intersect_key(array_filter($validated), array_flip(['waive_upgrade', 'waive_overage', 'waive_new_overage']))) {
            abort_if(empty($validated['reason']), 422, 'Please supply a reason for the waiver.');
        }
        $result = $this->commands->run($customer, $actor->reference, $key, $action, $validated, $execute);
        if ($web) {
            return redirect($request->path() === 'portal/invoices/'.($result['invoice_id'] ?? '').'/credits'
                ? '/portal/invoices/'.$result['invoice_id'] : '/portal?customer_id='.$customer->id)
                ->with('notice', isset($result['credit_id']) ? 'Credit note issued.' : 'Plan change: '.$result['status'].'.');
        }

        return response()->json(['data' => $result]);
    }
}
