<?php

namespace Tests\Feature;

use App\Models\PosTerminal;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\RateLimiter;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\TestCase;

class PosStaffLoginTest extends TestCase
{
    use RefreshDatabase;

    private string $terminalSecret = 'test-terminal-secret';
    private PosTerminal $terminal;

    protected function setUp(): void
    {
        parent::setUp();
        RateLimiter::clear('pos-badge-login:' . User::staffCredentialHash('EMP-0001'));

        $this->terminal = PosTerminal::create([
            'name'       => 'Касса 1',
            'token_hash' => hash('sha256', $this->terminalSecret),
        ]);
    }

    private function cashier(array $permissions = ['pos.access'], string $badge = 'EMP-0001', string $pin = '4821'): User
    {
        RolePermission::where('role', 'cashier')->delete();
        foreach ($permissions as $permission) {
            RolePermission::create(['role' => 'cashier', 'permission' => $permission]);
        }

        return User::factory()->create([
            'role'            => 'cashier',
            'badge_code_hash' => User::staffCredentialHash($badge),
            'staff_pin_hash'  => User::staffCredentialHash($pin),
        ]);
    }

    private function login(array $body, ?string $secret = null)
    {
        return $this->withHeader('X-Pos-Terminal', $secret ?? $this->terminalSecret)
            ->postJson('/api/pos/staff-login', $body);
    }

    public function test_badge_and_pin_give_a_working_token()
    {
        $cashier = $this->cashier();

        $response = $this->login(['badge' => 'EMP-0001', 'pin' => '4821']);

        $response->assertOk()
            ->assertJsonPath('user.id', $cashier->id)
            ->assertJsonPath('terminal.name', 'Касса 1');
        $token = $response->json('token');
        $this->assertNotEmpty($token);

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/user')
            ->assertOk()
            ->assertJsonPath('id', $cashier->id);

    }

    public function test_badge_login_expires_after_a_shift()
    {
        $this->cashier();
        $token = $this->login(['badge' => 'EMP-0001', 'pin' => '4821'])->json('token');

        $this->travel(13)->hours();
        $this->app['auth']->forgetGuards();

        $this->withHeader('Authorization', "Bearer {$token}")
            ->getJson('/api/user')
            ->assertStatus(401);
    }

    public function test_wrong_pin_and_unknown_badge_get_the_same_answer()
    {
        $this->cashier();

        $wrongPin = $this->login(['badge' => 'EMP-0001', 'pin' => '0000']);
        $unknown  = $this->login(['badge' => 'EMP-9999', 'pin' => '4821']);

        $wrongPin->assertStatus(422);
        $unknown->assertStatus(422);
        $this->assertSame($wrongPin->json('message'), $unknown->json('message'));
    }

    public function test_pin_alone_of_another_employee_does_not_log_in()
    {
        $this->cashier();
        User::factory()->create([
            'role'            => 'cashier',
            'badge_code_hash' => User::staffCredentialHash('EMP-0002'),
            'staff_pin_hash'  => User::staffCredentialHash('7777'),
        ]);

        // Бейдж первого + PIN второго — не вход
        $this->login(['badge' => 'EMP-0001', 'pin' => '7777'])->assertStatus(422);
    }

    public function test_badge_is_locked_after_five_wrong_pins()
    {
        $this->cashier();

        for ($i = 0; $i < 5; $i++) {
            $this->login(['badge' => 'EMP-0001', 'pin' => '000' . $i])->assertStatus(422);
        }

        // Даже верный PIN не пускает, пока бейдж заблокирован
        $this->login(['badge' => 'EMP-0001', 'pin' => '4821'])->assertStatus(429);
    }

    public function test_unregistered_or_revoked_terminal_is_rejected()
    {
        $this->cashier();

        $this->login(['badge' => 'EMP-0001', 'pin' => '4821'], 'other-secret')->assertStatus(401);
        $this->postJson('/api/pos/staff-login', ['badge' => 'EMP-0001', 'pin' => '4821'])->assertStatus(401);

        $this->terminal->update(['revoked_at' => now()]);
        $this->login(['badge' => 'EMP-0001', 'pin' => '4821'])->assertStatus(401);
    }

    public function test_employee_without_pos_access_is_refused()
    {
        $this->cashier(['orders.view']);

        $this->login(['badge' => 'EMP-0001', 'pin' => '4821'])->assertStatus(403);
    }

    public function test_next_cashier_closes_previous_login_on_same_terminal()
    {
        $this->cashier();
        User::factory()->create([
            'role'            => 'cashier',
            'badge_code_hash' => User::staffCredentialHash('EMP-0002'),
            'staff_pin_hash'  => User::staffCredentialHash('7777'),
        ]);

        $this->login(['badge' => 'EMP-0001', 'pin' => '4821'])->assertOk();
        $this->login(['badge' => 'EMP-0002', 'pin' => '7777'])->assertOk();

        $this->assertSame(1, PersonalAccessToken::where('name', 'pos-badge:' . $this->terminal->id)->count());
    }

    public function test_only_admin_registers_and_revokes_terminals()
    {
        $cashier = $this->cashier();
        $this->actingAs($cashier, 'sanctum')
            ->postJson('/api/pos/terminals', ['name' => 'Касса 2'])
            ->assertStatus(403);

        $admin    = User::factory()->create(['role' => 'admin']);
        $response = $this->actingAs($admin, 'sanctum')
            ->postJson('/api/pos/terminals', ['name' => 'Касса 2'])
            ->assertCreated();

        $secret   = $response->json('terminal_token');
        $terminal = PosTerminal::findOrFail($response->json('terminal.id'));
        $this->assertSame(hash('sha256', $secret), $terminal->token_hash);

        $this->login(['badge' => 'EMP-0001', 'pin' => '4821'], $secret)->assertOk();

        $this->actingAs($admin, 'sanctum')
            ->postJson("/api/pos/terminals/{$terminal->id}/revoke")
            ->assertOk();

        $this->assertSame(0, PersonalAccessToken::where('name', 'pos-badge:' . $terminal->id)->count());
    }
}
