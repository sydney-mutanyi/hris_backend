<!DOCTYPE html>
<html>
<head>
<meta charset="utf-8">
<title>{{ $title }}</title>
<style>
    @page { margin: 40pt 54pt 70pt; }
    body { font-family: {!! $font !!}; font-size: 11pt; line-height: 1.5; color: #1a1a1a; margin: 0; }

    .letterhead { width: 100%; border-collapse: collapse; }
    .letterhead td { vertical-align: middle; padding: 0 0 12pt; }
    .letterhead img { max-height: 52pt; max-width: 180pt; }
    .employer { text-align: right; }
    .employer .name { font-size: 13pt; font-weight: bold; color: {{ $primary }}; letter-spacing: 0.4pt; }
    .employer .meta { font-size: 8.5pt; color: #5f6672; margin-top: 2pt; }
    .rule { height: 2.5pt; background: {{ $primary }}; }
    .rule-accent { height: 2.5pt; width: 80pt; background: {{ $accent }}; margin-bottom: 18pt; }

    .reference { width: 100%; border-collapse: collapse; font-size: 8.5pt; color: #5f6672; margin-bottom: 14pt; }
    .reference td { padding: 0; }
    .reference .right { text-align: right; }

    h1.title { font-size: 17pt; text-align: center; text-transform: uppercase; letter-spacing: 1.6pt;
        color: #111; margin: 6pt 0 18pt; line-height: 1.25; }
    h2 { font-size: 11pt; text-transform: uppercase; letter-spacing: 0.8pt; color: {{ $primary }};
        margin: 16pt 0 6pt; padding-bottom: 3pt; border-bottom: 0.75pt solid #d6d9df; page-break-after: avoid; }
    p { margin: 0 0 8pt; text-align: justify; }
    table.clauses { width: 100%; border-collapse: collapse; margin: 0 0 6pt; }
    table.clauses td { vertical-align: top; padding: 0 0 6pt; text-align: justify; }
    table.clauses td.number { width: 30pt; padding-right: 6pt; font-weight: bold; color: #333; text-align: left; white-space: nowrap; }
    h2 .number { padding-right: 9pt; }
    ul { margin: 0 0 8pt; padding-left: 20pt; }
    li { margin-bottom: 5pt; text-align: justify; }
    strong { font-weight: bold; }
    .field { color: {{ $primary }}; background: #eef1f6; }
    .missing { color: #b42318; background: #fde8e7; font-weight: bold; }

    .signatures { width: 100%; border-collapse: collapse; margin-top: 30pt; page-break-inside: avoid; }
    .signatures td { width: 50%; vertical-align: top; padding: 0 14pt 0 0; }
    .signatures td + td { padding: 0 0 0 14pt; }
    .signatures .party { font-size: 9pt; text-transform: uppercase; letter-spacing: 0.8pt; color: {{ $primary }}; font-weight: bold; margin-bottom: 6pt; }
    .signatures .who { margin: 0 0 4pt; text-align: left; }
    .signatures .line { border-top: 0.75pt solid #1a1a1a; margin-top: 34pt; padding-top: 3pt; font-size: 8.5pt; color: #5f6672; }
    .signatures .note { font-size: 9pt; color: #5f6672; margin: 0; text-align: left; }
</style>
</head>
<body>
<table class="letterhead">
    <tr>
        <td>@if ($logo)<img src="{{ $logo }}" alt="">@endif</td>
        <td class="employer">
            <div class="name">{{ $signature['employer_name'] ?? '' }}</div>
            @foreach ($letterhead as $line)
                <div class="meta">{{ $line }}</div>
            @endforeach
        </td>
    </tr>
</table>
<div class="rule"></div>
<div class="rule-accent"></div>

<table class="reference">
    <tr>
        <td>Reference: {{ $reference }}</td>
        <td class="right">{{ $draft ? 'Draft for review, not issued' : 'Issued '.$issuedOn }}</td>
    </tr>
</table>

<div class="wording">{!! $body !!}</div>

<table class="signatures">
    <tr>
        <td>
            <div class="party">For the employer</div>
            <p class="who"><strong>{{ $signature['signatory_name'] ?? '' }}</strong><br>{{ $signature['signatory_title'] ?? '' }}</p>
            <div class="line">Signature</div>
            <div class="line">Date</div>
        </td>
        <td>
            <div class="party">Employee</div>
            <p class="who"><strong>{{ $signature['employee_name'] ?? '' }}</strong></p>
            <p class="note">I have read and understood this contract, and I accept it.</p>
            <div class="line">Signature</div>
            <div class="line">Date</div>
        </td>
    </tr>
</table>
</body>
</html>
