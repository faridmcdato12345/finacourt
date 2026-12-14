<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use LogicException;

#[Fillable(['sales_partner_application_id', 'actor_user_id', 'action', 'metadata'])]
class SalesPartnerApplicationEvent extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Application audit events are immutable.'));
        static::deleting(fn () => throw new LogicException('Application audit events cannot be deleted.'));
    }

    protected function casts(): array { return ['metadata' => 'array']; }
}
