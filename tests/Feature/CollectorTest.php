<?php

namespace Tests\Feature;

use App\Contracts\SmsSender;
use App\Models\CustomerDebt;
use App\Models\DebtContact;
use App\Models\RolePermission;
use App\Models\User;
use App\Services\Sms\LogSmsSender;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

// Страница «Взыскание»: группы по просрочке, фильтры, сортировка, журнал, SMS
class CollectorTest extends TestCase
{
    use RefreshDatabase;

    private LogSmsSender $sms;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sms = new LogSmsSender();
        $this->app->instance(SmsSender::class, $this->sms);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin']));
    }

    private function debt(float $amount, ?string $due, array $user = []): CustomerDebt
    {
        $client = User::factory()->create(['role' => 'user'] + $user);

        return CustomerDebt::create([
            'user_id' => $client->id, 'total_amount' => $amount, 'paid_amount' => 0,
            'remaining_amount' => $amount, 'due_date' => $due, 'status' => 'active',
        ]);
    }

    private function seedBuckets(): array
    {
        return [
            'upcoming' => $this->debt(100, now()->addDays(5)->toDateString()),
            'today'    => $this->debt(200, now()->toDateString()),
            'd1_7'     => $this->debt(300, now()->subDays(3)->toDateString()),
            'd8_30'    => $this->debt(400, now()->subDays(20)->toDateString()),
            'd31_90'   => $this->debt(500, now()->subDays(60)->toDateString()),
            'd90_plus' => $this->debt(600, now()->subDays(120)->toDateString()),
            'no_date'  => $this->debt(700, null),
        ];
    }

    public function test_rows_get_bucket_and_days_overdue_and_default_sort_is_amount_desc()
    {
        $this->seedBuckets();

        $rows = $this->getJson('/api/collector/debts')->assertOk()->json('data');

        $this->assertSame([700, 600, 500, 400, 300, 200, 100], array_map('intval', array_column($rows, 'remaining_amount')));
        $byBucket = array_column($rows, null, 'bucket');
        $this->assertSame(3, $byBucket['d1_7']['days_overdue']);
        $this->assertSame(120, $byBucket['d90_plus']['days_overdue']);
        $this->assertSame(-5, $byBucket['upcoming']['days_overdue']);
        $this->assertNull($byBucket['no_date']['days_overdue']);
    }

    public function test_bucket_filter_and_summary_counts()
    {
        $this->seedBuckets();

        $res = $this->getJson('/api/collector/debts?bucket=d8_30')->assertOk();
        $this->assertCount(1, $res->json('data'));
        $this->assertSame(400, (int) $res->json('data.0.remaining_amount'));

        // Сводка не зависит от выбранной группы
        $summary = $res->json('summary');
        $this->assertSame(7, $summary['count']);
        $this->assertSame(4, $summary['overdue_count']);
        $this->assertEquals(1800, $summary['overdue_total']);
        $this->assertSame(1, $summary['buckets']['d90_plus']['count']);

        $overdue = $this->getJson('/api/collector/debts?bucket=overdue')->json('data');
        $this->assertCount(4, $overdue);
    }

    public function test_overdue_sort_puts_oldest_first_and_no_date_last()
    {
        $this->seedBuckets();

        $rows = $this->getJson('/api/collector/debts?sort=overdue&dir=desc')->json('data');

        $this->assertSame('d90_plus', $rows[0]['bucket']);
        $this->assertSame('no_date', end($rows)['bucket']);
    }

    public function test_amount_range_and_search_filters()
    {
        $this->seedBuckets();
        $this->debt(50, now()->subDay()->toDateString(), ['name' => 'Айбек Уникальный', 'phone' => '0555123456']);

        $this->assertCount(3, $this->getJson('/api/collector/debts?min_amount=300&max_amount=500')->json('data'));
        $this->assertCount(1, $this->getJson('/api/collector/debts?search=Уникальный')->json('data'));
        $this->assertCount(1, $this->getJson('/api/collector/debts?search=555123456')->json('data'));
    }

    public function test_closed_debts_are_not_listed()
    {
        $debt = $this->debt(100, now()->subDay()->toDateString());
        $debt->update(['status' => 'paid', 'remaining_amount' => 0]);

        $this->assertCount(0, $this->getJson('/api/collector/debts')->json('data'));
    }

    public function test_status_filter_shows_closed_debts_without_overdue_bucket()
    {
        $this->debt(100, now()->subDay()->toDateString());
        $paid = $this->debt(200, now()->subDays(40)->toDateString());
        $paid->update(['status' => 'paid', 'remaining_amount' => 0]);

        $this->assertCount(1, $this->getJson('/api/collector/debts')->json('data'));

        $rows = $this->getJson('/api/collector/debts?status=paid')->json('data');
        $this->assertCount(1, $rows);
        $this->assertSame('closed', $rows[0]['bucket']);
        $this->assertNull($rows[0]['days_overdue']);

        $this->assertCount(2, $this->getJson('/api/collector/debts?status=all')->json('data'));
    }

    public function test_contact_log_promise_and_filters()
    {
        $d = $this->debt(100, now()->subDays(10)->toDateString());
        $other = $this->debt(200, now()->subDays(10)->toDateString());

        $this->assertCount(2, $this->getJson('/api/collector/debts?contact=never')->json('data'));

        $this->postJson("/api/collector/debts/{$d->id}/contacts", [
            'type' => 'call', 'outcome' => 'promised', 'promise_date' => now()->addDays(2)->toDateString(),
        ])->assertCreated();

        $this->assertCount(1, $this->getJson('/api/collector/debts?contact=never')->json('data'));
        $this->assertCount(1, $this->getJson('/api/collector/debts?promise=active')->json('data'));
        $this->assertCount(1, $this->getJson('/api/collector/debts?promise=none')->json('data'));
        $this->assertCount(1, $this->getJson('/api/collector/debts?contact=today')->json('data'));

        $row = $this->getJson('/api/collector/debts?promise=active')->json('data.0');
        $this->assertSame($d->id, $row['id']);
        $this->assertSame('call', $row['last_contact']['type']);
        $this->assertSame(now()->addDays(2)->toDateString(), $row['promise_date']);

        // Обещание в прошлом при открытом долге — «не сдержал»
        DebtContact::where('customer_debt_id', $d->id)->update(['promise_date' => now()->subDay()->toDateString()]);
        $this->assertCount(1, $this->getJson('/api/collector/debts?promise=broken')->json('data'));
        $this->assertCount(0, $this->getJson('/api/collector/debts?promise=active')->json('data'));

        $this->assertSame($other->id, $this->getJson('/api/collector/debts?contact=never')->json('data.0.id'));
    }

    public function test_last_contact_sort_puts_never_contacted_last()
    {
        $a = $this->debt(100, now()->subDay()->toDateString());
        $b = $this->debt(200, now()->subDay()->toDateString());
        $this->debt(300, now()->subDay()->toDateString());
        $this->postJson("/api/collector/debts/{$a->id}/contacts", ['type' => 'call'])->assertCreated();
        $this->travel(1)->hours();
        $this->postJson("/api/collector/debts/{$b->id}/contacts", ['type' => 'call'])->assertCreated();

        $ids = array_column($this->getJson('/api/collector/debts?sort=last_contact&dir=desc')->json('data'), 'id');

        $this->assertSame($b->id, $ids[0]);
        $this->assertSame($a->id, $ids[1]);
        $this->assertCount(3, $ids);
    }

    public function test_promise_requires_date()
    {
        $d = $this->debt(100, now()->subDay()->toDateString());

        $this->postJson("/api/collector/debts/{$d->id}/contacts", ['type' => 'call', 'outcome' => 'promised'])
            ->assertStatus(422);
        $this->postJson("/api/collector/debts/{$d->id}/contacts", [
            'type' => 'call', 'promise_date' => now()->subDay()->toDateString(),
        ])->assertStatus(422);
    }

    public function test_sms_reminder_is_sent_logged_and_not_repeated_at_once()
    {
        $d = $this->debt(250, now()->subDay()->toDateString(), ['name' => 'Айбек', 'phone' => '0555123456']);

        $this->postJson("/api/collector/debts/{$d->id}/sms")->assertOk();

        $this->assertCount(1, $this->sms->sent);
        $this->assertSame('996555123456', $this->sms->sent[0]['phone']);
        $this->assertStringContainsString('250 сом', $this->sms->sent[0]['text']);
        $this->assertSame(1, DebtContact::where('customer_debt_id', $d->id)->where('type', 'sms')->count());

        $this->postJson("/api/collector/debts/{$d->id}/sms")->assertStatus(422);
        $this->assertCount(1, $this->sms->sent);
    }

    public function test_sms_without_phone_is_refused()
    {
        $d = $this->debt(100, now()->subDay()->toDateString(), ['phone' => null]);

        $this->postJson("/api/collector/debts/{$d->id}/sms")->assertStatus(422);
        $this->assertCount(0, $this->sms->sent);
    }

    public function test_bulk_sms_sends_one_message_per_client_with_total()
    {
        $client = User::factory()->create(['role' => 'user', 'phone' => '0700111222']);
        $ids = [];
        foreach ([100, 150] as $amount) {
            $ids[] = CustomerDebt::create([
                'user_id' => $client->id, 'total_amount' => $amount, 'paid_amount' => 0,
                'remaining_amount' => $amount, 'status' => 'active',
            ])->id;
        }
        $noPhone = $this->debt(10, null, ['phone' => null]);

        $res = $this->postJson('/api/collector/sms-bulk', ['debt_ids' => [...$ids, $noPhone->id]])->assertOk();

        $this->assertSame(1, $res->json('sent'));
        $this->assertCount(1, $res->json('skipped'));
        $this->assertCount(1, $this->sms->sent);
        $this->assertStringContainsString('250 сом', $this->sms->sent[0]['text']);
    }

    public function test_export_returns_one_row_per_client_with_total_debt()
    {
        $aibek = $this->debt(300, now()->subDays(3)->toDateString(), ['name' => 'Айбек', 'phone' => '+996700111222']);
        CustomerDebt::create([
            'user_id' => $aibek->user_id, 'total_amount' => 250, 'paid_amount' => 50,
            'remaining_amount' => 200, 'due_date' => null, 'status' => 'partial',
        ]);
        // Оплаченный долг под фильтр «открытые» не попадает и в сумму не входит
        CustomerDebt::create([
            'user_id' => $aibek->user_id, 'total_amount' => 999, 'paid_amount' => 999,
            'remaining_amount' => 0, 'due_date' => null, 'status' => 'paid',
        ]);
        $this->debt(100, null, ['name' => 'Бермет']);

        $res = $this->get('/api/collector/export');

        $res->assertOk();
        $lines = array_values(array_filter(explode("\n", str_replace("\xEF\xBB\xBF", '', $res->streamedContent()))));
        $rows  = array_map(fn ($l) => str_getcsv($l, ';'), $lines);

        $this->assertSame(['№', 'Клиент', 'Телефон', 'Заказов', 'Сумма долга'], $rows[0]);
        $this->assertSame(['1', 'Айбек', '+996700111222', '2', '500'], $rows[1]);
        $this->assertSame(['2', 'Бермет'], array_slice($rows[2], 0, 2));
        $this->assertSame('100', $rows[2][4]);
        $this->assertSame(['', 'ИТОГО', '', '3', '600'], $rows[3]);
        $this->assertCount(4, $rows);
    }

    public function test_export_respects_page_filters()
    {
        $this->debt(300, now()->subDays(3)->toDateString(), ['name' => 'Айбек']);
        $this->debt(100, null, ['name' => 'Бермет']);

        $body = $this->get('/api/collector/export?search=Бермет')->assertOk()->streamedContent();

        $this->assertStringContainsString('Бермет', $body);
        $this->assertStringNotContainsString('Айбек', $body);
    }

    public function test_debts_pdf_and_excel_reports_are_built_per_client()
    {
        $aibek = $this->debt(300, null, ['name' => 'Айбек']);
        CustomerDebt::create([
            'user_id' => $aibek->user_id, 'total_amount' => 200, 'paid_amount' => 0,
            'remaining_amount' => 200, 'due_date' => null, 'status' => 'active',
        ]);

        $this->get('/api/reports/debts?status=active')->assertOk()->assertHeader('Content-Type', 'application/pdf');
        $this->get('/api/reports/debts-excel?status=active')->assertOk();

        $rows = \App\Support\DebtGrouping::byClient(CustomerDebt::with('user')->get());
        $this->assertCount(1, $rows);
        $this->assertSame(['name' => 'Айбек', 'count' => 2, 'remaining' => 500.0], array_intersect_key($rows[0], array_flip(['name', 'count', 'remaining'])));
    }

    public function test_page_requires_debts_view_permission()
    {
        Sanctum::actingAs(User::factory()->create(['role' => 'cashier']));

        $this->getJson('/api/collector/debts')->assertStatus(403);

        RolePermission::create(['role' => 'cashier', 'permission' => 'debts.view']);
        $this->getJson('/api/collector/debts')->assertOk();
    }
}
