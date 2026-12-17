<?php

namespace Tests\Feature;

use App\Contracts\PaymentProviderInterface;
use App\Contracts\SmsSender;
use App\Models\CustomerDebt;
use App\Models\DebtPayment;
use App\Models\FinancialTransaction;
use App\Models\Order;
use App\Models\Payment;
use App\Models\SystemAlert;
use App\Models\User;
use App\Services\Sms\LogSmsSender;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Laravel\Sanctum\Sanctum;
use Tests\Support\FakePaymentProvider;
use Tests\TestCase;

// Список по клиентам и оплата одной суммой на все долги клиента (старые первыми)
class ClientDebtPaymentTest extends TestCase
{
    use RefreshDatabase;

    private User $client;

    protected function setUp(): void
    {
        parent::setUp();
        $this->app->instance(SmsSender::class, new LogSmsSender());
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
        $this->client = User::factory()->create(['role' => 'user', 'name' => 'Байжан', 'phone' => '0708828283']);
    }

    private function debt(float $amount, ?User $owner = null, ?string $due = null, array $order = []): CustomerDebt
    {
        $owner ??= $this->client;
        $orderId = DB::table('orders')->insertGetId($order + [
            'user_id' => $owner->id, 'order_number' => 'ORD-' . random_int(100000, 999999),
            'status' => 'delivered', 'payment_status' => 'pending', 'subtotal' => $amount, 'total' => $amount,
            'created_at' => now(), 'updated_at' => now(),
        ]);

        return CustomerDebt::create([
            'user_id' => $owner->id, 'order_id' => $orderId, 'total_amount' => $amount, 'paid_amount' => 0,
            'remaining_amount' => $amount, 'due_date' => $due, 'status' => 'active',
        ]);
    }

    public function test_list_has_one_row_per_client_with_total_and_debts_oldest_first()
    {
        $a = $this->debt(400, null, now()->subDays(10)->toDateString());
        $b = $this->debt(600, null, now()->subDays(3)->toDateString());
        $this->debt(100, User::factory()->create(['role' => 'user']), now()->addDays(5)->toDateString());

        $res = $this->getJson('/api/collector/clients')->assertOk();

        $this->assertSame(2, $res->json('total'));
        $row = collect($res->json('data'))->firstWhere('user_id', $this->client->id);
        $this->assertEquals(1000, $row['total_remaining']);
        $this->assertSame(2, $row['debts_count']);
        $this->assertSame(10, $row['days_overdue']);   // по самому давнему сроку
        $this->assertSame('d8_30', $row['bucket']);
        $this->assertSame([$a->id, $b->id], array_column($row['debts'], 'id'));
        // Сортировка по умолчанию — по сумме клиента
        $this->assertSame($this->client->id, $res->json('data.0.user_id'));
        $this->assertEquals(1100, $res->json('summary.total'));
        $this->assertSame(2, $res->json('summary.clients'));
    }

    public function test_payment_records_which_employee_took_the_cash()
    {
        $staff = User::factory()->create(['role' => 'admin', 'name' => 'Кассир Айбек']);
        Sanctum::actingAs($staff);
        $d1 = $this->debt(400);
        $d2 = $this->debt(600);

        $this->postJson("/api/collector/clients/{$this->client->id}/pay", ['amount' => 500])->assertOk();
        $this->postJson("/api/debts/{$d2->id}/pay", ['amount' => 100]);

        $rows = DebtPayment::orderBy('id')->get();
        $this->assertGreaterThanOrEqual(2, $rows->count());
        foreach ($rows as $p) {
            $this->assertSame($staff->id, $p->received_by);
            $this->assertSame('Кассир Айбек', $p->receiver->name);
        }

        $res = $this->getJson('/api/collector/clients')->assertOk();
        $this->assertSame('Кассир Айбек', $res->json('data.0.debts.0.payments.0.receiver.name'));
    }

