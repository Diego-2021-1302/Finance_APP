<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Commitment;
use App\Models\CommitmentOccurrence;
use App\Models\Debt;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class LoanDailyInterestTest extends TestCase
{
    use RefreshDatabase;

    public function test_daily_interest_is_capitalized_once_and_fixed_installment_is_preserved(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-03 12:00:00'));

        try {
            $user = User::factory()->create();
            $token = $user->createToken('test-token')->plainTextToken;
            $account = Account::query()->create([
                'user_id' => $user->id,
                'name' => 'Cuenta corriente',
                'type' => 'checking',
                'currency' => 'DOP',
                'is_active' => true,
            ]);
            $loan = Commitment::query()->create([
                'user_id' => $user->id,
                'name' => 'Préstamo personal',
                'type' => 'loan',
                'amount' => '500.00',
                'frequency' => 'monthly',
                'next_due_date' => '2026-01-15',
                'opening_balance' => '10000.00',
                'current_balance' => '10000.00',
                'interest_rate' => '12.000',
                'maturity_date' => '2027-01-15',
                'is_active' => true,
            ]);
            $loan->forceFill(['created_at' => Carbon::parse('2026-01-01 00:00:00')])->saveQuietly();
            $occurrence = CommitmentOccurrence::query()->create([
                'user_id' => $user->id,
                'commitment_id' => $loan->id,
                'amount_due' => '500.00',
                'due_date' => '2026-01-15',
                'status' => 'scheduled',
            ]);

            $this->artisan('finance:accrue-loan-interest', ['--through' => '2026-01-03'])->assertSuccessful();

            $this->assertSame('10006.58', $loan->fresh()->current_balance);
            $this->assertSame('500.00', $loan->fresh()->amount);
            $this->assertSame('500.00', $occurrence->fresh()->amount_due);
            $this->assertSame(2, DB::table('loan_interest_accruals')->where('loanable_type', Commitment::class)->where('loanable_id', $loan->id)->count());

            $this->artisan('finance:accrue-loan-interest', ['--through' => '2026-01-03'])->assertSuccessful();
            $this->assertSame('10006.58', $loan->fresh()->current_balance);
            $this->assertSame(2, DB::table('loan_interest_accruals')->where('loanable_type', Commitment::class)->where('loanable_id', $loan->id)->count());

            $this->withToken($token)->getJson('/api/v1/commitments')
                ->assertOk()
                ->assertJsonPath('commitments.0.amount', '500.00')
                ->assertJsonPath('commitments.0.amortization.installment', '500.00');

            $this->withToken($token)->postJson("/api/v1/commitments/{$loan->id}/occurrences/{$occurrence->id}/payments", [
                'account_id' => $account->id,
                'amount' => '500.00',
                'paid_at' => now()->toDateTimeString(),
                'idempotency_key' => (string) Str::uuid(),
            ])->assertCreated();

            $this->assertSame('9506.58', $loan->fresh()->current_balance);
            $this->assertSame('500.00', $loan->fresh()->amount);
            $this->withToken($token)->getJson('/api/v1/commitments?type=loan')
                ->assertOk()
                ->assertJsonPath('commitments.0.current_balance', '9506.58')
                ->assertJsonPath('commitments.0.accrued_interest_total', '6.58')
                ->assertJsonPath('commitments.0.payments_applied_total', '500.00');

            $this->artisan('finance:accrue-loan-interest', ['--through' => '2026-01-04'])->assertSuccessful();
            $this->assertSame('9509.70', $loan->fresh()->current_balance);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_custom_loan_installment_marks_the_occurrence_paid_without_changing_future_installments(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-03 12:00:00'));

        try {
            $user = User::factory()->create();
            $token = $user->createToken('test-token')->plainTextToken;
            $account = Account::query()->create([
                'user_id' => $user->id,
                'name' => 'Cuenta corriente',
                'type' => 'checking',
                'currency' => 'DOP',
                'is_active' => true,
            ]);
            $loan = Commitment::query()->create([
                'user_id' => $user->id,
                'name' => 'Préstamo personal',
                'type' => 'loan',
                'amount' => '500.00',
                'frequency' => 'monthly',
                'next_due_date' => '2026-01-15',
                'opening_balance' => '10000.00',
                'current_balance' => '10000.00',
                'interest_rate' => '0.000',
                'maturity_date' => '2027-01-15',
                'is_active' => true,
            ]);
            $occurrence = CommitmentOccurrence::query()->create([
                'user_id' => $user->id,
                'commitment_id' => $loan->id,
                'amount_due' => '500.00',
                'due_date' => '2026-01-15',
                'status' => 'scheduled',
            ]);

            $this->withToken($token)->postJson("/api/v1/commitments/{$loan->id}/occurrences/{$occurrence->id}/payments", [
                'account_id' => $account->id,
                'amount' => '350.00',
                'paid_at' => now()->toDateTimeString(),
                'idempotency_key' => (string) Str::uuid(),
                'custom_installment' => true,
            ])->assertCreated()->assertJsonPath('remaining_due', '0.00');

            $this->assertSame('paid', $occurrence->fresh()->status);
            $this->assertSame('350.00', $occurrence->fresh()->amount_due);
            $this->assertSame('9650.00', $loan->fresh()->current_balance);
            $this->assertSame('500.00', $loan->fresh()->amount);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_360_day_basis_capitalizes_qik_daily_interest_to_the_bank_balance(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 12:00:00'));

        try {
            $user = User::factory()->create();
            $loan = Commitment::query()->create([
                'user_id' => $user->id,
                'name' => 'Prestamo Qik',
                'type' => 'loan',
                'amount' => '1731.38',
                'frequency' => 'monthly',
                'next_due_date' => '2026-12-02',
                'opening_balance' => '23934.48',
                'current_balance' => '23934.48',
                'interest_rate' => '31.450',
                'interest_day_basis' => 360,
                'interest_accrue_through_today' => true,
                'loan_baseline_on' => '2026-12-01',
                'last_interest_accrued_on' => '2026-12-02',
                'maturity_date' => '2027-12-02',
                'is_active' => true,
            ]);
            $loan->forceFill(['created_at' => Carbon::parse('2026-12-01 00:00:00')])->saveQuietly();

            app(\App\Services\LoanInterestAccrualService::class)
                ->accrueCommitmentThrough($loan->id, Carbon::parse('2026-12-03'));

            $cut = app(\App\Services\InterestCutService::class)->calculate($user->id, '2026-12-03');
            $qikCut = collect($cut['items'])->firstWhere('name', 'Prestamo Qik');

            $this->assertSame('23955.39', $loan->fresh()->current_balance);
            $this->assertSame('2026-12-03', $loan->fresh()->last_interest_accrued_on->toDateString());
            $this->assertSame('41.82', $qikCut['financing_interest']);
            $this->assertDatabaseHas('loan_interest_accruals', [
                'loanable_type' => Commitment::class,
                'loanable_id' => $loan->id,
                'accrued_on' => '2026-12-03',
                'principal_base' => '23934.48',
                'annual_rate' => '31.450',
                'capitalized_amount' => '20.91',
            ]);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_popular_365_day_basis_accrues_only_the_day_after_its_recorded_balance_date(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-03 12:00:00'));

        try {
            $user = User::factory()->create();
            $loan = Commitment::query()->create([
                'user_id' => $user->id,
                'name' => 'Prestamo Popular',
                'type' => 'loan',
                'amount' => '2000.86',
                'frequency' => 'monthly',
                'next_due_date' => '2026-12-15',
                'opening_balance' => '31475.66',
                'current_balance' => '31475.66',
                'interest_rate' => '24.500',
                'interest_day_basis' => 365,
                'interest_accrue_through_today' => true,
                'maturity_date' => '2027-12-15',
                'is_active' => true,
            ]);
            $loan->forceFill(['created_at' => Carbon::parse('2026-12-02 21:14:00')])->saveQuietly();

            app(\App\Services\LoanInterestAccrualService::class)
                ->accrueCommitmentThrough($loan->id, Carbon::parse('2026-12-03'));
            $cut = app(\App\Services\InterestCutService::class)->calculate($user->id, '2026-12-03');
            $popularCut = collect($cut['items'])->firstWhere('name', 'Prestamo Popular');

            $this->assertSame('31496.79', $loan->fresh()->current_balance);
            $this->assertSame('21.13', $popularCut['financing_interest']);
            $this->assertSame('365', (string) $popularCut['day_count_basis']);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_independent_loan_rate_is_saved_and_daily_interest_updates_its_balance(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-03 12:00:00'));

        try {
            $user = User::factory()->create();
            $debt = Debt::query()->create([
                'user_id' => $user->id,
                'name' => 'Préstamo vehicular',
                'kind' => 'loan',
                'outstanding_amount' => '10000.00',
                'minimum_payment' => '500.00',
                'minimum_payment_confirmed' => true,
                'interest_rate' => '12.000',
                'due_date' => '2026-01-15',
                'maturity_date' => '2027-01-15',
                'amortization_type' => 'monthly',
            ]);
            $debt->forceFill(['created_at' => Carbon::parse('2026-01-01 00:00:00')])->saveQuietly();

            $this->artisan('finance:accrue-loan-interest', ['--through' => '2026-01-03'])->assertSuccessful();

            $this->assertSame('12.000', $debt->fresh()->interest_rate);
            $this->assertSame('10006.58', $debt->fresh()->outstanding_amount);
            $this->assertSame('500.00', $debt->fresh()->minimum_payment);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_commitment_listing_accrues_interest_and_returns_real_debt_components(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-03 12:00:00'));

        try {
            $user = User::factory()->create();
            $token = $user->createToken('test-token')->plainTextToken;
            $loan = Commitment::query()->create([
                'user_id' => $user->id,
                'name' => 'Préstamo consultado',
                'type' => 'loan',
                'amount' => '500.00',
                'frequency' => 'monthly',
                'next_due_date' => '2026-01-15',
                'opening_balance' => '10000.00',
                'current_balance' => '10000.00',
                'interest_rate' => '12.000',
                'maturity_date' => '2027-01-15',
                'is_active' => true,
            ]);
            $loan->forceFill(['created_at' => Carbon::parse('2026-01-01 00:00:00')])->saveQuietly();

            $this->withToken($token)->getJson('/api/v1/commitments?type=loan')
                ->assertOk()
                ->assertJsonPath('commitments.0.current_balance', '10003.29')
                ->assertJsonPath('commitments.0.opening_balance', '10000.00')
                ->assertJsonPath('commitments.0.accrued_interest_total', '3.29')
                ->assertJsonPath('commitments.0.payments_applied_total', '0.00');
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_migrated_loan_without_payments_catches_up_from_its_creation_date(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-12-02 12:00:00'));

        try {
            $user = User::factory()->create();
            $token = $user->createToken('test-token')->plainTextToken;
            $loan = Commitment::query()->create([
                'user_id' => $user->id,
                'name' => 'Préstamo existente',
                'type' => 'loan',
                'amount' => '2000.00',
                'frequency' => 'monthly',
                'next_due_date' => '2026-12-15',
                'opening_balance' => '31348.52',
                'current_balance' => '31348.52',
                'interest_rate' => '24.500',
                'maturity_date' => '2027-12-15',
                'loan_baseline_on' => '2026-12-02',
                'last_interest_accrued_on' => '2026-12-02',
                'is_active' => true,
            ]);
            $loan->forceFill(['created_at' => Carbon::parse('2026-11-27 11:03:27')])->saveQuietly();

            $this->withToken($token)->getJson('/api/v1/commitments?type=loan')
                ->assertOk()
                ->assertJsonPath('commitments.0.current_balance', '31432.77')
                ->assertJsonPath('commitments.0.opening_balance', '31348.52')
                ->assertJsonPath('commitments.0.accrued_interest_total', '84.25')
                ->assertJsonPath('commitments.0.balance_adjustment', '0.00');

            $this->assertSame('2026-11-27', $loan->fresh()->loan_baseline_on->toDateString());
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_manual_bank_balance_reconciliation_preserves_initial_principal(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-01-03 12:00:00'));

        try {
            $user = User::factory()->create();
            $token = $user->createToken('test-token')->plainTextToken;
            $loan = Commitment::query()->create([
                'user_id' => $user->id,
                'name' => 'Préstamo reconciliado',
                'type' => 'loan',
                'amount' => '500.00',
                'frequency' => 'monthly',
                'next_due_date' => '2026-01-15',
                'opening_balance' => '10000.00',
                'current_balance' => '10000.00',
                'interest_rate' => '12.000',
                'maturity_date' => '2027-01-15',
                'is_active' => true,
            ]);
            $loan->forceFill(['created_at' => Carbon::parse('2026-01-01 00:00:00')])->saveQuietly();

            $this->artisan('finance:accrue-loan-interest', ['--through' => '2026-01-03'])->assertSuccessful();
            $this->withToken($token)->putJson("/api/v1/commitments/{$loan->id}", [
                'name' => $loan->name,
                'type' => 'loan',
                'amount' => '500.00',
                'frequency' => 'monthly',
                'next_due_date' => '2026-01-15',
                'current_balance' => '10100.00',
                'interest_rate' => '12.000',
            ])->assertOk()
                ->assertJsonPath('data.current_balance', '10100.00')
                ->assertJsonPath('data.maturity_date', '2027-01-15');

            $this->withToken($token)->getJson('/api/v1/commitments?type=loan')
                ->assertOk()
                ->assertJsonPath('commitments.0.opening_balance', '10000.00')
                ->assertJsonPath('commitments.0.accrued_interest_total', '6.58')
                ->assertJsonPath('commitments.0.balance_adjustment', '93.42');
        } finally {
            Carbon::setTestNow();
        }
    }
}