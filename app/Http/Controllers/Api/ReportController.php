<?php
namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Order;
use App\Models\Product;
use App\Models\Purchase;
use App\Models\Supplier;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Http\Request;

class ReportController extends Controller
{
    // Кириллица в filename= ломается для части НТТP-клиентов, поэтому
    // добавляем RFC 5987 filename* с UTF-8-именем и ASCII-запасной вариант.
    private function contentDisposition(string $filename): string
    {
        $ascii = str_replace('"', '', mb_convert_encoding($filename, 'ISO-8859-1', 'UTF-8'));
        return 'attachment; filename="' . $ascii . '"; filename*=UTF-8\'\'' . rawurlencode($filename);
    }

    public function reconciliation(Supplier $supplier, Request $request)
    {
        $request->validate([
            'date_from' => 'nullable|date',
            'date_to'   => 'nullable|date|after_or_equal:date_from',
        ]);

        $from = \Carbon\Carbon::parse($request->get('date_from', now()->startOfMonth()->toDateString()))->startOfDay();
        $to   = \Carbon\Carbon::parse($request->get('date_to', now()->toDateString()))->endOfDay();

        // Акт составляется по данным магазина (покупателя), счёт расчётов с поставщиком:
        //   кредит — поставщик отгрузил товар (наш долг растёт);
        //   дебет  — мы оплатили или вернули товар (наш долг уменьшается).
        // Сальдо > 0 — магазин должен поставщику, < 0 — поставщик должен магазину.
        $entries = [];

        $purchases = Purchase::where('supplier_id', $supplier->id)
            ->where('created_at', '<=', $to)
            ->get();
        foreach ($purchases as $p) {
            $entries[] = [
                'at'          => $p->created_at,
                'description' => "Приход товара, закупка №{$p->id}",
                'debit'       => 0.0,
                'credit'      => (float) $p->total_amount,
            ];
        }

        // Оплаты — по дате самого платежа, а не закупки: доплата могла быть позже
        $payments = \App\Models\FinancialTransaction::where('trackable_type', Purchase::class)
            ->whereIn('trackable_id', $purchases->pluck('id'))
            ->whereIn('category', ['purchase', 'purchase_payment'])
            ->where('created_at', '<=', $to)
            ->get();
        foreach ($payments as $t) {
            $entries[] = [
                'at'          => $t->created_at,
                'description' => "Оплата по закупке №{$t->trackable_id}",
                'debit'       => (float) $t->amount,
                'credit'      => 0.0,
            ];
        }

        // Проведённые возвраты уменьшают долг; отменённые в учёте не действуют
        $returns = \App\Models\SupplierReturn::where('supplier_id', $supplier->id)
            ->where('status', 'confirmed')
            ->whereDate('return_date', '<=', $to->toDateString())
            ->get();
        foreach ($returns as $r) {
            $entries[] = [
                'at'          => $r->return_date->copy()->setTimeFrom($r->confirmed_at ?? $r->created_at),
                'description' => "Возврат товара поставщику №{$r->id}",
                'debit'       => (float) $r->total_amount,
                'credit'      => 0.0,
            ];
        }

        usort($entries, fn ($a, $b) => $a['at'] <=> $b['at']);

        $startBalance = 0.0;
        $totalDebit   = 0.0;
        $totalCredit  = 0.0;
        $transactions = [];
        foreach ($entries as $e) {
            if ($e['at'] < $from) {
                $startBalance += $e['credit'] - $e['debit'];
                continue;
            }
            $totalDebit  += $e['debit'];
            $totalCredit += $e['credit'];
            $transactions[] = [
                'date'        => $e['at']->format('d.m.Y'),
                'description' => $e['description'],
                'debit'       => $e['debit'],
                'credit'      => $e['credit'],
            ];
        }

        $startBalance = round($startBalance, 2);
        $endBalance   = round($startBalance + $totalCredit - $totalDebit, 2);

        $data = [
            'supplier'      => $supplier,
            'date_from'     => $from->format('d.m.Y'),
            'date_to'       => $to->format('d.m.Y'),
            'act_date'      => now()->format('d.m.Y'),
            'transactions'  => $transactions,
            'start_balance' => $startBalance,
            'total_debit'   => round($totalDebit, 2),
            'total_credit'  => round($totalCredit, 2),
            'end_balance'   => $endBalance,
            'settings'      => $this->getReceiptSettings(),
        ];

        $pdf = Pdf::loadView('pdf.reconciliation', $data);
        $supplierName = str_replace(['/', '\\'], '-', $supplier->name);
        return $pdf->download("Сверка_{$supplierName}_№{$supplier->id}.pdf");
    }

