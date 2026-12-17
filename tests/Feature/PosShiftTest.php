<?php

namespace Tests\Feature;

use App\Models\CustomerDebt;
use App\Models\FinancialTransaction;
use App\Models\Order;
use App\Models\PosShift;
use App\Models\PosTerminal;
use App\Models\Product;
use App\Models\RolePermission;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

// Кассовая смена: открытие, продажи и наличные операции в смене, X/Z-отчёт,
// просмотр администратором.
class PosShiftTest extends TestCase
{
    use RefreshDatabase;

    private User $cashier;

    protected function setUp(): void
    {
        parent::setUp();

        RolePermission::firstOrCreate(['role' => 'cashier', 'permission' => 'pos.access']);
        RolePermission::firstOrCreate(['role' => 'cashier', 'permission' => 'pos.debt_sale']);
        RolePermission::firstOrCreate(['role' => 'cashier', 'permission' => 'debts.view']);
        Setting::updateOrCreate(['key' => 'pos_allow_debt'], ['value' => '1']);
        $this->cashier = User::factory()->create(['role' => 'cashier']);
    }

    private function openShift(float $cash = 1000): int
    {
        return $this->actingAs($this->cashier)
            ->postJson('/api/pos/shift/open', ['opening_cash' => $cash])
            ->assertStatus(201)
            ->json('shift.id');
    }

    private function sell(int $shiftId, float $price, float $cash, array $extra = [])
    {
        $product = Product::factory()->create(['stock_quantity' => 10, 'price' => $price, 'sale_price' => null, 'purchase_price' => 0]);

        return $this->actingAs($this->cashier)
            ->withHeader('X-Pos-Shift', (string) $shiftId)
            ->postJson('/api/pos/sales', array_merge([
                'items'       => [['product_id' => $product->id, 'quantity' => 1, 'price' => $price]],
                'cash_amount' => $cash,
            ], $extra));
    }

    public function test_current_is_empty_until_shift_is_opened()
    {
        $this->actingAs($this->cashier)->getJson('/api/pos/shift/current')
            ->assertOk()->assertJson(['shift' => null]);

        $id = $this->openShift(500);

        $this->actingAs($this->cashier)->getJson('/api/pos/shift/current')
            ->assertOk()->assertJsonPath('shift.id', $id)->assertJsonPath('shift.opening_cash', 500);
    }

    public function test_opening_twice_returns_the_same_shift()
    {
        $id = $this->openShift();

        $this->actingAs($this->cashier)->postJson('/api/pos/shift/open', ['opening_cash' => 50])
            ->assertOk()->assertJsonPath('shift.id', $id)->assertJsonPath('existing', true);
        $this->assertSame(1, PosShift::count());
    }

    public function test_sales_and_cash_operations_add_up_in_x_and_z_reports()
    {
        $id = $this->openShift(1000);

        // 300 наличными (дали 500, сдача 200) и 700 в долг с первым взносом 100
        $this->sell($id, 300, 500)->assertStatus(201);
        $customer = User::factory()->create(['role' => 'user']);
        $this->sell($id, 800, 100, ['is_debt' => true, 'user_id' => $customer->id])->assertStatus(201);

        // Оплата долга наличными на этой кассе — тоже в ящик смены
        $debt = CustomerDebt::first();
        $this->actingAs($this->cashier)->withHeader('X-Pos-Shift', (string) $id)
            ->postJson("/api/accounting/debts/{$debt->id}/pay", ['amount' => 200])->assertOk();

        $this->actingAs($this->cashier)->postJson('/api/pos/shift/cash-operations', ['type' => 'deposit', 'amount' => 150, 'comment' => 'размен'])
            ->assertStatus(201);
        $this->actingAs($this->cashier)->postJson('/api/pos/shift/cash-operations', ['type' => 'withdrawal', 'amount' => 250])
            ->assertStatus(201);

        $x = $this->actingAs($this->cashier)->getJson('/api/pos/shift/x-report')->assertOk();
        $x->assertJsonPath('sales.count', 2)
            ->assertJsonPath('sales.debt_count', 1);
        $this->assertEquals(1100, $x->json('sales.total'));
        $this->assertEquals(400, $x->json('sales.cash'));
        $this->assertEquals(700, $x->json('sales.debt'));
        $this->assertEquals(200, $x->json('cash.debt_payments'));
        // 1000 + 400 + 200 + 150 − 250
        $this->assertEquals(1500, $x->json('cash.expected'));

        $z = $this->actingAs($this->cashier)->postJson('/api/pos/shift/close', ['counted_cash' => 1480])->assertOk();
        $this->assertEquals(-20, $z->json('shift.cash_difference'));
        $this->assertEquals(1500, $z->json('report.cash.expected'));
        $this->assertEquals(1480, $z->json('report.cash.counted'));

        $this->actingAs($this->cashier)->getJson('/api/pos/shift/current')->assertJson(['shift' => null]);
        // Следующую смену предлагают открыть с пересчитанной суммой
        $this->actingAs($this->cashier)->getJson('/api/pos/shift/current')->assertJsonPath('suggested_opening_cash', 1480);
    }

    public function test_withdrawal_cannot_exceed_cash_in_drawer()
    {
        $this->openShift(100);

        $this->actingAs($this->cashier)->postJson('/api/pos/shift/cash-operations', ['type' => 'withdrawal', 'amount' => 101])
            ->assertStatus(422);
    }

