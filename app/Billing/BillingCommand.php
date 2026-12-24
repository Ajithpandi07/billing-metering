<?php

namespace App\Billing;

use App\Models\Customer;
use Closure;
use Illuminate\Support\Facades\DB;

final class BillingCommand
{
    /** Owner-scoped command receipts are committed with the change or credit they describe. */
    public function run(Customer $customer, string $actor, string $key, string $action, array $data, Closure $execute): array
    {
        $owner = ['merchant_id' => $customer->merchant_id, 'customer_id' => $customer->id];
        $digest = hash('sha256', json_encode([$owner, $actor, $key], JSON_THROW_ON_ERROR));
        ksort($data);
        $hash = hash('sha256', json_encode([$action, $data], JSON_THROW_ON_ERROR));

        return DB::transaction(function () use ($customer, $owner, $digest, $hash, $execute, $data) {
            $locked = Customer::forMerchant($customer->merchant_id)
                ->where('active', true)->lockForUpdate()->findOrFail($customer->id);
            $query = DB::table('billing_commands')->where($owner)->where('command_key', $digest);
            $prior = $query->first();
            if ($prior) {
                abort_unless(hash_equals($prior->payload_hash, $hash), 409, 'Idempotency key already used for a different command.');

                return json_decode($prior->result, true, 512, JSON_THROW_ON_ERROR);
            }
            $result = $execute($locked, $data);
            DB::table('billing_commands')->insert($owner + ['command_key' => $digest, 'payload_hash' => $hash,
                'result' => json_encode($result, JSON_THROW_ON_ERROR), 'created_at' => now('UTC')->format('Y-m-d H:i:s.u')]);

            return $result;
        }, 3);
    }
}
