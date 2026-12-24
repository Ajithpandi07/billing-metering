<?php

namespace Database\Factories;

use App\Models\BillingCycle;
use App\Models\Customer;
use App\Models\PlanVersion;
use Illuminate\Database\Eloquent\Factories\Factory;

class BillingCycleFactory extends Factory
{
    public function definition(): array
    {
        $start = now()->startOfMonth();
        $end = $start->copy()->addMonth();

        return [
            'customer_id' => Customer::factory(),
            'merchant_id' => fn (array $attributes) => Customer::findOrFail($attributes['customer_id'])->merchant_id,
            'starts_at' => $start,
            'ends_at' => $end,
            'nominal_starts_at' => $start,
            'nominal_ends_at' => $end,
            'billing_interval' => PlanVersion::MONTHLY,
            'status' => BillingCycle::OPEN,
            'closed_at' => null,
        ];
    }

    public function invoiced(): static
    {
        $end = now()->startOfMonth();
        $start = $end->copy()->subMonth();

        return $this->state([
            'starts_at' => $start,
            'ends_at' => $end,
            'nominal_starts_at' => $start,
            'nominal_ends_at' => $end,
            'status' => BillingCycle::INVOICED,
            'closed_at' => $end,
        ]);
    }
}
