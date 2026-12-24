<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class UsageEvent extends ImmutableTenantModel
{
    protected $fillable = [
        'merchant_id',
        'customer_id',
        'subscription_id',
        'billing_cycle_id',
        'idempotency_key',
        'payload_hash',
        'occurred_at',
        'usage_date',
        'units',
    ];

    protected $hidden = [
        'payload_hash',
    ];

    protected function casts(): array
    {
        return [
            'occurred_at' => 'immutable_datetime',
            'usage_date' => 'immutable_date',
            'units' => 'integer',
        ];
    }

    /** Hash the canonical business payload, independent of the timestamp's input timezone. */
    public static function hashPayload(int $customerId, int $units, CarbonInterface $occurredAt): string
    {
        return hash('sha256', json_encode([
            'customer_id' => $customerId,
            'occurred_at' => CarbonImmutable::instance($occurredAt)->utc()->format('Y-m-d\TH:i:s.u\Z'),
            'units' => $units,
        ], JSON_THROW_ON_ERROR));
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function billingCycle(): BelongsTo
    {
        return $this->belongsTo(BillingCycle::class);
    }
}
