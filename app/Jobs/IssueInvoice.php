<?php

namespace App\Jobs;

use App\Billing\InvoiceCalculator;
use App\Models\BillingCycle;
use App\Models\Customer;
use App\Models\DailyUsageAggregate;
use App\Models\Invoice;
use App\Models\InvoiceAdjustment;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;

class IssueInvoice implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Queueable;

    public int $tries = 5;

    public int $timeout = 75;

    public array $backoff = [5, 15, 30, 60];

    /** Bounds how long a lost job can delay the scheduler's recovery dispatch. */
    public int $uniqueFor = 3600;

    public function __construct(public int $merchantId, public int $customerId, public int $cycleId)
    {
        $this->onQueue('billing');
    }

    /** The scheduler runs every minute; keep one waiting job per cycle while the worker is behind. */
    public function uniqueId(): string
    {
        return "{$this->merchantId}:{$this->customerId}:{$this->cycleId}";
    }

    /** Freeze ingestion before reconciling. A failed attempt leaves a recoverable closing cycle. */
    public function handle(InvoiceCalculator $calculator): void
    {
        $ready = DB::transaction(function (): bool {
            $cycle = $this->lockedCycle();
            if ($cycle->status === BillingCycle::INVOICED || $cycle->ends_at->isFuture()) {
                return false;
            }
            if ($cycle->status === BillingCycle::OPEN) {
                // A plan switch marks its cycle closing itself and is invoiced without waiting.
                if ($cycle->ends_at->gt(BillingCycle::graceCutoff())) {
                    return false;
                }
                $cycle->update(['status' => BillingCycle::CLOSING]);
            }

            return $cycle->status === BillingCycle::CLOSING;
        }, 3);

        if (! $ready) {
            return;
        }

        DB::transaction(function () use ($calculator): void {
            $cycle = $this->lockedCycle();
            if ($cycle->status !== BillingCycle::CLOSING) {
                return;
            }
            $owner = $cycle->only(['merchant_id', 'customer_id']);
            $this->reconcile($cycle);
            $bill = $calculator->calculate($cycle, true);
            $now = CarbonImmutable::now('UTC');
            $invoice = Invoice::create($owner + [
                'billing_cycle_id' => $cycle->id, 'issued_at' => $now, 'base_total_paise' => $bill['base_total_paise'],
                'overage_total_paise' => $bill['overage_total_paise'], 'total_paise' => $bill['total_paise'],
            ]);
            foreach ($bill['items'] as $line) {
                unset($line['plan']);
                $invoice->items()->create($owner + $line);
            }
            foreach ($bill['adjustments'] as $adjustment) {
                InvoiceAdjustment::create($owner + ['invoice_id' => $invoice->id] + $adjustment);
            }
            $cycle->update(['status' => BillingCycle::INVOICED, 'closed_at' => $now]);
        }, 3);
    }

    private function lockedCycle(): BillingCycle
    {
        $customer = Customer::forMerchant($this->merchantId)->lockForUpdate()->findOrFail($this->customerId);

        return $customer->billingCycles()->forMerchant($this->merchantId)->lockForUpdate()->findOrFail($this->cycleId);
    }

    /** Group in SQL; fetch bounded pages of daily summaries, never raw event collections. */
    private function reconcile(BillingCycle $cycle): void
    {
        $key = $cycle->only(['merchant_id', 'customer_id']) + ['billing_cycle_id' => $cycle->id];
        $cycle->dailyUsageAggregates()->where($key)->delete();
        $cycle->usageEvents()->where($key)
            ->selectRaw('subscription_id, usage_date, SUM(units) AS total_units, COUNT(*) AS event_count')
            ->groupBy('subscription_id', 'usage_date')->orderBy('subscription_id')->orderBy('usage_date')
            ->toBase()->chunk(200, function ($groups) use ($key): void {
                $now = CarbonImmutable::now('UTC')->format('Y-m-d H:i:s.u');
                DailyUsageAggregate::insert($groups->map(fn ($row) => $key + (array) $row + ['aggregated_at' => $now])->all());
            });
    }
}
