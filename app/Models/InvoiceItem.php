<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class InvoiceItem extends ImmutableTenantModel
{
    protected $fillable = [
        'merchant_id',
        'customer_id',
        'invoice_id',
        'subscription_id',
        'period_starts_at',
        'period_ends_at',
        'base_price_paise',
        'included_units',
        'overage_rate_paise',
        'prorated_base_paise',
        'prorated_included_units',
        'actual_units',
        'overage_units',
        'overage_amount_paise',
        'upgrade_eligible_paise',
        'line_total_paise',
    ];

    protected function casts(): array
    {
        return [
            'period_starts_at' => 'immutable_datetime',
            'period_ends_at' => 'immutable_datetime',
            'base_price_paise' => 'integer',
            'included_units' => 'integer',
            'overage_rate_paise' => 'integer',
            'prorated_base_paise' => 'integer',
            'prorated_included_units' => 'integer',
            'actual_units' => 'integer',
            'overage_units' => 'integer',
            'overage_amount_paise' => 'integer',
            'upgrade_eligible_paise' => 'integer',
            'line_total_paise' => 'integer',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(Invoice::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }
}
