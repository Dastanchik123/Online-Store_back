<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        body {
            font-family: 'DejaVu Sans', sans-serif;
            font-size: 10px;
            color: #333;
        }

        .header {
            margin-bottom: 20px;
            border-bottom: 2px solid #e63946;
            padding-bottom: 10px;
        }

        .header h1 {
            color: #e63946;
            margin: 0;
            font-size: 18px;
            text-transform: uppercase;
        }

        .meta {
            position: absolute;
            top: 0;
            right: 0;
            text-align: right;
            font-size: 9px;
            color: #666;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 10px;
        }

        th {
            background-color: #2c3e50;
            color: white;
            padding: 6px;
            text-align: left;
            text-transform: uppercase;
            font-size: 8px;
        }

        td {
            padding: 6px;
            border-bottom: 1px solid #eee;
            font-size: 11px;
        }

        .text-end {
            text-align: right;
        }

        .text-center {
            text-align: center;
        }

        .text-danger {
            color: #e63946;
            font-weight: bold;
        }

        .footer {
            margin-top: 20px;
            text-align: right;
            font-size: 12px;
            font-weight: bold;
        }
    </style>
</head>

<body>
    <div class="header">
        <h1>{{ $title }}</h1>
        <div style="font-size: 10px; font-weight: bold; margin-bottom: 5px;">{{ $settings['site_name'] ?? '' }} (ИНН: {{ $settings['site_inn'] ?? '' }})</div>
        <div class="meta">
            Дата отчета: {{ $date }}<br>
            Клиентов: {{ count($clients) }}
        </div>
    </div>

    <table>
        <thead>
            <tr>
                <th width="30" class="text-center">№</th>
                <th>Клиент</th>
                <th>Телефон</th>
                <th class="text-center">Заказов</th>
                <th class="text-end">Сумма долга</th>
            </tr>
        </thead>
        <tbody>
            @foreach ($clients as $i => $client)
                <tr>
                    <td class="text-center">{{ $i + 1 }}</td>
                    <td>{{ $client['name'] }}</td>
                    <td>{{ $client['phone'] ?: '-' }}</td>
                    <td class="text-center">{{ $client['count'] }}</td>
                    <td class="text-end text-danger">{{ number_format($client['remaining'], 2, '.', ' ') }}</td>
                </tr>
            @endforeach
        </tbody>
    </table>

    <div class="footer">
        ИТОГО К ЗАЧИСЛЕНИЮ: {{ number_format($total, 2, '.', ' ') }} сом
    </div>
</body>

</html>
