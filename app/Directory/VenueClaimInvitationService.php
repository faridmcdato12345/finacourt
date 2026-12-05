<?php

namespace App\Directory;

use App\Enums\DirectoryClaimStatus;
use App\Enums\DirectoryListingStatus;
use App\Enums\MembershipRole;
use App\Models\Membership;
use App\Models\Organization;
use App\Models\User;
use App\Models\Venue;
use App\Models\VenueClaimInvitation;
use App\Models\VenueDirectoryListing;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class VenueClaimInvitationService
{
    public function __construct(private readonly VenueDirectoryAudit $audit) {}

    /** @return array{invitation: VenueClaimInvitation, token: string} */
    public function issue(VenueDirectoryListing $listing, User $administrator): array
    {
        abort_unless($administrator->is_platform_admin, 403);

        return DB::transaction(function () use ($listing, $administrator): array {
            $locked = VenueDirectoryListing::query()->lockForUpdate()->findOrFail($listing->getKey());

            if (! $locked->isClaimable()) {
                throw ValidationException::withMessages([
                    'invitation' => 'Check and publish this venue before inviting its owner.',
                ]);
            }

            if ($locked->claimRequests()->where('status', DirectoryClaimStatus::Pending)->exists()) {
                throw ValidationException::withMessages([
                    'invitation' => 'This venue already has an ownership request under review.',
                ]);
            }

            $now = now('UTC');
            $locked->claimInvitations()
                ->whereNull('used_at')
                ->whereNull('revoked_at')
                ->update(['revoked_at' => $now, 'updated_at' => $now]);

            $token = bin2hex(random_bytes(32));
            $hours = max(1, (int) config('directory.claim_invitation_hours', 168));
            $invitation = $this->createInvitation($locked, $administrator, $token, $now, $hours);

            return ['invitation' => $invitation, 'token' => $token];
        });
    }

    /** @return array{invitation: VenueClaimInvitation, token: string} */
    public function issuePlatformAssisted(VenueDirectoryListing $listing, User $administrator, string $recipientEmail): array
    {
        abort_unless($administrator->is_platform_admin, 403);

        return DB::transaction(function () use ($listing, $administrator, $recipientEmail): array {
            $locked = VenueDirectoryListing::query()
                ->with(['sports:id', 'hours'])
                ->lockForUpdate()
                ->findOrFail($listing->getKey());

            $this->guardIssuable($locked);

            $now = now('UTC');
            $locked->claimInvitations()
                ->whereNull('used_at')
                ->whereNull('revoked_at')
                ->update(['revoked_at' => $now, 'updated_at' => $now]);

            $token = bin2hex(random_bytes(32));
            $hours = max(1, (int) config('directory.claim_invitation_hours', 168));
            $invitation = $this->createInvitation($locked, $administrator, $token, $now, $hours, [
                'mode' => 'platform_assisted',
                'recipient_email' => Str::lower(trim($recipientEmail)),
                'prepared_snapshot' => $this->snapshot($locked),
                'platform_verified_by_user_id' => $administrator->getKey(),
                'platform_verified_at' => $now,
            ]);

            $this->audit->record($locked, 'platform_assisted_handover_prepared', $administrator, changes: [
                'invitation_id' => $invitation->getKey(),
                'recipient_email_hint' => $this->emailHint($recipientEmail),
                'expires_at' => $invitation->expires_at->toIso8601String(),
            ]);

            return ['invitation' => $invitation, 'token' => $token];
        });
    }

    public function resolveUsable(string $token): VenueClaimInvitation
    {
        $invitation = VenueClaimInvitation::query()
            ->with(['listing.sports:id,name'])
            ->where('token_hash', VenueClaimInvitation::hashToken($token))
            ->first();

        abort_unless(
            $invitation?->isUsable() && $invitation->listing->isClaimable(),
            404,
            'This private venue link is invalid or has expired.',
        );

        return $invitation;
    }

    public function revoke(
        VenueDirectoryListing $listing,
        VenueClaimInvitation $invitation,
        User $administrator,
    ): void {
        abort_unless($administrator->is_platform_admin, 403);

        DB::transaction(function () use ($listing, $invitation, $administrator): void {
            $lockedListing = VenueDirectoryListing::query()->lockForUpdate()->findOrFail($listing->getKey());
            $lockedInvitation = VenueClaimInvitation::query()->lockForUpdate()->findOrFail($invitation->getKey());
            abort_unless($lockedInvitation->venue_directory_listing_id === $lockedListing->getKey(), 404);

            if ($lockedInvitation->used_at !== null) {
                throw ValidationException::withMessages([
                    'invitation' => 'This private link was already used and cannot be changed.',
                ]);
            }

            if ($lockedInvitation->revoked_at === null) {
                $lockedInvitation->update(['revoked_at' => now('UTC')]);
                $this->audit->record($lockedListing, 'claim_invitation_revoked', $administrator, changes: [
                    'invitation_id' => $lockedInvitation->getKey(),
                ]);
            }
        });
    }

    /** @return array{organization: Organization, venue: Venue, invitation: VenueClaimInvitation} */
    public function acceptPlatformAssisted(string $token, User $recipient): array
    {
        abort_unless($recipient->hasVerifiedEmail(), 403, 'Verify the invited email address before accepting this handover.');

        return DB::transaction(function () use ($token, $recipient): array {
            $invitation = VenueClaimInvitation::query()
                ->where('token_hash', VenueClaimInvitation::hashToken($token))
                ->lockForUpdate()
                ->first();

            abort_unless($invitation?->isUsable() && $invitation->isPlatformAssisted(), 404, 'This platform-assisted handover is invalid or has expired.');

            if (Str::lower($recipient->email) !== Str::lower((string) $invitation->recipient_email)) {
                throw ValidationException::withMessages([
                    'email' => 'Sign in with the exact email address that received this private handover link. Ask FinACourt to reissue it if that address is wrong.',
                ]);
            }

            $listing = VenueDirectoryListing::query()
                ->with(['sports:id', 'hours'])
                ->lockForUpdate()
                ->findOrFail($invitation->venue_directory_listing_id);

            if (! $listing->isClaimable()) {
                throw ValidationException::withMessages([
                    'listing' => 'This venue is no longer available for handover.',
                ]);
            }

            $snapshot = $invitation->prepared_snapshot ?? $this->snapshot($listing);
            $organization = Organization::query()->create([
                'name' => $snapshot['organization_name'] ?? $listing->name,
                'slug' => $this->uniqueOrganizationSlug($snapshot['organization_name'] ?? $listing->name),
                'requires_venue_claim_approval' => false,
            ]);
            Membership::query()->create([
                'organization_id' => $organization->getKey(),
                'user_id' => $recipient->getKey(),
                'role' => MembershipRole::Owner,
                'joined_at' => now('UTC'),
            ]);

            $venue = Venue::query()->create([
                'organization_id' => $organization->getKey(),
                ...$snapshot['venue'],
                'slug' => $this->uniqueVenueSlug($snapshot['venue']['name'] ?? $listing->name),
                'is_published' => false,
                'claimed_at' => now('UTC'),
                'verified_at' => null,
                'marketplace_review_requested_at' => null,
            ]);
            $venue->sports()->sync($snapshot['sport_ids'] ?? []);
            foreach ($snapshot['hours'] ?? [] as $hour) {
                $venue->operatingHours()->create($hour);
            }

            $now = now('UTC');
            $invitation->update([
                'used_by_user_id' => $recipient->getKey(),
                'accepted_organization_id' => $organization->getKey(),
                'used_at' => $now,
                'accepted_at' => $now,
            ]);
            $listing->update([
                'status' => DirectoryListingStatus::Claimed,
                'claimed_venue_id' => $venue->getKey(),
                'claimed_at' => $now,
            ]);
            $this->audit->record($listing, 'platform_assisted_handover_accepted', $recipient, changes: [
                'invitation_id' => $invitation->getKey(),
                'organization_id' => $organization->getKey(),
                'venue_id' => $venue->getKey(),
            ]);

            return compact('organization', 'venue', 'invitation');
        });
    }

    public function confirmPlatformAssistedHandover(VenueClaimInvitation $invitation, User $recipient, Organization $organization): void
    {
        DB::transaction(function () use ($invitation, $recipient, $organization): void {
            $locked = VenueClaimInvitation::query()->lockForUpdate()->findOrFail($invitation->getKey());
            abort_unless($locked->isPlatformAssisted() && $locked->accepted_organization_id === $organization->getKey(), 404);
            abort_unless($locked->used_by_user_id === $recipient->getKey() && $locked->accepted_at !== null, 403);

            if ($locked->handover_confirmed_at === null) {
                $locked->update(['handover_confirmed_at' => now('UTC')]);
                $this->audit->record($locked->listing, 'platform_assisted_handover_confirmed', $recipient, changes: [
                    'invitation_id' => $locked->getKey(),
                    'organization_id' => $organization->getKey(),
                ]);
            }
        });
    }

    private function guardIssuable(VenueDirectoryListing $listing): void
    {
        if (! $listing->isClaimable()) {
            throw ValidationException::withMessages([
                'invitation' => 'Check and publish this venue before inviting its owner.',
            ]);
        }

        if ($listing->claimRequests()->where('status', DirectoryClaimStatus::Pending)->exists()) {
            throw ValidationException::withMessages([
                'invitation' => 'This venue already has an ownership request under review.',
            ]);
        }
    }

    private function createInvitation(VenueDirectoryListing $listing, User $administrator, string $token, mixed $now, int $hours, array $attributes = []): VenueClaimInvitation
    {
        $this->guardIssuable($listing);

        $invitation = $listing->claimInvitations()->create([
            'created_by_user_id' => $administrator->getKey(),
            'token_hash' => VenueClaimInvitation::hashToken($token),
            'expires_at' => $now->copy()->addHours($hours),
            ...$attributes,
        ]);

        $this->audit->record($listing, 'claim_invitation_created', $administrator, changes: [
            'invitation_id' => $invitation->getKey(),
            'mode' => $invitation->mode,
            'expires_at' => $invitation->expires_at->toIso8601String(),
        ]);

        return $invitation;
    }

    /** @return array<string, mixed> */
    private function snapshot(VenueDirectoryListing $listing): array
    {
        return [
            'organization_name' => $listing->name,
            'venue' => [
                'name' => $listing->name,
                'description' => $listing->description,
                'address' => $listing->address,
                'city' => $listing->city,
                'city_slug' => $listing->city_slug,
                'province' => $listing->province,
                'province_slug' => $listing->province_slug,
                'psgc_region_code' => $listing->psgc_region_code,
                'psgc_province_code' => $listing->psgc_province_code,
                'psgc_city_municipality_code' => $listing->psgc_city_municipality_code,
                'latitude' => $listing->coordinates_verified_at ? $listing->latitude : null,
                'longitude' => $listing->coordinates_verified_at ? $listing->longitude : null,
                'coordinates_source' => $listing->coordinates_verified_at ? 'directory_listing' : null,
                'coordinates_verified_at' => $listing->coordinates_verified_at?->toISOString(),
                'phone' => $listing->phone,
                'email' => $listing->email,
                'website' => $listing->website,
            ],
            'sport_ids' => $listing->sports->pluck('id')->values()->all(),
            'hours' => $listing->hours->map(fn ($hour) => [
                'day_of_week' => $hour->day_of_week,
                'is_closed' => $hour->is_closed,
                'opens_at' => $hour->opens_at,
                'closes_at' => $hour->closes_at,
            ])->values()->all(),
        ];
    }

    private function uniqueOrganizationSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'organization';
        do {
            $slug = $base.'-'.Str::lower(Str::random(6));
        } while (Organization::query()->where('slug', $slug)->exists());

        return $slug;
    }

    private function uniqueVenueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'venue';
        do {
            $slug = $base.'-'.Str::lower(Str::random(6));
        } while (Venue::query()->where('slug', $slug)->exists());

        return $slug;
    }

    private function emailHint(string $email): string
    {
        [$local, $domain] = array_pad(explode('@', Str::lower(trim($email)), 2), 2, '');

        return Str::substr($local, 0, 1).str_repeat('*', max(1, Str::length($local) - 1)).'@'.$domain;
    }
}
