<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

/** Base for business records owned by a merchant. */
abstract class TenantModel extends Model
{
    use HasFactory;

    protected $dateFormat = 'Y-m-d H:i:s.u';

    /** Prevent moving existing records between merchants. */
    protected static function booted(): void
    {
        static::updating(function (TenantModel $model): void {
            if ($model->isDirty('merchant_id')) {
                throw new LogicException('A business record cannot change merchant.');
            }
        });
    }

    /** Restrict queries to the authenticated merchant or a trusted job's merchant. */
    public function scopeForMerchant(Builder $query, int $merchantId): Builder
    {
        return $query->where($this->qualifyColumn('merchant_id'), $merchantId);
    }

    public function merchant(): BelongsTo
    {
        return $this->belongsTo(Merchant::class);
    }
}
