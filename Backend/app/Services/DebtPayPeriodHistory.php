<?php

namespace App\Services;

use App\Models\Debt;
use App\Models\DebtBalanceMovement;
use App\Models\User;
use App\Models\UserPreference;
use Illuminate\Support\Carbon;

class DebtPayPeriodHistory
{
    private const PERIOD_COUNT = 8;

    public function __construct(private readonly DebtBalanceSummary $balanceSummary) {}

    public function forUser(User $user): array
    {
        $frequency = UserPreference::query()->where('user_id', $user->id)->value('pay_frequency') ?? 'monthly';
        [$intervalDays, $frequencyLabel] = match ($frequency) {
            'weekly' => [7, 'Semanal'],
            'biweekly' => [15, 'Quincenal'],
            default => [30, 'Mensual'],
        };

        $now = now();
        $firstBoundary = $now->copy()->subDays($intervalDays * self::PERIOD_COUNT);
        $debts = Debt::query()->where('user_id', $user->id)->get(['id', 'kind', 'outstanding_amount', 'created_at']);
        $loanCommitments = $this->balanceSummary->unlinkedLoanCommitments($user->id, $firstBoundary);
        $currentBalances = $this->balanceSummary->forUser($user->id);
        $currentCut = [
            'date' => $now->toDateString(),
            'label' => $now->locale('es')->translatedFormat('d M Y'),
            'card_debt' => $currentBalances['card_balance_total'],
            'loan_debt' => $currentBalances['loan_balance_total'],
            'other_debt' => $currentBalances['other_balance_total'],
            'total_debt' => $currentBalances['total_balance'],
        ];

        if (!$currentBalances['has_debts']) {
            return [
                'has_debts' => false,
                'pay_frequency' => $frequency,
                'frequency_label' => $frequencyLabel,
                'interval_days' => $intervalDays,
                'current_balance' => $currentCut,
                'periods' => [],
            ];
        }

        $currentByCategory = [
            'card' => $currentBalances['card_balance_total'],
            'loan' => $currentBalances['loan_balance_total'],
            'other' => $currentBalances['other_balance_total'],
        ];

        $activationAt = DebtBalanceMovement::query()
            ->where('user_id', $user->id)
            ->where('kind', 'opening_balance')
            ->where('description', 'like', '%history activation%')
            ->max('occurred_at');
        $historyAvailableFrom = $activationAt ? Carbon::parse($activationAt) : null;

        $events = [];
        $appendEvent = static function (Carbon $date, string $delta, string $category) use (&$events, $firstBoundary, $now): void {
            if ($date->gt($firstBoundary) && $date->lte($now)) {
                $events[] = ['date' => $date, 'delta' => $delta, 'category' => $category];
            }
        };

        $movements = DebtBalanceMovement::query()
            ->where('user_id', $user->id)
            ->whereBetween('occurred_at', [$firstBoundary, $now])
            ->orderBy('occurred_at')
            ->get(['debt_id', 'delta', 'occurred_at']);
        foreach ($movements as $movement) {
            $kind = $debts->firstWhere('id', $movement->debt_id)?->kind;
            $category = $kind === 'credit_card' ? 'card' : ($kind === 'loan' ? 'loan' : 'other');
            $appendEvent($movement->occurred_at, (string) $movement->delta, $category);
        }

        $debtIdsWithMovements = DebtBalanceMovement::query()
            ->where('user_id', $user->id)
            ->distinct()
            ->pluck('debt_id')
            ->all();
        foreach ($debts as $debt) {
            if (!in_array($debt->id, $debtIdsWithMovements, true)) {
                $category = $debt->kind === 'credit_card' ? 'card' : ($debt->kind === 'loan' ? 'loan' : 'other');
                $appendEvent($debt->created_at, (string) $debt->outstanding_amount, $category);
            }
        }

        foreach ($loanCommitments as $loan) {
            if ($loan->created_at) {
                $openingBalance = (string) ($loan->opening_balance ?? $loan->current_balance ?? '0.00');
                $appendEvent($loan->created_at, $openingBalance, 'loan');
            }
            foreach ($loan->occurrences as $occurrence) {
                if ($occurrence->interest_accrued !== null && $occurrence->payments->isNotEmpty()) {
                    $appendEvent($occurrence->due_date->copy()->endOfDay(), (string) $occurrence->interest_accrued, 'loan');
                }
                foreach ($occurrence->payments as $payment) {
                    $appendEvent($payment->paid_at, bcsub('0.00', (string) $payment->amount, 2), 'loan');
                }
            }
        }

        $boundaries = [];
        for ($index = 0; $index <= self::PERIOD_COUNT; $index++) {
            $boundaries[] = $now->copy()->subDays($intervalDays * (self::PERIOD_COUNT - $index));
        }

        $balances = [];
        foreach ($boundaries as $boundary) {
            $balanceByCategory = $currentByCategory;
            foreach ($events as $event) {
                if ($event['date']->gt($boundary)) {
                    $balanceByCategory[$event['category']] = bcsub($balanceByCategory[$event['category']], $event['delta'], 2);
                }
            }
            $balanceByCategory['total'] = bcadd(
                bcadd($balanceByCategory['card'], $balanceByCategory['loan'], 2),
                $balanceByCategory['other'],
                2
            );
            $balances[] = $balanceByCategory;
        }

        $periods = [];
        for ($index = 1; $index <= self::PERIOD_COUNT; $index++) {
            if ($historyAvailableFrom && $boundaries[$index - 1]->lt($historyAvailableFrom)) {
                continue;
            }
            $change = bcsub($balances[$index]['total'], $balances[$index - 1]['total'], 2);
            $periods[] = [
                'date' => $boundaries[$index]->toDateString(),
                'label' => $boundaries[$index]->locale('es')->translatedFormat('d M'),
                'period_label' => $boundaries[$index - 1]->locale('es')->translatedFormat('d M').' – '.$boundaries[$index]->locale('es')->translatedFormat('d M'),
                'card_debt' => $balances[$index]['card'],
                'loan_debt' => $balances[$index]['loan'],
                'other_debt' => $balances[$index]['other'],
                'total_debt' => $balances[$index]['total'],
                'change' => $change,
                'direction' => bccomp($change, '0.00', 2) > 0 ? 'increase' : (bccomp($change, '0.00', 2) < 0 ? 'decrease' : 'unchanged'),
            ];
        }

        return [
            'has_debts' => true,
            'pay_frequency' => $frequency,
            'frequency_label' => $frequencyLabel,
            'interval_days' => $intervalDays,
            'current_balance' => $currentCut,
            'periods' => $periods,
        ];
    }
}