<?php

namespace App\Http\Controllers\Api;

use App\Contracts\SmsSender;
use App\Exceptions\SmsSendException;
use App\Http\Controllers\Controller;
use App\Models\CustomerDebt;
use App\Models\DebtContact;
use App\Models\User;
use App\Services\Debts\DebtPaymentService;
use App\Services\Push\PushNotificationService;
use App\Support\DebtGrouping;
use App\Support\Phone;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Log;

/**
 * Страница «Взыскание»: открытые долги с просрочкой по сроку оплаты, журнал
 * контактов с должником (звонок, SMS, визит, обещание) и напоминания по SMS.
 * Оплата долга — прежние маршруты accounting/debts/{debt}/pay и /qr.
 * Права — debts.view (отдельной роли «коллектор» пока нет).
 */
class CollectorController extends Controller
{
    // Группы по просрочке: ключ → подпись и цвет для интерфейса
    public const BUCKETS = ['upcoming', 'today', 'd1_7', 'd8_30', 'd31_90', 'd90_plus', 'no_date'];

    // Повторное SMS по тому же долгу раньше этого срока — почти наверняка двойной клик
    private const SMS_COOLDOWN_MINUTES = 10;

    public function __construct(private SmsSender $sms, private DebtPaymentService $debtPayments, private PushNotificationService $push)
    {
    }

    public function index(Request $request)
    {
        $filters = $this->validateFilters($request);

        $query = $this->filtered($filters, withBucket: true);
        $query = $this->sorted($query, $filters);

        $perPage   = min(max((int) ($filters['per_page'] ?? 25), 1), 200);
        $paginator = $query->paginate($perPage);

        $this->decorate($paginator->getCollection());

        return response()->json(array_merge($paginator->toArray(), [
            'summary' => $this->summary($filters),
        ]));
    }

