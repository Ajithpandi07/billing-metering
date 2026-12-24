<?php

namespace Database\Factories;

use App\Models\BillingCycle;
use Illuminate\Database\Eloquent\Factories\Factory;

class InvoiceFactory extends Factory
{
    /** Default full monthly base charge with no overage. */
    public function definition(): array
    {
        return [
            'billing_cycle_id' => BillingCycle::factory()->invoiced(),
            'merchant_id' => fn (array $attributes) => BillingCycle::findOrFail($attributes['billing_cycle_id'])->merchant_id,
            'customer_id' => fn (array $attributes) => BillingCycle::findOrFail($attributes['billing_cycle_id'])->customer_id,
            'base_total_paise' => 100000,
            'overage_total_paise' => 0,
            'total_paise' => 100000,
            'issued_at' => fn (array $attributes) => BillingCycle::findOrFail($attributes['billing_cycle_id'])->ends_at,
        ];
    }
}
