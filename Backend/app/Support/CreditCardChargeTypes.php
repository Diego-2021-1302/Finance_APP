<?php

namespace App\Support;

final class CreditCardChargeTypes
{
    public const INTEREST_TYPES = ['financing_interest', 'cash_advance_interest', 'late_interest'];

    public const OPTIONS = [
        'financing_interest' => 'Interés de financiamiento',
        'cash_advance_interest' => 'Interés por avance de efectivo',
        'late_interest' => 'Interés moratorio o por atraso',
        'overdraft_fee' => 'Comisión por sobregiro o exceso de límite',
        'cash_advance_fee' => 'Comisión por avance de efectivo',
        'issuance_renewal_fee' => 'Emisión o renovación de tarjeta',
        'replacement_fee' => 'Reposición de tarjeta',
        'insurance_fee' => 'Seguro o protección de saldo',
        'foreign_exchange_fee' => 'Conversión de moneda extranjera',
        'installment_plan_fee' => 'Cargo por plan de cuotas o financiamiento especial',
        'returned_payment_fee' => 'Pago devuelto o rechazado',
        'statement_service_fee' => 'Estado de cuenta, voucher u otro servicio',
        'other' => 'Otro cargo',
    ];
}
