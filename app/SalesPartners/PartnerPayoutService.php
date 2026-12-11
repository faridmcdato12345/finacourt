<?php

namespace App\SalesPartners;

use App\Enums\CommissionEntryStatus;
use App\Enums\PartnerPayoutStatus;
use App\Models\CommissionEntry;
use App\Models\PartnerPayout;
use App\Models\PartnerPayoutReferenceLock;
use App\Models\SalesPartnerProfile;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class PartnerPayoutService
{
    public function __construct(private readonly PartnerAudit $audit) {}

    public function create(SalesPartnerProfile $partner, CarbonImmutable $from, CarbonImmutable $until, User $admin, ?string $note = null): PartnerPayout
    {
        $this->assertAdmin($admin);
        if ($from->gt($until)) {
            throw ValidationException::withMessages(['period_ended_at' => 'Payout end date must be on or after its start date.']);
        }

        return DB::transaction(function () use ($partner, $from, $until, $admin, $note): PartnerPayout {
            $partner = SalesPartnerProfile::query()->whereKey($partner->getKey())->lockForUpdate()->firstOrFail();
            $entries = CommissionEntry::query()->where('sales_partner_profile_id', $partner->getKey())->where('status', CommissionEntryStatus::Available)->whereNull('partner_payout_id')->whereDate('available_at', '>=', $from)->whereDate('available_at', '<=', $until)->orderBy('id')->lockForUpdate()->get();
            $total = $entries->sum(fn (CommissionEntry $entry) => (float) $entry->amount);
            if ($entries->isEmpty() || $total <= 0) {
                throw ValidationException::withMessages(['payout' => 'No positive available commission exists in this period.']);
            }
            $payout = PartnerPayout::query()->create(['sales_partner_profile_id' => $partner->getKey(), 'period_started_at' => $from->toDateString(), 'period_ended_at' => $until->toDateString(), 'amount' => number_format($total, 2, '.', ''), 'currency' => config('sales_partners.currency'), 'status' => PartnerPayoutStatus::Pending, 'note' => $note]);
            $entries->each(fn (CommissionEntry $entry) => $entry->update(['partner_payout_id' => $payout->getKey()]));
            $this->audit->record('payout.created', $admin, payout: $payout, metadata: ['entry_ids' => $entries->modelKeys()]);

            return $payout;
        }, 5);
    }

    public function approve(PartnerPayout $payout, User $admin): PartnerPayout
    {
        $this->assertAdmin($admin);

        return DB::transaction(function () use ($payout, $admin): PartnerPayout {
            $payout = PartnerPayout::query()->whereKey($payout->getKey())->lockForUpdate()->firstOrFail();
            $entries = $this->lockEntries($payout);
            if ($payout->status !== PartnerPayoutStatus::Pending || $entries->isEmpty() || $entries->contains(fn (CommissionEntry $entry) => $entry->status !== CommissionEntryStatus::Available)) {
                throw ValidationException::withMessages(['payout' => 'Only a complete pending payout of available commissions can be approved.']);
            }
            $payout->update(['status' => PartnerPayoutStatus::Approved, 'approved_by_user_id' => $admin->getKey(), 'approved_at' => now('UTC')]);
            $this->audit->record('payout.approved', $admin, payout: $payout);

            return $payout->refresh();
        }, 5);
    }

    public function markPaid(PartnerPayout $payout, User $admin, string $reference, ?string $note = null): PartnerPayout
    {
        $this->assertAdmin($admin);
        $reference = trim($reference);
        if ($reference === '') {
            throw ValidationException::withMessages(['payment_reference' => 'A payment reference is required.']);
        }

        return $this->withPaymentReferenceLock($reference, function () use ($payout, $admin, $reference, $note): PartnerPayout {
            return DB::transaction(function () use ($payout, $admin, $reference, $note): PartnerPayout {
            $this->lockPaymentReference($reference);
            $payout = PartnerPayout::query()->whereKey($payout->getKey())->lockForUpdate()->firstOrFail();
            if ($payout->status === PartnerPayoutStatus::Paid) {
                if (hash_equals((string) $payout->payment_reference, $reference)) {
                    return $payout;
                }
                throw ValidationException::withMessages(['payment_reference' => 'This payout is already paid with a different payment reference.']);
            }
            if ($payout->status !== PartnerPayoutStatus::Approved) {
                throw ValidationException::withMessages(['payout' => 'Only an approved payout can be marked paid.']);
            }
            // Current payouts are external/manual and have no provider identifier.
            // Until a provider-scoped payout schema exists, accepting the same
            // reference anywhere would create an unreconcilable double-payment risk.
            $usedElsewhere = PartnerPayout::query()->where('payment_reference', $reference)->whereKeyNot($payout->getKey())->lockForUpdate()->exists();
            if ($usedElsewhere) {
                throw ValidationException::withMessages(['payment_reference' => 'This payment reference is already recorded for another partner payout.']);
            }
            $entries = $this->lockEntries($payout);
            if ($entries->isEmpty() || $entries->contains(fn (CommissionEntry $entry) => $entry->status !== CommissionEntryStatus::Available)) {
                throw ValidationException::withMessages(['payout' => 'The payout entries are no longer eligible to mark paid.']);
            }
            $entries->each(fn (CommissionEntry $entry) => $entry->update(['status' => CommissionEntryStatus::Paid]));
            $payout->update(['status' => PartnerPayoutStatus::Paid, 'paid_by_user_id' => $admin->getKey(), 'paid_at' => now('UTC'), 'payment_reference' => $reference, 'note' => $note ?? $payout->note]);
            $this->audit->record('payout.paid', $admin, payout: $payout, metadata: ['reference' => $reference]);

            return $payout->refresh();
            }, 10);
        });
    }

    public function cancel(PartnerPayout $payout, User $admin, string $reason): PartnerPayout
    {
        $this->assertAdmin($admin);

        return DB::transaction(function () use ($payout, $admin, $reason): PartnerPayout {
            $payout = PartnerPayout::query()->whereKey($payout->getKey())->lockForUpdate()->firstOrFail();
            if (! in_array($payout->status, [PartnerPayoutStatus::Pending, PartnerPayoutStatus::Approved], true)) {
                throw ValidationException::withMessages(['payout' => 'A paid or cancelled payout cannot be cancelled.']);
            }
            $entries = $this->lockEntries($payout);
            if ($entries->contains(fn (CommissionEntry $entry) => $entry->status !== CommissionEntryStatus::Available)) {
                throw ValidationException::withMessages(['payout' => 'Only available reserved commissions can be released.']);
            }
            $entries->each(fn (CommissionEntry $entry) => $entry->update(['partner_payout_id' => null]));
            $payout->update(['status' => PartnerPayoutStatus::Cancelled, 'note' => $reason]);
            $this->audit->record('payout.cancelled', $admin, payout: $payout, metadata: ['reason' => $reason]);

            return $payout->refresh();
        }, 5);
    }

    /** @return \Illuminate\Database\Eloquent\Collection<int, CommissionEntry> */
    private function lockEntries(PartnerPayout $payout): \Illuminate\Database\Eloquent\Collection
    {
        return CommissionEntry::query()->where('partner_payout_id', $payout->getKey())->orderBy('id')->lockForUpdate()->get();
    }

    private function assertAdmin(User $user): void
    {
        if (! $user->is_platform_admin) {
            abort(403);
        }
    }

    /**
     * Lock a reference-specific row before checking or assigning it. MySQL
     * does not lock an absent row selected by a non-unique predicate, so this
     * makes two different payouts using the same new reference deterministic.
     */
    private function lockPaymentReference(string $reference): void
    {
        PartnerPayoutReferenceLock::query()->insertOrIgnore([
            'payment_reference' => $reference,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        PartnerPayoutReferenceLock::query()
            ->where('payment_reference', $reference)
            ->lockForUpdate()
            ->firstOrFail();
    }

    /** @template T @param \Closure():T $callback @return T */
    private function withPaymentReferenceLock(string $reference, \Closure $callback): mixed
    {
        // MySQL user-level lock names are limited to 64 characters.
        $name = 'fc:payout:'.substr(hash('sha256', $reference), 0, 48);
        $acquired = (int) (DB::selectOne('SELECT GET_LOCK(?, 15) AS acquired', [$name])->acquired ?? 0);
        if ($acquired !== 1) {
            throw ValidationException::withMessages(['payment_reference' => 'This payment reference is currently being recorded. Please try again.']);
        }

        try {
            return $callback();
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [$name]);
        }
    }
}
