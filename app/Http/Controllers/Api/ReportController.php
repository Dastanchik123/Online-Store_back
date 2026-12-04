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
        $dateFrom = $request->get('date_from', now()->startOfMonth()->toDateString());
        $dateTo   = $request->get('date_to', now()->toDateString());

        $startBalance = 0;

        $purchases = Purchase::where('supplier_id', $supplier->id)
            ->whereBetween('created_at', [$dateFrom . ' 00:00:00', $dateTo . ' 23:59:59'])
            ->get();

        $transactions = [];
        $totalDebit   = 0;
        $totalCredit  = 0;

        foreach ($purchases as $p) {
            $transactions[] = [
                'date'        => $p->created_at->format('d.m.Y'),
                'description' => "Закупка №{$p->id}",
                'debit'  => $p->total_amount,
                'credit' => 0,
            ];
            $totalDebit += $p->total_amount;

            if ($p->paid_amount > 0) {
                $transactions[] = [
                    'date'        => $p->created_at->format('d.m.Y'),
                    'description' => "Оплата по закупке №{$p->id}",
                    'debit'  => 0,
                    'credit' => $p->paid_amount,
                ];
                $totalCredit += $p->paid_amount;
            }
        }

        usort($transactions, function ($a, $b) {
            return strtotime($a['date']) - strtotime($b['date']);
        });

        $endBalance = $supplier->debt_to_supplier;

        $data = [
            'supplier'      => $supplier,
            'date_from'     => $dateFrom,
            'date_to'       => $dateTo,
            'transactions'  => $transactions,
            'start_balance' => $startBalance,
            'total_debit'   => $totalDebit,
            'total_credit'  => $totalCredit,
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
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%");
            });
        }

        $products = $query->orderBy('name')->get();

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
        $query = \App\Models\CustomerDebt::with('user', 'order');

        if ($request->filled('status') && $request->status !== 'all') {
            if ($request->status === 'active') {
                $query->whereIn('status', ['active', 'partial']);
            } else {
                $query->where('status', $request->status);
            }
        }

        if ($request->filled('search')) {
            $search = $request->search;
            $query->where(function ($q) use ($search) {
                $q->whereHas('user', function ($sq) use ($search) {
                    $sq->where('name', 'like', "%{$search}%")
                        ->orWhere('phone', 'like', "%{$search}%");
                })
                    ->orWhere('order_id', 'like', "%{$search}%");
            });
        }

        $debts          = $query->get();
        $isGrouped      = $request->boolean('isGrouped');
        $expandedGroups = $request->get('expandedGroups', []);
        $filename       = "Отчёт_по_долгам_" . date('Y-m-d');

        $rows = [];
        if ($isGrouped) {
            $headings = ['ID', 'Клиент', 'Телефон', 'Заказ №', 'Общая сумма', 'Оплачено', 'Остаток', 'Статус', 'Срок'];

            $grouped = [];
            foreach ($debts as $debt) {
                $userName           = $debt->user->name ?? 'Гость';
                $userId             = $debt->user_id ?? ('guest-' . $userName);
                $grouped[$userId][] = $debt;
            }

            foreach ($grouped as $userId => $userDebts) {
                $user      = $userDebts[0]->user;
                $userName  = $user ? $user->name : 'N/A';
                $userPhone = $user ? $user->phone : '';

                $totalSum = collect($userDebts)->sum('total_amount');
                $paidSum  = collect($userDebts)->sum('paid_amount');
                $remSum   = collect($userDebts)->sum('remaining_amount');
                $count    = count($userDebts);

                $rows[] = [
                    '',
                    $userName,
                    $userPhone,
                    $count . ' зак.',
                    $totalSum,
                    $paidSum,
                    $remSum,
                    $remSum > 0 ? 'ДОЛГ' : 'ОПЛАЧЕН',
                    '',
                ];

                if (in_array((string) $userId, $expandedGroups)) {
                    foreach ($userDebts as $d) {
                        $rows[] = [
                            $d->id,
                            '',
                            '',
                            '#' . $d->order_id,
                            $d->total_amount,
                            $d->paid_amount,
                            $d->remaining_amount,
                            $d->status,
                            $d->due_date,
                        ];
                    }
                }

                $rows[] = ['', '', '', '', '', '', '', '', ''];
            }
        } else {
            $headings = ['ID', 'Клиент', 'Телефон', 'Заказ №', 'Общая сумма', 'Оплачено', 'Остаток', 'Статус', 'Срок'];
            foreach ($debts as $d) {
                $rows[] = [
                    $d->id,
                    $d->user ? $d->user->name : 'N/A',
                    $d->user ? $d->user->phone : '',
                    '#' . $d->order_id,
                    $d->total_amount,
                    $d->paid_amount,
                    $d->remaining_amount,
                    $d->status,
                    $d->due_date,
                ];
            }
        }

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