    public function test_sale_into_a_closed_shift_is_rejected()
    {
        $id = $this->openShift();
        $this->actingAs($this->cashier)->postJson('/api/pos/shift/close', ['counted_cash' => 1000])->assertOk();

        $this->sell($id, 100, 100)->assertStatus(409)->assertJsonPath('code', 'shift_closed');
        $this->assertSame(0, Order::count());
    }

    public function test_sale_without_shift_header_still_works_for_web_kassa()
    {
        $product = Product::factory()->create(['stock_quantity' => 10, 'price' => 100, 'sale_price' => null, 'purchase_price' => 0]);

        $this->actingAs($this->cashier)->postJson('/api/pos/sales', [
            'items'       => [['product_id' => $product->id, 'quantity' => 1, 'price' => 100]],
            'cash_amount' => 100,
        ])->assertStatus(201);

        $this->assertNull(Order::first()->pos_shift_id);
        $this->assertNull(FinancialTransaction::first()->pos_shift_id);
    }

    public function test_cashiers_on_one_terminal_share_the_shift()
    {
        $terminal = PosTerminal::create(['name' => 'Касса 1', 'token_hash' => hash('sha256', 'secret')]);
        $other    = User::factory()->create(['role' => 'cashier']);

        $first = $this->cashier->createToken($terminal->staffTokenName())->plainTextToken;
        $id = $this->withHeader('Authorization', 'Bearer ' . $first)
            ->postJson('/api/pos/shift/open', ['opening_cash' => 0])->assertStatus(201)->json('shift.id');

        $this->app['auth']->forgetGuards();
        $second = $other->createToken($terminal->staffTokenName())->plainTextToken;
        $this->withHeader('Authorization', 'Bearer ' . $second)
            ->getJson('/api/pos/shift/current')->assertJsonPath('shift.id', $id)->assertJsonPath('shift.terminal.name', 'Касса 1');
    }

    public function test_admin_lists_shifts_with_filters_and_sees_report()
    {
        $id = $this->openShift(100);
        $this->actingAs($this->cashier)->postJson('/api/pos/shift/close', ['counted_cash' => 90])->assertOk();
        $this->openShift(0);

        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)->getJson('/api/pos/shifts')->assertOk()->assertJsonPath('shifts.total', 2);
        $this->actingAs($admin)->getJson('/api/pos/shifts?status=closed&difference=shortage')
            ->assertOk()->assertJsonPath('shifts.total', 1)->assertJsonPath('shifts.data.0.id', $id);
        $this->actingAs($admin)->getJson('/api/pos/shifts?status=open')->assertJsonPath('shifts.total', 1);
        $this->actingAs($admin)->getJson("/api/pos/shifts/{$id}")->assertOk()->assertJsonPath('report.cash.counted', 90);
        $this->actingAs($admin)->getJson('/api/pos/cash-operations')->assertOk();
        $this->actingAs($admin)->get("/api/pos/shifts/{$id}/report/html")->assertOk()->assertSee('Z-ОТЧЁТ');

        // Кассир без shifts.view журнал смен не видит
        $this->actingAs($this->cashier)->getJson('/api/pos/shifts')->assertStatus(403);
    }

    public function test_admin_can_force_close_open_shift_with_permission()
    {
        $id = $this->openShift(100);
        $admin = User::factory()->create(['role' => 'admin']);

        // Причина обязательна
        $this->actingAs($admin)->postJson("/api/pos/shifts/{$id}/close", [])->assertStatus(422);

        // Без суммы — закрытие по учёту, расхождения нет
        $this->actingAs($admin)->postJson("/api/pos/shifts/{$id}/close", ['reason' => 'Кассир не закрыл'])
            ->assertOk()
            ->assertJsonPath('shift.is_open', false)
            ->assertJsonPath('shift.cash_difference', 0)
            ->assertJsonPath('shift.admin_close.reason', 'Кассир не закрыл')
            ->assertJsonPath('shift.closed_by.id', $admin->id);

        // Повторно — уже закрыта
        $this->actingAs($admin)->postJson("/api/pos/shifts/{$id}/close", ['reason' => 'ещё раз'])->assertStatus(409);

        // Новая смена на кассе открывается как обычно
        $this->openShift(0);
    }

    public function test_force_close_requires_shifts_close_permission()
    {
        $id = $this->openShift();
        RolePermission::firstOrCreate(['role' => 'cashier', 'permission' => 'shifts.view']);

        $this->actingAs($this->cashier)->postJson("/api/pos/shifts/{$id}/close", ['reason' => 'тест'])->assertStatus(403);

        RolePermission::firstOrCreate(['role' => 'cashier', 'permission' => 'shifts.close']);
        $this->actingAs($this->cashier)->postJson("/api/pos/shifts/{$id}/close", ['reason' => 'тест', 'counted_cash' => 900])
            ->assertOk()->assertJsonPath('shift.cash_difference', -100);
    }

    public function test_close_is_blocked_while_qr_sale_waits_for_payment()
    {
        $id = $this->openShift();
        $this->sell($id, 100, 100)->assertStatus(201);
        // Как продажа с QR-частью, которую банк ещё не подтвердил
        Order::query()->update(['status' => 'pending']);

        $this->actingAs($this->cashier)->postJson('/api/pos/shift/close', ['counted_cash' => 1000])->assertStatus(409);
    }
}
