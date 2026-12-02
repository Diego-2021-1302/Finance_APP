<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\MorphTo;

class LoanInterestAccrual extends Model
{
    protected $fillable = [
        'user_id', 'loanable_type', 'loanable_id', 'accrued_on', 'principal_base', 'annual_rate', 'interest_amount', 'capitalized_amount',
    ];

    protected function casts(): array
    {
        return [
            'accrued_on' => 'date',
            'principal_base' => 'decimal:2',
            'annual_rate' => 'decimal:3',
            'interest_amount' => 'decimal:12',
            'capitalized_amount' => 'decimal:2',
        ];
    }

    public function loanable(): MorphTo
    {
        return $this->morphTo();
    }
}