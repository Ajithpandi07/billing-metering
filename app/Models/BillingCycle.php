<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class BillingCycle extends TenantModel
{
    public const OPEN = 'open';

    public const CLOSING = 'closing';

    public const INVOICED = 'invoiced';

    protected $fillable = [
        'merchant_id',
        'customer_id',
        'starts_at',
        'ends_at',
        'nominal_starts_at',
        'nominal_ends_at',
        'billing_interval',
        'status',
        'closed_at',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
            'nominal_starts_at' => 'immutable_datetime',
            'nominal_ends_at' => 'immutable_datetime',
            'closed_at' => 'immutable_datetime',
        ];
    }

    /** Open cycles that ended before this instant have used up their time for late usage. */
    public static function graceCutoff(): CarbonImmutable
    {
        return CarbonImmutable::now('UTC')->subMinutes(config('billing.late_usage_grace_minutes'));
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function usageEvents(): HasMany
    {
        return $this->hasMany(UsageEvent::class);
    }

    public function dailyUsageAggregates(): HasMany
    {
        return $this->hasMany(DailyUsageAggregate::class);
    }

    public function invoice(): HasOne
    {
        return $this->hasOne(Invoice::class);
    }
}
