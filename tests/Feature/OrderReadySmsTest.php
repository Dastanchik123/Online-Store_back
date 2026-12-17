<?php

namespace Tests\Feature;

use App\Contracts\SmsSender;
use App\Events\OrderStatusUpdated;
use App\Listeners\SendOrderReadySms;
use App\Models\Order;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class OrderReadySmsTest extends TestCase
{
    use RefreshDatabase;

    private function sender(): object
    {
        return new class implements SmsSender {
            public array $sent = [];
            public bool $fail = false;

            public function send(string $phone, string $text): void
            {
                if ($this->fail) {
                    throw new \RuntimeException('gateway down');
                }
                $this->sent[] = [$phone, $text];
            }
        };
    }

    private function order(string $channel = 'online', ?string $phone = '+996555123456'): Order
    {
        $user = User::create(['name' => 'Айбек', 'phone' => $phone, 'role' => 'user', 'password' => bcrypt('x')]);
        $id = DB::table('orders')->insertGetId([
            'user_id' => $user->id, 'order_number' => 'ORD-SMS1', 'status' => 'pending', 'channel' => $channel,
            'subtotal' => 100, 'total' => 100, 'created_at' => now(), 'updated_at' => now(),
        ]);

        return Order::find($id);
    }

    private function changeStatus(object $sms, Order $order, string $status): void
    {
        $order->update(['status' => $status]);
        (new SendOrderReadySms($sms))->handle(new OrderStatusUpdated($order));
    }

    public function test_sms_is_sent_when_online_order_is_assembled()
    {
        $sms = $this->sender();
        $this->changeStatus($sms, $this->order(), 'shipped');

        $this->assertCount(1, $sms->sent);
        $this->assertStringContainsString('ORD-SMS1', $sms->sent[0][1]);
    }

    // Через настоящий запрос персонала: контроллер после смены статуса
    // сохраняет заказ ещё раз (shipped_at), и прежняя проверка
    // wasChanged('status') молча пропускала SMS
    public function test_sms_is_sent_when_staff_marks_order_assembled_via_api()
    {
        $sms = $this->sender();
        $this->app->instance(SmsSender::class, $sms);

        $order = $this->order();
        DB::table('orders')->where('id', $order->id)->update(['status' => 'processing']);
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->putJson("/api/orders/{$order->id}", ['status' => 'shipped'])->assertOk();

        $this->assertSame('shipped', $order->fresh()->status);
        $this->assertNotNull($order->fresh()->shipped_at);
        $this->assertCount(1, $sms->sent);
        $this->assertSame('+996555123456', $sms->sent[0][0]);

        // Повторное сохранение без смены статуса — второй SMS нет
        $this->actingAs($admin)->putJson("/api/orders/{$order->id}", ['notes' => 'x'])->assertOk();
        $this->assertCount(1, $sms->sent);
    }

    public function test_no_sms_for_other_statuses_or_pos_orders()
    {
        $sms = $this->sender();
        $this->changeStatus($sms, $this->order(), 'processing');
        $this->assertCount(0, $sms->sent);

        DB::table('orders')->delete();
        $this->changeStatus($sms, $this->order('pos', '+996555000111'), 'shipped');
        $this->assertCount(0, $sms->sent);
    }

    public function test_gateway_failure_does_not_break_status_change()
    {
        $sms = $this->sender();
        $sms->fail = true;
        $order = $this->order();
        $this->changeStatus($sms, $order, 'shipped');

        $this->assertSame('shipped', $order->fresh()->status);
    }
}
