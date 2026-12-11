<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

#[Fillable(['sales_lead_id', 'sales_partner_attribution_id', 'commission_entry_id', 'status', 'details', 'recorded_at'])]
class SalesPartnerActivationOutcome extends Model
{
    /** @return BelongsTo<SalesLead, $this> */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(SalesLead::class, 'sales_lead_id');
    }

    /** @return BelongsTo<SalesPartnerAttribution, $this> */
    public function attribution(): BelongsTo
    {
        return $this->belongsTo(SalesPartnerAttribution::class, 'sales_partner_attribution_id');
    }

    /** @return BelongsTo<CommissionEntry, $this> */
    public function commissionEntry(): BelongsTo
    {
        return $this->belongsTo(CommissionEntry::class);
    }

    /** @return HasOne<SalesPartnerActivationResolution, $this> */
    public function resolution(): HasOne
    {
        return $this->hasOne(SalesPartnerActivationResolution::class, 'sales_partner_activation_outcome_id');
    }

    protected function casts(): array
    {
        return ['details' => 'array', 'recorded_at' => 'immutable_datetime'];
    }
}
