<!DOCTYPE html>
<html lang="ru">
<head>
<meta charset="utf-8">
<title>{{ $title }}</title>
<style>
    @page { margin: 14mm 12mm 16mm 12mm; }
    body { font-family: 'DejaVu Sans', sans-serif; font-size: 9px; color: #1f2937; margin: 0; }
    .footer { position: fixed; bottom: -11mm; left: 0; right: 0; font-size: 8px; color: #9ca3af; border-top: 1px solid #e5e7eb; padding-top: 4px; }
    .footer .pg { float: right; }
    .footer .pg:after { content: counter(page); }
    .pb { page-break-after: always; }
    .hero { background: #4338ca; color: #fff; padding: 14px 18px; border-radius: 10px; margin-bottom: 12px; }
    .hero h1 { margin: 0; font-size: 22px; letter-spacing: .3px; }
    .hero .meta { margin-top: 4px; font-size: 10px; color: #c7d2fe; }
    .hero .tag { float: right; background: #f59e0b; color: #1f2937; font-weight: bold; padding: 3px 10px; border-radius: 10px; font-size: 10px; }
    h2 { font-size: 13px; margin: 0 0 6px; color: #312e81; border-left: 4px solid #4338ca; padding-left: 8px; }
    .sub { color: #6b7280; font-size: 8.5px; margin: 0 0 6px; }
    table.kpi { width: 786pt; border-spacing: 8px 0; margin: 0 -8px 12px; }
    table.kpi td { width: 20%; border-radius: 8px; padding: 9px 11px; vertical-align: top; }
    .k1 { background: #eef2ff; } .k2 { background: #ecfeff; } .k3 { background: #fef3c7; } .k4 { background: #fce7f3; } .k5 { background: #4338ca; color: #fff; }
    .kl { font-size: 8.5px; color: #6b7280; } .k5 .kl { color: #c7d2fe; }
    .kv { font-size: 15px; font-weight: bold; margin: 4px 0 2px; }
    .up { color: #059669; font-weight: bold; } .down { color: #dc2626; font-weight: bold; } .flat { color: #6b7280; }
    .k5 .up { color: #6ee7b7; } .k5 .down { color: #fca5a5; }
    .card { border: 1px solid #e5e7eb; border-radius: 8px; padding: 10px 12px; margin-bottom: 10px; }
    .legend span { display: inline-block; margin-right: 14px; font-size: 8.5px; color: #4b5563; }
    .dot { display: inline-block; width: 9px; height: 9px; border-radius: 2px; margin-right: 4px; }
    img.chart { width: 100%; }
    table.t { width: 100%; border-collapse: collapse; }
    table.t th { background: #eef2ff; color: #312e81; font-size: 8px; text-align: right; padding: 5px 6px; border-bottom: 2px solid #4338ca; }
    table.t th.l, table.t td.l { text-align: left; }
    table.t td { padding: 4px 6px; text-align: right; border-bottom: 1px solid #eef0f4; }
    table.t tr.alt td { background: #f8f9ff; }
    .badge { display: inline-block; background: #4338ca; color: #fff; border-radius: 8px; padding: 0 5px; font-size: 8px; }
    .two { width: 788pt; border-spacing: 10px 0; margin: 0 -10px; } .two td { vertical-align: top; width: 50%; }
    .three { width: 788pt; border-spacing: 10px 0; margin: 0 -10px; } .three td { vertical-align: top; width: 33.3%; }
    ul.l { list-style: none; margin: 0; padding: 0; } ul.l li { padding: 3px 0; border-bottom: 1px solid #eef0f4; } ul.l li span { float: right; }
    .heat td.c { text-align: center; padding: 3px 2px; font-size: 8px; border: 1.5px solid #fff; }
    .heat th { font-size: 7.5px; color: #6b7280; padding: 3px 1px; }
    .heat td.n { text-align: left; padding: 3px 6px 3px 0; font-size: 8.5px; white-space: nowrap; }
    .cat-sub td.l { padding-left: 18px; color: #4b5563; }
</style>
</head>
<body>
@php($f = $fmt)
<div class="footer">{{ $title }} · {{ $period }} · {{ $channel }} · сформирован {{ $generated }}<span class="pg">Стр. </span></div>

{{-- Страница 1: итоги и динамика --}}
<div class="hero">
    <span class="tag">{{ $channel }}</span>
    <h1>{{ $title }}</h1>
    <div class="meta">Период: {{ $period }} &nbsp;·&nbsp; Канал: {{ $channel }}</div>
</div>

@php($k = $overview['kpi'])
@php($delta = fn ($v) => $compare ? '<span class="'.($v === null || $v == 0 ? 'flat' : ($v > 0 ? 'up' : 'down')).'">'.($v === null ? 'нет данных' : ($v > 0 ? '▲ ' : ($v < 0 ? '▼ ' : '')).$f->sp($v)).'</span> <span class="flat">к пред. периоду</span>' : '')
<table class="kpi"><tr>
    <td class="k1"><div class="kl">Выручка</div><div class="kv">{{ $f->n($k['revenue']['value'], 0) }} {{ $cur }}</div>{!! $delta($k['revenue']['change_pct']) !!}</td>
    <td class="k2"><div class="kl">Продано единиц</div><div class="kv">{{ $f->q($k['units']['value']) }}</div>{!! $delta($k['units']['change_pct']) !!}</td>
    <td class="k3"><div class="kl">Заказов</div><div class="kv">{{ $f->n($k['orders']['value']) }}</div>{!! $delta($k['orders']['change_pct']) !!}</td>
    <td class="k4"><div class="kl">Средний чек</div><div class="kv">{{ $f->n($k['average_check']['value'], 2) }} {{ $cur }}</div>{!! $delta($k['average_check']['change_pct']) !!}</td>
    @php($cs = $overview['channel_share'])
    <td class="k5"><div class="kl">{{ ($overview['channel'] ?? 'all') === 'cashier' ? 'Доля обычной кассы' : 'Доля самообслуживания' }}</div><div class="kv">{{ $f->pct($cs['revenue_pct']) }}</div><span class="kl">выручки · {{ $f->pct($cs['units_pct']) }} единиц</span></td>
</tr></table>

<table class="two"><tr>
<td style="width:73%"><div class="card">
    <h2>Динамика продаж, выручка</h2>
    <img class="chart" src="{{ $svg_trend }}">
    <div class="legend"><span><i class="dot" style="background:#0ea5a4"></i>Обычная касса</span><span><i class="dot" style="background:#4338ca"></i>Самообслуживание</span></div>
</div></td>
<td><div class="card"><h2>Доля каналов</h2><img class="chart" src="{{ $svg_share }}"></div></td>
</tr></table>

<div class="pb"></div>

{{-- Страница 2: рейтинг товаров --}}
<h2>Рейтинг товаров — топ {{ count($products['data']) }} по количеству</h2>
<p class="sub">Всего товаров с продажами: {{ $f->n($products['total']) }}. Доля считается от общих продаж выбранного канала.</p>
<table class="t">
<tr><th class="l">№</th><th class="l">Товар</th><th class="l">Категория</th><th>Продано</th><th>Выручка</th>@if($products['has_cost'])<th>Прибыль</th>@endif<th>Доля</th><th>Шт./день</th>@if($compare)<th>Изм.</th>@endif<th>Остаток</th><th>Хватит на</th><th>Самообсл.</th></tr>
@foreach($products['data'] as $r)
<tr class="{{ $loop->even ? 'alt' : '' }}">
    <td class="l"><span class="badge">{{ $r['rank'] }}</span></td>
    <td class="l"><b>{{ \Illuminate\Support\Str::limit($r['name'], 34) }}</b></td>
    <td class="l" style="color:#6b7280">{{ \Illuminate\Support\Str::limit($r['category'] ?? '—', 20) }}</td>
    <td>{{ $f->q($r['units']) }}</td>
    <td>{{ $f->n($r['revenue'], 0) }}</td>
    @if($products['has_cost'])<td>{{ $r['profit'] === null ? '—' : $f->n($r['profit'], 0) }}</td>@endif
    <td>{{ $f->pct($r['share_revenue']) }}</td>
    <td>{{ $f->n($r['velocity'], 2) }}</td>
    @if($compare)<td class="{{ $r['change_pct'] === null || $r['change_pct'] == 0 ? 'flat' : ($r['change_pct'] > 0 ? 'up' : 'down') }}">{{ $f->sp($r['change_pct']) }}</td>@endif
    <td>{{ $r['stock'] === null ? '—' : $f->q($r['stock']) }}</td>
    <td>{{ $r['days_of_stock'] === null ? '—' : $f->n($r['days_of_stock']) . ' дн.' }}</td>
    <td>{{ $f->pct($r['ss_share'], 0) }}</td>
</tr>
@endforeach
</table>

<div class="pb"></div>

{{-- Страница 3: самообслуживание и быстрые срезы --}}
<h2>Рейтинг: касса самообслуживания</h2>
<p class="sub">Только продажи через самообслуживание. Всего: {{ $f->q($self['total']['units']) }} ед. на {{ $f->n($self['total']['revenue'], 0) }} {{ $cur }}.</p>
@if(count($self['top']))
<table class="two"><tr><td style="width:62%">
<table class="t">
<tr><th class="l">№</th><th class="l">Товар</th><th>Продано</th><th>Выручка</th><th>Доля в самообсл.</th><th>В общем рейтинге</th></tr>
@foreach(array_slice($self['top'], 0, 12) as $r)
<tr class="{{ $loop->even ? 'alt' : '' }}"><td class="l"><span class="badge">{{ $r['rank'] }}</span></td><td class="l"><b>{{ \Illuminate\Support\Str::limit($r['name'], 30) }}</b></td><td>{{ $f->q($r['ss_units']) }}</td><td>{{ $f->n($r['ss_revenue'], 0) }}</td><td>{{ $f->pct($r['share_of_self_service']) }}</td><td>{{ $r['overall_rank'] ? '№ '.$r['overall_rank'] : '—' }}</td></tr>
@endforeach
</table></td>
<td>
<div class="card" style="background:#eef2ff;border-color:#c7d2fe"><h2>Чаще на самообслуживании</h2>
<ul class="l">@foreach(array_slice($self['prefer_self_service'], 0, 6) as $r)<li>{{ \Illuminate\Support\Str::limit($r['name'], 26) }}<span><b style="color:#4338ca">{{ $f->pct($r['ss_share'], 0) }}</b> · инд. {{ $r['preference_index'] === null ? '—' : $f->n($r['preference_index'], 2) }}</span></li>@endforeach</ul></div>
<div class="card" style="background:#ecfeff;border-color:#a5f3fc"><h2 style="border-color:#0ea5a4;color:#115e59">Чаще на обычной кассе</h2>
<ul class="l">@foreach(array_slice($self['prefer_cashier'], 0, 6) as $r)<li>{{ \Illuminate\Support\Str::limit($r['name'], 26) }}<span><b style="color:#0e7490">{{ $f->pct(100 - $r['ss_share'], 0) }}</b> на кассе · инд. {{ $r['preference_index'] === null ? '—' : $f->n($r['preference_index'], 2) }}</span></li>@endforeach</ul></div>
<p class="sub">Индекс = доля самообслуживания у товара ÷ во всех продажах ({{ $f->pct($self['overall_self_share_pct']) }}). Порог: от {{ $self['min_volume'] }} ед.</p>
</td></tr></table>
@else
<div class="card">На кассе самообслуживания продаж за период нет.</div>
@endif

<h2 style="margin-top:6px">Быстрые срезы</h2>
<table class="three"><tr>
@foreach([['fastest','Быстрее всего продаются','#ecfdf5'],['growing','Растут','#eff6ff'],['falling','Падают','#fef2f2']] as [$key,$ttl,$bg])
<td><div class="card" style="background:{{ $bg }}"><b>{{ $ttl }}</b>
<ul class="l">
@forelse($overview['quick'][$key] as $r)
<li>{{ \Illuminate\Support\Str::limit($r['name'], 24) }}<span>@if($key === 'fastest'){{ $f->n($r['velocity'], 2) }}/день @else <b class="{{ $r['change_pct'] > 0 ? 'up' : 'down' }}">{{ $f->sp($r['change_pct']) }}</b>@endif</span></li>
@empty <li class="flat">Нет данных</li> @endforelse
</ul></div></td>
@endforeach
</tr></table>
<p class="sub">Товаров без продаж за период: {{ $f->n($overview['no_sales_count']) }}.</p>

<div class="pb"></div>

{{-- Страница 4: категории и каналы --}}
<h2>Рейтинг по категориям, выручка</h2>
@if($svg_cats)
<div class="card"><img class="chart" src="{{ $svg_cats }}">
<div class="legend"><span><i class="dot" style="background:#0ea5a4"></i>Обычная касса</span><span><i class="dot" style="background:#4338ca"></i>Самообслуживание</span></div></div>
<table class="t">
<tr><th class="l">Категория</th><th>Товаров</th><th>Продано</th><th>Выручка</th><th>Доля</th>@if($compare)<th>Изм.</th>@endif<th>Самообсл.</th><th class="l">Лидер</th><th class="l">Лидер на самообсл.</th></tr>
@foreach($categories as $r)
<tr class="{{ $r['depth'] ? 'cat-sub' : '' }}"><td class="l" style="{{ $r['depth'] ? 'padding-left:'.(6 + $r['depth']*12).'px;color:#4b5563' : 'font-weight:bold' }}">{{ $r['name'] }}</td><td>{{ $r['products_sold'] }}</td><td>{{ $f->q($r['units']) }}</td><td>{{ $f->n($r['revenue'], 0) }}</td><td>{{ $f->pct($r['share_revenue']) }}</td>@if($compare)<td class="{{ $r['change_pct'] === null || $r['change_pct'] == 0 ? 'flat' : ($r['change_pct'] > 0 ? 'up' : 'down') }}">{{ $f->sp($r['change_pct']) }}</td>@endif<td>{{ $f->pct($r['ss_share'], 0) }}</td><td class="l">{{ $r['leader'] ? \Illuminate\Support\Str::limit($r['leader']['name'], 22) : '—' }}</td><td class="l">{{ $r['ss_leader'] ? \Illuminate\Support\Str::limit($r['ss_leader']['name'], 22) : '—' }}</td></tr>
@endforeach
</table>
@else
<div class="card">Продаж за период нет.</div>
@endif

@if($svg_compare)
<div class="pb"></div>
<div class="card" style="page-break-inside:avoid"><h2>Сравнение каналов по периодам</h2>
<p class="sub">Столбцы — выручка по каналам, янтарная линия — доля самообслуживания в штуках.</p><img class="chart" src="{{ $svg_compare }}">
<div class="legend"><span><i class="dot" style="background:#0ea5a4"></i>Обычная касса</span><span><i class="dot" style="background:#4338ca"></i>Самообслуживание</span><span><i class="dot" style="background:#f59e0b"></i>Доля самообслуживания</span></div></div>
@endif

@if(count($heat['rows']))
<h2 style="margin-top:6px">Товар × период, штуки (топ-{{ min(12, count($heat['rows'])) }})</h2>
<table class="heat" style="width:100%;border-collapse:separate">
<tr><th style="width:20%"></th>@foreach($heat['buckets'] as $b)<th>{{ $heat['bucket'] === 'month' ? substr($b,5,2).'.'.substr($b,0,4) : substr($b,8,2).'.'.substr($b,5,2) }}</th>@endforeach</tr>
@foreach(array_slice($heat['rows'], 0, 12) as $r)
<tr><td class="n">{{ \Illuminate\Support\Str::limit($r['name'], 28) }}</td>@foreach($r['cells'] as $c)<td class="c" style="{{ $f->heat($c, $heat['max']) }}">{{ $c ? $f->q($c) : '' }}</td>@endforeach</tr>
@endforeach
</table>
@endif
</body>
</html>
