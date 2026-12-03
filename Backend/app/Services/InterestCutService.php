<?php

namespace App\Services;

use App\Models\Debt;
use App\Models\DebtBalanceMovement;
use App\Models\Commitment;
use App\Models\Expense;
use App\Models\LoanInterestAccrual;
use App\Models\Payment;
use App\Models\UserPreference;
use App\Support\CreditCardChargeTypes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;

class InterestCutService
{
    public function __construct(private readonly FinancialProductEngine $products) {}

    public function calculate(int $userId, ?string $asOfDate = null): array
    {
        $now = now();
        $reference = $asOfDate ? Carbon::parse($asOfDate)->endOfDay() : $now->copy();
        $historical = $reference->lt($now);
        $today = $reference->copy()->startOfDay();
        $preference = UserPreference::query()->where('user_id', $userId)->first();
        $frequency = $preference?->pay_frequency ?? 'monthly';
        [$start, $end, $periodLabel] = $this->period($today, $frequency, $preference?->week_starts ?? 'Monday');
        $through = $reference->copy()->min($end->copy()->endOfDay());
        $daysElapsed = $start->diffInDays($through->copy()->startOfDay()) + 1;

        $debtsQuery = Debt::query()
            ->where('user_id', $userId)
            ->whereIn('kind', ['credit_card', 'loan'])
            ->with('commitment')
            ->orderBy('kind')
            ->orderBy('name');
        if ($historical) {
            $debtsQuery->where('created_at', '<=', $through);
        } else {
            $debtsQuery->where('outstanding_amount', '>', 0);
        }
        $debts = $debtsQuery->get();
        $representedCommitments = $debts->pluck('commitment_id')->filter()->map(fn ($id) => (int) $id)->all();
        $representedNames = $debts->map(fn (Debt $debt) => $debt->kind . ':' . mb_strtolower($debt->name))->all();
        $loanCommitmentsQuery = Commitment::query()
            ->where('user_id', $userId)
            ->whereIn('type', ['credit_card', 'loan'])
            ->whereNotIn('id', $representedCommitments ?: [0])
            ->orderBy('type')
            ->orderBy('name');
        if ($historical) {
            $loanCommitmentsQuery
                ->where('created_at', '<=', $through)
                ->where(fn ($query) => $query->where('current_balance', '>', 0)->orWhere('opening_balance', '>', 0));
        } else {
            $loanCommitmentsQuery->where('current_balance', '>', 0);
        }
        $loanCommitments = $loanCommitmentsQuery->get();

        $movementsByDebt = DebtBalanceMovement::query()
            ->where('user_id', $userId)
            ->whereIn('debt_id', $debts->pluck('id'))
            ->where('occurred_at', '<=', $now)
            ->orderBy('occurred_at')
            ->orderBy('id')
            ->get()
            ->groupBy('debt_id');

        $entries = $debts->map(function (Debt $debt) use ($movementsByDebt, $historical, $through) {
            $balance = (string) $debt->outstanding_amount;
            if ($historical) {
                $futureDelta = '0.00';
                foreach ($movementsByDebt->get($debt->id, collect()) as $movement) {
                    if ($movement->occurred_at->gt($through)) {
                        $futureDelta = bcadd($futureDelta, (string) $movement->delta, 2);
                    }
                }
                $balance = bcsub($balance, $futureDelta, 2);
            }
            if (bccomp($balance, '0.00', 2) <= 0) return null;

            return [
                'id' => 'debt-' . $debt->id,
                'debt' => $debt,
                'commitment' => $debt->commitment,
                'kind' => $debt->kind,
                'name' => $debt->name,
                'balance' => $balance,
            ];
        })->filter()->values();
        foreach ($loanCommitments as $commitment) {
            if (in_array($commitment->type . ':' . mb_strtolower($commitment->name), $representedNames, true)) {
                continue;
            }
            $balance = (string) ($commitment->current_balance ?? $commitment->opening_balance ?? '0.00');
            if ($historical && $commitment->type === 'loan') {
                $balance = $this->loanCommitmentBalanceAt($userId, $commitment, $through, $now);
            }
            if (bccomp($balance, '0.00', 2) <= 0) continue;
            $entries->push([
                'id' => 'commitment-' . $commitment->id,
                'debt' => null,
                'commitment' => $commitment,
                'kind' => $commitment->type,
                'name' => $commitment->name,
                'balance' => $balance,
            ]);
        }

        $interestExpenses = Expense::query()
            ->where('user_id', $userId)
            ->where('category', 'Intereses')
            ->whereBetween('occurred_at', [$start, $through]);
        $cardInterestExpenses = (string) (clone $interestExpenses)
            ->whereHas('account', fn ($query) => $query->where('user_id', $userId)->where('type', 'credit_card'))
            ->sum('amount');
        $accountInterestExpenses = (string) (clone $interestExpenses)
            ->whereHas('account', fn ($query) => $query->where('user_id', $userId)->whereIn('type', ['checking', 'savings']))
            ->sum('amount');

        $items = [];
        $cardFinancingInterest = '0.00';
        $cardOtherCharges = '0.00';
        $loanInterest = '0.00';
        $overdraftCharge = '0.00';

        foreach ($entries as $entry) {
            $debt = $entry['debt'];
            $commitment = $entry['commitment'];
            $kind = $entry['kind'];
            $balance = $entry['balance'];
            $movements = $debt ? $movementsByDebt->get($debt->id, collect()) : collect();
            $balanceEvents = $movements;
            $loanAccruals = collect();
            if ($kind === 'loan') {
                $loanableType = $debt && $debt->commitment_id === null ? Debt::class : Commitment::class;
                $loanableId = $loanableType === Debt::class
                    ? $debt?->id
                    : ($commitment?->id ?? $debt?->commitment_id);
                $loanAccruals = LoanInterestAccrual::query()
                    ->where('user_id', $userId)
                    ->where('loanable_type', $loanableType)
                    ->where('loanable_id', $loanableId)
                    ->whereBetween('accrued_on', [$start->toDateString(), $through->toDateString()])
                    ->orderBy('accrued_on')
                    ->get();
                if ($commitment) {
                    foreach ($loanAccruals as $accrual) {
                        if (bccomp((string) $accrual->capitalized_amount, '0.00', 2) <= 0) continue;
                        $balanceEvents->push((object) [
                            'occurred_at' => $accrual->accrued_on->copy()->endOfDay(),
                            'delta' => (string) $accrual->capitalized_amount,
                        ]);
                    }
                }
            }
            if ($commitment && $kind === 'loan') {
                $payments = Payment::query()
                    ->where('user_id', $userId)
                    ->whereNull('reversed_at')
                    ->where('paid_at', '<=', $now)
                    ->whereHas('occurrence', fn ($query) => $query->where('commitment_id', $commitment->id))
                    ->with('occurrence')
                    ->get();
                foreach ($payments as $payment) {
                    if ($payment->paid_at->gt($through)) continue;
                    $balanceEvents->push((object) [
                        'occurred_at' => $payment->paid_at,
                        'delta' => bcsub('0.00', (string) $payment->amount, 2),
                    ]);
                }
            }
            $balanceEvents = $balanceEvents->sortBy(fn ($movement) => $movement->occurred_at->getTimestamp())->values();
            $balances = $this->dailyBalances($balance, $balanceEvents, $start, $through);
            $product = $commitment ?? $debt;
            $dayBasis = 365;
            if ($kind === 'credit_card') {
                $manualCharges = $movements->filter(fn (DebtBalanceMovement $movement) =>
                    $movement->charge_type !== null
                    && $movement->occurred_at->gte($start)
                    && $movement->occurred_at->lte($through)
                );
                $manualInterest = $manualCharges
                    ->filter(fn (DebtBalanceMovement $movement) => in_array($movement->charge_type, CreditCardChargeTypes::INTEREST_TYPES, true))
                    ->sum('delta');
                $manualOverdraft = $manualCharges
                    ->filter(fn (DebtBalanceMovement $movement) => $movement->charge_type === 'overdraft_fee')
                    ->sum('delta');
                $manualOther = $manualCharges
                    ->reject(fn (DebtBalanceMovement $movement) =>
                        in_array($movement->charge_type, CreditCardChargeTypes::INTEREST_TYPES, true)
                        || $movement->charge_type === 'overdraft_fee'
                    )
                    ->sum('delta');
                $annualRate = '0.000';
                $dailyRate = '0.000000000000';
                $rateMissing = true;
                $accruedInterest = bcadd((string) $manualInterest, '0.00', 2);
                $cardOtherForItem = bcadd((string) $manualOther, '0.00', 2);
                $dailyInterestIfUnpaid = '0.00';
                $financingBalances = [
                    'balance' => '0.00',
                    'projected_balance' => '0.00',
                    'source' => 'manual_card_charges',
                    'status' => 'manual_only',
                    'statement_balance' => null,
                    'financing_starts_on' => null,
                    'detail' => 'No se estiman intereses de tarjeta; solo se muestran importes ingresados manualmente.',
                ];
                $fee = [
                    'amount' => bcadd((string) $manualOverdraft, '0.00', 2),
                    'status' => bccomp((string) $manualOverdraft, '0.00', 2) > 0 ? 'manual_recorded' : 'no_manual_charge',
                    'detail' => bccomp((string) $manualOverdraft, '0.00', 2) > 0
                        ? 'Cargo por sobregiro ingresado manualmente desde el estado de cuenta.'
                        : 'No se estima el cargo por sobregiro; se registra manualmente cuando el banco lo informa.',
                ];
                $rateSource = 'Registro manual';
                $interestLabel = 'Intereses informados manualmente';
            } else {
                $conditions = $this->products->resolveApplicableConditions($product, $through->toDateString());
                $annualRate = (string) ($conditions['annual_interest_rate'] ?? '0.000');
                $dayBasis = (int) ($conditions['day_count_basis'] ?? 365);
                $rateMissing = $product->interest_rate === null && !($conditions['is_promotional'] ?? false);
                $dailyRate = bcdiv(bcdiv($annualRate, '100', 12), (string) $dayBasis, 12);
                $financingBalances = [
                    'daily' => $balances['daily'],
                    'balance' => $balances['balance'],
                    'projected_balance' => $balances['balance'],
                    'source' => $balances['source'],
                    'status' => 'accruing',
                    'statement_balance' => null,
                    'financing_starts_on' => null,
                    'detail' => sprintf('Saldo pendiente × tasa anual de %s%% ÷ %d durante los días del corte.', $annualRate, $dayBasis),
                ];
                $accruedInterestRaw = '0.000000000000';
                foreach ($financingBalances['daily'] as $dayBalance) {
                    if (bccomp($dayBalance['balance'], '0.00', 2) > 0) {
                        $accruedInterestRaw = bcadd(
                            $accruedInterestRaw,
                            bcmul($dayBalance['balance'], $dailyRate, 12),
                            12,
                        );
                    }
                }
                $accrualsByDay = $loanAccruals->groupBy(fn (LoanInterestAccrual $accrual) => $accrual->accrued_on->toDateString());
                $accruedInterestRaw = '0.000000000000';
                $interestStartsOn = Carbon::parse($product->loan_baseline_on ?? $product->created_at)
                    ->startOfDay()
                    ->addDay()
                    ->toDateString();
                foreach ($financingBalances['daily'] as $dayBalance) {
                    if ($dayBalance['date'] < $interestStartsOn) continue;
                    $actualAccruals = $accrualsByDay->get($dayBalance['date'], collect());
                    if ($actualAccruals->isNotEmpty()) {
                        foreach ($actualAccruals as $actualAccrual) {
                            $accruedInterestRaw = bcadd($accruedInterestRaw, (string) $actualAccrual->interest_amount, 12);
                        }
                    } elseif (bccomp($dayBalance['balance'], '0.00', 2) > 0) {
                        $accruedInterestRaw = bcadd(
                            $accruedInterestRaw,
                            bcmul($dayBalance['balance'], $dailyRate, 12),
                            12,
                        );
                    }
                }
                $accruedInterest = $this->roundMoney($accruedInterestRaw);
                $dailyInterestIfUnpaid = $this->roundMoney(
                    bcmul($financingBalances['projected_balance'], $dailyRate, 12),
                );
                $fee = ['amount' => '0.00', 'status' => 'not_applicable', 'detail' => 'No aplica a préstamos.'];
                $rateSource = $rateMissing ? 'Tasa no registrada' : ($conditions['explanation']['rate_source'] ?? 'Contrato individual');
                $interestLabel = 'Interés de préstamo';
                $cardOtherForItem = '0.00';
            }
            $total = bcadd(bcadd($accruedInterest, $cardOtherForItem, 2), $fee['amount'], 2);

            $items[] = [
                'id' => $entry['id'],
                'debt_id' => $debt?->id,
                'name' => $entry['name'],
                'kind' => $kind,
                'kind_label' => $kind === 'credit_card' ? 'Tarjeta de crédito' : 'Préstamo',
                'balance' => $balance,
                'balance_source' => $kind === 'credit_card' ? 'manual_card_charges' : $balances['source'],
                'statement_balance' => $financingBalances['statement_balance'],
                'financed_balance' => $financingBalances['balance'],
                'projected_financed_balance' => $financingBalances['projected_balance'],
                'daily_interest_if_unpaid' => $dailyInterestIfUnpaid,
                'financing_starts_on' => $financingBalances['financing_starts_on'],
                'financing_status' => $financingBalances['status'],
                'annual_rate' => $annualRate,
                'day_count_basis' => $kind === 'loan' ? $dayBasis : null,
                'rate_source' => $rateSource,
                'daily_interest_rate' => bcmul($dailyRate, '100', 8),
                'financing_interest' => $accruedInterest,
                'financing_interest_label' => $interestLabel,
                'financing_interest_detail' => $financingBalances['detail'],
                'card_other_charges' => $cardOtherForItem,
                'overdraft_cut_charge' => $fee['amount'],
                'overdraft_charge_status' => $fee['status'],
                'overdraft_charge_detail' => $fee['detail'],
                'total' => $total,
                'rate_missing' => $rateMissing,
            ];

            if ($kind === 'credit_card') {
                $cardFinancingInterest = bcadd($cardFinancingInterest, $accruedInterest, 2);
                $cardOtherCharges = bcadd($cardOtherCharges, $cardOtherForItem, 2);
            } else {
                $loanInterest = bcadd($loanInterest, $accruedInterest, 2);
            }
            $overdraftCharge = bcadd($overdraftCharge, $fee['amount'], 2);
        }

        $cardFinancingInterest = bcadd($cardFinancingInterest, $cardInterestExpenses, 2);

        return [
            'period' => [
                'pay_frequency' => $frequency,
                'label' => $periodLabel,
                'starts_on' => $start->toDateString(),
                'ends_on' => $end->toDateString(),
                'calculated_through' => $through->toDateString(),
                'days_elapsed' => $daysElapsed,
            ],
            'summary' => [
                'card_financing_interest' => $cardFinancingInterest,
                'account_interest' => $accountInterestExpenses,
                'card_other_charges' => $cardOtherCharges,
                'loan_interest' => $loanInterest,
                'financing_interest' => bcadd($cardFinancingInterest, $loanInterest, 2),
                'overdraft_cut_charge' => $overdraftCharge,
                'total' => bcadd(bcadd(bcadd($cardFinancingInterest, $cardOtherCharges, 2), $loanInterest, 2), $overdraftCharge, 2),
            ],
            'items' => $items,
        ];
    }

