<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Invoice extends ImmutableTenantModel
{
    protected $fillable = [
        'merchant_id',
        'customer_id',
        'billing_cycle_id',
        'base_total_paise',
        'overage_total_paise',
        'total_paise',
        'issued_at',
    ];

    protected function casts(): array
    {
        return [
            'base_total_paise' => 'integer',
            'overage_total_paise' => 'integer',
            'total_paise' => 'integer',
            'issued_at' => 'immutable_datetime',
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

    public function items(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }
}
