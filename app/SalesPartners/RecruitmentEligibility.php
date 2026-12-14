<?php

namespace App\SalesPartners;

use App\Enums\SalesPartnerApplicationStatus;
use App\Enums\SalesPartnerStatus;
use App\Models\SalesPartnerApplication;
use App\Models\SalesPartnerProfile;
use App\Models\SalesPartnerRecruitmentSetting;
use App\Models\Venue;

class RecruitmentEligibility
{
    public function settings(bool $lock = false): SalesPartnerRecruitmentSetting
    {
        if (! $lock) {
            return SalesPartnerRecruitmentSetting::query()->firstOrCreate(['id' => 1], [
                'public_recruitment_enabled' => false,
                'auto_close_at_verified_venues' => true,
                'verified_venue_threshold' => 50,
            ]);
        }

        // The singleton row is seeded by the migration. Retrieve it as an
        // explicit current locking read instead of using firstOrCreate(): the
        // latter is intended for convenience reads and does not make the
        // serialized capacity decision obvious or auditable.
        //
        return SalesPartnerRecruitmentSetting::query()
            ->lockForUpdate()
            ->findOrFail(1);
    }

    /** @return array{open: bool, reason: string|null} */
    public function publicState(?SalesPartnerRecruitmentSetting $settings = null): array
    {
        $settings ??= $this->settings();
        if (! $settings->public_recruitment_enabled) {
            return ['open' => false, 'reason' => $settings->closure_message ?: 'Applications are not open right now.'];
        }
        if ($settings->auto_close_at_verified_venues && $this->verifiedVenueCount() >= $settings->verified_venue_threshold) {
            return ['open' => false, 'reason' => $settings->closure_message ?: 'Applications are currently paused while we support existing venues.'];
        }
        if ($settings->max_active_partners !== null && $this->usedCapacity() >= $settings->max_active_partners) {
            return ['open' => false, 'reason' => $settings->closure_message ?: 'Applications are currently at capacity.'];
        }

        return ['open' => true, 'reason' => null];
    }

    public function assertPubliclyOpen(): void
    {
        $state = $this->publicState();
        abort_unless($state['open'], 404);
    }

    public function verifiedVenueCount(): int
    {
        // Matches the canonical marketplace rule: a publishable venue must be
        // verified when it originated through a claim/application workflow.
        return Venue::query()->marketplace()->count();
    }

    public function usedCapacity(bool $lock = false): int
    {
        // A plain consistent read can retain a pre-lock InnoDB snapshot when
        // two approvals begin together. The caller already serializes approval
        // through the settings row; locking these reads makes that serialized
        // decision observe the latest committed reservations as well.
        $profiles = SalesPartnerProfile::query()->where('status', SalesPartnerStatus::Active);
        $approvedApplications = SalesPartnerApplication::query()
            ->where('status', SalesPartnerApplicationStatus::Approved)
            ->where('activation_expires_at', '>', now('UTC'));
        if ($lock) {
            $profiles->lockForUpdate();
            $approvedApplications->lockForUpdate();
        }

        // Do not use COUNT(*) with FOR UPDATE. MySQL does not provide useful
        // row-level locking semantics for locking clauses on aggregate reads.
        // Materialising the rows keeps this a current locking read.
        return $profiles->get()->count()
            // An approval reserves a slot only while its activation link is
            // usable. An expired approval must never leave recruitment closed.
            + $approvedApplications->get()->count();
    }

    public function canReserveCapacity(SalesPartnerRecruitmentSetting $settings): bool
    {
        return $settings->max_active_partners === null || $this->usedCapacity(lock: true) < $settings->max_active_partners;
    }
}
