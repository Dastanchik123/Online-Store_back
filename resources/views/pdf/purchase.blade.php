<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <title>Приходная накладная №{{ $purchase->id }}</title>
    @php
        $money = fn ($v) => number_format((float) $v, 2, ',', ' ');
        $qty = fn ($v) => rtrim(rtrim(number_format((float) $v, 3, ',', ' '), '0'), ',');
        $debt = max(0, (float) $purchase->total_amount - (float) $purchase->paid_amount);
    @endphp
    <style>
        @page { margin: 1cm; }
        body {
            font-family: 'DejaVu Sans', sans-serif;
            font-size: 9.5px;
            color: #1f2937;
            line-height: 1.15;
        }
        table { width: 100%; border-collapse: collapse; }
        td, th { padding: 0; vertical-align: top; }
        .right { text-align: right; }
        .center { text-align: center; }
        .nowrap { white-space: nowrap; }
        .muted { color: #6b7280; }

        .accent { height: 4px; background: #1d4ed8; margin-bottom: 10px; }
        .company { font-size: 15px; font-weight: bold; color: #111827; }
        .title { font-size: 18px; font-weight: bold; color: #1d4ed8; text-align: right; }
        .subtitle { text-align: right; margin-top: 2px; }

        .info { margin: 10px 0; background: #f3f4f6; }
        .info td { padding: 6px 10px; }
        .label { font-size: 7.5px; color: #6b7280; text-transform: uppercase; }
        .value { font-size: 10.5px; font-weight: bold; margin-top: 1px; }

        .items th {
            background: #1d4ed8;
            color: #fff;
            font-size: 8px;
            text-transform: uppercase;
            text-align: left;
            padding: 5px;
        }
        .items td { padding: 2px 5px 3px; border-bottom: 1px solid #e5e7eb; }
        .items tr { page-break-inside: avoid; }
        .items tr.even td { background: #f9fafb; }
        .items th.right { text-align: right; }
        .items th.center { text-align: center; }

        .closing { page-break-inside: avoid; margin-top: 8px; }
        .totals { width: 42%; margin-left: 58%; }
        .totals td { padding: 2px 5px; }
        .totals .grand td {
            background: #1d4ed8;
            color: #fff;
            font-size: 12px;
            font-weight: bold;
            padding: 5px;
        }
        .note { margin-top: 6px; }
        .signs { margin-top: 18px; }
        .signs td { vertical-align: bottom; }
        .line { display: inline-block; width: 190px; border-bottom: 1px solid #6b7280; }
    </style>
</head>
<body>
    <div class="accent"></div>

    <table>
        <tr>
            <td>
                <div class="company">{{ mb_strtoupper($settings['site_name'] ?? 'Мой Магазин') }}</div>
                <div class="muted">ИНН: {{ $settings['site_inn'] ?? '—' }} · {{ $settings['contact_address'] ?? '' }}</div>
            </td>
            <td>
                <div class="title">Приход № {{ $purchase->id }}</div>
                <div class="subtitle muted">от {{ $purchase->created_at->format('d.m.Y H:i') }}</div>
            </td>
        </tr>
    </table>

    <table class="info">
        <tr>
            <td style="width: 60%;">
                <div class="label">Поставщик</div>
                <div class="value">{{ $purchase->supplier->name }}</div>
            </td>
            <td class="right">
                <div class="label">Позиций</div>
                <div class="value">{{ $purchase->items->count() }}</div>
            </td>
            <td class="right">
                <div class="label">Сумма документа</div>
                <div class="value nowrap">{{ $money($purchase->total_amount) }} сом</div>
            </td>
        </tr>
    </table>

    <table class="items">
        <thead>
            <tr>
                <th style="width: 5%;" class="center">№</th>
                <th style="width: 43%;">Наименование товара</th>
                <th style="width: 17%;">Артикул</th>
                <th style="width: 9%;" class="right">Кол-во</th>
                <th style="width: 12%;" class="right">Цена</th>
                <th style="width: 14%;" class="right">Сумма</th>
            </tr>
        </thead>
        <tbody>
            @foreach($purchase->items as $item)
            <tr class="{{ $loop->even ? 'even' : '' }}">
                <td class="center muted">{{ $loop->iteration }}</td>
                <td>{{ $item->product->name }}</td>
                <td class="muted">{{ $item->product->sku }}</td>
                <td class="right nowrap">{{ $qty($item->quantity) }}</td>
                <td class="right nowrap">{{ $money($item->buy_price) }}</td>
                <td class="right nowrap">{{ $money($item->total) }}</td>
            </tr>
            @endforeach
        </tbody>
    </table>

    <div class="closing">
        <table class="totals">
            <tr>
                <td class="muted">Оплачено</td>
                <td class="right nowrap">{{ $money($purchase->paid_amount) }}</td>
            </tr>
            <tr>
                <td class="muted">Остаток к оплате</td>
                <td class="right nowrap">{{ $money($debt) }}</td>
            </tr>
            <tr class="grand">
                <td class="nowrap">ИТОГО</td>
                <td class="right nowrap">{{ $money($purchase->total_amount) }} сом</td>
            </tr>
        </table>

        @if($purchase->notes)
        <div class="note muted">Комментарий: {{ $purchase->notes }}</div>
        @endif

        <table class="signs">
            <tr>
                <td>Ответственный: <span class="line"></span></td>
                <td class="right">М.П. <span class="line"></span></td>
            </tr>
        </table>
    </div>
</body>
</html>
