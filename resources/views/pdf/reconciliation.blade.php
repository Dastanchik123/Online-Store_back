@php
    $org    = $settings['site_name'] ?? 'Организация';
    $vendor = $supplier->name;
    $money  = fn ($v) => number_format((float) $v, 2, '.', ' ');
    $abs    = abs($end_balance);
@endphp
<!DOCTYPE html>
<html lang="ru">
<head>
    <meta charset="utf-8">
    <title>Акт сверки - {{ $vendor }}</title>
    <style>
        @page { margin: 1.2cm 1cm; }
        body { font-family: 'DejaVu Sans', sans-serif; font-size: 10px; color: #222; line-height: 1.4; }
        .title { text-align: center; font-size: 15px; font-weight: bold; }
        .subtitle { text-align: center; font-size: 11px; margin: 4px 0 2px; }
        .act-date { text-align: right; font-size: 10px; margin-bottom: 12px; }

        table.parties { width: 100%; margin-bottom: 12px; border-collapse: collapse; }
        table.parties td { width: 50%; vertical-align: top; padding: 0 8px 0 0; }
        .label { font-size: 8px; color: #777; text-transform: uppercase; }
        .name { font-weight: bold; font-size: 11px; }

        table.ledger { width: 100%; border-collapse: collapse; margin-top: 8px; }
        table.ledger th, table.ledger td { border: 1px solid #555; padding: 4px; }
        table.ledger th { background: #eee; font-size: 9px; font-weight: bold; text-align: center; }
        .r { text-align: right; white-space: nowrap; }
        .c { text-align: center; }
        tr.total td { font-weight: bold; background: #f6f6f6; }

        .conclusion { margin-top: 14px; padding: 8px; border: 1px solid #555; }
        .conclusion strong { font-size: 11px; }

        table.signatures { width: 100%; margin-top: 28px; border-collapse: collapse; }
        table.signatures td { width: 50%; vertical-align: top; padding-right: 20px; }
        .sig-row { margin-top: 18px; border-bottom: 1px solid #000; height: 14px; }
        .sig-hint { font-size: 8px; color: #777; text-align: center; }
        .mp { margin-top: 14px; font-size: 10px; }
    </style>
</head>
<body>
    <div class="title">АКТ СВЕРКИ ВЗАИМНЫХ РАСЧЁТОВ</div>
    <div class="subtitle">за период с {{ $date_from }} по {{ $date_to }}</div>
    <div class="subtitle">между {{ $org }} и {{ $vendor }}</div>
    <div class="act-date">Дата составления: {{ $act_date }}</div>

    <table class="parties">
        <tr>
            <td>
                <div class="label">Покупатель</div>
                <div class="name">{{ $org }}</div>
                <div>ИНН: {{ $settings['site_inn'] ?: '________________' }}</div>
                <div>Адрес: {{ $settings['contact_address'] ?: '________________' }}</div>
                @if(!empty($settings['contact_phone']))<div>Тел.: {{ $settings['contact_phone'] }}</div>@endif
            </td>
            <td>
                <div class="label">Поставщик</div>
                <div class="name">{{ $vendor }}</div>
                <div>ИНН: ________________</div>
                <div>Адрес: {{ $supplier->address ?: '________________' }}</div>
                @if($supplier->phone)<div>Тел.: {{ $supplier->phone }}</div>@endif
                @if($supplier->contact_person)<div>Контактное лицо: {{ $supplier->contact_person }}</div>@endif
            </td>
        </tr>
    </table>

    <p>Мы, нижеподписавшиеся, представитель {{ $org }}, с одной стороны, и представитель {{ $vendor }}, с другой стороны,
        составили настоящий акт о том, что состояние взаимных расчётов по данным учёта следующее (суммы в сомах):</p>

    <table class="ledger">
        <thead>
            <tr>
                <th colspan="4">По данным {{ $org }}</th>
                <th colspan="4">По данным {{ $vendor }}</th>
            </tr>
            <tr>
                <th width="9%">Дата</th>
                <th width="26%">Документ</th>
                <th width="10%">Дебет</th>
                <th width="10%">Кредит</th>
                <th width="9%">Дата</th>
                <th width="16%">Документ</th>
                <th width="10%">Дебет</th>
                <th width="10%">Кредит</th>
            </tr>
        </thead>
        <tbody>
            <tr class="total">
                <td colspan="2">Сальдо на {{ $date_from }}</td>
                <td class="r">{{ $start_balance < 0 ? $money(-$start_balance) : '' }}</td>
                <td class="r">{{ $start_balance > 0 ? $money($start_balance) : ($start_balance == 0 ? $money(0) : '') }}</td>
                <td colspan="2"></td><td></td><td></td>
            </tr>
            @forelse($transactions as $tx)
            <tr>
                <td class="c">{{ $tx['date'] }}</td>
                <td>{{ $tx['description'] }}</td>
                <td class="r">{{ $tx['debit'] > 0 ? $money($tx['debit']) : '' }}</td>
                <td class="r">{{ $tx['credit'] > 0 ? $money($tx['credit']) : '' }}</td>
                <td></td><td></td><td></td><td></td>
            </tr>
            @empty
            <tr>
                <td colspan="4" class="c">Операций за период нет</td>
                <td></td><td></td><td></td><td></td>
            </tr>
            @endforelse
            <tr class="total">
                <td colspan="2">Обороты за период</td>
                <td class="r">{{ $money($total_debit) }}</td>
                <td class="r">{{ $money($total_credit) }}</td>
                <td colspan="2"></td><td></td><td></td>
            </tr>
            <tr class="total">
                <td colspan="2">Сальдо на {{ $date_to }}</td>
                <td class="r">{{ $end_balance < 0 ? $money(-$end_balance) : '' }}</td>
                <td class="r">{{ $end_balance > 0 ? $money($end_balance) : ($end_balance == 0 ? $money(0) : '') }}</td>
                <td colspan="2"></td><td></td><td></td>
            </tr>
        </tbody>
    </table>

    <div class="conclusion">
        По данным {{ $org }} на {{ $date_to }}
        @if($end_balance > 0)
            задолженность <strong>{{ $org }}</strong> перед <strong>{{ $vendor }}</strong>
            составляет <strong>{{ $money($abs) }} сом</strong>.
        @elseif($end_balance < 0)
            задолженность <strong>{{ $vendor }}</strong> перед <strong>{{ $org }}</strong>
            составляет <strong>{{ $money($abs) }} сом</strong>.
        @else
            задолженность между сторонами <strong>отсутствует</strong>.
        @endif
        <br>
        По данным {{ $vendor }} на {{ $date_to }}: ______________________________________________
    </div>

    <table class="signatures">
        <tr>
            <td>
                <div class="name">От {{ $org }}</div>
                <div class="sig-row"></div><div class="sig-hint">должность</div>
                <div class="sig-row"></div><div class="sig-hint">подпись / Ф.И.О.</div>
                <div class="mp">М.П.</div>
            </td>
            <td>
                <div class="name">От {{ $vendor }}</div>
                <div class="sig-row"></div><div class="sig-hint">должность</div>
                <div class="sig-row"></div><div class="sig-hint">подпись / Ф.И.О.</div>
                <div class="mp">М.П.</div>
            </td>
        </tr>
    </table>
</body>
</html>
