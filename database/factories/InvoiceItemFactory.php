<?php

namespace Database\Factories;

use App\Models\Invoice;
use App\Models\Subscription;
use Illuminate\Database\Eloquent\Factories\Factory;

class InvoiceItemFactory extends Factory
{
    /** One full monthly segment matching the default invoice fixture. */
    public function definition(): array
    {
        return [
            'invoice_id' => Invoice::factory(),
            'merchant_id' => fn (array $attributes) => Invoice::findOrFail($attributes['invoice_id'])->merchant_id,
            'customer_id' => fn (array $attributes) => Invoice::findOrFail($attributes['invoice_id'])->customer_id,
            'subscription_id' => fn (array $attributes) => Subscription::factory()
                ->forCycle(Invoice::findOrFail($attributes['invoice_id'])->billingCycle)->create()->id,
            'period_starts_at' => fn (array $attributes) => Invoice::findOrFail($attributes['invoice_id'])->billingCycle->starts_at,
            'period_ends_at' => fn (array $attributes) => Invoice::findOrFail($attributes['invoice_id'])->billingCycle->ends_at,
            'base_price_paise' => 100000,
            'included_units' => 10000,
            'overage_rate_paise' => 10,
            'prorated_base_paise' => 100000,
            'prorated_included_units' => 10000,
            'actual_units' => 0,
            'overage_units' => 0,
            'overage_amount_paise' => 0,
            'line_total_paise' => 100000,
        ];
    }
}
