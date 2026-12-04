@php
    $m = fn ($v) => number_format((float) $v, 2, '.', ' ');
    $t = fn ($iso) => $iso ? \Illuminate\Support\Carbon::parse($iso)->setTimezone(config('app.timezone'))->format('d.m.Y H:i') : '—';
    $s = $report['sales'];
    $c = $report['cash'];
@endphp
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <meta name="print-roll-width-mm" content="80">
    <title>{{ $isZ ? 'Z-отчёт' : 'X-отчёт' }} — смена №{{ $report['shift_id'] }}</title>
    <style>
        /* Термолента 80 мм, как чек (thermal_receipt.blade.php): ширина 72 мм, только #000 */
        @page { margin: 0; }
        html { color-scheme: light; }
        * { box-sizing: border-box; }
        html, body { margin: 0; padding: 0; background: #fff; }
        body {
            font-family: Tahoma, Verdana, 'DejaVu Sans', sans-serif;
            width: 72mm;
            margin: 0 0 0 max(0mm, min(calc((100% - 72mm) / 2), calc(4mm - (100% - 80mm))));
            padding: 0 0 4mm;
            font-size: 13px;
            color: #000;
            line-height: 1.3;
        }
        .center { text-align: center; }
        .bold { font-weight: 700; }
        .title { font-size: 18px; font-weight: 700; }
        .divider { border-top: 1px dashed #000; margin: 2.5mm 0; }
        table { width: 100%; border-collapse: collapse; }
        td { padding: 0.4mm 0; vertical-align: top; }
        td.r { text-align: right; white-space: nowrap; padding-left: 2mm; }
        .section { font-weight: 700; margin-top: 1mm; }
        .total td { font-weight: 700; font-size: 14px; border-top: 1px solid #000; padding-top: 1mm; }
        .small { font-size: 11px; }
    </style>
</head>
<body>
    <div class="center bold">{{ $shopName }}</div>
    <div class="center title">{{ $isZ ? 'Z-ОТЧЁТ' : 'X-ОТЧЁТ' }}</div>
    <div class="center">Смена №{{ $report['shift_id'] }}{{ $isZ ? ' закрыта' : '' }}</div>
    <div class="center small">нефискальный документ</div>
    <div class="divider"></div>

    <table>
        @if ($report['terminal'])
            <tr><td>Касса</td><td class="r">{{ $report['terminal'] }}</td></tr>
        @endif
        <tr><td>Открыта</td><td class="r">{{ $t($report['opened_at']) }}</td></tr>
        <tr><td>Открыл</td><td class="r">{{ $report['opened_by'] ?? '—' }}</td></tr>
        @if ($isZ)
            <tr><td>Закрыта</td><td class="r">{{ $t($report['closed_at'] ?? null) }}</td></tr>
            <tr><td>Закрыл</td><td class="r">{{ $report['closed_by'] ?? '—' }}</td></tr>
        @else
            <tr><td>На момент</td><td class="r">{{ $t($report['as_of']) }}</td></tr>
        @endif
    </table>

    <div class="divider"></div>
    <div class="section">ПРОДАЖИ</div>
    <table>
        <tr><td>Чеков</td><td class="r">{{ $s['count'] }}</td></tr>
        <tr><td>Продано на</td><td class="r">{{ $m($s['total']) }}</td></tr>
        @if ($s['discount'] > 0)
            <tr><td>в т.ч. скидки</td><td class="r">{{ $m($s['discount']) }}</td></tr>
        @endif
        <tr><td>Наличными</td><td class="r">{{ $m($s['cash']) }}</td></tr>
        <tr><td>По QR</td><td class="r">{{ $m($s['qr']) }}</td></tr>
        @if ($s['debt_count'] > 0)
            <tr><td>В долг ({{ $s['debt_count'] }})</td><td class="r">{{ $m($s['debt']) }}</td></tr>
        @endif
        @if ($s['cancelled'] > 0)
            <tr><td>Отменено QR-чеков</td><td class="r">{{ $s['cancelled'] }}</td></tr>
        @endif
        <tr class="total"><td>ПОЛУЧЕНО</td><td class="r">{{ $m($s['received']) }}</td></tr>
    </table>

    @if (count($report['cashiers']) > 1)
        <div class="divider"></div>
        <div class="section">ПО КАССИРАМ</div>
        <table>
            @foreach ($report['cashiers'] as $row)
                <tr><td>{{ $row['name'] }} ({{ $row['count'] }})</td><td class="r">{{ $m($row['total']) }}</td></tr>
            @endforeach
        </table>
    @endif

    <div class="divider"></div>
    <div class="section">НАЛИЧНЫЕ В ЯЩИКЕ</div>
    <table>
        <tr><td>На начало смены</td><td class="r">{{ $m($c['opening']) }}</td></tr>
        <tr><td>+ продажи</td><td class="r">{{ $m($c['sales']) }}</td></tr>
        @if ($c['debt_payments'] > 0)
            <tr><td>+ оплаты долгов</td><td class="r">{{ $m($c['debt_payments']) }}</td></tr>
        @endif
        @if ($c['other_income'] > 0)
            <tr><td>+ прочий приход</td><td class="r">{{ $m($c['other_income']) }}</td></tr>
        @endif
        <tr><td>+ внесения</td><td class="r">{{ $m($c['deposits']) }}</td></tr>
        <tr><td>− изъятия</td><td class="r">{{ $m($c['withdrawals']) }}</td></tr>
        @if ($c['refunds'] > 0)
            <tr><td>− возвраты</td><td class="r">{{ $m($c['refunds']) }}</td></tr>
        @endif
        @if ($c['other_expense'] > 0)
            <tr><td>− прочий расход</td><td class="r">{{ $m($c['other_expense']) }}</td></tr>
        @endif
        <tr class="total"><td>ДОЛЖНО БЫТЬ</td><td class="r">{{ $m($c['expected']) }}</td></tr>
        @if ($isZ && isset($c['counted']))
            <tr><td>Пересчитано</td><td class="r">{{ $m($c['counted']) }}</td></tr>
            <tr class="bold">
                <td>{{ $c['difference'] < 0 ? 'НЕДОСТАЧА' : ($c['difference'] > 0 ? 'ИЗЛИШЕК' : 'Расхождение') }}</td>
                <td class="r">{{ $m(abs($c['difference'])) }}</td>
            </tr>
        @endif
    </table>

    @if (count($report['operations']))
        <div class="divider"></div>
        <div class="section">ВНЕСЕНИЯ И ИЗЪЯТИЯ</div>
        <table class="small">
            @foreach ($report['operations'] as $op)
                <tr>
                    <td>{{ \Illuminate\Support\Carbon::parse($op['created_at'])->setTimezone(config('app.timezone'))->format('H:i') }}
                        {{ $op['type'] === 'deposit' ? 'внесение' : 'изъятие' }}
                        @if ($op['comment'])<br>{{ $op['comment'] }}@endif
                    </td>
                    <td class="r">{{ $op['type'] === 'deposit' ? '+' : '−' }}{{ $m($op['amount']) }}</td>
                </tr>
            @endforeach
        </table>
    @endif

    @if (! $isZ && $s['pending_qr'] > 0)
        <div class="divider"></div>
        <div class="bold">Ждут оплаты по QR: {{ $s['pending_qr'] }}</div>
    @endif

    <div class="divider"></div>
    @if ($isZ)
        <div style="margin-top: 6mm">Кассир ____________________</div>
        <div style="margin-top: 6mm">Принял ____________________</div>
    @endif
</body>
</html>
