<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PlanChange extends TenantModel
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected $hidden = ['pending_slot'];

    protected function casts(): array
    {
        return [
            'requested_at' => 'immutable_datetime', 'decided_at' => 'immutable_datetime',
            'waive_upgrade' => 'boolean', 'waive_overage' => 'boolean', 'waive_new_overage' => 'boolean',
        ];
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function planVersion(): BelongsTo
    {
        return $this->belongsTo(PlanVersion::class);
    }
}
