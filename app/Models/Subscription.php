<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use LogicException;

class Subscription extends TenantModel
{
    protected $fillable = [
        'merchant_id',
        'customer_id',
        'plan_version_id',
        'starts_at',
        'ends_at',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'immutable_datetime',
            'ends_at' => 'immutable_datetime',
        ];
    }

    /** Close a period when changing plans; keep its original customer and price. */
    protected static function booted(): void
    {
        parent::booted();

        static::updating(function (Subscription $subscription): void {
            if ($subscription->isDirty(['customer_id', 'plan_version_id', 'starts_at'])) {
                throw new LogicException('The original subscription assignment cannot be changed.');
            }

            if ($subscription->isDirty('ends_at') && $subscription->getRawOriginal('ends_at') !== null) {
                throw new LogicException('A closed subscription cannot be changed.');
            }
        });
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function planVersion(): BelongsTo
    {
        return $this->belongsTo(PlanVersion::class);
    }

    public function usageEvents(): HasMany
    {
        return $this->hasMany(UsageEvent::class);
    }

    public function dailyUsageAggregates(): HasMany
    {
        return $this->hasMany(DailyUsageAggregate::class);
    }

    public function invoiceItems(): HasMany
    {
        return $this->hasMany(InvoiceItem::class);
    }
}
