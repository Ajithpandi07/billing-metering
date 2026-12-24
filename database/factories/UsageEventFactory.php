<?php

namespace Database\Factories;

use App\Models\BillingCycle;
use App\Models\Subscription;
use App\Models\UsageEvent;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Support\Str;

class UsageEventFactory extends Factory
{
    public function definition(): array
    {
        return [
            'billing_cycle_id' => BillingCycle::factory(),
            'merchant_id' => fn (array $attributes) => BillingCycle::findOrFail($attributes['billing_cycle_id'])->merchant_id,
            'customer_id' => fn (array $attributes) => BillingCycle::findOrFail($attributes['billing_cycle_id'])->customer_id,
            'subscription_id' => fn (array $attributes) => Subscription::factory()
                ->forCycle(BillingCycle::findOrFail($attributes['billing_cycle_id']))->create()->id,
            'idempotency_key' => (string) Str::uuid(),
            'occurred_at' => fn (array $attributes) => BillingCycle::findOrFail($attributes['billing_cycle_id'])->starts_at,
            'usage_date' => fn (array $attributes) => CarbonImmutable::parse($attributes['occurred_at'])->utc()->toDateString(),
            'units' => fake()->numberBetween(1, 1000),
            'payload_hash' => fn (array $attributes) => UsageEvent::hashPayload(
                $attributes['customer_id'],
                $attributes['units'],
                CarbonImmutable::parse($attributes['occurred_at']),
            ),
        ];
    }
}
