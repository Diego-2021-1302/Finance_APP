<?php

namespace App\Actions;

use App\Models\Commitment;
use App\Models\CommitmentOccurrence;

class RecalculateCommitmentAmortization
{
    public function interestFor(string $balance, string $annualRate, string $frequency): string
    {
        $periodsPerYear = match ($frequency) {
            'weekly' => 52,
            'biweekly' => 26,
            'monthly' => 12,
            'quarterly' => 4,
            'yearly' => 1,
            default => 12,
        };
        $interest = bcdiv(bcmul($balance, $annualRate, 8), (string) (100 * $periodsPerYear), 8);

        return bcadd($interest, '0.005', 2);
    }

    public function execute(Commitment $commitment): void
    {
        if ($commitment->type !== 'loan' || $commitment->opening_balance === null) {
            return;
        }
        if ($commitment->current_balance === null) {
            $commitment->update(['current_balance' => $commitment->opening_balance]);
        }
    }
}