    public function purchase(Purchase $purchase)
    {
        $purchase->load(['supplier', 'items.product']);
        $pdf = Pdf::loadView('pdf.purchase', ['purchase' => $purchase, 'settings' => $this->getReceiptSettings()]);
        return $pdf->download("Накладная_закупка_№{$purchase->id}.pdf");
    }

    public function products(Request $request)
    {
        $pdf = (new \App\Support\ReportExportService())->productsPdf($request->query());
        return response($pdf, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => $this->contentDisposition('Отчёт_по_товарам.pdf'),
        ]);
    }

    public function productsExcel(Request $request)
    {
        $query = Product::query()->with('category');

        if ($request->filled('category_id')) {
            $query->where('category_id', $request->category_id);
        }
        if ($request->filled('is_active')) {
            $query->where('is_active', $request->boolean('is_active'));
        }
        if ($request->filled('in_stock')) {
            $query->where('in_stock', $request->boolean('in_stock'));
        }
        if ($request->filled('search')) {
            // Тот же поиск, что в списке «Товары» (ProductController, search_strict):
            // обычный LIKE различает регистр, и файл расходился бы с экраном
            $search = trim($request->search);
            $query->whereIn('id', \App\Support\TextSearch::productIds($search));
        }

        $products = $query->orderBy('name')->orderBy('id')->get();

        $headings = ['ID', 'Название', 'SKU', 'Категория', 'Закупка', 'Продажа', 'Акция', 'Остаток', 'Статус'];
        $rows     = [];
        foreach ($products as $p) {
            $rows[] = [
                $p->id,
                $p->name,
                $p->sku,
                $p->category ? $p->category->name : 'Без категории',
                $p->purchase_price,
                $p->price,
                $p->sale_price,
                $p->stock_quantity,
                $p->is_active ? 'Активен' : 'Скрыт',
            ];
        }

        return $this->exportExcel($rows, $headings, "Отчёт_по_товарам_" . date('Y-m-d'));
    }

    public function debtsPdf(Request $request)
    {
        $pdf = (new \App\Support\ReportExportService())->debtsPdf($request->query());
        return response($pdf, 200, [
            'Content-Type'        => 'application/pdf',
            'Content-Disposition' => $this->contentDisposition('Отчёт_по_долгам_' . date('Y-m-d') . '.pdf'),
        ]);
    }

    public function debtsExcel(Request $request)
    {
        $query = \App\Models\CustomerDebt::with('user:id,name,phone');

        if ($request->filled('status') && $request->status !== 'all') {
            if ($request->status === 'active') {
                $query->whereIn('status', ['active', 'partial']);
            } else {
                $query->where('status', $request->status);
            }
        }

        // Тот же поиск, что в списке «Долги клиентов»
        \App\Support\DebtSearch::apply($query, $request->search);

        // Одна строка на клиента: имя и общая сумма долга (см. DebtGrouping)
        $clients  = \App\Support\DebtGrouping::byClient($query->get());
        $filename = "Отчёт_по_долгам_" . date('Y-m-d');
        $headings = ['№', 'Клиент', 'Телефон', 'Заказов', 'Сумма долга'];

        $rows = [];
        foreach ($clients as $i => $c) {
            $rows[] = [$i + 1, $c['name'], $c['phone'], $c['count'], round($c['remaining'], 2)];
        }
        $rows[] = ['', 'ИТОГО', '', array_sum(array_column($clients, 'count')), round(array_sum(array_column($clients, 'remaining')), 2)];

        return $this->exportExcel($rows, $headings, $filename);
    }

    public function order(Order $order)
    {
        // Покупатель — только свой заказ. 404, а не 403: номера идут подряд,
        // и чужие заказы не должны выдавать, что они существуют
        $viewer = request()->user();
        abort_if($viewer->role === 'user' && (int) $order->user_id !== (int) $viewer->id, 404);

        $order->load(['items.product', 'user', 'shippingAddress', 'staff']);
        $settings = $this->getReceiptSettings();

        $pdf = Pdf::loadView('pdf.order', array_merge(['order' => $order, 'settings' => $settings], $settings));
        return $pdf->stream("Накладная_заказ_№{$order->id}.pdf");
    }

    public function thermalReceipt(Order $order)
    {
        $order->load(['items.product', 'user', 'shippingAddress', 'staff']);
        $settings = $this->getReceiptSettings();

        // Высота чека зависит от количества позиций, чтобы весь чек уместился
        // на одной непрерывной "ленте" вместо разбивки на несколько страниц.
        $itemCount = $order->items->count();
        // Запас под увеличенные для термопечати шрифты (13px строки, 20px итог)
        $height = max(560, 380 + $itemCount * 40);

        $pdf = Pdf::loadView('pdf.thermal_receipt', array_merge(['order' => $order, 'settings' => $settings], $settings));
        $pdf->setPaper([0, 0, 226.77, $height], 'portrait');
        return $pdf->stream("Чек_№{$order->id}.pdf");
    }

    public function orderHtml(Order $order)
    {
        $order->load(['items.product', 'user', 'shippingAddress', 'staff']);
        $settings = $this->getReceiptSettings();
        return view('pdf.order', array_merge(['order' => $order], $settings));
    }

    public function thermalReceiptHtml(Order $order)
    {
        $order->load(['items.product', 'user', 'shippingAddress', 'staff']);
        $settings = $this->getReceiptSettings();
        return view('pdf.thermal_receipt', array_merge(['order' => $order, 'settings' => $settings], $settings));
    }

    private function getReceiptSettings()
    {
        $keys = [
            'receipt_header',
            'receipt_title',
            'receipt_phone',
            'receipt_footer',
            'site_name',
            'site_inn',
            'contact_phone',
            'contact_address',
            'receipt_public_url',
        ];

        $settings = \App\Models\Setting::whereIn('key', $keys)->pluck('value', 'key');

        return [
            'receipt_header'  => $settings['receipt_header'] ?? $settings['site_name'] ?? 'Shop',
            'receipt_title'   => $settings['receipt_title'] ?? '',
            'receipt_phone'   => $settings['receipt_phone'] ?? $settings['contact_phone'] ?? '',
            'receipt_footer'  => $settings['receipt_footer'] ?? "СПАСИБО ЗА ПОКУПКУ!\nТовар обмену и возврату подлежит\nв течение 14 дней при наличии чека",
            'site_name'       => $settings['site_name'] ?? 'Мой Магазин',
            'site_inn'        => $settings['site_inn'] ?? null,
            'contact_phone'   => $settings['contact_phone'] ?? null,
            'contact_address' => $settings['contact_address'] ?? null,
            'receipt_public_url' => $settings['receipt_public_url'] ?? null,
        ];
    }

    public function barcode(Product $product)
    {
        $pdf = Pdf::loadView('pdf.barcode', ['product' => $product]);
        $pdf->setPaper([0, 0, 164.41, 113.39], 'portrait');
        return $pdf->stream("Штрихкод_{$product->sku}.pdf");
    }

    // Настоящий .xlsx: HTML-таблица под видом .xls вызывала предупреждение
    // в Excel 2013 и не открывалась на телефонах
    private function exportExcel($rows, $headings, $filename)
    {
        return response(\App\Support\XlsxWriter::build($headings, $rows, 'Отчёт'), 200, [
            'Content-Type'        => 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'Content-Disposition' => $this->contentDisposition($filename . '.xlsx'),
        ]);
    }
}
