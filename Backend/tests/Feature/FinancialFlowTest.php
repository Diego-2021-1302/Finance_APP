<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Commitment;
use App\Models\CommitmentOccurrence;
use App\Models\Debt;
use App\Models\DebtBalanceMovement;
use App\Models\Income;
use App\Models\User;
use App\Models\UserPreference;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class FinancialFlowTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_register_and_create_account_and_income_receipt(): void
    {
        $registerResponse = $this->postJson('/api/v1/auth/register', [
            'name' => 'Juan Perez',
            'email' => 'juan@example.com',
            'password' => 'SuperSecretPassword123!',
            'password_confirmation' => 'SuperSecretPassword123!',
        ]);

        $registerResponse->assertCreated();

        $loginResponse = $this->postJson('/api/v1/auth/login', [
            'email' => 'juan@example.com',
            'password' => 'SuperSecretPassword123!',
            'device_id' => '123e4567-e89b-12d3-a456-426614174000',
        ]);

        $loginResponse->assertOk();
        $token = $loginResponse->json('data.token');

        // Create account
        $accountResponse = $this->withToken($token)->postJson('/api/v1/accounts', [
            'name' => 'Cuenta de Ahorros',
            'institution' => 'Banco Popular',
            'type' => 'checking',
            'currency' => 'DOP',
            'opening_balance' => '10000.00',
        ]);

        $accountResponse->assertCreated();
        $accountId = $accountResponse->json('data.id');

        // Create income
        $incomeResponse = $this->withToken($token)->postJson('/api/v1/incomes', [
            'source' => 'Salario Mensual',
            'amount' => '25000.00',
            'expected_date' => now()->toDateString(),
        ]);

        $incomeResponse->assertCreated();
        $incomeId = $incomeResponse->json('data.id');

        // Record income receipt
        $receiptResponse = $this->withToken($token)->postJson("/api/v1/incomes/{$incomeId}/receipts", [
            'account_id' => $accountId,
            'amount' => '25000.00',
            'received_at' => now()->toDateTimeString(),
            'idempotency_key' => '123e4567-e89b-12d3-a456-426614174001',
        ]);

        $receiptResponse->assertCreated();
        $this->assertEquals('25000.00', $receiptResponse->json('data.amount'));
    }

    public function test_commitment_list_returns_unique_active_inactive_and_filtered_records(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token')->plainTextToken;

        Commitment::query()->create([
            'user_id' => $user->id,
            'name' => 'Internet Hogar',
            'type' => 'utility',
            'institution' => 'Claro',
            'amount' => '2450.00',
            'frequency' => 'monthly',
            'next_due_date' => now()->addDays(3)->toDateString(),
            'is_active' => true,
        ]);
        Commitment::query()->create([
            'user_id' => $user->id,
            'name' => 'Seguro archivado',
            'type' => 'insurance',
            'institution' => 'ARS Universal',
            'amount' => '6800.00',
            'frequency' => 'monthly',
            'next_due_date' => now()->subMonth()->toDateString(),
            'is_active' => false,
        ]);

        $active = $this->withToken($token)->getJson('/api/v1/commitments?status=active&type=utility&search=internet');
        $active->assertOk()
            ->assertJsonCount(1, 'commitments')
            ->assertJsonPath('commitments.0.name', 'Internet Hogar')
            ->assertJsonPath('commitments.0.is_active', true)
            ->assertJsonStructure(['summary', 'meta']);

        $inactive = $this->withToken($token)->getJson('/api/v1/commitments?status=inactive');
        $inactive->assertOk()
            ->assertJsonCount(1, 'commitments')
            ->assertJsonPath('commitments.0.name', 'Seguro archivado')
            ->assertJsonPath('commitments.0.is_active', false);
    }

    public function test_commitment_summary_sums_card_and_loan_balances_without_double_counting_linked_loans(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token')->plainTextToken;

        Debt::query()->create([
            'user_id' => $user->id,
            'name' => 'Tarjeta principal',
            'kind' => 'credit_card',
            'outstanding_amount' => '12500.00',
            'minimum_payment' => '500.00',
        ]);
        Debt::query()->create([
            'user_id' => $user->id,
            'name' => 'Préstamo independiente',
            'kind' => 'loan',
            'outstanding_amount' => '18000.00',
            'minimum_payment' => '1200.00',
        ]);

        $linkedLoan = Commitment::query()->create([
            'user_id' => $user->id,
            'name' => 'Préstamo vinculado',
            'type' => 'loan',
            'amount' => '1500.00',
            'frequency' => 'monthly',
            'next_due_date' => now()->addDays(15)->toDateString(),
            'opening_balance' => '30000.00',
            'current_balance' => '30000.00',
            'is_active' => true,
        ]);
        $linkedDebt = Debt::query()->create([
            'user_id' => $user->id,
            'commitment_id' => $linkedLoan->id,
            'name' => 'Préstamo vinculado',
            'kind' => 'loan',
            'outstanding_amount' => '27500.00',
            'minimum_payment' => '1500.00',
        ]);
        $linkedLoan->update(['debt_id' => $linkedDebt->id]);

        Commitment::query()->create([
            'user_id' => $user->id,
            'name' => 'Préstamo de compromiso',
            'type' => 'loan',
            'amount' => '800.00',
            'frequency' => 'monthly',
            'next_due_date' => now()->addDays(20)->toDateString(),
            'opening_balance' => '9000.00',
            'current_balance' => '8200.00',
            'is_active' => true,
        ]);

        $this->withToken($token)->getJson('/api/v1/commitments?type=loan')
            ->assertOk()
            ->assertJsonPath('summary.pending_debt', '66200.00')
            ->assertJsonPath('summary.card_balance_total', '12500.00')
            ->assertJsonPath('summary.loan_balance_total', '53700.00');

        $this->withToken($token)->getJson('/api/v1/dashboard/debt-pay-period-history')
            ->assertOk()
            ->assertJsonPath('data.current_balance.card_debt', '12500.00')
            ->assertJsonPath('data.current_balance.loan_debt', '53700.00')
            ->assertJsonPath('data.current_balance.total_debt', '66200.00')
            ->assertJsonPath('data.periods.7.card_debt', '12500.00')
            ->assertJsonPath('data.periods.7.loan_debt', '53700.00')
            ->assertJsonPath('data.periods.7.other_debt', '0.00')
            ->assertJsonPath('data.periods.7.total_debt', '66200.00');
    }

    public function test_debt_pay_period_history_uses_user_frequency_and_reports_net_change(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 12:00:00'));

        try {
            $user = User::factory()->create();
            $token = $user->createToken('test-token')->plainTextToken;
            $preference = UserPreference::query()->create([
                'user_id' => $user->id,
                'currency' => 'DOP',
                'timezone' => 'America/Santo_Domingo',
                'reminders' => 3,
                'week_starts' => 'Monday',
                'appearance' => 'system',
                'pay_frequency' => 'weekly',
            ]);
            $debt = Debt::query()->create([
                'user_id' => $user->id,
                'name' => 'Préstamo personal',
                'kind' => 'personal',
                'outstanding_amount' => '850.00',
                'minimum_payment' => '0.00',
            ]);
            $loanCommitment = Commitment::query()->create([
                'user_id' => $user->id,
                'name' => 'Préstamo comprometido fuera del registro de deudas',
                'type' => 'loan',
                'amount' => '100.00',
                'frequency' => 'monthly',
                'next_due_date' => now()->toDateString(),
                'opening_balance' => '5000.00',
                'current_balance' => '5000.00',
                'is_active' => true,
            ]);
            $loanCommitment->forceFill([
                'created_at' => now()->subDays(29),
                'updated_at' => now()->subDays(29),
            ])->saveQuietly();

            foreach ([
                ['kind' => 'opening_balance', 'delta' => '1000.00', 'date' => now()->subDays(60)],
                ['kind' => 'payment', 'delta' => '-200.00', 'date' => now()->subDays(9)],
                ['kind' => 'increase', 'delta' => '100.00', 'date' => now()->subDays(5)],
                ['kind' => 'payment', 'delta' => '-50.00', 'date' => now()->subDays(2)],
            ] as $movement) {
                DebtBalanceMovement::query()->create([
                    'user_id' => $user->id,
                    'debt_id' => $debt->id,
                    'kind' => $movement['kind'],
                    'delta' => $movement['delta'],
                    'occurred_at' => $movement['date'],
                ]);
            }

            $weekly = $this->withToken($token)->getJson('/api/v1/dashboard/debt-pay-period-history');
            $weekly->assertOk()
                ->assertJsonPath('data.pay_frequency', 'weekly')
                ->assertJsonPath('data.interval_days', 7)
                ->assertJsonPath('data.periods.6.change', '-200.00')
                ->assertJsonPath('data.periods.6.direction', 'decrease')
                ->assertJsonPath('data.periods.7.loan_debt', '5000.00')
                ->assertJsonPath('data.periods.7.other_debt', '850.00')
                ->assertJsonPath('data.periods.7.total_debt', '5850.00')
                ->assertJsonPath('data.periods.7.change', '50.00')
                ->assertJsonPath('data.periods.7.direction', 'increase');

            $preference->update(['pay_frequency' => 'biweekly']);
            $biweekly = $this->withToken($token)->getJson('/api/v1/dashboard/debt-pay-period-history');
            $biweekly->assertOk()
                ->assertJsonPath('data.pay_frequency', 'biweekly')
                ->assertJsonPath('data.interval_days', 15)
                ->assertJsonPath('data.periods.7.change', '-150.00')
                ->assertJsonPath('data.periods.7.direction', 'decrease');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_card_unknown_limit_remains_null_during_create_and_update(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token')->plainTextToken;

        $create = $this->withToken($token)->postJson('/api/v1/commitments', [
            'name' => 'Tarjeta sin verificar',
            'type' => 'credit_card',
            'reference_number' => '4321',
            'institution' => 'Banco Popular',
            'current_balance' => '12500.00',
            'statement_day' => 15,
            'payment_grace_days' => 21,
            'approved_credit_limit' => null,
            'authorized_overdraft_limit' => null,
            'limit_status' => 'unknown',
        ]);

        $create->assertCreated()
            ->assertJsonPath('data.approved_credit_limit', null)
            ->assertJsonPath('data.limit_status', 'unknown');

        $commitmentId = $create->json('data.id');
        $update = $this->withToken($token)->putJson("/api/v1/commitments/{$commitmentId}", [
            'name' => 'Tarjeta sin verificar actualizada',
            'type' => 'credit_card',
            'reference_number' => '4321',
            'institution' => 'Banco Popular',
            'current_balance' => '12500.00',
            'statement_day' => 15,
            'payment_grace_days' => 21,
            'approved_credit_limit' => null,
            'authorized_overdraft_limit' => null,
            'limit_status' => 'unknown',
        ]);

        $update->assertOk()
            ->assertJsonPath('data.approved_credit_limit', null)
            ->assertJsonPath('data.authorized_overdraft_limit', '0.00')
            ->assertJsonPath('data.limit_status', 'unknown');
    }

    public function test_manual_credit_card_stores_complete_manual_product_details(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token')->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/v1/commitments', [
            'name' => 'Visa Manual',
            'type' => 'credit_card',
            'reference_number' => '4321',
            'institution' => 'Banco Popular',
            'current_balance' => '12500.00',
            'statement_balance' => '12500.00',
            'statement_day' => 15,
            'payment_grace_days' => 21,
            'approved_credit_limit' => '50000.00',
            'authorized_overdraft_limit' => '10000.00',
            'limit_status' => 'confirmed',
            'card_product_name' => 'Visa Gold',
            'card_variant' => 'Gold',
            'card_network' => 'Visa',
            'card_currency' => 'DOP',
            'issued_at' => '2026-01-15',
            'annual_fee' => '8500.00',
            'replacement_fee' => '600.00',
            'cash_advance_fee' => '1000.00',
            'late_fee' => '700.00',
            'card_benefits' => ['Seguro de viaje', 'Acceso a promociones'],
            'card_payment_methods' => ['Cuenta Popular', 'Banca móvil', 'Caja'],
        ]);

        $response->assertCreated()
            ->assertJsonPath('data.card_product_name', 'Visa Gold')
            ->assertJsonPath('data.card_variant', 'Gold')
            ->assertJsonPath('data.card_network', 'Visa')
            ->assertJsonPath('data.card_currency', 'DOP')
            ->assertJsonPath('data.annual_fee', '8500.00')
            ->assertJsonPath('data.card_benefits.0', 'Seguro de viaje');

        $commitment = \App\Models\Commitment::where('user_id', $user->id)->where('name', 'Visa Manual')->firstOrFail();
        $this->assertSame('Visa Gold', $commitment->card_product_name);
        $this->assertSame(['Seguro de viaje', 'Acceso a promociones'], $commitment->card_benefits);
        $this->assertSame(['Cuenta Popular', 'Banca móvil', 'Caja'], $commitment->card_payment_methods);

        $this->assertSame('Visa Gold', $commitment->account?->card_product_name);
        $this->assertSame('Visa Gold', $commitment->debt?->card_product_name);
    }

    public function test_loan_commitment_detail_exposes_contractual_amortization(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token')->plainTextToken;

        $commitment = Commitment::query()->create([
            'user_id' => $user->id,
            'name' => 'Préstamo contractual',
            'type' => 'loan',
            'reference_number' => 'PREST-001',
            'institution' => 'Banco Popular',
            'amount' => '5000.00',
            'frequency' => 'monthly',
            'next_due_date' => now()->addMonth()->toDateString(),
            'opening_balance' => '50000.00',
            'current_balance' => '50000.00',
            'interest_rate' => '12.000',
            'maturity_date' => now()->addYear()->toDateString(),
            'is_active' => true,
        ]);

        $response = $this->withToken($token)->getJson('/api/v1/commitments');
        $response->assertOk()
            ->assertJsonPath('commitments.0.id', $commitment->id)
            ->assertJsonPath('commitments.0.contract_conditions.amortization_type', 'french')
            ->assertJsonPath('commitments.0.contract_conditions.term_months', 12)
            ->assertJsonStructure(['commitments' => [['amortization' => ['installment', 'schedule']]]]);

        $this->assertNotEmpty($response->json('commitments.0.amortization.schedule'));
    }

    public function test_commitment_can_only_archive_without_pending_occurrences(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token')->plainTextToken;

        $commitment = Commitment::query()->create([
            'user_id' => $user->id,
            'name' => 'Internet mensual',
            'type' => 'utility',
            'amount' => '2450.00',
            'frequency' => 'monthly',
            'next_due_date' => now()->addMonth()->toDateString(),
            'is_active' => true,
        ]);
        CommitmentOccurrence::query()->create([
            'user_id' => $user->id,
            'commitment_id' => $commitment->id,
            'amount_due' => '2450.00',
            'due_date' => now()->subMonth()->toDateString(),
            'status' => 'paid',
        ]);
        CommitmentOccurrence::query()->create([
            'user_id' => $user->id,
            'commitment_id' => $commitment->id,
            'amount_due' => '2450.00',
            'due_date' => now()->addMonth()->toDateString(),
            'status' => 'scheduled',
        ]);

        $pause = $this->withToken($token)->postJson("/api/v1/commitments/{$commitment->id}/archive");
        $this->assertSame(422, $pause->status(), $pause->getContent());

        $this->assertDatabaseCount('commitment_occurrences', 2);

        CommitmentOccurrence::query()
            ->where('commitment_id', $commitment->id)
            ->where('status', 'scheduled')
            ->update(['status' => 'paid']);

        $archive = $this->withToken($token)->postJson("/api/v1/commitments/{$commitment->id}/archive");
        $archive->assertOk()->assertJsonPath('data.is_active', false);

        $this->assertDatabaseCount('commitment_occurrences', 2);
    }

    public function test_commitment_recurrence_generation_and_partial_payment(): void
    {
        $user = User::factory()->create();
        $account = Account::query()->create([
            'user_id' => $user->id,
            'name' => 'Cuenta Corriente',
            'type' => 'checking',
            'currency' => 'DOP',
            'is_active' => true,
        ]);

        $commitment = Commitment::query()->create([
            'user_id' => $user->id,
            'name' => 'Internet',
            'amount' => '2000.00',
            'frequency' => 'monthly',
            'next_due_date' => now()->toDateString(),
            'is_active' => true,
        ]);

        $occurrence = CommitmentOccurrence::query()->create([
            'user_id' => $user->id,
            'commitment_id' => $commitment->id,
            'amount_due' => '2000.00',
            'due_date' => now()->toDateString(),
            'status' => 'scheduled',
        ]);

        // Run occurrence generator command
        $this->artisan('finance:generate-occurrences')->assertSuccessful();

        // Make partial payment of 500
        $token = $user->createToken('test-token')->plainTextToken;

        $paymentResponse = $this->withToken($token)->postJson("/api/v1/commitments/{$commitment->id}/occurrences/{$occurrence->id}/payments", [
            'account_id' => $account->id,
            'amount' => '500.00',
            'paid_at' => now()->toDateTimeString(),
            'idempotency_key' => '123e4567-e89b-12d3-a456-426614174002',
        ]);

        $paymentResponse->assertCreated();
        $this->assertEquals('1500.00', $paymentResponse->json('remaining_due'));
    }

    public function test_quincenal_loan_update_rebuilds_unpaid_occurrences_every_15_days(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-01 09:00:00'));

        try {
            $user = User::factory()->create();
            $token = $user->createToken('test-token')->plainTextToken;
            $commitment = Commitment::query()->create([
                'user_id' => $user->id,
                'name' => 'Préstamo vehicular',
                'type' => 'loan',
                'amount' => '9500.00',
                'frequency' => 'monthly',
                'next_due_date' => '2026-12-31',
                'is_active' => true,
            ]);

            CommitmentOccurrence::query()->create([
                'user_id' => $user->id,
                'commitment_id' => $commitment->id,
                'amount_due' => '9500.00',
                'due_date' => '2026-12-01',
                'status' => 'paid',
            ]);
            foreach (['2026-12-31', '2027-01-30'] as $dueDate) {
                CommitmentOccurrence::query()->create([
                    'user_id' => $user->id,
                    'commitment_id' => $commitment->id,
                    'amount_due' => '9500.00',
                    'due_date' => $dueDate,
                    'status' => 'scheduled',
                ]);
            }

            $this->withToken($token)->putJson("/api/v1/commitments/{$commitment->id}", [
                'name' => 'Préstamo vehicular',
                'type' => 'loan',
                'amount' => '9500.00',
                'frequency' => 'biweekly',
                'next_due_date' => '2026-12-15',
            ])->assertOk()
                ->assertJsonPath('data.frequency', 'biweekly')
                ->assertJsonPath('data.next_due_date', '2026-12-15');

            $this->assertDatabaseHas('commitments', [
                'id' => $commitment->id,
                'frequency' => 'biweekly',
            ]);
            $this->assertDatabaseHas('commitment_occurrences', [
                'commitment_id' => $commitment->id,
                'due_date' => '2026-12-01',
                'status' => 'paid',
            ]);
            $this->assertDatabaseMissing('commitment_occurrences', [
                'commitment_id' => $commitment->id,
                'due_date' => '2026-12-31',
            ]);

            $this->artisan('finance:generate-occurrences')->assertSuccessful();

            $dates = CommitmentOccurrence::query()
                ->where('commitment_id', $commitment->id)
                ->orderBy('due_date')
                ->pluck('due_date')
                ->map(fn ($date) => $date->toDateString())
                ->all();

            $this->assertSame([
                '2026-12-01',
                '2026-12-15',
                '2026-12-30',
                '2027-01-14',
                '2027-01-29',
            ], $dates);

            $this->withToken($token)->getJson('/api/v1/commitments')
                ->assertOk()
                ->assertJsonPath('commitments.0.frequency', 'biweekly');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_loan_commitment_requires_contract_details(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token')->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/v1/commitments', [
            'name' => 'Préstamo personal',
            'type' => 'loan',
            'amount' => '5000.00',
            'frequency' => 'monthly',
            'next_due_date' => now()->toDateString(),
        ]);
        $response->assertUnprocessable()
            ->assertJsonPath('error.code', 'VALIDATION_ERROR')
            ->assertJsonPath('error.details.reference_number.0', 'validation.required')
            ->assertJsonPath('error.details.institution.0', 'validation.required')
            ->assertJsonPath('error.details.current_balance.0', 'validation.required')
            ->assertJsonPath('error.details.interest_rate.0', 'validation.required')
            ->assertJsonPath('error.details.maturity_date.0', 'validation.required');
    }

    public function test_full_payment_leaves_occurrence_generation_to_scheduler_and_preserves_month_end(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-31 12:00:00'));

        try {
            $user = User::factory()->create();
            $account = Account::query()->create([
                'user_id' => $user->id,
                'name' => 'Cuenta corriente',
                'type' => 'checking',
                'currency' => 'DOP',
                'is_active' => true,
            ]);
            $commitment = Commitment::query()->create([
                'user_id' => $user->id,
                'name' => 'Factura mensual',
                'type' => 'utility',
                'amount' => '1000.00',
                'frequency' => 'monthly',
                'next_due_date' => '2026-01-31',
                'is_active' => true,
            ]);
            $occurrence = CommitmentOccurrence::query()->create([
                'user_id' => $user->id,
                'commitment_id' => $commitment->id,
                'amount_due' => '1000.00',
                'due_date' => '2026-01-31',
                'status' => 'scheduled',
            ]);
            $token = $user->createToken('test-token')->plainTextToken;

            $this->withToken($token)->postJson("/api/v1/commitments/{$commitment->id}/occurrences/{$occurrence->id}/payments", [
                'account_id' => $account->id,
                'amount' => '1000.00',
                'paid_at' => now()->toDateTimeString(),
                'idempotency_key' => '123e4567-e89b-12d3-a456-426614174003',
            ])->assertCreated()
                ->assertJsonPath('remaining_due', '0.00');

            $this->assertDatabaseCount('commitment_occurrences', 1);

            $this->artisan('finance:generate-occurrences')->assertSuccessful();

            $dates = CommitmentOccurrence::query()
                ->where('commitment_id', $commitment->id)
                ->orderBy('due_date')
                ->pluck('due_date')
                ->map(fn ($date) => $date->toDateString())
                ->all();

            $this->assertSame(['2026-01-31', '2026-02-28', '2026-03-31'], $dates);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_calendar_and_cash_flow_share_month_end_recurrence_dates(): void
    {
        $user = User::factory()->create();
        $commitment = Commitment::query()->create([
            'user_id' => $user->id,
            'name' => 'Factura mensual',
            'type' => 'utility',
            'amount' => '2000.00',
            'frequency' => 'monthly',
            'next_due_date' => '2026-01-31',
            'is_active' => true,
        ]);
        CommitmentOccurrence::query()->create([
            'user_id' => $user->id,
            'commitment_id' => $commitment->id,
            'amount_due' => '2000.00',
            'due_date' => '2026-01-31',
            'status' => 'paid',
        ]);
        CommitmentOccurrence::query()->create([
            'user_id' => $user->id,
            'commitment_id' => $commitment->id,
            'amount_due' => '1234.00',
            'due_date' => '2026-02-28',
            'status' => 'scheduled',
        ]);
        $token = $user->createToken('test-token')->plainTextToken;

        $calendarEvents = $this->withToken($token)
            ->getJson('/api/v1/calendar?from=2026-02-01&to=2026-03-31')
            ->assertOk()
            ->json('events');

        $this->assertSame(['2026-02-28', '2026-03-31'], array_column($calendarEvents, 'date'));
        $this->assertSame(['1234.00', '2000.00'], array_column($calendarEvents, 'amount'));

        $this->withToken($token)
            ->getJson('/api/v1/reports/cash-flow?from=2026-02-01&to=2026-03-31')
            ->assertOk()
            ->assertJsonPath('totals.forecast', '-3234.00');
    }
}
