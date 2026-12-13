<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use LogicException;

#[Fillable([
    'partner_payout_id', 'uploaded_by_user_id', 'disk', 'path', 'original_name',
    'mime_type', 'size_bytes', 'sha256',
])]
class PartnerPayoutEvidence extends Model
{
    public const UPDATED_AT = null;

    protected static function booted(): void
    {
        static::updating(fn () => throw new LogicException('Payout evidence is append-only.'));
        static::deleting(fn () => throw new LogicException('Payout evidence cannot be deleted directly.'));
    }

    /** @return BelongsTo<PartnerPayout, $this> */
    public function payout(): BelongsTo
    {
        return $this->belongsTo(PartnerPayout::class, 'partner_payout_id');
    }

    /** @return BelongsTo<User, $this> */
    public function uploader(): BelongsTo
    {
        return $this->belongsTo(User::class, 'uploaded_by_user_id');
    }
}
