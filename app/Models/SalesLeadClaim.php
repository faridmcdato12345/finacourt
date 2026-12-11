<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

#[Fillable(['dedupe_hash', 'sales_lead_id', 'sales_partner_profile_id', 'protection_expires_at'])]
class SalesLeadClaim extends Model
{
    /**
     * This is a Sales Partner-specific protection record. Laravel would infer
     * `sales_lead_claims`, which is not the hardened migration's table.
     */
    protected $table = 'sales_partner_lead_claims';

    /** @return BelongsTo<SalesLead, $this> */
    public function lead(): BelongsTo
    {
        return $this->belongsTo(SalesLead::class, 'sales_lead_id');
    }

    protected function casts(): array
    {
        return ['protection_expires_at' => 'immutable_datetime'];
    }
}
