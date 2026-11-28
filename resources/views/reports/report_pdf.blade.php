<!DOCTYPE html>
<html>

<head>
    <meta charset="utf-8">
    <title>{{ $title }}</title>
    <style>
        body {
            font-family: DejaVu Sans, sans-serif;
            font-size: 11px;
            color: #1e293b;
        }

        h2 {
            margin-bottom: 4px;
            color: #4f46e5;
        }

        p {
            margin-top: 0;
            color: #64748b;
            font-size: 10px;
        }

        table {
            width: 100%;
            border-collapse: collapse;
            margin-top: 12px;
        }

        th,
        td {
            border: 1px solid #cbd5e1;
            padding: 6px 8px;
            text-align: left;
        }

        th {
            background-color: #f1f5f9;
            font-weight: bold;
        }

        tr:nth-child(even) {
            background-color: #f8fafc;
        }
    </style>
</head>

<body>
    <h2>{{ $title }}</h2>
    <p>
        Generated: {{ now()->format('Y-m-d H:i') }}
        @if ($from || $to)
            | Period: {{ $from ?: 'Start' }} to {{ $to ?: 'Today' }}
        @endif
    </p>

    <table>
        <thead>
            <tr>
                @foreach ($headings as $h)
                    <th>{{ $h }}</th>
                @endforeach
            </tr>
        </thead>
        <tbody>
            @forelse($rows as $row)
                <tr>
                    @foreach ($row as $cell)
                        <td>{{ $cell }}</td>
                    @endforeach
                </tr>
            @empty
                <tr>
                    <td colspan="{{ count($headings) }}" style="text-align: center;">No records found.</td>
                </tr>
            @endforelse
        </tbody>
    </table>
</body>

</html>
