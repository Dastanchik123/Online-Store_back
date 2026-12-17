<?php

namespace App\Services\Debts;

use App\Models\CustomerDebt;
use App\Models\DebtPayment;

/**
 * Данные квитанции об оплате долга. Одна оплата может состоять из нескольких
 * выплат (сумма клиента, распределённая по долгам) — квитанция на них одна.
 * Клиенту (веб-касса, WPF) ничего досчитывать не нужно.
 */
class DebtReceipt
{
    public function forPayment(DebtPayment $payment): array
    {
        $payments = $payment->operation_id
            ? DebtPayment::where('operation_id', $payment->operation_id)->orderBy('id')->get()
            : $payment->newCollection([$payment]);
        $payments->load('debt.order', 'debt.user');

        $lines = $payments->map(function (DebtPayment $p) {
            $debt = $p->debt;
            $total = (float) ($p->debt_total ?? $debt->total_amount);
            $paid = (float) $p->amount;
            // Платежи до появления квитанций: остаток после этой выплаты =
            // нынешний остаток плюс всё, что внесли позже
            $remaining = $p->remaining_after !== null
                ? (float) $p->remaining_after
                : (float) $debt->remaining_amount
                    + (float) DebtPayment::where('customer_debt_id', $p->customer_debt_id)
                        ->where('id', '>', $p->id)->sum('amount');

            return [
                'order_number' => $debt->order->order_number ?? null,
                'debt_total'   => round($total, 2),
                // Всё внесённое раньше, включая первый взнос на кассе
                'paid_before'  => max(round($total - $paid - $remaining, 2), 0),
                'paid'         => round($paid, 2),
                'remaining'    => round($remaining, 2),
            ];
        })->values();

        $first = $payments->first();
        $last = $payments->last();
        $customer = $first->debt->user;
        // Общий долг клиента на момент оплаты; у старых выплат его не запомнили
        $isCurrent = $last->client_remaining_after === null;
        $clientRemaining = $isCurrent
            ? (float) CustomerDebt::where('user_id', $first->debt->user_id)
                ->whereIn('status', ['active', 'partial'])->sum('remaining_amount')
            : (float) $last->client_remaining_after;

        return [
            'payment_id'                  => $first->id,
            'number'                      => 'КВ-' . str_pad((string) $first->id, 6, '0', STR_PAD_LEFT),
            'paid_at'                     => $first->created_at?->toIso8601String(),
            'method'                      => $first->payment_method,
            'cashier_name'                => $first->receiver->name ?? null,
            'customer'                    => [
                'name'  => $customer->name ?? "Клиент #{$first->debt->user_id}",
                'phone' => $customer->phone ?? null,
            ],
            'lines'                       => $lines->all(),
            'paid_total'                  => round((float) $lines->sum('paid'), 2),
            'client_remaining'            => round($clientRemaining, 2),
            'client_remaining_is_current' => $isCurrent,
        ];
    }
}
