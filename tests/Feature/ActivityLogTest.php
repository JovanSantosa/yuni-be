<?php

namespace Tests\Feature;

use App\Models\ActivityLog;
use App\Models\Customer;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class ActivityLogTest extends TestCase
{
    use RefreshDatabase;

    public function test_activity_logs_record_auth_and_model_actions_with_sensitive_masking(): void
    {
        $user = User::factory()->create([
            'name' => 'Admin Audit',
            'email' => 'audit@yunicounter.com',
            'password' => Hash::make('secret123'),
        ]);

        // Failed login attempt
        $this->postJson('/api/login', [
            'email' => 'audit@yunicounter.com',
            'password' => 'wrongpass',
        ])->assertStatus(422);

        $this->assertDatabaseHas('activity_logs', [
            'module' => 'auth',
            'action' => 'login_failed',
            'subject_label' => 'audit@yunicounter.com',
        ]);

        // Successful login
        $this->postJson('/api/login', [
            'email' => 'audit@yunicounter.com',
            'password' => 'secret123',
        ])->assertStatus(200);

        $this->assertDatabaseHas('activity_logs', [
            'module' => 'auth',
            'action' => 'login',
            'user_id' => $user->id,
        ]);

        // Act as user for customer & service order actions
        Sanctum::actingAs($user);

        $cust = Customer::create([
            'name' => 'Siti Aminah',
            'phone' => '0988777666',
        ]);

        $srvRes = $this->postJson('/api/admin/services', [
            'branch' => 'room330',
            'customer_id' => $cust->id,
            'device_type' => 'iPhone 14',
            'service_description' => 'Ganti LCD',
            'account_security_note' => 'PIN: 998877',
            'service_fee' => 2500,
            'paid_amount' => 0,
        ])->assertStatus(201);

        $orderId = $srvRes->json('data.id');

        $this->putJson("/api/admin/services/{$orderId}", [
            'status' => 'completed',
        ])->assertStatus(200);

        // Verify sensitive note is masked in activity log properties
        $serviceCreateLog = ActivityLog::where('module', 'services')
            ->where('action', 'created')
            ->where('subject_id', $orderId)
            ->firstOrFail();

        $this->assertSame('***', $serviceCreateLog->properties['new']['account_security_note']);

        $this->assertDatabaseHas('activity_logs', [
            'module' => 'services',
            'action' => 'status_changed',
            'subject_id' => $orderId,
        ]);

        // Query API with filter & pagination
        $this->getJson('/api/admin/activity-logs?module=services&per_page=10')
            ->assertStatus(200)
            ->assertJsonPath('summary.retention_months', 6)
            ->assertJsonCount(2, 'data');
    }

    public function test_activity_logs_older_than_six_months_are_pruned(): void
    {
        $oldLog = ActivityLog::create([
            'actor_name' => 'Old Admin',
            'module' => 'auth',
            'action' => 'login',
            'description' => 'Old login log',
            'created_at' => now()->subMonths(6)->subDay(),
        ]);

        $recentLog = ActivityLog::create([
            'actor_name' => 'Current Admin',
            'module' => 'auth',
            'action' => 'login',
            'description' => 'Recent login log',
            'created_at' => now()->subDays(10),
        ]);

        $this->artisan('model:prune', [
            '--model' => [ActivityLog::class],
        ])->assertSuccessful();

        $this->assertDatabaseMissing('activity_logs', ['id' => $oldLog->id]);
        $this->assertDatabaseHas('activity_logs', ['id' => $recentLog->id]);
    }
}
