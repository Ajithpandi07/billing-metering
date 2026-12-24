<?php

namespace Database\Factories;

use App\Models\Plan;
use App\Models\PlanVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

class PlanVersionFactory extends Factory
{
    public function definition(): array
    {
        return [
            'plan_id' => Plan::factory(),
            'merchant_id' => fn (array $attributes) => Plan::findOrFail($attributes['plan_id'])->merchant_id,
            'version' => 1,
            'base_price_paise' => 100000,
            'included_units' => 10000,
            'overage_rate_paise' => 10,
            'billing_interval' => PlanVersion::MONTHLY,
            'effective_from' => now()->subYear()->startOfYear(),
        ];
    }
}