    public function history(int $userId, int $cutCount = 8): array
    {
        $current = $this->calculate($userId);
        $cuts = [$this->historyCut($current, true)];
        $previousCutEnd = Carbon::parse($current['period']['starts_on'])->subDay();

        for ($index = 1; $index < max(1, $cutCount); $index++) {
            $report = $this->calculate($userId, $previousCutEnd->toDateString());
            $cuts[] = $this->historyCut($report, false);
            $previousCutEnd = Carbon::parse($report['period']['starts_on'])->subDay();
        }

        return [
            'pay_frequency' => $current['period']['pay_frequency'],
            'frequency_label' => $current['period']['label'],
            'cuts' => $cuts,
        ];
    }

    private function historyCut(array $report, bool $current): array
    {
        $cardInterest = $report['summary']['card_financing_interest'];
        $cardCharges = $report['summary']['card_other_charges'];
        $loanInterest = $report['summary']['loan_interest'];
        $accountInterest = $report['summary']['account_interest'];

        return [
            'id' => $report['period']['starts_on'],
            'label' => $current
                ? 'Actual · '.$report['period']['calculated_through']
                : $report['period']['starts_on'].' – '.$report['period']['ends_on'],
            'starts_on' => $report['period']['starts_on'],
            'ends_on' => $report['period']['ends_on'],
            'calculated_through' => $report['period']['calculated_through'],
            'card_interest' => $cardInterest,
            'card_charges' => $cardCharges,
            'account_interest' => $accountInterest,
            'loan_interest' => $loanInterest,
            'total_interest' => bcadd(bcadd($cardInterest, $accountInterest, 2), $loanInterest, 2),
        ];
    }

