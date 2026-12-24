<?php

namespace App\Models;

class InvoiceAdjustment extends ImmutableTenantModel
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['amount_paise' => 'integer'];
    }
}
