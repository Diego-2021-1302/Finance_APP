<?php

namespace App\Http\Requests;

use App\Support\CreditCardChargeTypes;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

class StoreCreditCardChargeRequest extends FormRequest
{
    public function authorize(): bool
    {
        return true;
    }

    public function rules(): array
    {
        return [
            'charge_type' => ['required', Rule::in(array_keys(CreditCardChargeTypes::OPTIONS))],
            'amount' => ['required', 'numeric', 'gt:0', 'decimal:0,2'],
            'occurred_at' => ['required', 'date', 'before_or_equal:today'],
            'description' => [Rule::requiredIf($this->input('charge_type') === 'other'), 'nullable', 'string', 'max:200'],
            'idempotency_key' => ['required', 'uuid'],
        ];
    }
}