    public function test_client_qr_is_distributed_over_oldest_debts_after_bank_confirms()
    {
        $provider = new FakePaymentProvider();
        $this->app->instance(PaymentProviderInterface::class, $provider);

        $d1 = $this->debt(400);
        $d2 = $this->debt(600);
        $d3 = $this->debt(800);

        $res = $this->postJson("/api/collector/clients/{$this->client->id}/qr", ['amount' => 600])->assertCreated();
        $id = $res->json('id');
        $this->assertNotEmpty($res->json('qr_value'));

        // Пока банк не подтвердил, долги не тронуты, а наличные блокируются
        $this->assertEquals(400, $d1->fresh()->remaining_amount);
        $this->postJson("/api/collector/clients/{$this->client->id}/pay", ['amount' => 100])->assertStatus(409);

        $provider->status = PaymentProviderInterface::STATUS_PAID;
        $this->getJson("/api/accounting/debts/qr/{$id}?check=1")->assertOk();

        $this->assertSame('paid', $d1->fresh()->status);
        $this->assertSame('partial', $d2->fresh()->status);
        $this->assertEquals(400, $d2->fresh()->remaining_amount);
        $this->assertSame('active', $d3->fresh()->status);
        $this->assertSame(2, DebtPayment::where('payment_method', 'qr')->count());
        // Повторная проверка не проведёт платёж второй раз
        $this->getJson("/api/accounting/debts/qr/{$id}?check=1")->assertOk();
        $this->assertSame(2, DebtPayment::count());
    }

    public function test_check_closes_qr_when_bank_says_it_expired()
    {
        $provider = new FakePaymentProvider();
        $this->app->instance(PaymentProviderInterface::class, $provider);
        $d1 = $this->debt(400);

        $id = $this->postJson("/api/collector/clients/{$this->client->id}/qr", ['amount' => 100])->json('id');

        $provider->status = PaymentProviderInterface::STATUS_CLOSED;
        $this->getJson("/api/accounting/debts/qr/{$id}?check=1")->assertOk()->assertJsonPath('status', 'failed');

        $this->assertSame('failed', Payment::find($id)->status);
        $this->assertEquals(400, $d1->fresh()->remaining_amount);
    }

    public function test_client_qr_rejects_amount_over_total()
    {
        $this->app->instance(PaymentProviderInterface::class, new FakePaymentProvider());
        $this->debt(400);

        $this->postJson("/api/collector/clients/{$this->client->id}/qr", ['amount' => 500])->assertStatus(422);
    }

    public function test_pay_distributes_over_oldest_debts_first()
    {
        // Пример: три заказа 400, 600 и 800, клиент отдал 600
        $d1 = $this->debt(400);
        $d2 = $this->debt(600);
        $d3 = $this->debt(800);

        $res = $this->postJson("/api/collector/clients/{$this->client->id}/pay", ['amount' => 600])->assertOk();

        $this->assertEquals(1200, $res->json('remaining_total'));
        $this->assertCount(2, $res->json('allocations'));

        $this->assertSame('paid', $d1->fresh()->status);
        $this->assertEquals(0, $d1->fresh()->remaining_amount);
        $this->assertSame('paid', $d1->order->fresh()->payment_status);

        $this->assertSame('partial', $d2->fresh()->status);
        $this->assertEquals(400, $d2->fresh()->remaining_amount);
        $this->assertEquals(200, $d2->fresh()->paid_amount);
        // Частично оплаченный заказ — «partial», не оплаченный и не ожидающий
        $this->assertSame('partial', $d2->order->fresh()->payment_status);
        $this->assertSame('pending', $d3->order->fresh()->payment_status);

        $this->assertSame('active', $d3->fresh()->status);
        $this->assertEquals(800, $d3->fresh()->remaining_amount);

        // Одна выплата и один приход в кассу на каждый затронутый долг
        $this->assertSame(2, DebtPayment::count());
        $this->assertSame(2, FinancialTransaction::where('category', 'debt_payment')->count());
        $this->assertEquals(600, FinancialTransaction::where('category', 'debt_payment')->sum('amount'));
        // Персоналу — одно уведомление на всю оплату
        $this->assertSame(1, SystemAlert::count());
    }

    public function test_pay_whole_total_closes_every_debt()
    {
        $debts = [$this->debt(400), $this->debt(600)];

        $this->postJson("/api/collector/clients/{$this->client->id}/pay", ['amount' => 1000])->assertOk();

        foreach ($debts as $d) {
            $this->assertSame('paid', $d->fresh()->status);
            $this->assertSame('paid', $d->order->fresh()->payment_status);
        }
        $this->assertCount(0, $this->getJson('/api/collector/clients')->json('data'));
    }

