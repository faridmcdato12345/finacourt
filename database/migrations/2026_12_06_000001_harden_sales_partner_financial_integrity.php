<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $duplicateReferences = DB::table('partner_payouts')
            ->select('payment_reference')
            ->whereNotNull('payment_reference')
            ->groupBy('payment_reference')
            ->havingRaw('COUNT(*) > 1')
            ->exists();

        if ($duplicateReferences) {
            throw new RuntimeException('Duplicate historical partner payout payment references exist. Reconcile them before applying Sales Partner P0 hardening.');
        }

        if (! Schema::hasTable('sales_partner_lead_claims')) {
            Schema::create('sales_partner_lead_claims', function (Blueprint $table) {
            $table->id();
            $table->char('dedupe_hash', 64)->unique();
            $table->foreignId('sales_lead_id')->nullable()->unique()->constrained()->restrictOnDelete();
            $table->foreignId('sales_partner_profile_id')->nullable()->constrained()->nullOnDelete();
            $table->timestamp('protection_expires_at')->nullable()->index();
            $table->timestamps();
            });
        }

        if (! Schema::hasTable('commission_rule_locks')) {
            Schema::create('commission_rule_locks', function (Blueprint $table) {
            $table->id();
            $table->string('trigger', 40);
            $table->char('currency', 3);
            $table->timestamps();
            $table->unique(['trigger', 'currency']);
            });
        }

        // Seed the currently supported commission scope. This lets activation
        // and rule changes lock an existing row instead of racing to create
        // the serialization row on the first live request.
        DB::table('commission_rule_locks')->insertOrIgnore([
            'trigger' => 'venue_activation',
            'currency' => 'PHP',
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);

        // A unique payout reference alone prevents double recording, but two
        // concurrent mark-paid requests can otherwise both observe it as free
        // and one will surface a raw SQL unique-key exception.  This small
        // lock table serializes that decision by the normalized reference.
        if (! Schema::hasTable('partner_payout_reference_locks')) {
            Schema::create('partner_payout_reference_locks', function (Blueprint $table) {
                $table->id();
                $table->string('payment_reference', 120)->unique();
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('sales_partner_activation_outcomes')) {
            Schema::create('sales_partner_activation_outcomes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('sales_lead_id');
            $table->unsignedBigInteger('sales_partner_attribution_id');
            $table->unsignedBigInteger('commission_entry_id')->nullable();
            $table->string('status', 32)->index();
            $table->json('details')->nullable();
            $table->timestamp('recorded_at');
            $table->timestamps();
            $table->unique('sales_lead_id', 'spao_lead_unique');
            $table->unique('sales_partner_attribution_id', 'spao_attribution_unique');
            $table->unique('commission_entry_id', 'spao_entry_unique');
            $table->foreign('sales_lead_id', 'spao_lead_fk')->references('id')->on('sales_leads')->restrictOnDelete();
            $table->foreign('sales_partner_attribution_id', 'spao_attribution_fk')->references('id')->on('sales_partner_attributions')->restrictOnDelete();
            $table->foreign('commission_entry_id', 'spao_entry_fk')->references('id')->on('commission_entries')->restrictOnDelete();
            });
        }

        if (! Schema::hasTable('sales_partner_lead_claim_conflicts')) {
            Schema::create('sales_partner_lead_claim_conflicts', function (Blueprint $table) {
                $table->id();
                $table->char('dedupe_hash', 64)->unique();
                $table->string('reason', 80);
                $table->json('sales_lead_ids');
                $table->timestamp('detected_at');
                $table->timestamps();
            });
        }

        if (! Schema::hasTable('sales_partner_activation_resolutions')) {
            Schema::create('sales_partner_activation_resolutions', function (Blueprint $table) {
                $table->id();
                $table->unsignedBigInteger('sales_partner_activation_outcome_id');
                $table->unsignedBigInteger('commission_entry_id')->nullable();
                $table->unsignedBigInteger('resolved_by_user_id');
                $table->string('resolution', 64);
                $table->decimal('resolved_amount', 12, 2)->nullable();
                $table->string('reason', 500);
                $table->timestamp('resolved_at');
                $table->timestamps();
                $table->unique('sales_partner_activation_outcome_id', 'spar_outcome_unique');
                $table->unique('commission_entry_id', 'spar_entry_unique');
                $table->foreign('sales_partner_activation_outcome_id', 'spar_outcome_fk')->references('id')->on('sales_partner_activation_outcomes')->restrictOnDelete();
                $table->foreign('commission_entry_id', 'spar_entry_fk')->references('id')->on('commission_entries')->restrictOnDelete();
                $table->foreign('resolved_by_user_id', 'spar_resolver_fk')->references('id')->on('users')->restrictOnDelete();
            });
        }

        if (! Schema::hasIndex('partner_payouts', 'partner_payout_payment_reference_unique')) {
            Schema::table('partner_payouts', function (Blueprint $table) {
                // Payouts are manually recorded today and have no provider discriminator.
                // A reference must therefore be globally unique until a provider-scoped
                // payout model is introduced deliberately.
                $table->unique('payment_reference', 'partner_payout_payment_reference_unique');
            });
        }

        $this->backfillLeadClaims();
        $this->backfillActivationOutcomes();
    }

    public function down(): void
    {
        if (Schema::hasIndex('partner_payouts', 'partner_payout_payment_reference_unique')) {
            Schema::table('partner_payouts', function (Blueprint $table) {
                $table->dropUnique('partner_payout_payment_reference_unique');
            });
        }

        Schema::dropIfExists('sales_partner_activation_resolutions');
        Schema::dropIfExists('sales_partner_lead_claim_conflicts');
        Schema::dropIfExists('sales_partner_activation_outcomes');
        Schema::dropIfExists('partner_payout_reference_locks');
        Schema::dropIfExists('commission_rule_locks');
        Schema::dropIfExists('sales_partner_lead_claims');
    }

    /** Safely preserves only unambiguous historical lead ownership. */
    private function backfillLeadClaims(): void
    {
        $now = now('UTC');
        $candidates = DB::table('sales_leads')
            ->whereNotNull('sales_partner_profile_id')
            ->where(function ($query) use ($now) {
                $query->whereNotNull('organization_id')
                    ->orWhereExists(function ($attributions) {
                        $attributions->selectRaw('1')
                            ->from('sales_partner_attributions')
                            ->whereColumn('sales_partner_attributions.sales_lead_id', 'sales_leads.id');
                    })
                    ->orWhere(function ($protected) use ($now) {
                        $protected->whereNotIn('status', ['lost', 'expired'])
                            ->where('conflict_status', '!=', 'disputed')
                            ->where('protection_expires_at', '>', $now);
                    });
            })
            ->orderBy('id')
            ->get(['id', 'dedupe_hash', 'sales_partner_profile_id', 'protection_expires_at']);

        foreach ($candidates->groupBy('dedupe_hash') as $dedupeHash => $leads) {
            if ($leads->count() !== 1) {
                DB::table('sales_partner_lead_claim_conflicts')->updateOrInsert(
                    ['dedupe_hash' => $dedupeHash],
                    [
                        'reason' => 'multiple_historical_ownership_candidates',
                        'sales_lead_ids' => json_encode($leads->pluck('id')->values()->all(), JSON_THROW_ON_ERROR),
                        'detected_at' => $now,
                        'updated_at' => $now,
                        'created_at' => $now,
                    ],
                );

                continue;
            }

            $lead = $leads->first();
            DB::table('sales_partner_lead_claims')->updateOrInsert(
                ['dedupe_hash' => $dedupeHash],
                [
                    'sales_lead_id' => $lead->id,
                    'sales_partner_profile_id' => $lead->sales_partner_profile_id,
                    'protection_expires_at' => $lead->protection_expires_at,
                    'updated_at' => $now,
                    'created_at' => $now,
                ],
            );
        }
    }

    /** Records historical decisions without changing a ledger amount or status. */
    private function backfillActivationOutcomes(): void
    {
        $now = now('UTC');
        $attributions = DB::table('sales_partner_attributions')
            ->whereNotNull('sales_lead_id')
            ->whereNotNull('activated_at')
            ->orderBy('id')
            ->get(['id', 'sales_lead_id']);

        foreach ($attributions as $attribution) {
            $entries = DB::table('commission_entries')
                ->where('sales_lead_id', $attribution->sales_lead_id)
                ->where('sales_partner_attribution_id', $attribution->id)
                ->where('source_type', 'venue_activation')
                ->orderBy('id')
                ->get(['id']);

            $status = $entries->count() === 1 ? 'issued' : 'requires_review';
            $details = match ($entries->count()) {
                0 => ['reason' => 'historical_activation_without_commission', 'historical_backfill' => true],
                1 => ['reason' => 'historical_activation_with_existing_commission', 'historical_backfill' => true],
                default => ['reason' => 'multiple_legacy_activation_commissions', 'historical_backfill' => true, 'commission_entry_ids' => $entries->pluck('id')->all()],
            };

            DB::table('sales_partner_activation_outcomes')->updateOrInsert(
                ['sales_lead_id' => $attribution->sales_lead_id],
                [
                    'sales_partner_attribution_id' => $attribution->id,
                    'commission_entry_id' => $entries->count() === 1 ? $entries->first()->id : null,
                    'status' => $status,
                    'details' => json_encode($details, JSON_THROW_ON_ERROR),
                    'recorded_at' => $now,
                    'updated_at' => $now,
                    'created_at' => $now,
                ],
            );
        }
    }
};
