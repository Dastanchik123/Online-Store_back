<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;

/**
 * Поиск в «Долгах клиентов»: по имени, телефону и почте клиента, по номеру
 * заказа и номеру долга. Один на список (accounting/debts, collector/*) и его
 * выгрузки в Excel и PDF — иначе файл расходится с тем, что видно на экране.
 *
 * Имя и почта — через TextSearch: обычный LIKE различает регистр, и «иванов»
 * не находил «Иванов».
 */
class DebtSearch
{
    /** Отбор долгов. Пустой запрос ничего не отсекает. */
    public static function apply(Builder $debts, $search): Builder
    {
        $search = trim((string) $search);
        if ($search === '') {
            return $debts;
        }

        return $debts->where(function ($q) use ($search) {
            $q->whereHas('user', fn ($u) => $u->where(fn ($w) => self::client($w, $search)));

            // Номер — целиком, а не часть: «12» не должно находить заказ 512
            if (is_numeric($search)) {
                $q->orWhere('order_id', (int) $search)->orWhere('id', (int) $search);
            }
        });
    }

    /** Условие на клиента: имя, телефон или почта содержат текст. Вызывать внутри where(fn). */
    public static function client(Builder $users, string $search): Builder
    {
        TextSearch::whereContains($users, 'name', $search);
        TextSearch::orWhereContains($users, 'email', $search);

        return $users->orWhere('phone', 'like', "%{$search}%");
    }
}
