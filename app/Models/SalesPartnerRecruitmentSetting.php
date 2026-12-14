<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable([
    'public_recruitment_enabled', 'auto_close_at_verified_venues',
    'verified_venue_threshold', 'max_active_partners', 'closure_message',
    'updated_by_user_id',
])]
class SalesPartnerRecruitmentSetting extends Model
{
    protected function casts(): array
    {
        return [
            'public_recruitment_enabled' => 'boolean',
            'auto_close_at_verified_venues' => 'boolean',
            'verified_venue_threshold' => 'integer',
            'max_active_partners' => 'integer',
        ];
    }

    /** @return BelongsTo<User, $this> */
    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_user_id');
    }
}