    public function test_pay_more_than_total_is_rejected_and_nothing_is_written()
    {
        $this->debt(400);

        $this->postJson("/api/collector/clients/{$this->client->id}/pay", ['amount' => 400.01])->assertStatus(422);

        $this->assertSame(0, DebtPayment::count());
        $this->assertEquals(400, CustomerDebt::first()->remaining_amount);
    }

    public function test_paid_and_cancelled_debts_are_skipped()
    {
        $paid = $this->debt(100);
        $paid->update(['status' => 'paid', 'remaining_amount' => 0, 'paid_amount' => 100]);
        $cancelled = $this->debt(100);
        $cancelled->update(['status' => 'cancelled']);
        $open = $this->debt(300);

        $this->postJson("/api/collector/clients/{$this->client->id}/pay", ['amount' => 300])->assertOk();

        $this->assertSame('paid', $open->fresh()->status);
        $this->assertSame('cancelled', $cancelled->fresh()->status);
        $this->assertSame(1, DebtPayment::count());
        $this->postJson("/api/collector/clients/{$this->client->id}/pay", ['amount' => 1])->assertStatus(409);
    }

    public function test_pending_qr_on_any_debt_blocks_cash_distribution()
    {
        $d = $this->debt(400);
        $this->debt(600);
        Payment::create([
            'order_id' => $d->order_id, 'customer_debt_id' => $d->id, 'payment_method' => 'qr',
            'status' => 'pending', 'amount' => 100, 'currency' => 'SOM',
        ]);

        $this->postJson("/api/collector/clients/{$this->client->id}/pay", ['amount' => 500])->assertStatus(409);

        $this->assertSame(0, DebtPayment::count());
    }

    public function test_replay_with_same_idempotency_key_does_not_pay_twice()
    {
        $this->debt(400);
        $this->debt(600);
        $headers = ['Idempotency-Key' => 'client-pay-1'];

        $this->postJson("/api/collector/clients/{$this->client->id}/pay", ['amount' => 500], $headers)->assertOk();
        $this->postJson("/api/collector/clients/{$this->client->id}/pay", ['amount' => 500], $headers)->assertOk();

        $this->assertEquals(500, DebtPayment::sum('amount'));
    }

    public function test_client_contact_goes_to_oldest_open_debt_and_shows_for_client()
    {
        $old = $this->debt(100);
        $this->debt(200);

        $this->postJson("/api/collector/clients/{$this->client->id}/contacts", [
            'type' => 'call', 'outcome' => 'promised', 'promise_date' => now()->addDays(2)->toDateString(),
        ])->assertCreated();

        $this->assertSame($old->id, \App\Models\DebtContact::first()->customer_debt_id);
        $this->assertCount(1, $this->getJson("/api/collector/clients/{$this->client->id}/contacts")->json());

        $row = $this->getJson('/api/collector/clients?promise=active')->json('data.0');
        $this->assertSame(1, $row['contacts_count']);
        $this->assertSame('call', $row['last_contact']['type']);
        $this->assertCount(0, $this->getJson('/api/collector/clients?contact=never')->json('data'));
    }

    public function test_client_sms_sums_all_open_debts()
    {
        $sms = new LogSmsSender();
        $this->app->instance(SmsSender::class, $sms);
        $this->debt(400);
        $this->debt(600);

        $this->postJson("/api/collector/clients/{$this->client->id}/sms")->assertOk();

        $this->assertCount(1, $sms->sent);
        $this->assertStringContainsString('1 000 сом', str_replace("\u{00A0}", ' ', $sms->sent[0]['text']));
    }

