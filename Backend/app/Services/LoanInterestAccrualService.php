<?php

namespace App\Services;

use App\Models\Commitment;
use App\Models\Debt;
use App\Models\DebtBalanceMovement;
use App\Models\LoanInterestAccrual;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class LoanInterestAccrualService
{
    public function __construct(private readonly FinancialProductEngine $products) {}

    public function accrueThrough(?Carbon $through = null): array
    {
        $explicitThrough = $through !== null;
        $through = ($through ?? now()->copy()->subDay())->startOfDay();
        $debtDays = 0;
        $commitmentDays = 0;

        Debt::query()->where('kind', 'loan')->whereNull('commitment_id')->chunkById(100, function ($debts) use ($through, &$debtDays) {
            foreach ($debts as $debt) {
                $debtDays += $this->accrueDebtThrough((int) $debt->id, $through);
            }
        });

        Commitment::query()->where('type', 'loan')
            ->where(fn ($query) => $query->where('current_balance', '>', 0)->orWhere('opening_balance', '>', 0))
            ->chunkById(100, function ($commitments) use ($through, $explicitThrough, &$commitmentDays) {
                foreach ($commitments as $commitment) {
                    $commitmentThrough = !$explicitThrough && $commitment->interest_accrue_through_today
                        ? now()->startOfDay()
                        : $through;
                    $commitmentDays += $this->accrueCommitmentThrough((int) $commitment->id, $commitmentThrough);
                }
            });

        return ['debt_days' => $debtDays, 'commitment_days' => $commitmentDays];
    }

    public function accrueDebtThrough(int $debtId, Carbon $through): int
    {
        return DB::transaction(function () use ($debtId, $through) {
            $debt = Debt::query()->whereKey($debtId)->lockForUpdate()->first();
            if (!$debt || $debt->kind !== 'loan' || $debt->commitment_id !== null) return 0;

            return $this->accrueLoanDays($debt, $through);
        }, 3);
    }

    public function accrueCommitmentThrough(int $commitmentId, Carbon $through): int
    {
        return DB::transaction(function () use ($commitmentId, $through) {
            $commitment = Commitment::query()->whereKey($commitmentId)->lockForUpdate()->first();
            if (!$commitment || $commitment->type !== 'loan') return 0;

            $debt = Debt::query()
                ->where('user_id', $commitment->user_id)
                ->where('kind', 'loan')
                ->where(fn ($query) => $query->where('commitment_id', $commitment->id)->orWhere('id', $commitment->debt_id ?? 0))
                ->lockForUpdate()
                ->first();

            return $this->accrueLoanDays($commitment, $through, $debt);
        }, 3);
    }

    private function accrueLoanDays(Commitment|Debt $loan, Carbon $through, ?Debt $linkedDebt = null): int
    {
        $through = $through->copy()->startOfDay();
        $loanableType = $loan::class;
        $createdDate = Carbon::parse($loan->created_at)->startOfDay();
        $baselineDate = $loan->loan_baseline_on
            ? Carbon::parse($loan->loan_baseline_on)->startOfDay()
            : $createdDate;
        $principal = (string) ($loan->opening_balance ?? ($loan instanceof Commitment
            ? ($loan->current_balance ?? '0.00')
            : $loan->outstanding_amount));
        if ($loan->opening_balance === null) {
            $loan->opening_balance = $principal;
            $loan->loan_baseline_on = $baselineDate->toDateString();
            $loan->save();
        }
        $totals = LoanInterestAccrual::query()
            ->where('loanable_type', $loanableType)
            ->where('loanable_id', $loan->id)
            ->whereDate('accrued_on', '>=', $baselineDate->toDateString())
            ->get(['interest_amount', 'capitalized_amount']);
        $balance = (string) ($loan instanceof Commitment
            ? ($loan->current_balance ?? $loan->opening_balance ?? '0.00')
            : $loan->outstanding_amount);
        if ($totals->isEmpty()
            && $baselineDate->gt($createdDate)
            && bccomp($balance, $principal, 2) === 0) {
            $baselineDate = $createdDate;
            $loan->loan_baseline_on = $baselineDate->toDateString();
            $loan->last_interest_accrued_on = $baselineDate->toDateString();
            $loan->save();
            if ($linkedDebt) {
                $linkedDebt->update([
                    'opening_balance' => $linkedDebt->opening_balance ?? $principal,
                    'loan_baseline_on' => $baselineDate->toDateString(),
                    'last_interest_accrued_on' => $baselineDate->toDateString(),
                ]);
            }
        }
        $rawAccrued = '0.000000000000';
        $capitalized = '0.00';
        foreach ($totals as $accrual) {
            $rawAccrued = bcadd($rawAccrued, (string) $accrual->interest_amount, 12);
            $capitalized = bcadd($capitalized, (string) $accrual->capitalized_amount, 2);
        }

        $lastAccrued = $loan->last_interest_accrued_on
            ? Carbon::parse($loan->last_interest_accrued_on)->startOfDay()
            : $baselineDate;
        if ($lastAccrued->gte($through)) return 0;

        $days = 0;

        while ($lastAccrued->lt($through)) {
            $day = $lastAccrued->copy()->addDay();
            if (bccomp($balance, '0.00', 2) <= 0) {
                $this->setLastAccruedDate($loan, $linkedDebt, $day);
                $lastAccrued = $day;
                continue;
            }

            $conditions = $this->products->resolveApplicableConditions($loan, $day->toDateString());
            $annualRate = (string) ($conditions['annual_interest_rate'] ?? '0.000');
            $dayBasis = (int) ($conditions['day_count_basis'] ?? 365);
            $dailyRate = bcdiv($annualRate, (string) ($dayBasis * 100), 12);
            $dailyInterest = bcmul($balance, $dailyRate, 12);
            $rawAccrued = bcadd($rawAccrued, $dailyInterest, 12);
            $targetCapitalized = $this->roundMoney($rawAccrued);
            $capitalizedToday = bccomp($targetCapitalized, $capitalized, 2) > 0
                ? bcsub($targetCapitalized, $capitalized, 2)
                : '0.00';

            LoanInterestAccrual::query()->create([
                'user_id' => $loan->user_id,
                'loanable_type' => $loanableType,
                'loanable_id' => $loan->id,
                'accrued_on' => $day->toDateString(),
                'principal_base' => $balance,
                'annual_rate' => $annualRate,
                'interest_amount' => $dailyInterest,
                'capitalized_amount' => $capitalizedToday,
            ]);

            if (bccomp($capitalizedToday, '0.00', 2) > 0) {
                $balance = bcadd($balance, $capitalizedToday, 2);
                $loan->forceFill([
                    $loan instanceof Commitment ? 'current_balance' : 'outstanding_amount' => $balance,
                ]);
                $loan->last_interest_accrued_on = $day->toDateString();
                $loan->save();

                if ($linkedDebt) {
                    $linkedDebt->update([
                        'outstanding_amount' => $balance,
                        'opening_balance' => $linkedDebt->opening_balance ?? $principal,
                        'loan_baseline_on' => $linkedDebt->loan_baseline_on ?? $baselineDate->toDateString(),
                        'last_interest_accrued_on' => $day->toDateString(),
                    ]);
                }
                $movementDebt = $loan instanceof Debt ? $loan : $linkedDebt;
                if ($movementDebt) {
                    DebtBalanceMovement::query()->create([
                        'user_id' => $loan->user_id,
                        'debt_id' => $movementDebt->id,
                        'account_id' => $movementDebt->account_id,
                        'kind' => 'increase',
                        'charge_type' => 'loan_interest',
                        'delta' => $capitalizedToday,
                        'description' => sprintf('Interés diario de préstamo (%s%% anual)', $annualRate),
                        'occurred_at' => $day->copy()->endOfDay(),
                        'idempotency_key' => Str::uuid()->toString(),
                    ]);
                }
            } else {
                $loan->last_interest_accrued_on = $day->toDateString();
                $loan->save();
                if ($linkedDebt) {
                    $linkedDebt->update([
                        'opening_balance' => $linkedDebt->opening_balance ?? $principal,
                        'loan_baseline_on' => $linkedDebt->loan_baseline_on ?? $baselineDate->toDateString(),
                        'last_interest_accrued_on' => $day->toDateString(),
                    ]);
                }
            }

            $capitalized = bcadd($capitalized, $capitalizedToday, 2);
            $lastAccrued = $day;
            $days++;
        }

        return $days;
    }

    private function setLastAccruedDate(Commitment|Debt $loan, ?Debt $linkedDebt, Carbon $day): void
    {
        $loan->last_interest_accrued_on = $day->toDateString();
        $loan->save();
        if ($linkedDebt) $linkedDebt->update(['last_interest_accrued_on' => $day->toDateString()]);
    }

    private function roundMoney(string $amount): string
    {
        [$whole, $fraction] = array_pad(explode('.', $amount, 2), 2, '');
        $fraction = str_pad($fraction, 3, '0');
        $cents = (int) substr($fraction, 0, 2);
        if ((int) substr($fraction, 2, 1) >= 5) $cents++;
        if ($cents >= 100) {
            $whole = bcadd($whole ?: '0', '1', 0);
            $cents = 0;
        }

        return ($whole ?: '0') . '.' . str_pad((string) $cents, 2, '0', STR_PAD_LEFT);
    }
}