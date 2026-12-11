<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ReportSalesPartnerActivationReconciliation extends Command
{
    protected $signature = 'sales-partners:activation-reconciliation-report
                            {--exit-zero : Always return success, even when review items exist}';

    protected $description = 'Read-only report of historical activated partner attributions needing activation-outcome reconciliation.';

    public function handle(): int
    {
        if (! Schema::hasTable('sales_partner_activation_outcomes')) {
            $this->error('Sales Partner P0 tables are not installed. Run the P0 migration first.');

            return self::FAILURE;
        }

        $rows = DB::table('sales_partner_attributions as attribution')
            ->leftJoin('sales_partner_activation_outcomes as outcome', 'outcome.sales_partner_attribution_id', '=', 'attribution.id')
            ->leftJoin('commission_entries as entry', function ($join) {
                $join->on('entry.sales_partner_attribution_id', '=', 'attribution.id')
                    ->where('entry.source_type', '=', 'venue_activation');
            })
            ->whereNotNull('attribution.activated_at')
            ->groupBy('attribution.id', 'attribution.sales_lead_id', 'outcome.id')
            ->havingRaw('outcome.id IS NULL OR COUNT(entry.id) > 1')
            ->orderBy('attribution.id')
            ->get([
                'attribution.id as attribution_id',
                'attribution.sales_lead_id as lead_id',
                'outcome.id as outcome_id',
                DB::raw('COUNT(entry.id) as legacy_activation_entries'),
            ]);

        if ($rows->isEmpty()) {
            $this->info('No activation-outcome reconciliation items found.');

            return self::SUCCESS;
        }

        $this->table(['Attribution', 'Lead', 'Outcome', 'Legacy activation entries'], $rows->map(fn ($row) => [
            $row->attribution_id,
            $row->lead_id,
            $row->outcome_id ?? 'missing',
            $row->legacy_activation_entries,
        ])->all());
        $this->warn('Read-only report: no commissions, outcomes, or attributions were changed.');

        return $this->option('exit-zero') ? self::SUCCESS : self::FAILURE;
    }
}
