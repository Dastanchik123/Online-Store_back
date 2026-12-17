<?php

namespace Tests\Feature;

use App\Models\CustomerDebt;
use App\Models\InventoryAdjustment;
use App\Models\Order;
use App\Models\Product;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\View;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Поиск в «Долгах клиентов». Раньше обычный LIKE различал регистр («иванов» не
 * находил «Иванов»), а Excel и PDF искали иначе, чем список на экране.
 */
class DebtSearchTest extends TestCase
{
    use RefreshDatabase;

    private ?array $pdfClients = null;

    protected function setUp(): void
    {
        parent::setUp();
        // Запросов к выгрузкам здесь больше, чем разрешено в минуту
        $this->withoutMiddleware(\Illuminate\Routing\Middleware\ThrottleRequests::class);
        Sanctum::actingAs(User::factory()->create(['role' => 'admin', 'name' => 'Админ', 'email' => 'boss@shop.test']));

        $this->client('Иванов Пётр', '+996700555666', 'ivanov@mail.test', 12);
        $this->client('Алёна Ёлкина', '+996777333444', 'Elkina@Mail.test', 512);
        $this->client('САДЫКОВ Өмүр', '+996500888999', 'sadykov@mail.test', null);

        // Имена в PDF берём из данных шаблона: текст внутри файла сжат
        View::composer('pdf.debts', function ($view) {
            $this->pdfClients = array_column($view->getData()['clients'], 'name');
        });
    }

    private function client(string $name, string $phone, string $email, ?int $orderId): void
    {
        $user = User::factory()->create(['role' => 'user', 'name' => $name, 'phone' => $phone, 'email' => $email]);
        if ($orderId) {
            Order::forceCreate([
                'id' => $orderId, 'user_id' => $user->id, 'status' => 'delivered',
                'payment_status' => 'pending', 'subtotal' => 100, 'total' => 100,
            ]);
        }
        CustomerDebt::create([
            'user_id' => $user->id, 'order_id' => $orderId, 'total_amount' => 100, 'paid_amount' => 0,
            'remaining_amount' => 100, 'due_date' => null, 'status' => 'active',
        ]);
    }

    /** Кого находит каждый список и каждая выгрузка: источник => имена. */
    private function found(string $search): array
    {
        $q    = http_build_query(['search' => $search]);
        $json = fn ($url) => collect($this->getJson($url)->assertOk()->json('data'))->pluck('user.name')->all();

        $this->pdfClients = null;
        $this->get("/api/reports/debts?status=active&{$q}")->assertOk()->assertHeader('Content-Type', 'application/pdf');

        $found = [
            'касса: accounting/debts'     => $json("/api/accounting/debts?status=active&{$q}"),
            'страница: collector/clients' => $json("/api/collector/clients?{$q}"),
            'страница: collector/debts'   => $json("/api/collector/debts?{$q}"),
            'Excel'                       => $this->excelClients($this->get("/api/reports/debts-excel?status=active&{$q}")->assertOk()->getContent()),
            'PDF'                         => $this->pdfClients,
        ];

        return array_map(function ($names) {
            $this->assertNotNull($names);
            sort($names);

            return $names;
        }, $found);
    }

    private function excelClients(string $body): array
    {
        $tmp = tempnam(sys_get_temp_dir(), 'x');
        file_put_contents($tmp, $body);
        $zip = new \ZipArchive();
        $this->assertTrue($zip->open($tmp) === true);
        $sheet = $zip->getFromName('xl/worksheets/sheet1.xml');
        $zip->close();
        @unlink($tmp);

        return User::where('role', 'user')->pluck('name')
            ->filter(fn ($name) => str_contains($sheet, ">{$name}<"))->values()->all();
    }

    private function assertFound(array $expected, string $search): void
    {
        sort($expected);
        foreach ($this->found($search) as $source => $names) {
            $this->assertSame($expected, $names, "«{$search}» — {$source}");
        }
    }

    public function test_client_is_found_in_any_case_and_with_yo_or_ye()
    {
        foreach (['Иванов', 'иванов', 'ИВАНОВ', ' иванов ', 'петр', 'ПЁТР'] as $search) {
            $this->assertFound(['Иванов Пётр'], $search);
        }
        foreach (['алёна', 'алена', 'АЛЕНА', 'елкина', 'Ёлкина'] as $search) {
            $this->assertFound(['Алёна Ёлкина'], $search);
        }
        foreach (['садыков', 'Садыков', 'өмүр'] as $search) {
            $this->assertFound(['САДЫКОВ Өмүр'], $search);
        }

        $this->assertFound([], 'петренко');
        $this->assertFound(['Иванов Пётр', 'Алёна Ёлкина', 'САДЫКОВ Өмүр'], '');
    }

    public function test_phone_email_and_order_number_still_work()
    {
        $this->assertFound(['Иванов Пётр'], '700555');
        $this->assertFound(['Алёна Ёлкина'], '+996777333444');
        $this->assertFound(['Алёна Ёлкина'], 'elkina@mail');
        $this->assertFound(['Иванов Пётр', 'Алёна Ёлкина', 'САДЫКОВ Өмүр'], 'MAIL.TEST');

        // Номер заказа — целиком: 12 не находит заказ 512
        $this->assertFound(['Иванов Пётр'], '12');
        $this->assertFound(['Алёна Ёлкина'], '512');
    }

    public function test_search_keeps_the_status_filter()
    {
        CustomerDebt::where('order_id', 12)->update(['status' => 'paid', 'remaining_amount' => 0]);

        $this->assertFound([], 'иванов');
        $this->assertCount(1, $this->getJson('/api/collector/debts?status=paid&search=' . urlencode('иванов'))->json('data'));
    }

    public function test_inventory_adjustments_search_ignores_case()
    {
        $cement = Product::factory()->create(['name' => 'Цемент М500', 'sku' => 'Арт-7']);
        $brush  = Product::factory()->create(['name' => 'Ёршик', 'sku' => 'B-8']);
        foreach ([$cement, $brush] as $product) {
            InventoryAdjustment::create([
                'product_id' => $product->id, 'old_quantity' => 1, 'new_quantity' => 2,
                'difference' => 1, 'reason' => 'Пересчёт', 'user_id' => auth()->id(),
            ]);
        }

        $names = fn ($s) => collect($this->getJson('/api/inventory/adjustments?' . http_build_query(['search' => $s]))
            ->assertOk()->json('data'))->pluck('product.name')->all();

        $this->assertSame(['Цемент М500'], $names('цемент'));
        $this->assertSame(['Цемент М500'], $names('АРТ-7'));
        $this->assertSame(['Ёршик'], $names('ершик'));
        $this->assertSame([], $names('кирпич'));
    }
}
