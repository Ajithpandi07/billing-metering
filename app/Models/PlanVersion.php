<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PlanVersion extends ImmutableTenantModel
{
    public const MONTHLY = 'monthly';

    public const ANNUAL = 'annual';

    protected $fillable = [
        'merchant_id',
        'plan_id',
        'version',
        'base_price_paise',
        'included_units',
        'overage_rate_paise',
        'billing_interval',
        'effective_from',
    ];

    protected function casts(): array
    {
        return [
            'version' => 'integer',
            'base_price_paise' => 'integer',
            'included_units' => 'integer',
            'overage_rate_paise' => 'integer',
            'effective_from' => 'immutable_datetime',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }
}
