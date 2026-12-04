<?php

namespace Tests\Feature;

use App\Models\FinancialTransaction;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FinancesPermissionTest extends TestCase
{
    use RefreshDatabase;

    private function managerWith(?string $permission): User
    {
        if ($permission) {
            RolePermission::create(['role' => 'manager', 'permission' => $permission]);
        }

        return User::factory()->create(['role' => 'manager']);
    }

    public function test_manager_with_finances_view_can_read_finances_and_balances(): void
    {
        $manager = $this->managerWith('finances.view');

        $this->actingAs($manager)->getJson('/api/finances')->assertOk();
        $this->actingAs($manager)->getJson('/api/finances/balances')->assertOk();
    }

    public function test_manager_with_finances_view_cannot_write(): void
    {
        $manager = $this->managerWith('finances.view');
        $tx = FinancialTransaction::create([
            'type' => 'expense', 'amount' => 50, 'payment_method' => 'cash', 'category' => 'rent',
        ]);

        $this->actingAs($manager)->postJson('/api/finances', [
            'type' => 'expense', 'amount' => 10, 'payment_method' => 'cash', 'category' => 'rent',
        ])->assertStatus(403);

        $this->actingAs($manager)->putJson("/api/finances/{$tx->id}", [
            'type' => 'expense', 'amount' => 99, 'payment_method' => 'cash', 'category' => 'rent',
            'reason' => 'Попытка правки',
        ])->assertStatus(403);

        $this->actingAs($manager)->deleteJson("/api/finances/{$tx->id}", ['reason' => 'Попытка удаления'])
            ->assertStatus(403);
    }

    public function test_manager_without_permission_is_forbidden(): void
    {
        $manager = $this->managerWith(null);

        $this->actingAs($manager)->getJson('/api/finances')->assertStatus(403);
        $this->actingAs($manager)->getJson('/api/finances/balances')->assertStatus(403);
    }

    public function test_balances_match_cash_and_bank_formula(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        FinancialTransaction::create(['type' => 'income', 'amount' => 100, 'payment_method' => 'cash', 'category' => 'other']);
        FinancialTransaction::create(['type' => 'expense', 'amount' => 30, 'payment_method' => 'cash', 'category' => 'rent']);
        FinancialTransaction::create(['type' => 'income', 'amount' => 200, 'payment_method' => 'bank', 'category' => 'other']);
        FinancialTransaction::create(['type' => 'expense', 'amount' => 50, 'payment_method' => 'qr', 'category' => 'rent']);

        $this->actingAs($admin)->getJson('/api/finances/balances')
            ->assertOk()
            ->assertJson(['cash_balance' => 70, 'bank_balance' => 150]);
    }
}
