<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyUsageAggregate extends TenantModel
{
    protected $fillable = [
        'merchant_id',
        'customer_id',
        'billing_cycle_id',
        'subscription_id',
        'usage_date',
        'total_units',
        'event_count',
        'aggregated_at',
    ];

    protected function casts(): array
    {
        return [
            'usage_date' => 'immutable_date',
            'total_units' => 'integer',
            'event_count' => 'integer',
            'aggregated_at' => 'immutable_datetime',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function billingCycle(): BelongsTo
    {
        return $this->belongsTo(BillingCycle::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }
}