    private function loanCommitmentBalanceAt(int $userId, Commitment $commitment, Carbon $through, Carbon $now): string
    {
        $balance = (string) ($commitment->current_balance ?? $commitment->opening_balance ?? '0.00');
        $payments = Payment::query()
            ->where('user_id', $userId)
            ->whereNull('reversed_at')
            ->where('paid_at', '>', $through)
            ->where('paid_at', '<=', $now)
            ->whereHas('occurrence', fn ($query) => $query->where('commitment_id', $commitment->id))
            ->with('occurrence')
            ->get();

        $futureDelta = '0.00';
        $futureAccruals = LoanInterestAccrual::query()
            ->where('user_id', $userId)
            ->where('loanable_type', Commitment::class)
            ->where('loanable_id', $commitment->id)
            ->whereDate('accrued_on', '>', $through->toDateString())
            ->whereDate('accrued_on', '<=', $now->toDateString())
            ->get(['capitalized_amount']);
        foreach ($futureAccruals as $accrual) {
            $futureDelta = bcadd($futureDelta, (string) $accrual->capitalized_amount, 2);
        }
        $countedInterestOccurrences = [];
        foreach ($payments as $payment) {
            $occurrence = $payment->occurrence;
            if ($occurrence?->interest_accrued !== null && !in_array($occurrence->id, $countedInterestOccurrences, true)) {
                $futureDelta = bcadd($futureDelta, (string) $occurrence->interest_accrued, 2);
                $countedInterestOccurrences[] = $occurrence->id;
            }
            $futureDelta = bcsub($futureDelta, (string) $payment->amount, 2);
        }

        return bcsub($balance, $futureDelta, 2);
    }

