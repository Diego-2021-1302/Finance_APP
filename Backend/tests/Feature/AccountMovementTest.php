<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\DebtBalanceMovement;
use App\Models\Expense;
use App\Models\FinancialTransaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AccountMovementTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_create_savings_checking_and_cash_accounts(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token')->plainTextToken;

        // 1. Savings
        $this->withToken($token)->postJson('/api/v1/accounts', [
            'name' => 'Cuenta Ahorro Popular',
            'type' => 'savings',
            'currency' => 'DOP',
            'opening_balance' => '15000.00',
        ])->assertCreated();

        // 2. Checking
        $this->withToken($token)->postJson('/api/v1/accounts', [
            'name' => 'Cuenta Corriente BHD',
            'type' => 'checking',
            'currency' => 'DOP',
            'opening_balance' => '5000.00',
        ])->assertCreated();

        // 3. Cash
        $this->withToken($token)->postJson('/api/v1/accounts', [
            'name' => 'Efectivo Personal',
            'type' => 'cash',
            'currency' => 'DOP',
            'opening_balance' => '2000.00',
        ])->assertCreated();

        $this->assertDatabaseCount('accounts', 3);
        $this->assertEquals('22000.00', FinancialTransaction::where('user_id', $user->id)->sum('amount'));
    }

    public function test_user_can_update_and_delete_or_archive_account(): void
    {
        $user = User::factory()->create();
        $account = Account::create([
            'user_id' => $user->id,
            'name' => 'Cuenta Vieja',
            'type' => 'checking',
            'currency' => 'DOP',
            'is_active' => true,
            'approved_credit_limit' => '50000.00',
            'authorized_overdraft_limit' => '10000.00',
            'limit_status' => 'confirmed',
        ]);
        $token = $user->createToken('test-token')->plainTextToken;

        // Update account
        $updateResponse = $this->withToken($token)->putJson("/api/v1/accounts/{$account->id}", [
            'name' => 'Cuenta Principal Editada',
            'institution' => 'Banco Banreservas',
            'type' => 'savings',
        ]);
        $updateResponse->assertOk()
            ->assertJsonPath('data.name', 'Cuenta Principal Editada')
            ->assertJsonPath('data.institution', 'Banco Banreservas');

        // Delete account without transactions (hard delete)
        $deleteResponse = $this->withToken($token)->deleteJson("/api/v1/accounts/{$account->id}");
        $deleteResponse->assertOk()
            ->assertJsonPath('data.deleted', true);

        $this->assertDatabaseMissing('accounts', ['id' => $account->id]);
    }

    public function test_credit_card_account_is_read_only_from_accounts_endpoints(): void
    {
        $user = User::factory()->create();
        $account = Account::create([
            'user_id' => $user->id,
            'name' => 'Visa vinculada',
            'type' => 'credit_card',
            'currency' => 'DOP',
            'is_active' => true,
        ]);
        $token = $user->createToken('test-token')->plainTextToken;

        $this->withToken($token)->putJson("/api/v1/accounts/{$account->id}", [
            'name' => 'Visa editada',
            'institution' => 'Banco Popular',
            'type' => 'checking',
        ])->assertUnprocessable();

        $this->withToken($token)->deleteJson("/api/v1/accounts/{$account->id}")->assertUnprocessable();
        $this->withToken($token)->postJson("/api/v1/accounts/{$account->id}/archive")->assertUnprocessable();
        $this->withToken($token)->postJson("/api/v1/accounts/{$account->id}/deposit", [
            'amount' => '100.00',
            'description' => 'Depósito manual',
            'occurred_at' => now()->toDateString(),
        ])->assertUnprocessable();
        $this->withToken($token)->postJson("/api/v1/accounts/{$account->id}/reconcile", [
            'target_balance' => '100.00',
            'reason' => 'Ajuste manual',
        ])->assertUnprocessable();
        $this->withToken($token)->postJson('/api/v1/accounts', [
            'name' => 'Tarjeta huérfana',
            'type' => 'credit_card',
            'currency' => 'DOP',
            'opening_balance' => '0.00',
        ])->assertUnprocessable();

        $this->assertDatabaseHas('accounts', [
            'id' => $account->id,
            'name' => 'Visa vinculada',
            'type' => 'credit_card',
            'is_active' => true,
        ]);
        $this->assertDatabaseMissing('transactions', [
            'account_id' => $account->id,
            'kind' => 'account_deposit',
        ]);
    }

    public function test_user_can_record_direct_expense(): void
    {
        $user = User::factory()->create();
        $account = Account::create([
            'user_id' => $user->id,
            'name' => 'Cuenta Ahorros',
            'type' => 'savings',
            'currency' => 'DOP',
            'is_active' => true,
        ]);
        FinancialTransaction::create([
            'user_id' => $user->id,
            'account_id' => $account->id,
            'description' => 'Balance inicial',
            'amount' => '5000.00',
            'occurred_at' => now(),
            'kind' => 'account_opening',
        ]);
        $token = $user->createToken('test-token')->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/v1/expenses', [
            'account_id' => $account->id,
            'category' => 'Combustible',
            'amount' => '2000.00',
            'occurred_at' => now()->toDateString(),
            'description' => 'Gasolina para vehículo',
            'idempotency_key' => '123e4567-e89b-12d3-a456-426614174999',
        ]);

        $response->assertCreated();
        $this->assertDatabaseHas('expenses', [
            'user_id' => $user->id,
            'amount' => '2000.00',
            'category' => 'Combustible',
        ]);

        $this->assertEquals('3000.00', (string) FinancialTransaction::where('account_id', $account->id)->sum('amount'));
    }

    public function test_expense_category_summary_is_monthly_user_scoped_and_sorted_by_amount(): void
    {
        $user = User::factory()->create();
        $account = Account::create([
            'user_id' => $user->id,
            'name' => 'Cuenta corriente',
            'type' => 'checking',
            'currency' => 'DOP',
            'is_active' => true,
        ]);
        foreach ([
            ['category' => 'Alimentación', 'amount' => '120.00', 'date' => '2026-12-01', 'key' => '123e4567-e89b-12d3-a456-426614174101'],
            ['category' => 'Transporte', 'amount' => '300.00', 'date' => '2026-12-01', 'key' => '123e4567-e89b-12d3-a456-426614174102'],
            ['category' => 'Alimentación', 'amount' => '80.00', 'date' => '2026-12-01', 'key' => '123e4567-e89b-12d3-a456-426614174103'],
            ['category' => 'Salud', 'amount' => '900.00', 'date' => '2026-11-30', 'key' => '123e4567-e89b-12d3-a456-426614174104'],
        ] as $item) {
            Expense::query()->create([
                'user_id' => $user->id,
                'account_id' => $account->id,
                'category' => $item['category'],
                'amount' => $item['amount'],
                'occurred_at' => $item['date'],
                'description' => $item['category'],
                'idempotency_key' => $item['key'],
            ]);
        }

        $otherUser = User::factory()->create();
        $otherAccount = Account::create([
            'user_id' => $otherUser->id,
            'name' => 'Otra cuenta',
            'type' => 'checking',
            'currency' => 'DOP',
            'is_active' => true,
        ]);
        Expense::query()->create([
            'user_id' => $otherUser->id,
            'account_id' => $otherAccount->id,
            'category' => 'Alquiler',
            'amount' => '5000.00',
            'occurred_at' => '2026-12-01',
            'description' => 'Gasto de otro usuario',
            'idempotency_key' => '123e4567-e89b-12d3-a456-426614174105',
        ]);

        $token = $user->createToken('test-token')->plainTextToken;
        $this->withToken($token)->getJson('/api/v1/expenses/category-summary?from=2026-12-01&to=2026-12-01')
            ->assertOk()
            ->assertJsonPath('data.total', '500.00')
            ->assertJsonPath('data.categories.0.category', 'Transporte')
            ->assertJsonPath('data.categories.0.total', '300.00')
            ->assertJsonPath('data.categories.1.category', 'Alimentación')
            ->assertJsonPath('data.categories.1.total', '200.00');
    }

    public function test_credit_card_expense_updates_debt_balance(): void
    {
        $user = User::factory()->create();
        $account = Account::create([
            'user_id' => $user->id,
            'name' => 'Tarjeta principal',
            'type' => 'credit_card',
            'currency' => 'DOP',
            'is_active' => true,
            'approved_credit_limit' => '50000.00',
            'authorized_overdraft_limit' => '10000.00',
            'limit_status' => 'confirmed',
        ]);
        $token = $user->createToken('test-token')->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/v1/expenses', [
            'account_id' => $account->id,
            'category' => 'Compras',
            'amount' => '1200.00',
            'occurred_at' => now()->toDateString(),
            'description' => 'Compra con tarjeta',
            'idempotency_key' => '123e4567-e89b-12d3-a456-426614174998',
        ]);
        $response->assertCreated();

        $this->assertDatabaseHas('debts', [
            'user_id' => $user->id,
            'account_id' => $account->id,
            'outstanding_amount' => '1200.00',
            'minimum_payment' => '0.00',
            'minimum_payment_confirmed' => false,
        ]);
        $this->assertDatabaseHas('debt_balance_movements', [
            'user_id' => $user->id,
            'account_id' => $account->id,
            'kind' => 'increase',
            'delta' => '1200.00',
        ]);

        $expenseId = $response->json('data.id');
        $this->withToken($token)->putJson("/api/v1/expenses/{$expenseId}", [
            'account_id' => $account->id,
            'category' => 'Compras',
            'amount' => '1500.00',
            'occurred_at' => now()->toDateString(),
            'description' => 'Compra editada con tarjeta',
        ])->assertOk();
        $debtId = \App\Models\Debt::query()->where('account_id', $account->id)->value('id');
        $this->assertSame('1500.00', (string) \App\Models\Debt::query()->findOrFail($debtId)->outstanding_amount);
        $this->assertSame('1500.00', (string) DebtBalanceMovement::query()->where('debt_id', $debtId)->sum('delta'));

        $this->withToken($token)->deleteJson("/api/v1/expenses/{$expenseId}")->assertOk();
        $this->assertSame('0.00', (string) \App\Models\Debt::query()->findOrFail($debtId)->outstanding_amount);
        $this->assertSame('0.00', (string) DebtBalanceMovement::query()->where('debt_id', $debtId)->sum('delta'));
    }

    public function test_internal_transfer_does_not_alter_total_user_wealth(): void
    {
        $user = User::factory()->create();
        $acc1 = Account::create(['user_id' => $user->id, 'name' => 'Ahorros', 'type' => 'savings', 'currency' => 'DOP', 'is_active' => true]);
        $acc2 = Account::create(['user_id' => $user->id, 'name' => 'Efectivo', 'type' => 'cash', 'currency' => 'DOP', 'is_active' => true]);

        // Opening balance: Acc1 = 20000, Acc2 = 5000 (Total = 25000)
        FinancialTransaction::create(['user_id' => $user->id, 'account_id' => $acc1->id, 'description' => 'Apertura', 'amount' => '20000.00', 'occurred_at' => now(), 'kind' => 'account_opening']);
        FinancialTransaction::create(['user_id' => $user->id, 'account_id' => $acc2->id, 'description' => 'Apertura', 'amount' => '5000.00', 'occurred_at' => now(), 'kind' => 'account_opening']);

        $token = $user->createToken('test-token')->plainTextToken;

        // Transfer 3000 from Acc1 to Acc2
        $response = $this->withToken($token)->postJson('/api/v1/transfers', [
            'source_account_id' => $acc1->id,
            'destination_account_id' => $acc2->id,
            'amount' => '3000.00',
            'transferred_at' => now()->toDateString(),
            'notes' => 'Retiro para efectivo',
            'idempotency_key' => '123e4567-e89b-12d3-a456-426614174888',
        ]);

        $response->assertCreated();

        // Acc1 balance = 17000, Acc2 balance = 8000
        $this->assertEquals('17000.00', FinancialTransaction::where('account_id', $acc1->id)->sum('amount'));
        $this->assertEquals('8000.00', FinancialTransaction::where('account_id', $acc2->id)->sum('amount'));

        // Total user wealth remains exactly 25000.00
        $totalWealth = FinancialTransaction::where('user_id', $user->id)->sum('amount');
        $this->assertEquals('25000.00', $totalWealth);
    }

    public function test_user_cannot_record_expense_with_insufficient_funds(): void
    {
        $user = User::factory()->create();
        $account = Account::create(['user_id' => $user->id, 'name' => 'Ahorros', 'type' => 'savings', 'currency' => 'DOP', 'is_active' => true]);
        FinancialTransaction::create(['user_id' => $user->id, 'account_id' => $account->id, 'description' => 'Depósito', 'amount' => '500.00', 'occurred_at' => now(), 'kind' => 'account_opening']);
        $token = $user->createToken('test-token')->plainTextToken;

        $response = $this->withToken($token)->postJson('/api/v1/expenses', [
            'account_id' => $account->id,
            'category' => 'Alimentación',
            'amount' => '1500.00',
            'occurred_at' => now()->toDateString(),
            'description' => 'Supermercado grande',
            'idempotency_key' => '123e4567-e89b-12d3-a456-426614174777',
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('error.code', 'VALIDATION_ERROR');
    }

    public function test_user_can_update_and_delete_income(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token')->plainTextToken;

        $createResp = $this->withToken($token)->postJson('/api/v1/incomes', [
            'source' => 'Trabajo freelance',
            'amount' => '10000.00',
            'expected_date' => now()->toDateString(),
        ])->assertCreated();

        $incomeId = $createResp->json('data.id');

        $this->withToken($token)->putJson("/api/v1/incomes/{$incomeId}", [
            'source' => 'Trabajo freelance actualizado',
            'amount' => '12000.00',
            'expected_date' => now()->toDateString(),
        ])->assertOk()->assertJsonPath('data.source', 'Trabajo freelance actualizado');

        $this->withToken($token)->deleteJson("/api/v1/incomes/{$incomeId}")->assertOk();
        $this->assertDatabaseMissing('incomes', ['id' => $incomeId]);
    }

    public function test_user_can_update_and_delete_expense(): void
    {
        $user = User::factory()->create();
        $account = Account::create(['user_id' => $user->id, 'name' => 'Corriente', 'type' => 'checking', 'currency' => 'DOP', 'is_active' => true]);
        FinancialTransaction::create(['user_id' => $user->id, 'account_id' => $account->id, 'description' => 'Fondo inicial', 'amount' => '10000.00', 'occurred_at' => now(), 'kind' => 'account_opening']);
        $token = $user->createToken('test-token')->plainTextToken;

        $createResp = $this->withToken($token)->postJson('/api/v1/expenses', [
            'account_id' => $account->id,
            'category' => 'Combustible',
            'amount' => '2000.00',
            'occurred_at' => now()->toDateString(),
            'description' => 'Gasolina',
            'idempotency_key' => '123e4567-e89b-12d3-a456-426614174666',
        ])->assertCreated();

        $expenseId = $createResp->json('data.id');

        $this->withToken($token)->putJson("/api/v1/expenses/{$expenseId}", [
            'account_id' => $account->id,
            'category' => 'Combustible',
            'amount' => '2500.00',
            'occurred_at' => now()->toDateString(),
            'description' => 'Gasolina Premium',
        ])->assertOk()->assertJsonPath('data.description', 'Gasolina Premium');

        $this->withToken($token)->deleteJson("/api/v1/expenses/{$expenseId}")->assertOk();
        $this->assertDatabaseMissing('expenses', ['id' => $expenseId]);
    }
}
