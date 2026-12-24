<?php

namespace Database\Seeders;

use App\Models\Merchant;
use App\Models\User;
use Illuminate\Database\Seeder;

class BillingAccountSeeder extends Seeder
{
    /** Demo credentials are only seeded in isolated development environments. */
    public function run(): void
    {
        if (! app()->environment('local', 'testing')) {
            throw new \LogicException('Local billing accounts only.');
        }
        foreach (['alpha', 'beta'] as $code) {
            $merchant = Merchant::where('api_key_hash', hash('sha256', "billing-demo-{$code}-local-only-2026"))->firstOrFail();
            foreach (['merchant', 'steady', 'dormant', 'heavy', 'upgrade', 'annual', 'mid-cycle', 'churn-risk'] as $role) {
                $customer = $role === 'merchant' ? null : $merchant->customers()->where('external_reference', $role)->firstOrFail();
                $user = User::firstOrNew(['email' => "{$role}@{$code}.test"]);
                if (! $user->exists) {
                    $user->forceFill([
                        'merchant_id' => $merchant->id, 'customer_id' => $customer?->id,
                        'name' => $customer?->name ?? $merchant->name, 'password' => 'BillingDemo!2026',
                        'token_digest' => $customer ? hash('sha256', "customer-demo-{$code}-{$role}-local-only-2026") : null,
                    ])->save();
                }
            }
        }
    }
}