    private function period(Carbon $today, string $frequency, string $weekStarts): array
    {
        $start = $today->copy();
        $end = $today->copy();

        if ($frequency === 'weekly') {
            $weekStart = $weekStarts === 'Sunday' ? Carbon::SUNDAY : Carbon::MONDAY;
            $start->startOfWeek($weekStart);
            $end = $start->copy()->addDays(6);
            $label = 'Semanal';
        } elseif ($frequency === 'biweekly') {
            if ($today->day <= 15) {
                $start->startOfMonth();
                $end->day(15);
                $label = 'Quincenal · 1–15';
            } else {
                $start->startOfMonth()->day(16);
                $end->endOfMonth();
                $label = 'Quincenal · 16–fin de mes';
            }
        } else {
            $start->startOfMonth();
            $end->endOfMonth();
            $label = 'Mensual';
        }

        return [$start->startOfDay(), $end->startOfDay(), $label];
    }

    private function dailyBalances(string $currentBalance, Collection $movements, Carbon $start, Carbon $through): array
    {
        $throughDate = $through->toDateString();
        $periodMovements = $movements->filter(fn ($movement) =>
            $movement->occurred_at->toDateString() >= $start->toDateString()
            && $movement->occurred_at->toDateString() <= $throughDate
        )->values();

        if ($periodMovements->isEmpty()) {
            $balance = $currentBalance;
            $daily = [];
            for ($day = $start->copy(); $day->lte($through); $day->addDay()) {
                $daily[] = ['date' => $day->toDateString(), 'balance' => $balance];
            }
            return ['daily' => $daily, 'balance' => $balance, 'source' => 'current_balance'];
        }

        $periodDelta = '0.00';
        foreach ($periodMovements as $movement) {
            $periodDelta = bcadd($periodDelta, (string) $movement->delta, 2);
        }
        $balance = bcsub($currentBalance, $periodDelta, 2);
        $index = 0;
        $daily = [];
        for ($day = $start->copy(); $day->lte($through); $day->addDay()) {
            $endOfDay = $day->copy()->endOfDay();
            while ($index < $periodMovements->count() && $periodMovements[$index]->occurred_at->lte($endOfDay)) {
                $balance = bcadd($balance, (string) $periodMovements[$index]->delta, 2);
                $index++;
            }
            if (bccomp($balance, '0.00', 2) < 0) {
                $balance = '0.00';
            }
            $daily[] = ['date' => $day->toDateString(), 'balance' => $balance];
        }

        return ['daily' => $daily, 'balance' => $balance, 'source' => 'current_balance_and_period_movements'];
    }

    private function roundMoney(string $amount): string
    {
        $negative = str_starts_with($amount, '-');
        $digits = ltrim($amount, '+-');
        [$whole, $fraction] = array_pad(explode('.', $digits, 2), 2, '');
        $fraction = str_pad($fraction, 3, '0');
        $cents = (int) substr($fraction, 0, 2);
        if ((int) substr($fraction, 2, 1) >= 5) {
            $cents++;
        }
        if ($cents >= 100) {
            $whole = bcadd($whole ?: '0', '1', 0);
            $cents = 0;
        }
        return ($negative ? '-' : '') . ($whole ?: '0') . '.' . str_pad((string) $cents, 2, '0', STR_PAD_LEFT);
    }
}