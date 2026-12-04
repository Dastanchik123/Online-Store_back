<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PosEvent;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Validator;

class PosEventController extends Controller
{
    /**
     * Приём пачки событий с кассы. Касса копит их локально и удаляет из
     * очереди то, что вернулось в accepted — поэтому негодная запись тоже
     * «принимается», иначе она навсегда заблокировала бы очередь.
     */
    public function store(Request $request)
    {
        $request->validate(['events' => 'required|array|max:100']);

        $accepted = [];
        foreach ($request->input('events') as $event) {
            $validator = Validator::make(is_array($event) ? $event : [], [
                'uuid'             => 'required|uuid',
                'type'             => 'required|in:' . implode(',', PosEvent::TYPES),
                'register'         => 'nullable|string|max:20',
                'receipt_uid'      => 'nullable|string|max:64',
                'receipt_number'   => 'nullable|integer|min:0|max:1000000',
                'amount'           => 'nullable|numeric|min:0|max:9999999999',
                'actor_id'         => 'nullable|integer',
                'occurred_at'      => 'nullable|date',
                'items'            => 'nullable|array|max:300',
                'items.*.name'     => 'nullable|string|max:255',
                'items.*.sku'      => 'nullable|max:100',
                'items.*.quantity' => 'nullable|numeric',
                'items.*.from'     => 'nullable|numeric',
                'items.*.price'    => 'nullable|numeric',
            ]);

            $uuid = is_array($event) && is_string($event['uuid'] ?? null) ? $event['uuid'] : null;
            if ($validator->fails()) {
                if ($uuid) {
                    $accepted[] = $uuid;
                    logger()->warning('POS event rejected', ['uuid' => $uuid, 'errors' => $validator->errors()->all()]);
                }
                continue;
            }

            $data = $validator->validated();
            PosEvent::firstOrCreate(['uuid' => $data['uuid']], [
                'user_id'        => $this->actorId($data['actor_id'] ?? null, $request),
                'sent_by'        => $request->user()->id,
                'type'           => $data['type'],
                'register'       => $data['register'] ?? 'web',
                'receipt_uid'    => $data['receipt_uid'] ?? null,
                'receipt_number' => $data['receipt_number'] ?? null,
                'amount'         => $data['amount'] ?? 0,
                'items'          => $data['items'] ?? [],
                'occurred_at'    => $this->occurredAt($data['occurred_at'] ?? null),
                'ip'             => $request->ip(),
            ]);
            $accepted[] = $data['uuid'];
        }

        return response()->json(['accepted' => $accepted]);
    }

    /** Журнал для администратора: список, итоги по кассирам, невозвращённые чеки. */
    public function index(Request $request)
    {
        $request->validate([
            'date_from' => 'nullable|date',
            'date_to'   => 'nullable|date',
            'user_id'   => 'nullable|integer',
            'type'      => 'nullable|in:' . implode(',', PosEvent::TYPES),
        ]);

        // Период и кассир — общие для списка и итогов, тип — только для списка
        $scope = PosEvent::query()
            ->when($request->date_from, fn ($q, $date) => $q->whereDate('occurred_at', '>=', $date))
            ->when($request->date_to, fn ($q, $date) => $q->whereDate('occurred_at', '<=', $date))
            ->when($request->user_id, fn ($q, $id) => $q->where('user_id', $id));

        $events = (clone $scope)
            ->with('user:id,name')
            ->when($request->type, fn ($q, $type) => $q->where('type', $type))
            ->orderByDesc('occurred_at')
            ->orderByDesc('id')
            ->paginate(min(max((int) $request->get('per_page', 50), 1), 200));

        // Что стало с каждым отложенным чеком на этой странице
        $uids = $events->getCollection()->where('type', 'receipt_held')->pluck('receipt_uid')->filter()->unique();
        $closed = $uids->isEmpty() ? collect() : PosEvent::query()
            ->whereIn('receipt_uid', $uids)
            ->whereIn('type', ['receipt_restored', 'held_deleted'])
            ->pluck('type', 'receipt_uid');
        $events->getCollection()->each(function (PosEvent $event) use ($closed) {
            if ($event->type === 'receipt_held') {
                $event->setAttribute('held_state', match ($closed->get($event->receipt_uid)) {
                    'receipt_restored' => 'restored',
                    'held_deleted'     => 'deleted',
                    default            => 'open',
                });
            }
        });

        $summary = (clone $scope)
            ->selectRaw('user_id, type, COUNT(*) as events_count, SUM(amount) as amount_sum')
            ->groupBy('user_id', 'type')
            ->get();

        $open = (clone $scope)
            ->where('type', 'receipt_held')
            ->whereNotExists(function ($q) {
                $q->selectRaw('1')
                    ->from('pos_events as closing')
                    ->whereColumn('closing.receipt_uid', 'pos_events.receipt_uid')
                    ->whereIn('closing.type', ['receipt_restored', 'held_deleted']);
            })
            ->selectRaw('COUNT(*) as events_count, COALESCE(SUM(amount), 0) as amount_sum')
            ->first();

        $names = User::withTrashed()
            ->whereIn('id', PosEvent::query()->whereNotNull('user_id')->distinct()->pluck('user_id'))
            ->orderBy('name')
            ->get(['id', 'name']);

        return response()->json([
            'events'  => $events,
            'summary' => $summary->map(fn ($row) => [
                'user_id' => $row->user_id,
                'type'    => $row->type,
                'count'   => (int) $row->events_count,
                'amount'  => (float) $row->amount_sum,
            ])->values(),
            'open_held' => [
                'count'  => (int) $open->events_count,
                'amount' => (float) $open->amount_sum,
            ],
            'cashiers' => $names,
        ]);
    }

    // Автор — сотрудник, названный кассой; иначе тот, под чьим входом пришло
    private function actorId($actorId, Request $request): int
    {
        if ($actorId && User::where('id', $actorId)->where('role', '!=', 'user')->exists()) {
            return (int) $actorId;
        }

        return $request->user()->id;
    }

    // Часы кассы могут спешить: время из будущего заменяем временем сервера
    private function occurredAt(?string $value): Carbon
    {
        $now = now();
        if (! $value) {
            return $now;
        }
        $time = Carbon::parse($value)->setTimezone(config('app.timezone'));

        return $time->greaterThan($now->copy()->addMinutes(5)) ? $now : $time;
    }
}
