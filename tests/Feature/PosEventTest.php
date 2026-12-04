<?php

namespace Tests\Feature;

use App\Models\PosEvent;
use App\Models\RolePermission;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

class PosEventTest extends TestCase
{
    use RefreshDatabase;

    private function cashier(): User
    {
        RolePermission::firstOrCreate(['role' => 'cashier', 'permission' => 'cashier.access']);

        return User::factory()->create(['role' => 'cashier']);
    }

    private function event(array $overrides = []): array
    {
        return array_merge([
            'uuid'        => (string) Str::uuid(),
            'type'        => 'cart_cleared',
            'register'    => 'web',
            'amount'      => 615,
            'items'       => [['name' => 'Цемент', 'sku' => '1001', 'quantity' => 1, 'price' => 520]],
            'occurred_at' => now()->subMinute()->toIso8601String(),
        ], $overrides);
    }

    public function test_cashier_writes_events_and_resending_does_not_duplicate()
    {
        $cashier = $this->cashier();
        $event = $this->event();

        foreach ([1, 2] as $attempt) {
            $this->actingAs($cashier)->postJson('/api/pos/events', ['events' => [$event]])
                ->assertOk()
                ->assertJson(['accepted' => [$event['uuid']]]);
        }

        $this->assertEquals(1, PosEvent::count());
        $saved = PosEvent::first();
        $this->assertEquals($cashier->id, $saved->user_id);
        $this->assertEquals(615.0, $saved->amount);
        $this->assertEquals('Цемент', $saved->items[0]['name']);
    }

    public function test_invalid_event_is_acknowledged_but_not_stored()
    {
        $bad = $this->event(['type' => 'something_else']);
        $good = $this->event();

        $this->actingAs($this->cashier())->postJson('/api/pos/events', ['events' => [$bad, $good]])
            ->assertOk()
            ->assertJson(['accepted' => [$bad['uuid'], $good['uuid']]]);

        $this->assertEquals(1, PosEvent::count());
    }

    public function test_queued_event_keeps_its_author_and_remembers_sender()
    {
        $author = $this->cashier();
        $sender = $this->cashier();
        $buyer = User::factory()->create(['role' => 'user']);

        $this->actingAs($sender)->postJson('/api/pos/events', ['events' => [
            $this->event(['actor_id' => $author->id]),
            // покупателя автором записать нельзя
            $this->event(['actor_id' => $buyer->id]),
        ]])->assertOk();

        $this->assertEquals([$author->id, $sender->id], PosEvent::orderBy('id')->pluck('user_id')->all());
        $this->assertEquals([$sender->id, $sender->id], PosEvent::pluck('sent_by')->all());
    }

    public function test_only_admin_reads_the_journal()
    {
        $cashier = $this->cashier();
        $this->actingAs($cashier)->getJson('/api/pos/events')->assertStatus(403);

        $customer = User::factory()->create(['role' => 'user']);
        $this->actingAs($customer)->postJson('/api/pos/events', ['events' => [$this->event()]])->assertStatus(403);
    }

    public function test_admin_sees_totals_and_held_receipts_that_never_came_back()
    {
        $cashier = $this->cashier();
        $this->actingAs($cashier)->postJson('/api/pos/events', ['events' => [
            $this->event(['type' => 'receipt_held', 'receipt_uid' => 'a', 'amount' => 100]),
            $this->event(['type' => 'receipt_restored', 'receipt_uid' => 'a', 'amount' => 100]),
            $this->event(['type' => 'receipt_held', 'receipt_uid' => 'b', 'amount' => 250]),
            $this->event(['type' => 'line_removed', 'amount' => 40]),
            $this->event(['type' => 'line_removed', 'amount' => 60]),
        ]])->assertOk();

        $response = $this->actingAs(User::factory()->create(['role' => 'admin']))
            ->getJson('/api/pos/events?type=receipt_held&date_from=' . now()->subDay()->toDateString());

        $response->assertOk()
            ->assertJsonPath('open_held.count', 1)
            ->assertJsonPath('open_held.amount', 250)
            ->assertJsonPath('events.total', 2)
            ->assertJsonPath('cashiers.0.id', $cashier->id);

        $states = collect($response->json('events.data'))->pluck('held_state', 'receipt_uid')->all();
        $this->assertEquals(['b' => 'open', 'a' => 'restored'], $states);

        $removed = collect($response->json('summary'))->firstWhere('type', 'line_removed');
        $this->assertEquals(2, $removed['count']);
        $this->assertEquals(100, $removed['amount']);
    }
}
