<?php

namespace App\Console\Commands;

use App\Enums\CommissionCalculation;
use App\Models\CommissionRule;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;

class ReportSalesPartnerCommissionRuleConflicts extends Command
{
    protected $signature = 'sales-partners:commission-rule-conflicts
        {--exit-zero : Report conflicts without returning a failure status}';

    protected $description = 'Report active fixed-commission rules whose effective date windows overlap';

    public function handle(): int
    {
        $rules = CommissionRule::query()
            ->where('calculation', CommissionCalculation::Fixed)
            ->where('is_active', true)
            ->orderBy('trigger')->orderBy('currency')->orderBy('effective_from')->orderBy('id')
            ->get();

        $conflicts = collect();
        $rules->groupBy(fn (CommissionRule $rule) => $rule->trigger->value.'|'.$rule->currency)
            ->each(function (Collection $scope) use ($conflicts): void {
                foreach ($scope->values() as $index => $left) {
                    foreach ($scope->slice($index + 1) as $right) {
                        if ($this->overlaps($left, $right)) {
                            $conflicts->push([
                                $left->trigger->value.' / '.$left->currency,
                                '#'.$left->getKey().' '.$left->name,
                                $this->window($left),
                                '#'.$right->getKey().' '.$right->name,
                                $this->window($right),
                            ]);
                        }
                    }
                }
            });

        if ($conflicts->isEmpty()) {
            $this->info('No active fixed-commission rule conflicts found.');

            return self::SUCCESS;
        }

        $this->error("{$conflicts->count()} conflicting active commission-rule pair(s) found.");
        $this->table(['Scope', 'Rule A', 'Effective window A', 'Rule B', 'Effective window B'], $conflicts->all());
        $this->line('Remediation: pause one conflicting rule in Platform → Sales, or correct its effective date window. Existing activation outcomes remain immutable.');

        return $this->option('exit-zero') ? self::SUCCESS : self::FAILURE;
    }

    private function overlaps(CommissionRule $left, CommissionRule $right): bool
    {
        $leftStartsBeforeRightEnds = $right->effective_until === null
            || $left->effective_from === null
            || $left->effective_from->lte($right->effective_until);
        $rightStartsBeforeLeftEnds = $left->effective_until === null
            || $right->effective_from === null
            || $right->effective_from->lte($left->effective_until);

        return $leftStartsBeforeRightEnds && $rightStartsBeforeLeftEnds;
    }

    private function window(CommissionRule $rule): string
    {
        return ($rule->effective_from?->toDateString() ?? 'open')
            .' to '.($rule->effective_until?->toDateString() ?? 'open');
    }
}
