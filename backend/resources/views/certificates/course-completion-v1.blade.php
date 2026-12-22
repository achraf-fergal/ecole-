<!doctype html>
<html lang="{{ $locale }}" dir="{{ $direction }}">
<head>
    <meta charset="utf-8">
    <style>
        @page { margin: 15mm; }
        * { box-sizing: border-box; }
        body { font-family: dejavusans; color: #153653; }
        .frame { border: 2px solid #173b5c; padding: 4mm; }
        .inner { border: 1px solid #198b86; text-align: center; padding: 3mm 6mm; }
        .brand { height: 15mm; color: #537081; font-size: 9pt; }
        .logo { max-height: 12mm; max-width: 32mm; }
        .eyebrow { color: #14827f; font-size: 9pt; letter-spacing: 1px; margin-top: 1mm; }
        h1 { font-size: 19pt; margin: 2mm 0 3mm; color: #123756; }
        .label { color: #536d7e; font-size: 12pt; }
        .student { font-size: 25pt; line-height: 1; color: #087f7c; margin: 1mm 0 2mm; word-wrap: break-word; }
        .course { font-size: 18pt; line-height: 1; color: #173b5c; margin: 1mm 0 2mm; word-wrap: break-word; }
        .statement { font-size: 9pt; color: #536d7e; margin: 2mm auto; }
        .footer { width: 100%; margin-top: 2mm; }
        .footer td { width: 33%; vertical-align: bottom; font-size: 8pt; color: #536d7e; }
        .qr { width: 18mm; height: 18mm; }
        .muted { font-size: 8pt; color: #6b7e8a; }
        .signatory { border-top: 1px solid #98aab4; padding-top: 2mm; }
        .sign-name { font-size: 11pt; color: #153653; }
    </style>
</head>
<body>
<div class="frame"><div class="inner">
    <div class="brand">
        @if ($logo)
            <img class="logo" src="{{ $logo }}" alt="">
        @endif
        <div>{{ $certificate->center_name_snapshot }}</div>
    </div>
    <div class="eyebrow">{{ $labels['award'] }}</div>
    <h1>{{ $certificate->certificate_title_snapshot }}</h1>
    <div class="label">{{ $labels['awarded_to'] }}</div>
    <div class="student" style="font-size:{{ $studentFontSize }}pt">{{ $certificate->student_name_snapshot }}</div>
    <div class="label">{{ $labels['completion'] }}</div>
    <div class="course" style="font-size:{{ $courseFontSize }}pt">{{ $certificate->course_title_snapshot }}</div>
    <div class="statement">{{ $statement }}</div>
    <table class="footer"><tr>
        <td>
            <div>{{ $labels['issued'] }} {{ $issueDate }}</div>
            <div class="muted">{{ $labels['number'] }}: {{ $certificate->certificate_number }}</div>
        </td>
        <td>
            @if ($certificate->signatory_name_snapshot)
                <div class="signatory">
                    <div class="sign-name">{{ $certificate->signatory_name_snapshot }}</div>
                    <div class="muted">{{ $certificate->signatory_title_snapshot ?: $labels['signatory'] }}</div>
                </div>
            @endif
        </td>
        <td>
            <img class="qr" src="{{ $qrCode }}" alt="QR">
            <div class="muted">{{ $labels['verify'] }}</div>
        </td>
    </tr></table>
</div></div>
</body>
</html>
