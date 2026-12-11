<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['sales_partner_activation_outcome_id', 'commission_entry_id', 'resolved_by_user_id', 'resolution', 'resolved_amount', 'reason', 'resolved_at'])]
class SalesPartnerActivationResolution extends Model
{
    /** @return BelongsTo<SalesPartnerActivationOutcome, $this> */
    public function outcome(): BelongsTo
    {
        return $this->belongsTo(SalesPartnerActivationOutcome::class, 'sales_partner_activation_outcome_id');
    }

    /** @return BelongsTo<CommissionEntry, $this> */
    public function commissionEntry(): BelongsTo
    {
        return $this->belongsTo(CommissionEntry::class);
    }

    /** @return BelongsTo<User, $this> */
    public function resolver(): BelongsTo
    {
        return $this->belongsTo(User::class, 'resolved_by_user_id');
    }

    protected function casts(): array
    {
        return ['resolved_at' => 'immutable_datetime'];
    }
}
