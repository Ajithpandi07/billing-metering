<?php

namespace App\Models;

use LogicException;

/** Historical records are append-only through Eloquent model operations. */
abstract class ImmutableTenantModel extends TenantModel
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        parent::booted();

        static::updating(function (): void {
            throw new LogicException('Historical records cannot be updated.');
        });

        static::deleting(function (): void {
            throw new LogicException('Historical records cannot be deleted.');
        });
    }
}
