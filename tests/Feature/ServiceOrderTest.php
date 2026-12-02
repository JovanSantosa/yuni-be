<?php

namespace Tests\Feature;

use App\Models\Account;
use App\Models\Customer;
use App\Models\User;
use App\Services\AccountingService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ServiceOrderTest extends TestCase
{
    use RefreshDatabase;

    private function actAsAdmin(): User
    {
        $user = User::factory()->create();
        Sanctum::actingAs($user);

        return $user;
    }

    public function test_flexible_service_order_dp_settlement_cost_adjustment_and_pnl(): void
    {
        $this->actAsAdmin();
        $accounting = app(AccountingService::class);
        $accounting->ensureSystemAccounts();

        $cash330 = Account::where('code', '1001')->firstOrFail();
        $bankAccount = Account::where('code', '1003')->firstOrFail();
        $customer = Customer::create([
            'name' => 'Budi Santoso',
            'phone' => '0988111222',
        ]);

        // 1. Create service order with modal servis 1,000 + DP 1,500 out of 3,500 fee + account password note
        $createRes = $this->postJson('/api/admin/services', [
            'branch' => 'room330',
            'customer_id' => $customer->id,
            'device_type' => 'iPhone 15 Pro Max',
            'imei_or_sn' => '358936950302805',
            'service_description' => 'Ganti LCD Original + Face ID check',
            'account_security_note' => 'PIN: 2580 | iCloud: budi@icloud.com',
            'service_cost' => 1000,
            'cost_account_id' => $cash330->id,
            'service_fee' => 3500,
            'paid_amount' => 1500,
            'payment_method' => 'cash',
            'payment_account_id' => $cash330->id,
            'status' => 'in_progress',
        ])->assertStatus(201);

        $orderId = $createRes->json('data.id');
        $this->assertEquals('partial', $createRes->json('data.payment_status'));
        $this->assertEquals(2000, $createRes->json('data.remaining_balance'));
        $this->assertEquals(2500, $createRes->json('data.estimated_profit'));
        $this->assertEquals('PIN: 2580 | iCloud: budi@icloud.com', $createRes->json('data.account_security_note'));

        // 2. Record settlement payment of 2,000 via Bank Transfer & mark picked_up
        $this->postJson("/api/admin/services/{$orderId}/payments", [
            'amount' => 2000,
            'payment_date' => now()->toDateString(),
            'payment_method' => 'transfer',
            'account_id' => $bankAccount->id,
            'notes' => 'Pelunasan saat ambil HP',
        ])->assertStatus(201)
            ->assertJsonPath('order.payment_status', 'paid')
            ->assertJsonPath('order.remaining_balance', 0);

        // 3. Update service_cost from 1,000 to 1,200 (+200 adjustment journal) & status picked_up
        $this->putJson("/api/admin/services/{$orderId}", [
            'service_cost' => 1200,
            'cost_account_id' => $cash330->id,
            'status' => 'picked_up',
        ])->assertStatus(200)
            ->assertJsonPath('data.status', 'picked_up')
            ->assertJsonPath('data.estimated_profit', 2300);

        // 4. Verify accounting balances & P&L include 4004 service revenue (3,500) and 6004 service expense (1,200)
        $balances = collect($accounting->computeAccountBalances())->keyBy('code');
        $this->assertEquals(300.0, (float) $balances['1001']['balance']); // +1500 DP - 1000 modal - 200 adj
        $this->assertEquals(2000.0, (float) $balances['1003']['balance']); // +2000 settlement
        $this->assertEquals(3500.0, (float) $balances['4004']['balance']); // service revenue
        $this->assertEquals(1200.0, (float) $balances['6004']['balance']); // service cost

        $pnl = $accounting->getProfitAndLoss(now()->startOfMonth()->toDateString(), now()->endOfMonth()->toDateString());
        $this->assertEquals(3500.0, (float) $pnl['revenue']['service_revenue']);
        $this->assertEquals(3500.0, (float) $pnl['revenue']['net_revenue']);
        $this->assertEquals(2300.0, (float) $pnl['net_profit']);

        // 5. Order with payments/cost cannot be deleted; order without financial transactions can be deleted
        $this->deleteJson("/api/admin/services/{$orderId}")->assertStatus(422);

        $emptyOrder = $this->postJson('/api/admin/services', [
            'branch' => 'room281',
            'customer_id' => $customer->id,
            'device_type' => 'Samsung S23',
            'service_description' => 'Cek konektor cas',
            'service_cost' => 0,
            'service_fee' => 0,
            'paid_amount' => 0,
        ])->assertStatus(201);

        $this->deleteJson('/api/admin/services/' . $emptyOrder->json('data.id'))->assertStatus(200);
    }
}
