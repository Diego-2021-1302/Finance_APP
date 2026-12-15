<?php

namespace Tests\Feature;

use App\Models\PiggyBankDeposit;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Tests\TestCase;

class PiggyBankTest extends TestCase
{
    use RefreshDatabase;

    public function test_user_can_deposit_withdraw_and_query_piggy_bank(): void
    {
        $user = User::factory()->create();
        $token = $user->createToken('test-token')->plainTextToken;

        // 1. Initial Deposit $25.00
        $depResponse = $this->withToken($token)->postJson('/api/v1/piggy-bank/deposits', [
            'amount' => '25.00',
            'type' => 'deposit',
            'note' => 'Primer ahorro',
        ]);

        $depResponse->assertCreated();
        $depResponse->assertJsonPath('data.new_balance', '25.00');

        // 2. Query Piggy Bank
        $indexResponse = $this->withToken($token)->getJson('/api/v1/piggy-bank');
        $indexResponse->assertOk();
        $indexResponse->assertJsonPath('data.total_balance', '25.00');
        $indexResponse->assertJsonPath('data.monthly_summary.total_saved', '25.00');

        // 3. Partial Withdrawal $10.00
        $withResponse = $this->withToken($token)->postJson('/api/v1/piggy-bank/deposits', [
            'amount' => '10.00',
            'type' => 'withdrawal',
            'note' => 'Para compra menor',
        ]);
        $withResponse->assertCreated();
        $withResponse->assertJsonPath('data.new_balance', '15.00');

        // 4. Excessive Withdrawal attempt (Attempting $50 when balance is $15) -> 422
        $excessResponse = $this->withToken($token)->postJson('/api/v1/piggy-bank/deposits', [
            'amount' => '50.00',
            'type' => 'withdrawal',
        ]);
        $excessResponse->assertStatus(422);

        // 5. Reset / Empty Alcancía
        $resetResponse = $this->withToken($token)->postJson('/api/v1/piggy-bank/reset');
        $resetResponse->assertOk();
        $resetResponse->assertJsonPath('data.new_balance', '0.00');
    }

    public function test_users_can_share_only_their_piggy_bank_totals_reciprocally(): void
    {
        $owner = User::factory()->create(['name' => 'Ana']);
        $partner = User::factory()->create(['name' => 'Luis']);

        PiggyBankDeposit::create([
            'user_id' => $owner->id,
            'amount' => '40.00',
            'type' => 'deposit',
            'occurred_at' => now(),
        ]);
        PiggyBankDeposit::create([
            'user_id' => $partner->id,
            'amount' => '60.00',
            'type' => 'deposit',
            'occurred_at' => now(),
        ]);

        $ownerToken = $owner->createToken('owner')->plainTextToken;
        $ownerShare = $this->withToken($ownerToken)->getJson('/api/v1/piggy-bank/share');
        $ownerShare->assertOk();
        $code = $ownerShare->json('data.share_code');

        $partnerToken = $partner->createToken('partner')->plainTextToken;
        Auth::forgetGuards();
        $connect = $this->withToken($partnerToken)->postJson('/api/v1/piggy-bank/share/connect', ['code' => $code]);
        $connect->assertOk();
        $connect->assertJsonPath('data.partner.name', 'Ana');
        $connect->assertJsonPath('data.partner_balance', '40.00');
        $connect->assertJsonPath('data.combined_balance', '100.00');

        Auth::forgetGuards();
        $ownerView = $this->withToken($ownerToken)->getJson('/api/v1/piggy-bank/share');
        $ownerView->assertOk();
        $ownerView->assertJsonPath('data.partner.name', 'Luis');
        $ownerView->assertJsonPath('data.partner_balance', '60.00');
        $ownerView->assertJsonPath('data.combined_balance', '100.00');

        Auth::forgetGuards();
        $disconnect = $this->withToken($ownerToken)->deleteJson('/api/v1/piggy-bank/share');
        $disconnect->assertOk();
        $disconnect->assertJsonPath('data.partner', null);
    }
}
