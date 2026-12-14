<?php

namespace App\Models;

use App\Enums\SalesPartnerApplicationStatus;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'public_id', 'first_name', 'middle_name', 'last_name', 'email', 'normalized_email',
    'mobile_number', 'province', 'city', 'territory', 'reason', 'sales_experience',
    'occupation', 'connections', 'additional_information', 'terms_version',
    'privacy_version', 'terms_accepted_at', 'status', 'email_verified_at',
    'email_verification_token_hash', 'email_verification_expires_at',
    'email_verification_sent_at', 'status_token_hash', 'status_expires_at', 'status_sent_at',
    'activation_token_hash', 'activation_expires_at',
    'activation_sent_at', 'approved_at', 'rejected_at', 'withdrawn_at', 'activated_at',
    'reviewed_by_user_id', 'review_note', 'user_id', 'sales_partner_profile_id',
    'capacity_reserved_at', 'active_email_key',
])]
#[Hidden(['email_verification_token_hash', 'status_token_hash', 'activation_token_hash', 'active_email_key'])]
class SalesPartnerApplication extends Model
{
    protected function casts(): array
    {
        return [
            'status' => SalesPartnerApplicationStatus::class,
            'terms_accepted_at' => 'immutable_datetime',
            'email_verified_at' => 'immutable_datetime',
            'email_verification_expires_at' => 'immutable_datetime',
            'email_verification_sent_at' => 'immutable_datetime',
            'status_expires_at' => 'immutable_datetime',
            'status_sent_at' => 'immutable_datetime',
            'activation_expires_at' => 'immutable_datetime',
            'activation_sent_at' => 'immutable_datetime',
            'approved_at' => 'immutable_datetime',
            'rejected_at' => 'immutable_datetime',
            'withdrawn_at' => 'immutable_datetime',
            'activated_at' => 'immutable_datetime',
            'capacity_reserved_at' => 'immutable_datetime',
        ];
    }

    public function fullName(): string
    {
        return collect([$this->first_name, $this->middle_name, $this->last_name])->filter()->join(' ');
    }

    /** @return BelongsTo<User, $this> */
    public function reviewedBy(): BelongsTo { return $this->belongsTo(User::class, 'reviewed_by_user_id'); }
    /** @return BelongsTo<User, $this> */
    public function user(): BelongsTo { return $this->belongsTo(User::class); }
    /** @return BelongsTo<SalesPartnerProfile, $this> */
    public function partnerProfile(): BelongsTo { return $this->belongsTo(SalesPartnerProfile::class, 'sales_partner_profile_id'); }
    /** @return HasMany<SalesPartnerApplicationEvent, $this> */
    public function events(): HasMany { return $this->hasMany(SalesPartnerApplicationEvent::class); }
}
