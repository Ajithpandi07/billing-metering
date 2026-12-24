<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\HasMany;

class Plan extends TenantModel
{
    protected $fillable = [
        'merchant_id',
        'name',
        'active',
    ];

    protected function casts(): array
    {
        return [
            'active' => 'boolean',
        ];
    }

    public function versions(): HasMany
    {
        return $this->hasMany(PlanVersion::class);
    }
}
