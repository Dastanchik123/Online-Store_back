<?php

namespace App\Support;

// Сводка долгов по клиенту для выгрузок (PDF, Excel, CSV): одна строка на
// клиента — имя, телефон, сколько долгов и сколько он всего должен (остаток).
// Отдельные заказы в выгрузки не попадают — так просил владелец магазина.
class DebtGrouping
{
    private array $rows = [];

    /** @param iterable<\App\Models\CustomerDebt> $debts */
    public function add(iterable $debts): self
    {
        foreach ($debts as $debt) {
            $key = (string) $debt->user_id;
            $this->rows[$key] ??= [
                'name'      => $debt->user->name ?? 'Клиент #' . $debt->user_id,
                'phone'     => $debt->user->phone ?? '',
                'count'     => 0,
                'remaining' => 0.0,
            ];
            $this->rows[$key]['count']++;
            $this->rows[$key]['remaining'] += (float) $debt->remaining_amount;
        }

        return $this;
    }

    // Самые большие долги сверху
    public function rows(): array
    {
        $rows = array_values($this->rows);
        usort($rows, fn ($a, $b) => $b['remaining'] <=> $a['remaining'] ?: strcmp($a['name'], $b['name']));

        return $rows;
    }

    /** @param iterable<\App\Models\CustomerDebt> $debts */
    public static function byClient(iterable $debts): array
    {
        return (new self())->add($debts)->rows();
    }
}