    public function test_postpone_moves_due_date_recolors_and_logs_to_journal()
    {
        $d1 = $this->debt(400, null, now()->subDays(10)->toDateString());
        $d2 = $this->debt(600, null, now()->subDays(3)->toDateString());
        $new = now()->addDays(14)->toDateString();

        $this->postJson("/api/collector/clients/{$this->client->id}/due-date", [
            'due_date' => $new, 'note' => 'Попросил подождать до зарплаты',
        ])->assertOk()->assertJson(['debts' => 2]);

        $this->assertSame($new, Carbon::parse($d1->fresh()->due_date)->toDateString());
        $this->assertSame($new, Carbon::parse($d2->fresh()->due_date)->toDateString());

        // Группа пересчиталась: просрочки больше нет
        $row = $this->getJson('/api/collector/clients')->json('data.0');
        $this->assertSame('upcoming', $row['bucket']);
        $this->assertSame(-14, $row['days_overdue']);

        // Одна запись в журнале с датой и временем (created_at) — без ввода вручную
        $contact = \App\Models\DebtContact::sole();
        $this->assertSame('note', $contact->type);
        $this->assertStringContainsString('перенесён на ' . now()->addDays(14)->format('d.m.Y'), $contact->note);
        $this->assertStringContainsString('до зарплаты', $contact->note);
        $this->assertNotNull($contact->created_at);
    }

    public function test_postpone_single_debt_and_rejects_past_date()
    {
        $d1 = $this->debt(400, null, now()->subDays(10)->toDateString());
        $d2 = $this->debt(600, null, now()->subDays(3)->toDateString());
        $new = now()->addDays(5)->toDateString();

        $this->postJson("/api/collector/clients/{$this->client->id}/due-date", ['due_date' => now()->subDay()->toDateString()])
            ->assertStatus(422);
        $this->postJson("/api/collector/clients/{$this->client->id}/due-date", ['due_date' => $new, 'debt_id' => $d2->id])
            ->assertOk()->assertJson(['debts' => 1]);

        $this->assertSame($new, Carbon::parse($d2->fresh()->due_date)->toDateString());
        $this->assertSame(now()->subDays(10)->toDateString(), Carbon::parse($d1->fresh()->due_date)->toDateString());
    }

    public function test_postpone_works_for_debt_without_due_date_and_rejects_foreign_debt()
    {
        $mine  = $this->debt(100);
        $other = $this->debt(100, User::factory()->create(['role' => 'user']));

        $this->postJson("/api/collector/clients/{$this->client->id}/due-date", [
            'due_date' => now()->addDays(2)->toDateString(), 'debt_id' => $other->id,
        ])->assertStatus(409);
        $this->postJson("/api/collector/clients/{$this->client->id}/due-date", [
            'due_date' => now()->addDays(2)->toDateString(),
        ])->assertOk();

        $this->assertNotNull($mine->fresh()->due_date);
        $this->assertNull($other->fresh()->due_date);
    }

    // ── конфликты частичной оплаты с остальным кодом ──

    public function test_online_debt_order_cannot_be_paid_again_by_regular_qr_or_manual_payment()
    {
        $d = $this->debt(800, null, null, ['payment_method' => 'mbank', 'channel' => 'online', 'status' => 'pending']);
        $d->update(['paid_amount' => 200, 'remaining_amount' => 600, 'status' => 'partial']);

        $this->postJson("/api/orders/{$d->order_id}/payment-qr")->assertStatus(409);
        $this->postJson('/api/payments', [
            'order_id' => $d->order_id, 'payment_method' => 'cash', 'amount' => 800,
        ])->assertStatus(409);

        $this->assertSame(0, Payment::count());
    }

    public function test_expire_command_does_not_cancel_online_debt_order()
    {
        $d = $this->debt(800, null, null, [
            'payment_method' => 'mbank', 'channel' => 'online', 'status' => 'pending',
            'created_at' => now()->subDays(3),
        ]);
        $d->update(['paid_amount' => 200, 'remaining_amount' => 600, 'status' => 'partial']);

        $this->artisan('orders:expire-unpaid')->assertSuccessful();

        $this->assertSame('pending', Order::find($d->order_id)->status);
        $this->assertSame('partial', $d->fresh()->status);
    }

    public function test_sync_payment_status_keeps_order_paid_when_debt_was_paid_off()
    {
        $d = $this->debt(400);
        $this->postJson("/api/collector/clients/{$this->client->id}/pay", ['amount' => 400])->assertOk();
        $order = Order::find($d->order_id);
        $this->assertSame('paid', $order->payment_status);

        $order->syncPaymentStatus();

        $this->assertSame('paid', $order->fresh()->payment_status);
    }
}
