<?php

namespace Tests\Feature;

use App\Models\FinancialTransaction;
use App\Models\Purchase;
use App\Models\Supplier;
use App\Models\SupplierReturn;
use App\Models\User;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class SupplierReconciliationTest extends TestCase
{
    use RefreshDatabase;

    private function purchase(Supplier $s, float $total, string $at): Purchase
    {
        $p = Purchase::create(['supplier_id' => $s->id, 'total_amount' => $total, 'paid_amount' => 0, 'status' => 'completed']);
        $p->forceFill(['created_at' => $at])->save();
        return $p;
    }

    private function payment(Purchase $p, float $amount, string $at): void
    {
        $t = FinancialTransaction::create([
            'type' => 'expense', 'amount' => $amount, 'category' => 'purchase_payment',
            'trackable_type' => Purchase::class, 'trackable_id' => $p->id, 'description' => 'x',
        ]);
        $t->forceFill(['created_at' => $at])->save();
    }

    private function act(Supplier $s, string $from, string $to): array
    {
        $captured = null;
        $real     = app('dompdf.wrapper');
        Pdf::shouldReceive('loadView')->once()->andReturnUsing(function ($view, $data) use (&$captured, $real) {
            $captured         = $data;
            $captured['html'] = view($view, $data)->render();
            return $real->loadView($view, $data); // настоящий PDF собирается без ошибок
        });

        $admin = User::factory()->create(['role' => 'admin']);
        $this->actingAs($admin)
            ->get("/api/reports/reconciliation/{$s->id}?date_from={$from}&date_to={$to}")
            ->assertOk();

        return $captured;
    }

    public function test_debt_goes_to_supplier_and_balances_follow_dates(): void
    {
        Carbon::setTestNow('2026-12-06 12:00:00');
        $s = Supplier::create(['name' => 'ждл', 'debt_to_supplier' => 0]);

        // До периода: закупка 1 000, оплата 400 → начальное сальдо 600
        $old = $this->purchase($s, 1000, '2026-11-20 10:00:00');
        $this->payment($old, 400, '2026-11-21 10:00:00');

        // В периоде — как на скриншоте
        $p2 = $this->purchase($s, 51810, '2026-12-06 09:00:00');
        $this->payment($p2, 5000, '2026-12-06 09:05:00');
        $this->purchase($s, 3310, '2026-12-06 10:00:00');

        // Возврат поставщику 120 — уменьшает долг
        $r = SupplierReturn::create(['supplier_id' => $s->id, 'status' => 'confirmed', 'return_date' => '2026-12-06', 'total_amount' => 120]);
        $r->forceFill(['confirmed_at' => '2026-12-06 11:00:00'])->save();
        // Отменённый возврат в акт не попадает
        SupplierReturn::create(['supplier_id' => $s->id, 'status' => 'cancelled', 'return_date' => '2026-12-06', 'total_amount' => 999]);

        // Оплата после периода не должна попасть
        $this->payment($p2, 100, '2026-12-10 10:00:00');

        $d = $this->act($s, '2026-12-01', '2026-12-06');

        $this->assertEquals(600, $d['start_balance']);
        $this->assertEquals(55120, $d['total_credit']);  // приход товара
        $this->assertEquals(5120, $d['total_debit']);    // оплата 5000 + возврат 120
        $this->assertEquals(50600, $d['end_balance']);   // 600 + 55120 − 5120
        $this->assertCount(4, $d['transactions']);

        $this->assertStringContainsString('перед <strong>ждл</strong>', $d['html']);
        $this->assertStringContainsString('По данным ждл', $d['html']);
        $this->assertStringNotContainsString('в пользу', $d['html']);
    }

    public function test_supplier_owes_store_after_overpayment_by_return(): void
    {
        Carbon::setTestNow('2026-12-06 12:00:00');
        $s = Supplier::create(['name' => 'ждл', 'debt_to_supplier' => 0]);
        $p = $this->purchase($s, 1000, '2026-12-02 10:00:00');
        $this->payment($p, 1000, '2026-12-02 10:05:00');
        SupplierReturn::create(['supplier_id' => $s->id, 'status' => 'confirmed', 'return_date' => '2026-12-03', 'total_amount' => 300]);

        $d = $this->act($s, '2026-12-01', '2026-12-06');

        $this->assertEquals(-300, $d['end_balance']);
        $this->assertMatchesRegularExpression('/задолженность <strong>ждл<\/strong> перед/u', $d['html']);
    }
}
