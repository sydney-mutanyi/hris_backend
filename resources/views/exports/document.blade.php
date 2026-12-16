@php
    use App\Support\Export\PdfFormat;

    $primary = $brand['primary_color'];
    $accent = $brand['accent_color'];
    $wide = $document->isWide();
    // Tables are read once here, so they can be counted and measured.
    $tables = [];
    foreach ($document->sections as $i => $s) {
        if ($s->kind === 'table') {
            $tables[$i] = collect($s->rows)->values()->all();
        }
    }
    $summary = array_map(fn ($v) => PdfFormat::value($v), $document->details);
    $summary['Generated'] = $document->generated();
    // A plain report is one unnamed table; say how long it is.
    if (count($document->sections) === 1 && isset($tables[0])) {
        $summary = ['Records' => number_format(count($tables[0]))] + $summary;
    }
@endphp
<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>{{ $document->title }}</title>
<style>
    @page { margin: 34pt 36pt 54pt; }
    body { font-family: {!! $font !!}; font-size: 9.5pt; line-height: 1.3; color: #1f2937; margin: 0; }
    table { width: 100%; border-collapse: collapse; }

    .masthead td { padding: 0 0 10pt; vertical-align: middle; }
    .masthead img { max-height: 46pt; max-width: 170pt; }
    .company { text-align: right; font-size: 8.5pt; color: #6b7280; }
    .company .name { font-size: 12pt; font-weight: bold; color: {{ $primary }}; }
    .rule { height: 2.5pt; background: {{ $primary }}; }
    .rule-accent { height: 2.5pt; width: 74pt; background: {{ $accent }}; }

    h1 { font-size: 19pt; line-height: 1.15; color: #111827; margin: 16pt 0 9pt; }
    .summary { background: #f5f6f9; }
    .summary td { padding: 7pt 10pt; vertical-align: top; }
    .label { font-size: 7pt; font-weight: bold; text-transform: uppercase; letter-spacing: 0.4pt; color: #6b7280; }
    .summary .value { font-size: 9.5pt; margin-top: 1pt; }

    h2 { font-size: 11.5pt; color: {{ $primary }}; margin: 18pt 0 7pt; padding-bottom: 4pt; border-bottom: 0.75pt solid #d1d5db; page-break-after: avoid; }
    .gap { height: 14pt; }

    .data { font-size: {{ $wide ? '8.5pt' : '9pt' }}; }
    .data th { background: {{ $primary }}; color: #ffffff; text-align: left; vertical-align: bottom; padding: 6pt 6pt; font-size: 8pt; font-weight: bold; }
    .data td { padding: 5.5pt 6pt; border-bottom: 0.5pt solid #e5e7eb; vertical-align: top; word-wrap: break-word; }
    .data tr { page-break-inside: avoid; }
    .data tr.alt td { background: #f8f9fb; }
    .data .num { text-align: right; }
    .data .empty { text-align: center; color: #6b7280; padding: 14pt; }

    .facts tr { page-break-inside: avoid; }
    .facts td { width: 50%; padding: 5pt 10pt 6pt 0; vertical-align: top; border-bottom: 0.5pt solid #eceef2; }
    .facts .value { font-size: 10.5pt; margin-top: 1.5pt; }

    .prose { margin: 0; font-size: 10pt; line-height: 1.5; white-space: pre-wrap; }

    .signatures { page-break-inside: avoid; }
    .signatures td { padding: 22pt 14pt 0 0; vertical-align: bottom; }
    .signatures tr { page-break-inside: avoid; }
    .signatures .who { width: 22%; font-weight: bold; }
    .signatures .line { border-bottom: 0.75pt solid #4b5563; }
    .signatures td.hint { font-size: 7pt; color: #6b7280; padding-top: 3pt; }
    .keep { page-break-inside: avoid; }

    .foot { position: fixed; left: 0; right: 0; bottom: -22pt; border-top: 0.75pt solid #d1d5db; }
</style>
</head>
<body>
    <div class="foot"></div>

    <table class="masthead">
        <tr>
            <td>@if ($logo)<img src="{{ $logo }}" alt="">@endif</td>
            <td class="company"><div class="name">{{ $brand['name'] }}</div>{{ $brand['tagline'] }}</td>
        </tr>
    </table>
    <div class="rule"><div class="rule-accent"></div></div>

    <h1>{{ $document->title }}</h1>
    <table class="summary">
        @foreach (array_chunk($summary, $wide ? 5 : 3, true) as $line)
            <tr>
                @foreach ($line as $label => $value)
                    <td @if ($loop->last && count($line) < ($wide ? 5 : 3)) colspan="{{ ($wide ? 5 : 3) - count($line) + 1 }}" @endif>
                        <div class="label">{{ $label }}</div><div class="value">{{ $value }}</div>
                    </td>
                @endforeach
            </tr>
        @endforeach
    </table>

    @foreach ($document->sections as $index => $section)
        {{-- Signature lines never part from their heading. --}}
        @if ($section->kind === 'signatures')<div class="keep">@endif
        @if ($section->heading !== '')<h2>{{ $section->heading }}</h2>@else<div class="gap"></div>@endif

        @if ($section->kind === 'facts')
            <table class="facts">
                @foreach (array_chunk($section->facts, 2, true) as $pair)
                    <tr>
                        @foreach ($pair as $label => $value)
                            <td><div class="label">{{ $label }}</div><div class="value">{{ PdfFormat::value($value) }}</div></td>
                        @endforeach
                        @if (count($pair) === 1)<td></td>@endif
                    </tr>
                @endforeach
            </table>
        @elseif ($section->kind === 'text')
            <p class="prose">{{ $section->text }}</p>
        @elseif ($section->kind === 'signatures')
            <table class="signatures">
                @foreach ($section->facts as $party)
                    <tr><td class="who">{{ $party }}</td><td class="line"></td><td class="line" style="width: 20%"></td></tr>
                    <tr><td></td><td class="hint">Signature</td><td class="hint">Date</td></tr>
                @endforeach
            </table>
            </div>
        @else
            @php $numeric = PdfFormat::numericColumns($section->columns, $tables[$index]); @endphp
            <table class="data">
                <thead><tr>@foreach ($section->columns as $key => $label)<th @class(['num' => in_array($key, $numeric, true)])>{{ $label }}</th>@endforeach</tr></thead>
                <tbody>
                    @forelse ($tables[$index] as $row)
                        <tr @class(['alt' => $loop->even])>@foreach ($section->columns as $key => $label)<td @class(['num' => in_array($key, $numeric, true)])>{{ PdfFormat::value($row[$key] ?? null) }}</td>@endforeach</tr>
                    @empty
                        <tr><td class="empty" colspan="{{ count($section->columns) }}">No records match.</td></tr>
                    @endforelse
                </tbody>
            </table>
        @endif
    @endforeach
</body>
</html>