    // Те же фильтры и сортировка, но файлом: CSV с «;» и BOM открывается в Excel
    public function export(Request $request)
    {
        $filters = $this->validateFilters($request);
        $query   = $this->filtered($filters, withBucket: true);

        // Одна строка на клиента: имя и общая сумма долга по долгам, которые
        // прошли фильтры страницы (см. DebtGrouping)
        $grouping = new DebtGrouping();
        $query->setEagerLoads([])->with('user:id,name,phone')->chunkById(500, fn ($debts) => $grouping->add($debts));
        $clients = $grouping->rows();

        return response()->streamDownload(function () use ($clients) {
            $out = fopen('php://output', 'w');
            fwrite($out, "\xEF\xBB\xBF");
            fputcsv($out, ['№', 'Клиент', 'Телефон', 'Заказов', 'Сумма долга'], ';');

            foreach ($clients as $i => $c) {
                fputcsv($out, [$i + 1, $c['name'], $c['phone'], $c['count'], round($c['remaining'], 2)], ';');
            }
            fputcsv($out, ['', 'ИТОГО', '', array_sum(array_column($clients, 'count')), round(array_sum(array_column($clients, 'remaining')), 2)], ';');

            fclose($out);
        },'collector_' . now()->format('Y-m-d') . '.csv', ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function contacts(CustomerDebt $debt)
    {
        return response()->json(
            $debt->contacts()->with('author:id,name')->latest('id')->limit(100)->get()
        );
    }

    public function storeContact(Request $request, CustomerDebt $debt)
    {
        return $this->createContact($request, $debt);
    }

    private function createContact(Request $request, CustomerDebt $debt)
    {
        $data = $request->validate([
            'type'           => 'required|in:' . implode(',', DebtContact::TYPES),
            'outcome'        => 'nullable|in:' . implode(',', DebtContact::OUTCOMES),
            'note'           => 'nullable|string|max:1000',
            'promise_date'   => 'nullable|date|after_or_equal:today',
            'promise_amount' => 'nullable|numeric|min:0.01',
        ]);

        if (! empty($data['promise_amount']) && empty($data['promise_date'])) {
            return response()->json(['message' => 'Укажите дату, когда клиент обещал оплатить.'], 422);
        }
        // «Обещал» без даты не поможет в следующий раз
        if (($data['outcome'] ?? null) === 'promised' && empty($data['promise_date'])) {
            return response()->json(['message' => 'Укажите дату обещанной оплаты.'], 422);
        }

        $contact = $debt->contacts()->create($data + ['user_id' => auth()->id()]);

        return response()->json($contact->load('author:id,name'), 201);
    }

    public function destroyContact(DebtContact $contact)
    {
        $contact->delete();

        return response()->json(['message' => 'Запись удалена']);
    }

    // SMS-напоминание по одному долгу
    public function sms(Request $request, CustomerDebt $debt)
    {
        $data = $request->validate(['text' => 'nullable|string|max:400']);

        $result = $this->remind(collect([$debt->load('user')]), $data['text'] ?? null);

        if ($result['status'] !== 'sent') {
            return response()->json(['message' => $result['reason']], 422);
        }

        return response()->json(['message' => 'SMS отправлено', 'text' => $result['text']]);
    }

    // Напоминание уведомлением в приложении клиента — бесплатно, текст можно изменить
    public function push(Request $request, CustomerDebt $debt)
    {
        $data = $request->validate(['text' => 'nullable|string|max:300']);

        $result = $this->remindPush(collect([$debt->load('user')]), $data['text'] ?? null);

        if ($result['status'] !== 'sent') {
            return response()->json(['message' => $result['reason']], 422);
        }

        return response()->json(['message' => 'Уведомление отправлено', 'text' => $result['text']]);
    }

    public function clientPush(Request $request, int $clientId)
    {
        $data = $request->validate(['text' => 'nullable|string|max:300']);

        $debts = CustomerDebt::with('user')
            ->where('user_id', $clientId)
            ->whereIn('status', ['active', 'partial'])
            ->orderBy('id')
            ->get();

        $result = $this->remindPush($debts, $data['text'] ?? null);

        if ($result['status'] !== 'sent') {
            return response()->json(['message' => $result['reason']], 422);
        }

        return response()->json(['message' => 'Уведомление отправлено', 'text' => $result['text']]);
    }

    // Есть ли у клиента приложение с уведомлениями: без него блок «Уведомление» не показываем
    public function pushStatus(int $clientId)
    {
        $available = $this->push->isEnabled()
            && \App\Models\PushToken::where('user_id', $clientId)->exists();

        return response()->json(['available' => $available]);
    }

    // Заготовка текста: клиент с несколькими долгами — одна общая сумма
    public function reminderText(Request $request, int $clientId)
    {
        $debts = CustomerDebt::with('user')
            ->where('user_id', $clientId)
            ->whereIn('status', ['active', 'partial'])
            ->orderBy('id')
            ->get();

        if ($debts->isEmpty()) {
            return response()->json(['message' => 'У клиента нет открытых долгов.'], 422);
        }

        return response()->json(['text' => $this->defaultText($debts->first()->user?->name, $debts)]);
    }

    // SMS-напоминание выбранным должникам: одно сообщение на клиента с суммой выбранных долгов
    public function smsBulk(Request $request)
    {
        $data = $request->validate([
            'debt_ids'   => 'required_without:user_ids|array|min:1|max:50',
            'debt_ids.*' => 'integer',
            'user_ids'   => 'required_without:debt_ids|array|min:1|max:50',
            'user_ids.*' => 'integer',
            'text'       => 'nullable|string|max:400',
        ]);

        $debts = CustomerDebt::with('user')
            ->where(function ($q) use ($data) {
                if (! empty($data['debt_ids'])) {
                    $q->whereIn('id', $data['debt_ids']);
                }
                // Клиент целиком: все его открытые долги — одно сообщение с общей суммой
                if (! empty($data['user_ids'])) {
                    $q->orWhere(fn ($w) => $w->whereIn('user_id', $data['user_ids'])
                        ->whereIn('status', ['active', 'partial']));
                }
            })
            ->get()
            ->groupBy('user_id');

        $sent = 0;
        $skipped = [];
        foreach ($debts as $group) {
            try {
                $result = $this->remind($group, $data['text'] ?? null);
            } catch (SmsSendException $e) {
                $result = ['status' => 'failed', 'reason' => 'шлюз не принял сообщение'];
            }

            if ($result['status'] === 'sent') {
                $sent++;
            } else {
                $skipped[] = ['client' => $group->first()->user->name ?? '—', 'reason' => $result['reason']];
            }
        }

        return response()->json(['sent' => $sent, 'skipped' => $skipped]);
    }

    // ── Клиенты: одна строка на должника, общий долг и его долги внутри ──

    /**
     * Открытые долги, сгруппированные по клиенту. Группировка, фильтры,
     * сортировка и страницы — в PHP по одному агрегатному запросу: так работает
     * одинаково на любой базе, а клиентов с долгом немного.
     * Цвет и группа клиента — по его самому давнему сроку оплаты.
     */
    public function clients(Request $request)
    {
        $f     = $this->validateFilters($request);
        $today = Carbon::today();

        $base = CustomerDebt::query()
            ->whereIn('status', ['active', 'partial'])
            ->where('remaining_amount', '>', 0);

        if (! empty($f['search'])) {
            $base->whereIn('user_id', $this->searchUserIds(trim($f['search'])));
        }

        $rows = $base
            ->selectRaw('user_id, SUM(remaining_amount) as total_remaining, SUM(total_amount) as total_amount, SUM(paid_amount) as total_paid, COUNT(*) as debts_count, MIN(due_date) as oldest_due')
            ->groupBy('user_id')
            ->get();

        // Контакты по клиенту: по всем его долгам сразу
        $stats = $rows->isEmpty() ? collect() : DebtContact::query()
            ->join('customer_debts', 'customer_debts.id', '=', 'debt_contacts.customer_debt_id')
            ->whereNull('customer_debts.deleted_at')
            ->whereIn('customer_debts.user_id', $rows->pluck('user_id'))
            ->groupBy('customer_debts.user_id')
            ->selectRaw('customer_debts.user_id as uid, MAX(debt_contacts.created_at) as last_at, MAX(debt_contacts.promise_date) as promise, COUNT(*) as cnt')
            ->get()
            ->keyBy('uid');

        $items = $rows->map(function ($r) use ($stats, $today) {
            $st   = $stats->get($r->user_id);
            $days = $r->oldest_due ? (int) Carbon::parse($r->oldest_due)->startOfDay()->diffInDays($today, false) : null;

            return [
                'user_id'         => (int) $r->user_id,
                'total_remaining' => round((float) $r->total_remaining, 2),
                'total_amount'    => round((float) $r->total_amount, 2),
                'total_paid'      => round((float) $r->total_paid, 2),
                'debts_count'     => (int) $r->debts_count,
                'oldest_due'      => $r->oldest_due ? Carbon::parse($r->oldest_due)->toDateString() : null,
                'days_overdue'    => $days,
                'bucket'          => $this->bucketFor($days),
                'last_at'         => $st?->last_at ? Carbon::parse($st->last_at) : null,
                'promise'         => $st?->promise ? Carbon::parse($st->promise)->toDateString() : null,
                'contacts_count'  => (int) ($st->cnt ?? 0),
            ];
        });

        $items = $items->filter(function ($c) use ($f, $today) {
            if (isset($f['min_amount']) && $f['min_amount'] !== '' && $c['total_remaining'] < (float) $f['min_amount']) {
                return false;
            }
            if (isset($f['max_amount']) && $f['max_amount'] !== '' && $c['total_remaining'] > (float) $f['max_amount']) {
                return false;
            }

            $t = $today->toDateString();
            $promiseOk = match ($f['promise'] ?? 'all') {
                'none'   => $c['promise'] === null,
                'active' => $c['promise'] !== null && $c['promise'] >= $t,
                'today'  => $c['promise'] === $t,
                'broken' => $c['promise'] !== null && $c['promise'] < $t,
                default  => true,
            };
            $contactOk = match ($f['contact'] ?? 'all') {
                'never' => $c['last_at'] === null,
                'stale' => $c['last_at'] === null || $c['last_at']->lt(now()->subDays(7)),
                'today' => $c['last_at'] !== null && $c['last_at']->gte($today),
                default => true,
            };

            return $promiseOk && $contactOk;
        })->values();

        // Сводка — до выбора группы: чипы показывают, сколько клиентов в каждой
        $summary = $this->clientSummary($items);

        $bucket = $f['bucket'] ?? 'all';
        if ($bucket !== 'all') {
            $items = $items->filter(fn ($c) => $bucket === 'overdue'
                ? in_array($c['bucket'], ['d1_7', 'd8_30', 'd31_90', 'd90_plus'], true)
                : $c['bucket'] === $bucket)->values();
        }

        $items = $this->sortClients($items, $f);

        $perPage = min(max((int) ($f['per_page'] ?? 25), 1), 200);
        $page    = max((int) $request->query('page', 1), 1);
        $total   = $items->count();
        $slice   = $items->slice(($page - 1) * $perPage, $perPage)->values();

        return response()->json([
            'data'         => $this->presentClients($slice),
            'current_page' => $page,
            'last_page'    => max((int) ceil($total / $perPage), 1),
            'total'        => $total,
            'summary'      => $summary,
        ]);
    }

    // Принять наличные от клиента одной суммой: идёт на старые долги первыми
    public function payClient(Request $request, int $clientId)
    {
        $data = $request->validate(['amount' => 'required|numeric|min:0.01']);

        // DebtPaymentException сам превращается в ответ с понятным текстом
        $result = $this->debtPayments->payClientCash($clientId, (float) $data['amount'], auth()->id());

        return response()->json($result);
    }

    // QR на общую сумму клиента; статус и отмена — через accounting/debts/qr/{payment}
    public function clientQr(Request $request, int $clientId)
    {
        $data = $request->validate(['amount' => 'required|numeric|min:0.01']);

        try {
            $payment = $this->debtPayments->createClientQr($clientId, (float) $data['amount']);
        } catch (\App\Exceptions\PaymentProviderUnavailableException $e) {
            return response()->json(['message' => $e->getMessage()], 503);
        }

        $details = json_decode((string) $payment->payment_details, true) ?: [];

        return response()->json([
            'id'         => $payment->id,
            'status'     => $payment->status,
            'amount'     => (float) $payment->amount,
            'qr_value'   => $details['qr_value'] ?? null,
            'expires_at' => $details['expires_at'] ?? null,
        ], 201);
    }

    public function clientContacts(int $clientId)
    {
        return response()->json(
            DebtContact::with(['author:id,name', 'debt:id,order_id'])
                ->whereIn('customer_debt_id', CustomerDebt::where('user_id', $clientId)->select('id'))
                ->latest('id')
                ->limit(100)
                ->get()
        );
    }

    // Запись о контакте с клиентом ложится на его самый старый открытый долг
    public function storeClientContact(Request $request, int $clientId)
    {
        $debt = CustomerDebt::where('user_id', $clientId)
            ->whereIn('status', ['active', 'partial'])
            ->orderBy('id')
            ->first();

        if (! $debt) {
            return response()->json(['message' => 'У клиента нет открытых долгов.'], 409);
        }

        return $this->createContact($request, $debt);
    }

    /**
     * Перенести срок оплаты: клиент позвонил или мы договорились о новой дате.
     * Без debt_id — на все открытые долги клиента, с debt_id — на один.
     * Просрочка и цвет пересчитываются сами (считаются от срока на лету),
     * в журнал ложится одна запись о переносе с прежними и новым сроком.
     */
    public function postponeClient(Request $request, int $clientId)
    {
        $data = $request->validate([
            'due_date' => 'required|date|after_or_equal:today',
            'debt_id'  => 'nullable|integer',
            'note'     => 'nullable|string|max:1000',
        ]);

        $query = CustomerDebt::where('user_id', $clientId)
            ->whereIn('status', ['active', 'partial'])
            ->orderBy('id');
        if (! empty($data['debt_id'])) {
            $query->whereKey($data['debt_id']);
        }

        $debts = $query->get();
        if ($debts->isEmpty()) {
            return response()->json(['message' => 'Открытый долг не найден.'], 409);
        }

        $newDate = Carbon::parse($data['due_date'])->toDateString();
        $fmt     = fn ($d) => $d ? Carbon::parse($d)->format('d.m.Y') : 'без срока';

        \Illuminate\Support\Facades\DB::transaction(function () use ($debts, $newDate, $data, $fmt) {
            $was = [];
            foreach ($debts as $debt) {
                $was[] = ($debt->order_id ? "заказ #{$debt->order_id}: " : '') . $fmt($debt->due_date);
                $debt->update(['due_date' => $newDate]);

                // Срок хранится и в заказе — чтобы не расходился с долгом
                if ($debt->order_id) {
                    \App\Models\Order::whereKey($debt->order_id)->where('is_debt', true)->update(['debt_due_date' => $newDate]);
                }
            }

            $text = 'Срок оплаты перенесён на ' . $fmt($newDate) . ' (было: ' . implode('; ', $was) . ').';
            if (! empty($data['note'])) {
                $text .= ' ' . trim($data['note']);
            }

            $debts->first()->contacts()->create([
                'user_id' => auth()->id(),
                'type'    => 'note',
                'outcome' => null,
                'note'    => $text,
            ]);
        });

        return response()->json(['due_date' => $newDate, 'debts' => $debts->count()]);
    }

    public function clientSms(Request $request, int $clientId)
    {
        $data = $request->validate(['text' => 'nullable|string|max:400']);

        $debts = CustomerDebt::with('user')
            ->where('user_id', $clientId)
            ->whereIn('status', ['active', 'partial'])
            ->orderBy('id')
            ->get();

        $result = $this->remind($debts, $data['text'] ?? null);

        if ($result['status'] !== 'sent') {
            return response()->json(['message' => $result['reason']], 422);
        }

        return response()->json(['message' => 'SMS отправлено', 'text' => $result['text']]);
    }

    private function searchUserIds(string $s): Collection
    {
        $ids = User::withTrashed()
            ->where(fn ($q) => \App\Support\DebtSearch::client($q, $s))
            ->pluck('id');

        if (is_numeric($s)) {
            $ids = $ids->merge(
                CustomerDebt::where(fn ($q) => $q->where('order_id', (int) $s)->orWhere('id', (int) $s))->pluck('user_id')
            );
        }

        return $ids->unique()->values();
    }

    private function clientSummary(Collection $items): array
    {
        $buckets = [];
        foreach (self::BUCKETS as $key) {
            $in = $items->where('bucket', $key);
            $buckets[$key] = ['count' => $in->count(), 'total' => round($in->sum('total_remaining'), 2)];
        }

        $overdue = collect($buckets)->only(['d1_7', 'd8_30', 'd31_90', 'd90_plus']);

        return [
            'count'         => (int) $items->sum('debts_count'),
            'total'         => round($items->sum('total_remaining'), 2),
            'clients'       => $items->count(),
            'overdue_count' => $overdue->sum('count'),
            'overdue_total' => round($overdue->sum('total'), 2),
            'buckets'       => $buckets,
        ];
    }

    private function sortClients(Collection $items, array $f): Collection
    {
        $sort = $f['sort'] ?? 'amount';
        $desc = ($f['dir'] ?? 'desc') !== 'asc';

        $names = $sort === 'client'
            ? User::withTrashed()->whereIn('id', $items->pluck('user_id'))->pluck('name', 'id')
            : collect();

        // Значения без данных (нет срока, не связывались) — всегда в конце
        $nullsLast = function ($a, $b, bool $asc): int {
            if ($a === null || $b === null) {
                return ($a === null) <=> ($b === null);
            }
            $cmp = $a <=> $b;

            return $asc ? $cmp : -$cmp;
        };

        return $items->sort(function ($a, $b) use ($sort, $desc, $nullsLast, $names) {
            $cmp = match ($sort) {
                // Самая давняя просрочка — самая ранняя дата срока
                'overdue'      => $nullsLast($a['oldest_due'], $b['oldest_due'], $desc),
                'due_date'     => $nullsLast($a['oldest_due'], $b['oldest_due'], ! $desc),
                'last_contact' => $nullsLast($a['last_at']?->getTimestamp(), $b['last_at']?->getTimestamp(), ! $desc),
                'client'       => (strcasecmp((string) ($names[$a['user_id']] ?? ''), (string) ($names[$b['user_id']] ?? ''))) * ($desc ? -1 : 1),
                default        => ($a['total_remaining'] <=> $b['total_remaining']) * ($desc ? -1 : 1),
            };

            // Стабильный порядок при равных значениях
            return $cmp ?: ($b['total_remaining'] <=> $a['total_remaining']) ?: ($a['user_id'] <=> $b['user_id']);
        })->values();
    }

    // Строки страницы: клиент + его открытые долги (старые первыми — в порядке погашения)
    private function presentClients(Collection $slice): array
    {
        if ($slice->isEmpty()) {
            return [];
        }

        $ids   = $slice->pluck('user_id');
        $users = User::withTrashed()->whereIn('id', $ids)->get(['id', 'name', 'phone', 'email', 'avatar_path'])->keyBy('id');

        $debts = CustomerDebt::with(['order.items.product', 'payments'])
            ->whereIn('user_id', $ids)
            ->whereIn('status', ['active', 'partial'])
            ->where('remaining_amount', '>', 0)
            ->orderBy('id')
            ->get();
        $this->decorate($debts);
        $byUser = $debts->groupBy('user_id');

        return $slice->map(function ($c) use ($users, $byUser) {
            $list = $byUser->get($c['user_id'], collect());
            $last = $list->pluck('last_contact')->filter()->sortByDesc('created_at')->first();

            return [
                'user_id'         => $c['user_id'],
                'user'            => $users->get($c['user_id']),
                'total_remaining' => $c['total_remaining'],
                'total_amount'    => $c['total_amount'],
                'total_paid'      => $c['total_paid'],
                'debts_count'     => $c['debts_count'],
                'oldest_due'      => $c['oldest_due'],
                'days_overdue'    => $c['days_overdue'],
                'bucket'          => $c['bucket'],
                'last_contact'    => $last,
                'promise_date'    => $c['promise'],
                'contacts_count'  => $c['contacts_count'],
                'debts'           => $list->values(),
            ];
        })->all();
    }

    // ---------------------------------------------------------------

    /**
     * Отправка одного SMS клиенту по списку его долгов (все — одного клиента).
     *
     * @return array{status: string, reason?: string, text?: string}
     */
    private function remind(Collection $debts, ?string $text): array
    {
        $debts = $debts->filter(fn (CustomerDebt $d) => in_array($d->status, ['active', 'partial'], true));
        if ($debts->isEmpty()) {
            return ['status' => 'skipped', 'reason' => 'долг уже закрыт'];
        }

        $user  = $debts->first()->user;
        $phone = Phone::normalize($user?->phone);
        if (! $phone) {
            return ['status' => 'skipped', 'reason' => 'у клиента нет номера телефона'];
        }

        $recent = DebtContact::whereIn('customer_debt_id', $debts->pluck('id'))
            ->where('type', 'sms')
            ->where('created_at', '>=', now()->subMinutes(self::SMS_COOLDOWN_MINUTES))
            ->exists();
        if ($recent) {
            return ['status' => 'skipped', 'reason' => 'напоминание только что отправляли'];
        }

        $text = trim((string) $text) !== '' ? trim($text) : $this->defaultText($user->name ?? null, $debts);

        $this->sms->send(Phone::digits($phone), $text);

        foreach ($debts as $debt) {
            $debt->contacts()->create([
                'user_id' => auth()->id(),
                'type'    => 'sms',
                'outcome' => null,
                'note'    => $text,
            ]);
        }

        Log::info('Collector SMS', ['user_id' => $user->id, 'debts' => $debts->pluck('id')->all(), 'by' => auth()->id()]);

        return ['status' => 'sent', 'text' => $text];
    }

    private function remindPush(Collection $debts, ?string $text): array
    {
        $debts = $debts->filter(fn (CustomerDebt $d) => in_array($d->status, ['active', 'partial'], true));
        if ($debts->isEmpty()) {
            return ['status' => 'skipped', 'reason' => 'долг уже закрыт'];
        }

        $user = $debts->first()->user;
        if (! $user) {
            return ['status' => 'skipped', 'reason' => 'у долга нет клиента'];
        }

        $recent = DebtContact::whereIn('customer_debt_id', $debts->pluck('id'))
            ->where('type', 'push')
            ->where('created_at', '>=', now()->subMinutes(self::SMS_COOLDOWN_MINUTES))
            ->exists();
        if ($recent) {
            return ['status' => 'skipped', 'reason' => 'напоминание только что отправляли'];
        }

        $text = trim((string) $text) !== '' ? trim($text) : $this->defaultText($user->name ?? null, $debts);

        if (! $this->push->isEnabled()) {
            return ['status' => 'skipped', 'reason' => 'уведомления на сервере не настроены'];
        }

        $delivered = $this->push->sendToUser($user->id, 'Напоминание о долге', $text, ['type' => 'debt_reminder']);
        if ($delivered === 0) {
            return ['status' => 'skipped', 'reason' => 'у клиента нет приложения с уведомлениями — отправьте WhatsApp или SMS'];
        }

        foreach ($debts as $debt) {
            $debt->contacts()->create([
                'user_id' => auth()->id(),
                'type'    => 'push',
                'outcome' => null,
                'note'    => $text,
            ]);
        }

        Log::info('Collector push', ['user_id' => $user->id, 'debts' => $debts->pluck('id')->all(), 'by' => auth()->id()]);

        return ['status' => 'sent', 'text' => $text];
    }

    private function defaultText(?string $name, Collection $debts): string
    {
        $sum = $debts->sum(fn ($d) => (float) $d->remaining_amount);
        $sum = rtrim(rtrim(number_format($sum, 2, ',', ' '), '0'), ',');

        $greeting = $name ? "Здравствуйте, {$name}!" : 'Здравствуйте!';
        $text     = "{$greeting} Напоминаем о задолженности {$sum} сом";

        // Срок называем, только если долг один и срок известен
        if ($debts->count() === 1 && $debts->first()->due_date) {
            $text .= ' (срок оплаты ' . Carbon::parse($debts->first()->due_date)->format('d.m.Y') . ')';
        }

        return $text . '. Просим погасить её в ближайшее время.';
    }

    private function validateFilters(Request $request): array
    {
        return $request->validate([
            'search'     => 'nullable|string|max:100',
            'status'     => 'nullable|in:open,paid,cancelled,all',
            'bucket'     => 'nullable|string|in:all,overdue,' . implode(',', self::BUCKETS),
            'min_amount' => 'nullable|numeric|min:0',
            'max_amount' => 'nullable|numeric|min:0',
            'promise'    => 'nullable|in:all,none,active,today,broken',
            'contact'    => 'nullable|in:all,never,stale,today',
            'sort'       => 'nullable|in:amount,overdue,due_date,last_contact,client',
            'dir'        => 'nullable|in:asc,desc',
            'per_page'   => 'nullable|integer',
        ]);
    }

    // Открытые долги по фильтрам. Закрытые и отменённые коллектору не нужны.
    private function filtered(array $f, bool $withBucket): Builder
    {
        $today = Carbon::today();

        $q = CustomerDebt::with(['user', 'order.items.product', 'payments']);

        // По умолчанию — только открытые долги; закрытые и отменённые — по запросу
        $status = $f['status'] ?? 'open';
        if ($status === 'open') {
            $q->whereIn('status', ['active', 'partial'])->where('remaining_amount', '>', 0);
        } elseif ($status !== 'all') {
            $q->where('status', $status);
        }

        \App\Support\DebtSearch::apply($q, $f['search'] ?? null);

        if (isset($f['min_amount']) && $f['min_amount'] !== '') {
            $q->where('remaining_amount', '>=', $f['min_amount']);
        }
        if (isset($f['max_amount']) && $f['max_amount'] !== '') {
            $q->where('remaining_amount', '<=', $f['max_amount']);
        }

        if ($withBucket && ! empty($f['bucket']) && $f['bucket'] !== 'all') {
            $this->applyBucket($q, $f['bucket'], $today);
        }

        match ($f['promise'] ?? 'all') {
            'none'   => $q->whereDoesntHave('contacts', fn ($c) => $c->whereNotNull('promise_date')),
            'active' => $q->whereIn('id', $this->promiseIds('>=', $today)),
            'today'  => $q->whereIn('id', $this->promiseIds('=', $today)),
            // Последнее обещание уже в прошлом, а долг всё ещё открыт
            'broken' => $q->whereIn('id', $this->promiseIds('<', $today)),
            default  => null,
        };

        match ($f['contact'] ?? 'all') {
            'never'  => $q->doesntHave('contacts'),
            'stale'  => $q->whereDoesntHave('contacts', fn ($c) => $c->where('created_at', '>=', now()->subDays(7))),
            'today'  => $q->whereHas('contacts', fn ($c) => $c->where('created_at', '>=', $today)),
            default  => null,
        };

        return $q;
    }

    // Долги, у которых самая поздняя обещанная дата сравнима с $date по оператору
    private function promiseIds(string $op, Carbon $date)
    {
        return DebtContact::query()
            ->select('customer_debt_id')
            ->whereNotNull('promise_date')
            ->groupBy('customer_debt_id')
            ->havingRaw("MAX(promise_date) {$op} ?", [$date->toDateString()]);
    }

    private function applyBucket(Builder $q, string $bucket, Carbon $today): void
    {
        $d = fn (int $days) => $today->copy()->subDays($days)->toDateString();

        match ($bucket) {
            'upcoming' => $q->whereDate('due_date', '>', $today->toDateString()),
            'today'    => $q->whereDate('due_date', $today->toDateString()),
            'overdue'  => $q->whereDate('due_date', '<', $today->toDateString()),
            'd1_7'     => $q->whereDate('due_date', '>=', $d(7))->whereDate('due_date', '<', $today->toDateString()),
            'd8_30'    => $q->whereDate('due_date', '>=', $d(30))->whereDate('due_date', '<', $d(7)),
            'd31_90'   => $q->whereDate('due_date', '>=', $d(90))->whereDate('due_date', '<', $d(30)),
            'd90_plus' => $q->whereDate('due_date', '<', $d(90)),
            'no_date'  => $q->whereNull('due_date'),
        };
    }

    private function sorted(Builder $q, array $f): Builder
    {
        $sort = $f['sort'] ?? 'amount';
        $dir  = ($f['dir'] ?? 'desc') === 'asc' ? 'asc' : 'desc';

        switch ($sort) {
            case 'overdue':
                // Самая давняя просрочка — это самая ранняя дата срока; без срока — в конец
                $q->orderByRaw('due_date IS NULL')->orderBy('due_date', $dir === 'desc' ? 'asc' : 'desc');
                break;
            case 'due_date':
                $q->orderByRaw('due_date IS NULL')->orderBy('due_date', $dir);
                break;
            case 'last_contact':
                // Подзапросом: Postgres не принимает псевдоним столбца внутри выражения ORDER BY
                $last = '(SELECT MAX(created_at) FROM debt_contacts WHERE debt_contacts.customer_debt_id = customer_debts.id)';
                $q->orderByRaw("{$last} IS NULL")->orderByRaw("{$last} {$dir}");
                break;
            case 'client':
                $q->orderBy(
                    \App\Models\User::withTrashed()->select('name')->whereColumn('users.id', 'customer_debts.user_id')->limit(1),
                    $dir
                );
                break;
            default:
                $q->orderBy('remaining_amount', $dir);
        }

        // Стабильный порядок при равных значениях — чтобы страницы не «плыли»
        return $q->orderBy('customer_debts.id', 'desc');
    }

    // Добавляет к каждому долгу просрочку, группу, последний контакт и общий долг клиента
    private function decorate(Collection $debts): void
    {
        if ($debts->isEmpty()) {
            return;
        }

        $today = Carbon::today();
        $ids   = $debts->pluck('id');

        $contacts = DebtContact::with('author:id,name')
            ->whereIn('customer_debt_id', $ids)
            ->orderByDesc('id')
            ->get()
            ->groupBy('customer_debt_id');

        $totals = CustomerDebt::whereIn('user_id', $debts->pluck('user_id')->unique())
            ->whereIn('status', ['active', 'partial'])
            ->selectRaw('user_id, SUM(remaining_amount) as total, COUNT(*) as cnt')
            ->groupBy('user_id')
            ->get()
            ->keyBy('user_id');

        foreach ($debts as $debt) {
            $open = in_array($debt->status, ['active', 'partial'], true);
            $days = $open && $debt->due_date ? (int) Carbon::parse($debt->due_date)->startOfDay()->diffInDays($today, false) : null;

            $list = $contacts->get($debt->id, collect());
            $last = $list->first();

            $debt->setAttribute('days_overdue', $days);
            $debt->setAttribute('bucket', $open ? $this->bucketFor($days) : 'closed');
            $debt->setAttribute('contacts_count', $list->count());
            $debt->setAttribute('last_contact', $last ? [
                'type'       => $last->type,
                'outcome'    => $last->outcome,
                'note'       => $last->note,
                'created_at' => $last->created_at->toIso8601String(),
                'author'     => $last->author->name ?? null,
            ] : null);
            $debt->setAttribute('promise_date', $list->whereNotNull('promise_date')->max('promise_date')?->toDateString());
            $debt->setAttribute('client_total_remaining', round((float) ($totals[$debt->user_id]->total ?? 0), 2));
            $debt->setAttribute('client_debts_count', (int) ($totals[$debt->user_id]->cnt ?? 0));
        }
    }

    // $days > 0 — просрочка в днях, 0 — срок сегодня, < 0 — ещё не наступил
    private function bucketFor(?int $days): string
    {
        return match (true) {
            $days === null => 'no_date',
            $days < 0      => 'upcoming',
            $days === 0    => 'today',
            $days <= 7     => 'd1_7',
            $days <= 30    => 'd8_30',
            $days <= 90    => 'd31_90',
            default        => 'd90_plus',
        };
    }

    private function bucketLabels(): array
    {
        return [
            'upcoming' => 'Срок не наступил',
            'today'    => 'Срок сегодня',
            'd1_7'     => 'Просрочка 1–7 дн.',
            'd8_30'    => 'Просрочка 8–30 дн.',
            'd31_90'   => 'Просрочка 31–90 дн.',
            'd90_plus' => 'Просрочка 90+ дн.',
            'no_date'  => 'Без срока',
            'closed'   => 'Закрыт',
        ];
    }

    // Сводка по тем же фильтрам, кроме группы: чипы групп показывают, сколько в каждой
    private function summary(array $f): array
    {
        $buckets = [];
        foreach (self::BUCKETS as $key) {
            $row = $this->applyBucketTo($this->filtered($f, withBucket: false), $key)
                ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(remaining_amount), 0) as total')
                ->first();
            $buckets[$key] = ['count' => (int) $row->cnt, 'total' => round((float) $row->total, 2)];
        }

        $all = $this->filtered($f, withBucket: false)
            ->selectRaw('COUNT(*) as cnt, COALESCE(SUM(remaining_amount), 0) as total, COUNT(DISTINCT user_id) as clients')
            ->first();

        $overdue = collect($buckets)->only(['d1_7', 'd8_30', 'd31_90', 'd90_plus']);

        return [
            'count'           => (int) $all->cnt,
            'total'           => round((float) $all->total, 2),
            'clients'         => (int) $all->clients,
            'overdue_count'   => $overdue->sum('count'),
            'overdue_total'   => round($overdue->sum('total'), 2),
            'buckets'         => $buckets,
        ];
    }

    private function applyBucketTo(Builder $q, string $bucket): Builder
    {
        $this->applyBucket($q, $bucket, Carbon::today());

        return $q;
    }
}
