<?php

namespace App\SalesPartners;

use App\Enums\CommissionCalculation;
use App\Enums\CommissionRuleTrigger;
use App\Models\CommissionRule;
use App\Models\CommissionRuleLock;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class CommissionRuleManager
{
    public function __construct(private readonly PartnerAudit $audit) {}

    /** @param array{name:string,trigger:string|CommissionRuleTrigger,fixed_amount:string|float,currency:string,is_active:bool,effective_from?:string|null,effective_until?:string|null} $data */
    public function create(array $data, User $admin): CommissionRule
    {
        $this->assertAdmin($admin);
        $this->assertAmount($data['fixed_amount']);

        $trigger = $data['trigger'] instanceof CommissionRuleTrigger ? $data['trigger'] : CommissionRuleTrigger::from($data['trigger']);

        return $this->withScopeLock($trigger, $data['currency'], function () use ($data, $admin, $trigger): CommissionRule {
            return DB::transaction(function () use ($data, $admin, $trigger): CommissionRule {
            $this->lockScope($trigger, $data['currency']);

            if ($data['is_active'] && $this->hasOverlap($trigger, $data['currency'], $data['effective_from'] ?? null, $data['effective_until'] ?? null)) {
                throw ValidationException::withMessages(['effective_from' => 'An active commission rule already overlaps this date window.']);
            }

            $rule = CommissionRule::query()->create([
                ...$data,
                'trigger' => $trigger,
                'calculation' => CommissionCalculation::Fixed,
                'created_by_user_id' => $admin->getKey(),
            ]);
            $this->audit->record('commission_rule.created', $admin, metadata: ['rule_id' => $rule->getKey(), 'trigger' => $trigger->value, 'amount' => $rule->fixed_amount, 'currency' => $rule->currency, 'is_active' => $rule->is_active]);

            return $rule;
            }, 10);
        });
    }

    public function setActive(CommissionRule $rule, bool $active, User $admin): CommissionRule
    {
        $this->assertAdmin($admin);

        return $this->withScopeLock($rule->trigger, $rule->currency, function () use ($rule, $active, $admin): CommissionRule {
            return DB::transaction(function () use ($rule, $active, $admin): CommissionRule {
            $rule = CommissionRule::query()->whereKey($rule->getKey())->lockForUpdate()->firstOrFail();
            $this->lockScope($rule->trigger, $rule->currency);

            if ($active && $this->hasOverlap($rule->trigger, $rule->currency, $rule->effective_from?->toDateString(), $rule->effective_until?->toDateString(), $rule)) {
                throw ValidationException::withMessages(['is_active' => 'Another active commission rule overlaps this rule.']);
            }

            $rule->update(['is_active' => $active]);
            $this->audit->record('commission_rule.status_changed', $admin, metadata: ['rule_id' => $rule->getKey(), 'is_active' => $active]);

            return $rule->refresh();
            }, 10);
        });
    }

    /** @return Collection<int, CommissionRule> */
    public function effectiveRulesAtLocked(CommissionRuleTrigger $trigger, string $currency, CarbonImmutable $at): Collection
    {
        $this->lockScope($trigger, $currency);
        $date = $at->setTimezone(config('sales_partners.timezone'))->toDateString();

        return CommissionRule::query()
            ->where('trigger', $trigger)
            ->where('calculation', CommissionCalculation::Fixed)
            ->where('currency', $currency)
            ->where('is_active', true)
            ->where(fn ($query) => $query->whereNull('effective_from')->orWhereDate('effective_from', '<=', $date))
            ->where(fn ($query) => $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $date))
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
    }

    public function lockScope(CommissionRuleTrigger $trigger, string $currency): void
    {
        CommissionRuleLock::query()->insertOrIgnore([
            'trigger' => $trigger->value,
            'currency' => $currency,
            'created_at' => now('UTC'),
            'updated_at' => now('UTC'),
        ]);
        CommissionRuleLock::query()->where('trigger', $trigger->value)->where('currency', $currency)->lockForUpdate()->firstOrFail();
    }

    /** @template T @param \Closure():T $callback @return T */
    private function withScopeLock(CommissionRuleTrigger $trigger, string $currency, \Closure $callback): mixed
    {
        $name = 'fc:commission-rule:'.$trigger->value.':'.$currency;
        $acquired = (int) (DB::selectOne('SELECT GET_LOCK(?, 15) AS acquired', [$name])->acquired ?? 0);
        if ($acquired !== 1) {
            throw ValidationException::withMessages(['commission_rule' => 'Another commission-rule update is being processed. Please try again.']);
        }

        try {
            return $callback();
        } finally {
            DB::selectOne('SELECT RELEASE_LOCK(?) AS released', [$name]);
        }
    }

    private function hasOverlap(CommissionRuleTrigger $trigger, string $currency, ?string $from, ?string $until, ?CommissionRule $except = null): bool
    {
        return CommissionRule::query()
            ->where('trigger', $trigger)
            ->where('currency', $currency)
            ->where('calculation', CommissionCalculation::Fixed)
            ->where('is_active', true)
            ->when($except, fn ($query) => $query->whereKeyNot($except->getKey()))
            ->where(fn ($query) => $until === null ? $query : $query->whereNull('effective_from')->orWhereDate('effective_from', '<=', $until))
            ->where(fn ($query) => $from === null ? $query : $query->whereNull('effective_until')->orWhereDate('effective_until', '>=', $from))
            ->exists();
    }

    private function assertAmount(string|float $amount): void
    {
        if ((float) $amount <= 0) {
            throw ValidationException::withMessages(['fixed_amount' => 'A fixed commission amount must be greater than zero.']);
        }
    }

    private function assertAdmin(User $user): void
    {
        if (! $user->is_platform_admin) {
            abort(403);
        }
    }
}
