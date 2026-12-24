<?php

namespace App\Billing;

use App\Models\BillingCycle;
use App\Models\Customer;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/** Opens the next cycle for customers who have none, including customers without usage. */
class Renewals
{
    private const MISSED_PERIODS_PER_RUN = 12;

    public function __construct(private PriceList $prices) {}

    /** Returns the number of customers that could not be renewed. */
    public function run(CarbonImmutable $now): int
    {
        $stamp = $now->format('Y-m-d H:i:s.u');
        $failed = 0;
        Customer::where('active', true)->whereHas('subscriptions', fn ($q) => $q->whereNull('ends_at')->where('starts_at', '<=', $stamp))
            ->whereDoesntHave('billingCycles', fn ($q) => $q->where('starts_at', '<=', $stamp)->where('ends_at', '>', $stamp))
            ->chunkById(100, function (Collection $customers) use ($now, &$failed): void {
                $failed += $this->renew($customers, $now);
            });

        return $failed;
    }

    /** One transaction per page. If it fails, retry one by one so a bad record affects only its own customer. */
    private function renew(Collection $customers, CarbonImmutable $now): int
    {
        try {
            DB::transaction(fn () => $this->open($customers, $now), 3);

            return 0;
        } catch (Throwable $exception) {
            if ($customers->count() > 1) {
                return $customers->sum(fn (Customer $customer) => $this->renew(new Collection([$customer]), $now));
            }
            report(new RuntimeException("Renewal failed for customer {$customers->first()->id}.", 0, $exception));

            return 1;
        }
    }

    private function open(Collection $customers, CarbonImmutable $now): void
    {
        $owners = fn ($query) => $query->whereIn('merchant_id', $customers->pluck('merchant_id')->unique())->whereIn('customer_id', $customers->pluck('id'));
        // The same lock order as usage and plan changes: customers first, in a fixed order.
        Customer::whereIn('id', $customers->pluck('id'))->orderBy('id')->lockForUpdate()->get(['id']);

        $stamp = $now->format('Y-m-d H:i:s.u');
        $subscriptions = Subscription::where($owners)->where('starts_at', '<=', $stamp)
            ->where(fn ($q) => $q->whereNull('ends_at')->orWhere('ends_at', '>', $stamp))->get();
        foreach ($subscriptions->groupBy('merchant_id') as $merchant => $owned) {
            $this->prices->attach($merchant, $owned);
        }
        $subscriptions = $subscriptions->groupBy('customer_id');
        $latest = BillingCycle::where($owners)->groupBy('customer_id')->selectRaw('customer_id, MAX(ends_at) AS last_end')
            ->toBase()->pluck('last_end', 'customer_id');

        $rows = [];
        foreach ($customers as $customer) {
            $active = $subscriptions->get($customer->id, collect());
            if ($active->count() !== 1) {
                throw new RuntimeException('Expected exactly one active subscription.');
            }
            $subscription = $active->first();
            $cursor = $subscription->starts_at;
            if ($latest->has($customer->id)) {
                $cursor = $cursor->max(CarbonImmutable::parse($latest[$customer->id], 'UTC'));
            }
            for ($count = 0; $count < self::MISSED_PERIODS_PER_RUN && $cursor->lte($now); $count++) {
                $period = Charges::period($cursor, $subscription->planVersion->billing_interval);
                $rows[] = array_map(fn ($value) => $value instanceof CarbonImmutable ? $value->format('Y-m-d H:i:s.u') : $value, $period)
                    + ['merchant_id' => $customer->merchant_id, 'customer_id' => $customer->id, 'created_at' => $stamp, 'updated_at' => $stamp];
                $cursor = $period['ends_at'];
            }
        }
        BillingCycle::insert($rows);
    }
}
