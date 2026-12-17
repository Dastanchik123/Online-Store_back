<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\RateLimiter;
use Tests\TestCase;

class LoginBruteForceTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        // Проверяем именно блокировку в контроллере, а не общий throttle по IP.
        $this->withoutMiddleware(ThrottleRequests::class);
    }

    private function admin(): User
    {
        return User::factory()->create([
            'email'    => 'boss@example.com',
            'password' => Hash::make('right-password'),
        ]);
    }

    public function test_five_wrong_passwords_lock_login_even_for_correct_password()
    {
        $this->admin();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['email' => 'boss@example.com', 'password' => 'wrong'])
                ->assertStatus(422);
        }

        $this->postJson('/api/login', ['email' => 'boss@example.com', 'password' => 'right-password'])
            ->assertStatus(429)
            ->assertJsonStructure(['message', 'retry_after']);
    }

    public function test_success_resets_failure_counter()
    {
        $this->admin();

        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/login', ['email' => 'boss@example.com', 'password' => 'wrong'])->assertStatus(422);
        }
        $this->postJson('/api/login', ['email' => 'boss@example.com', 'password' => 'right-password'])
            ->assertOk()->assertJsonStructure(['token']);

        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/login', ['email' => 'boss@example.com', 'password' => 'wrong'])->assertStatus(422);
        }
        $this->postJson('/api/login', ['email' => 'boss@example.com', 'password' => 'right-password'])->assertOk();
    }

    public function test_lock_is_per_email()
    {
        $this->admin();

        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['email' => 'other@example.com', 'password' => 'wrong'])->assertStatus(422);
        }

        $this->postJson('/api/login', ['email' => 'boss@example.com', 'password' => 'right-password'])->assertOk();
    }
}
