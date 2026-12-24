<?php

namespace Database\Factories;

use App\Models\BillingCycle;
use App\Models\Customer;
use App\Models\Plan;
use App\Models\PlanVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

class SubscriptionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'customer_id' => Customer::factory(),
            'merchant_id' => fn (array $attributes) => Customer::findOrFail($attributes['customer_id'])->merchant_id,
            'plan_version_id' => fn (array $attributes) => PlanVersion::factory()
                ->for(Plan::factory()->state(['merchant_id' => $attributes['merchant_id']]))->create()->id,
            'starts_at' => now()->startOfMonth(),
            'ends_at' => null,
        ];
    }

    /** Create an entitlement that covers the given customer's billing cycle. */
    public function forCycle(BillingCycle $cycle): static
    {
        return $this->state([
            'customer_id' => $cycle->customer_id,
            'merchant_id' => $cycle->merchant_id,
            'starts_at' => $cycle->starts_at,
            'plan_version_id' => fn () => PlanVersion::factory()
                ->for(Plan::factory()->state(['merchant_id' => $cycle->merchant_id]))
                ->create(['billing_interval' => $cycle->billing_interval])->id,
        ]);
    }
}
