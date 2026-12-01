<?php

namespace App\Http\Requests;

use Illuminate\Foundation\Http\FormRequest;

class StoreAccountRequest extends FormRequest
{
    public function authorize(): bool { return true; }

    public function rules(): array
    {
        return [
            'name' => ['required', 'string', 'max:160'],
            'institution' => ['nullable', 'string', 'max:160'],
            'type' => ['required', 'in:checking,savings,cash,other'],
            'currency' => ['required', 'in:DOP'],
            'opening_balance' => ['required', 'numeric', 'decimal:0,2'],
            'interest_type' => ['nullable', 'string', 'in:savings_yield,promotional_yield,interest_tax_withholding,savings_maintenance_fee,dormant_account_fee,savings_transfer_fee,checking_interest_yield,overdraft_interest,negative_balance_interest,late_account_interest,checking_maintenance_fee,insufficient_funds_fee,domestic_transfer_fee,interbank_transfer_fee,cash_withdrawal_fee,atm_fee,check_rejection_fee,account_statement_fee,debit_card_replacement_fee,checkbook_fee,other_bank_charge,none'],
            'interest_rate' => ['nullable', 'numeric', 'min:0', 'max:100', 'decimal:0,3'],
            'interest_frequency' => ['nullable', 'string', 'in:daily,monthly,quarterly,semiannual,annual'],
            'interest_options' => ['nullable', 'array'],
            'interest_options.*' => ['string', 'in:savings_yield,promotional_yield,interest_tax_withholding,savings_maintenance_fee,dormant_account_fee,savings_transfer_fee,checking_interest_yield,overdraft_interest,negative_balance_interest,late_account_interest,checking_maintenance_fee,insufficient_funds_fee,domestic_transfer_fee,interbank_transfer_fee,cash_withdrawal_fee,atm_fee,check_rejection_fee,account_statement_fee,debit_card_replacement_fee,checkbook_fee,other_bank_charge'],
        ];
    }
}
