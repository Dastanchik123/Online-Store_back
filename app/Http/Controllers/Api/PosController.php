<?php
namespace App\Http\Controllers\Api;

use App\Support\TextSearch;
use App\Exceptions\OrderStateException;
use App\Exceptions\PaymentProviderUnavailableException;
use App\Http\Controllers\Controller;
use App\Models\Cart;
use App\Models\FinancialTransaction;
use App\Models\Order;
use App\Models\Product;
use App\Services\Pos\PosSaleService;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class PosController extends Controller
{
    public function __construct(private PosSaleService $sales)
    {
    }

    public function summary(Request $request)
    {
        $today   = now()->startOfDay();
        $staffId = $request->get('staff_id');

        // Кассир без права reports.view видит только свою выручку,
        // даже если попробует запросить чужой staff_id напрямую через API.
        if (!$request->user()->hasPermission('reports.view')) {
            $staffId = $request->user()->id;
        }

        $cashQuery = FinancialTransaction::where('type', 'income')
            ->whereDate('created_at', $today)
            ->where('category', PosSaleService::CATEGORY_CASH);

        // QR GoPay; «Перевод» — старые продажи до перехода на QR
        $qrQuery = FinancialTransaction::where('type', 'income')
            ->whereDate('created_at', $today)
            ->where(function ($q) {
                $q->where('category', PosSaleService::CATEGORY_QR)
                    ->orWhere('category', 'like', '%POS - Перевод%');
            });

        if ($staffId) {
            $cashQuery->whereHasMorph('trackable', [Order::class], function ($q) use ($staffId) {
                $q->where('staff_id', $staffId);
            });
            $qrQuery->whereHasMorph('trackable', [Order::class], function ($q) use ($staffId) {
                $q->where('staff_id', $staffId);
            });
        }

        $cashConfirmed = (float) $cashQuery->sum('amount');
        $qrConfirmed   = (float) $qrQuery->sum('amount');

        $salesCountQuery = Order::whereDate('created_at', $today)
            ->where('channel', Order::CHANNEL_POS)
            ->whereNotIn('status', ['cancelled']);

        if ($staffId) {
            $salesCountQuery->where('staff_id', $staffId);
        }

        return response()->json([
            'cash_total'  => $cashConfirmed,
            'qr_total'    => $qrConfirmed,
            'total'       => $cashConfirmed + $qrConfirmed,
            'sales_count' => $salesCountQuery->count(),
        ]);
    }

    public function store(Request $request)
    {
        $validated = $request->validate([
            'items'              => 'required|array|min:1',
            'items.*.product_id' => 'required|exists:products,id',
            'items.*.quantity'   => 'required|numeric|min:0.001',
            'items.*.is_package' => 'nullable|boolean',
            'items.*.price'      => 'required|numeric|min:0',
            'items.*.barcode'    => 'nullable|string|max:32',
            'user_id'            => 'nullable|exists:users,id',
            'cash_amount'        => 'required|numeric|min:0',
            // QR-часть смешанной оплаты (GoPay). Ручной «перевод» больше не
            // принимается — его нельзя проверить.
            'qr_amount'          => 'nullable|numeric|min:0',
            'is_debt'            => 'boolean',
            'due_date'           => 'nullable|date|after:today',
            // Скидку касса не присылает готовой суммой: купон сервер
            // пересчитывает сам по коду, ручная скидка проверяется по правам.
            'coupon_code'        => 'nullable|string|max:64',
            'manual_discount'    => 'nullable|numeric|min:0',
        ]);

        if ((float) $request->input('transfer_amount', 0) > 0) {
            return response()->json([
                'message' => 'Оплата переводом больше не принимается — используйте QR. Обновите страницу кассы.',
            ], 422);
        }

        // Касса со сменой присылает её номер: продажа попадёт в X/Z-отчёт.
        // Смена закрыта (например, с другого компьютера) — чек не проводим.
        $validated['pos_shift_id'] = app(\App\Services\Pos\PosShiftService::class)->fromRequest($request)?->id;

        try {
            $result = $this->sales->create($validated, $request->user());
        } catch (PaymentProviderUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        return response()->json($this->presentSale($result['order'], $result['payment']), 201);
    }

    // Экран ожидания QR: опрос состояния; ?check=1 — спросить и провайдера
    public function saleStatus(Request $request, Order $order)
    {
        $this->authorizeSale($request, $order);

        $order = $this->sales->status($order, $request->boolean('check'));

        return response()->json($this->presentSale($order, $order->payments->whereIn('status', ['pending', 'processing'])->last()));
    }

    public function cancelSale(Request $request, Order $order)
    {
        $this->authorizeSale($request, $order);

        // Кассир отменяет только свой неоплаченный QR-чек; остальное — с правом «Управление заказами»
        $user = $request->user();
        if (! $user->hasPermission('orders.edit') && ($order->staff_id !== $user->id || $order->status !== 'pending')) {
            return response()->json(['message' => 'Кассир может отменить только свою неоплаченную продажу. Остальное — администратор.'], 403);
        }

        if ($order->status !== 'pending') {
            return response()->json(['message' => 'Продажа уже не ожидает оплаты.'], 409);
        }

        try {
            $order = $this->sales->cancelPending($order);
        } catch (OrderStateException $e) {
            return response()->json(['message' => $e->getMessage(), 'order' => $this->presentSale($order->fresh(['items.product', 'user']), null)], 409);
        } catch (PaymentProviderUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        return response()->json($this->presentSale($order->load(['items.product', 'user']), null));
    }

    public function regenerateSaleQr(Request $request, Order $order)
    {
        $this->authorizeSale($request, $order);

        try {
            $payment = $this->sales->regenerateQr($order);
        } catch (OrderStateException $e) {
            return response()->json(['message' => $e->getMessage(), 'order' => $this->presentSale($order->fresh(['items.product', 'user']), null)], 409);
        } catch (PaymentProviderUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        return response()->json($this->presentSale($order->fresh(['items.product', 'user']), $payment));
    }

    // Вместо QR покупатель платит наличными — тем же чеком
    public function payCash(Request $request, Order $order)
    {
        $this->authorizeSale($request, $order);

        // Сколько дал покупатель; пусто — ровно к оплате
        $validated = $request->validate(['cash_amount' => 'nullable|numeric|min:0|max:99999999']);

        $shift = app(\App\Services\Pos\PosShiftService::class)->fromRequest($request);

        try {
            $order = $this->sales->payWithCash(
                $order,
                $request->user(),
                isset($validated['cash_amount']) ? (float) $validated['cash_amount'] : null,
                $shift?->id
            );
        } catch (OrderStateException $e) {
            return response()->json(['message' => $e->getMessage(), 'order' => $this->presentSale($order->fresh(['items.product', 'user']), null)], 409);
        } catch (PaymentProviderUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        return response()->json($this->presentSale($order->load(['items.product', 'user']), null));
    }

    // Заказ кассы + данные QR для экрана оплаты (qr_value, expires_at)
    private function presentSale(Order $order, $payment): array
    {
        $data = $order->toArray();
        // Строка «Кассир» на чеке: только имя, без остальных данных сотрудника
        $data['cashier_name'] = $order->staff()->value('name');
        $data['awaiting_payment'] = $order->status === 'pending';
        $data['qr_payment'] = $payment
            ? array_merge(
                json_decode((string) $payment->payment_details, true) ?: [],
                ['id' => $payment->id, 'amount' => (float) $payment->amount]
            )
            : null;
        // Чек ждёт оплату, а QR уже не действует: declined | expired | closed
        $data['qr_closed_reason'] = $payment ? null : $this->sales->qrClosedReason($order);

        return $data;
    }

    // Продажа кассы — её кассир или персонал с правом на заказы
    private function authorizeSale(Request $request, Order $order): void
    {
        $user = $request->user();

        abort_if($order->channel !== Order::CHANNEL_POS, 404);
        abort_if($order->staff_id !== $user->id && ! $user->hasPermission('orders.edit'), 403);
    }

    public function searchProducts(Request $request)
    {
        $search = trim((string) $request->get('q'));
        if (! $search) {
            return response()->json([]);
        }

        $query = Product::where('is_active', true);

        // Короткий артикул кассира = ID товара: чисто цифровой запрос ищет ещё и по нему.
        $idMatch = ctype_digit($search) && strlen($search) <= 9 ? (int) $search : null;

        // На кассе критично не промахнуться по опечатке кассира — та же логика
        // нечёткого поиска (триграммы + Левенштейн), что и в каталоге
        // (ProductController::buildIndexPayload), доступна только на Postgres
        // (pg_trgm/fuzzystrmatch). В тестах/sqlite падаем обратно на LIKE.
        // Точное совпадение артикула (ID) или sku/штрихкода — всегда первым
        // (этот orderBy добавляется раньше остальных).
        $query->orderByRaw('CASE WHEN id = ? OR sku = ? THEN 0 ELSE 1 END', [$idMatch ?? 0, $search]);

        // Регистр и опечатки — через TextSearch: ilike и pg_trgm в локали C
        // базы не работают с кириллицей («клей» не находил «Клей»)
        $direct = function ($q) use ($search, $idMatch) {
            TextSearch::whereContains($q, 'name', $search);
            TextSearch::orWhereContains($q, 'sku', $search);
            if ($idMatch !== null) {
                $q->orWhere('id', $idMatch);
            }
        };

        if ((clone $query)->where($direct)->exists()) {
            $needle = TextSearch::normalize($search);
            $name   = TextSearch::column('name');
            $query->where($direct)
                ->orderByRaw("CASE WHEN {$name} LIKE ? THEN 0 ELSE 1 END", [$needle . '%']);
        } else {
            $ids = TextSearch::fuzzyRank((clone $query)->reorder()->pluck('name', 'id')->all(), $search, 10);
            if (! $ids) {
                return response()->json([]);
            }
            TextSearch::orderByIds($query->whereIn('id', $ids), $ids);
        }

        return response()->json($query->limit(10)->get());
    }

    public function getAllProducts()
    {
        $products = Product::where('is_active', true)
            ->get(['id', 'name', 'sku', 'sale_price', 'price', 'stock_quantity', 'unit', 'package_unit', 'package_size', 'package_price', 'is_weighted', 'min_weight', 'max_weight']);

        return response()->json($products);
    }

    public function getStaff()
    {
        // Персонал — любая роль, кроме покупателя (как в middleware IsStaff):
        // роли динамические, новые не должны выпадать из списка
        $staff = \App\Models\User::where('role', '!=', 'user')->get(['id', 'name', 'role']);
        return response()->json($staff);
    }

    // Поиск покупателя для продажи в долг. Кассир не имеет доступа к /users
    // (только superadmin), поэтому отдаём здесь лишь поля, нужные кассе.
    public function searchCustomers(Request $request)
    {
        $search = trim((string) $request->get('search'));
        if (mb_strlen($search) < 2) {
            return response()->json(['data' => []]);
        }

        // Номер хранится как +996XXXXXXXXX, а кассир вводит как привык:
        // «0555 12 34», «555-123» — ищем по цифрам без ведущего 0/996
        $digits = preg_replace('/^(996|0)/', '', preg_replace('/\D+/', '', $search));

        $customers = \App\Models\User::where('role', 'user')
            ->where(function ($q) use ($search, $digits) {
                TextSearch::whereContains($q, 'name', $search);
                TextSearch::orWhereContains($q, 'email', $search);
                $q->orWhere('phone', 'like', "%{$search}%");
                if (strlen($digits) >= 3) {
                    $q->orWhere('phone', 'like', "%{$digits}%");
                }
            })
            ->orderBy('name')
            ->limit(20)
            ->get(['id', 'uuid', 'name', 'phone', 'email', 'avatar_path']);

        return response()->json(['data' => $customers]);
    }

    // Новый покупатель с кассы: имя и номер. Он сразу может войти на сайт по
    // этому номеру через SMS и увидит свои покупки и долги. Если номер уже
    // есть — возвращается существующий клиент (кассир не создаст дубль).
    public function createCustomer(Request $request)
    {
        $validated = $request->validate([
            'name'  => 'required|string|max:255',
            'phone' => 'required|string|max:32',
            // Фото должника: снимок с камеры или загруженный файл
            'photo' => 'nullable|image|mimes:jpeg,png,jpg,webp|max:10240',
        ]);

        $phone = \App\Support\Phone::normalize($validated['phone']);
        if ($phone === null) {
            return response()->json([
                'message' => 'Введите номер полностью: 9 цифр после +996.',
                'errors'  => ['phone' => ['Введите номер полностью: 9 цифр после +996.']],
            ], 422);
        }

        $existing = \App\Models\User::withTrashed()->where('phone', $phone)->first();
        if ($existing) {
            if ($existing->trashed() || $existing->role !== 'user') {
                return response()->json([
                    'message' => 'Этот номер уже занят и не может быть клиентом.',
                    'errors'  => ['phone' => ['Этот номер уже занят и не может быть клиентом.']],
                ], 422);
            }

            // Чужое фото молча не затираем: только если у клиента его ещё нет
            if ($request->hasFile('photo') && ! $existing->avatar_path) {
                $existing->update(['avatar_path' => $request->file('photo')->store('avatars', 'public')]);
            }

            return response()->json(['customer' => $existing->only(['id', 'uuid', 'name', 'phone', 'email', 'avatar_path', 'avatar_url']), 'existing' => true]);
        }

        $customer = \App\Models\User::create([
            'name'     => trim($validated['name']),
            'phone'    => $phone,
            'role'     => 'user',
            'password' => \Illuminate\Support\Facades\Hash::make(\Illuminate\Support\Str::random(40)),
            'avatar_path' => $request->hasFile('photo') ? $request->file('photo')->store('avatars', 'public') : null,
        ]);

        return response()->json(['customer' => $customer->only(['id', 'uuid', 'name', 'phone', 'email', 'avatar_path', 'avatar_url']), 'existing' => false], 201);
    }

    // Фото клиента (должника) с кассы: добавить или заменить. Кассир не имеет
    // прав на /users, поэтому отдельный маршрут — и только для покупателей.
    public function setCustomerPhoto(Request $request, \App\Models\User $user)
    {
        if ($user->trashed() || $user->role !== 'user') {
            return response()->json(['message' => 'Фото можно добавить только покупателю.'], 422);
        }

        $request->validate(['photo' => 'required|image|mimes:jpeg,png,jpg,webp|max:10240']);

        $old = $user->avatar_path;
        $user->update(['avatar_path' => $request->file('photo')->store('avatars', 'public')]);
        if ($old) {
            \Illuminate\Support\Facades\Storage::disk('public')->delete($old);
        }

        return response()->json(['customer' => $user->only(['id', 'uuid', 'name', 'phone', 'email', 'avatar_path', 'avatar_url'])]);
    }

    // Покупатель собрал корзину сканером на /tsd и получил QR (см.
    // CartController::checkoutQr). Здесь касса читает актуальное содержимое
    // той же корзины по cart_id из токена — и сразу забирает товары
    // (очищает корзину), чтобы повторный скан того же QR не задвоил продажу.
    public function scanCheckout(Request $request)
    {
        $request->validate(['token' => 'required|string']);

        try {
            $payload = json_decode(Crypt::decryptString($request->token), true);
        } catch (DecryptException $e) {
            return response()->json(['message' => 'QR-код недействителен'], 422);
        }

        if (! is_array($payload) || empty($payload['cart_id']) || empty($payload['exp'])) {
            return response()->json(['message' => 'QR-код повреждён'], 422);
        }

        if ($payload['exp'] < now()->timestamp) {
            return response()->json(['message' => 'QR-код истёк — попросите покупателя пересканировать товары'], 410);
        }

        $cart = Cart::with('items.product')->find($payload['cart_id']);
        if (! $cart || $cart->items->isEmpty()) {
            return response()->json(['message' => 'Корзина пуста или уже использована'], 404);
        }

        $items = $cart->items
            ->filter(fn ($item) => $item->product && $item->product->is_active)
            ->map(function ($item) {
                $product = $item->product;
                return [
                    'product_id'     => $product->id,
                    'sku'            => $product->sku,
                    'name'           => $product->name,
                    'price'          => $product->final_price,
                    'quantity'       => min($item->quantity, max($product->stock_quantity, 0)),
                    'stock_quantity' => $product->stock_quantity,
                    'image_url'      => $product->image_url,
                ];
            })
            ->filter(fn ($item) => $item['quantity'] > 0)
            ->values();

        $cart->items()->delete();

        return response()->json(['items' => $items]);
    }
}
