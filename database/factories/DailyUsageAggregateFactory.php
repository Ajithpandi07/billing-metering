<?php

namespace Database\Factories;

use App\Models\BillingCycle;
use App\Models\Subscription;
use Illuminate\Database\Eloquent\Factories\Factory;

class DailyUsageAggregateFactory extends Factory
{
    /** An empty daily bucket, which can be populated by an aggregation job. */
    public function definition(): array
    {
        return [
            'billing_cycle_id' => BillingCycle::factory(),
            'merchant_id' => fn (array $attributes) => BillingCycle::findOrFail($attributes['billing_cycle_id'])->merchant_id,
            'customer_id' => fn (array $attributes) => BillingCycle::findOrFail($attributes['billing_cycle_id'])->customer_id,
            'subscription_id' => fn (array $attributes) => Subscription::factory()
                ->forCycle(BillingCycle::findOrFail($attributes['billing_cycle_id']))->create()->id,
            'usage_date' => fn (array $attributes) => BillingCycle::findOrFail($attributes['billing_cycle_id'])->starts_at->toDateString(),
            'total_units' => 0,
            'event_count' => 0,
            'aggregated_at' => now(),
        ];
    }
}
