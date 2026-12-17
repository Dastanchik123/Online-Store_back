<?php

namespace Tests\Feature;

use App\Models\CustomerDebt;
use App\Models\DebtContact;
use App\Models\User;
use App\Services\Push\PushNotificationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Напоминание должнику уведомлением в приложении (вместо платного SMS)
class DebtPushReminderTest extends TestCase
{
    use RefreshDatabase;

    private function debt(): CustomerDebt
    {
        $client = User::factory()->create(['role' => 'user', 'name' => 'Айбек']);

        return CustomerDebt::create([
            'user_id' => $client->id, 'total_amount' => 1500, 'paid_amount' => 0,
            'remaining_amount' => 1500, 'due_date' => '2026-12-20', 'status' => 'active',
        ]);
    }

    private function fakePush(int $delivered, bool $enabled = true): \Mockery\MockInterface
    {
        $mock = \Mockery::mock(PushNotificationService::class);
        $mock->shouldReceive('isEnabled')->andReturn($enabled);
        $this->app->instance(PushNotificationService::class, $mock);

        return $mock;
    }

    public function test_default_text_is_sent_and_logged(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $debt = $this->debt();
        $this->fakePush(1)->shouldReceive('sendToUser')->once()
            ->withArgs(fn ($id, $title, $body) => $id === $debt->user_id && str_contains($body, '1 500'))
            ->andReturn(1);

        $this->postJson("/api/collector/debts/{$debt->id}/push")->assertOk();

        $this->assertDatabaseHas('debt_contacts', ['customer_debt_id' => $debt->id, 'type' => 'push']);
    }

    public function test_edited_text_is_used_for_client(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $debt = $this->debt();
        $this->fakePush(1)->shouldReceive('sendToUser')->once()
            ->withArgs(fn ($id, $title, $body) => $body === 'Айбек, занесите, пожалуйста, 500 сом')
            ->andReturn(1);

        $this->postJson("/api/collector/clients/{$debt->user_id}/push", ['text' => 'Айбек, занесите, пожалуйста, 500 сом'])
            ->assertOk()->assertJsonPath('text', 'Айбек, занесите, пожалуйста, 500 сом');
    }

    public function test_client_without_app_gets_clear_error_and_no_log(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $debt = $this->debt();
        $this->fakePush(0)->shouldReceive('sendToUser')->once()->andReturn(0);

        $this->postJson("/api/collector/debts/{$debt->id}/push")->assertStatus(422);

        $this->assertSame(0, DebtContact::where('type', 'push')->count());
    }

    public function test_cooldown_and_default_text_endpoint(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $debt = $this->debt();
        $this->fakePush(1)->shouldReceive('sendToUser')->once()->andReturn(1);

        $this->postJson("/api/collector/debts/{$debt->id}/push")->assertOk();
        $this->postJson("/api/collector/debts/{$debt->id}/push")->assertStatus(422);

        $text = $this->getJson("/api/collector/clients/{$debt->user_id}/reminder-text")->assertOk()->json('text');
        $this->assertStringContainsString('Айбек', $text);
        $this->assertStringContainsString('1 500', $text);
    }

    public function test_push_status_depends_on_client_devices(): void
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $debt = $this->debt();
        $this->fakePush(1);

        $this->getJson("/api/collector/clients/{$debt->user_id}/push-status")->assertOk()->assertJson(['available' => false]);

        \App\Models\PushToken::create(['user_id' => $debt->user_id, 'token' => 'tok', 'platform' => 'android']);
        $this->getJson("/api/collector/clients/{$debt->user_id}/push-status")->assertOk()->assertJson(['available' => true]);
    }
}
