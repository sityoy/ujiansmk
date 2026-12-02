@php([, $paperWidth, $paperHeight] = \App\Services\Reports\ReportPrintOptions::PAPER[$options['paper']])
<style>
    @page {
        size: {{ $paperWidth }}mm {{ $paperHeight }}mm;
        margin: {{ (int) $options['margin_top'] }}mm {{ (int) $options['margin_right'] }}mm {{ (int) $options['margin_bottom'] }}mm {{ (int) $options['margin_left'] }}mm;
        @bottom-right { content: "Halaman " counter(page); font: 8pt Arial, sans-serif; color: #41576a; }
    }
    @foreach ($footers as $footer)
        @page report-student-{{ $loop->iteration }} {
            @bottom-left { content: "{!! $footer !!}"; font: 8pt Arial, sans-serif; color: #41576a; }
        }
    @endforeach
    * { box-sizing: border-box; }
    body { margin: 0; font: 10pt/1.37 Arial, sans-serif; color: #162638; background: #eef2f6; }
    .toolbar, .report-page { width: min(100%, {{ $paperWidth }}mm); margin: 14px auto; background: #fff; }
    .report-page { padding: {{ (int) $options['margin_top'] }}mm {{ (int) $options['margin_right'] }}mm {{ (int) $options['margin_bottom'] }}mm {{ (int) $options['margin_left'] }}mm; }
    .toolbar { display: flex; align-items: center; flex-wrap: wrap; justify-content: space-between; gap: 12px; padding: 12px 16px; border-radius: 10px; }
    .toolbar a { color: #174e6d; font-weight: bold; }
    .toolbar button { font: inherit; font-weight: bold; padding: 9px 14px; border: 1px solid #174e6d; border-radius: 6px; color: white; background: #174e6d; cursor: pointer; }
    .letterhead { border-bottom: 1.5px solid #174e6d; padding-bottom: 6px; margin-bottom: 10px; text-align: center; }
    .letterhead > img { display: block; width: 100%; max-height: 25mm; object-fit: contain; }
    .letterhead-default { display: flex; justify-content: center; align-items: center; gap: 10px; }
    .letterhead-default img { height: 15mm; width: 15mm; object-fit: contain; }
    .letterhead-default p { margin: 0; }
    .letterhead-default strong { font-size: 12pt; }
    h1 { font-size: 14pt; text-align: center; margin: 10px 0 3px; }
    h2 { font-size: 11pt; text-align: center; margin: 0 0 10px; font-weight: normal; }
    h3 { font-size: 10pt; margin: 0 0 4px; break-after: avoid; }
    dl { display: grid; grid-template-columns: max-content minmax(0, 1fr); gap: 2px 9px; margin: 0; }
    dt { font-weight: bold; }
    dd { margin: 0; overflow-wrap: anywhere; }
    .identity { display: grid; grid-template-columns: minmax(0, 1.9fr) minmax(0, 1fr); gap: 8px 18px; margin-bottom: 12px; break-inside: avoid; }
    table { border-collapse: collapse; width: 100%; table-layout: fixed; }
    thead { display: table-header-group; }
    th, td { padding: 5px 7px; border: 1px solid #8c9eaa; overflow-wrap: anywhere; text-align: left; vertical-align: top; }
    thead th { background: #dfebf1; }
    .group th { background: #eff4f7; color: #1b475f; text-align: left; }
    .report-table tbody th { font-weight: normal; }
    .number, .score { text-align: center; }
    .note { white-space: pre-wrap; overflow-wrap: anywhere; }
    .summary { margin: 8px 0 0; }
    .report-complements { margin-top: 11px; }
    .report-complements p { margin: 0; }
    .complement-box { border: 1px solid #8c9eaa; padding: 8px; margin-top: 9px; }
    .complement-grid { display: grid; grid-template-columns: minmax(0, 1fr) minmax(0, 1.7fr); gap: 8px; break-inside: avoid; }
    .complement-grid dl { grid-template-columns: minmax(0, auto) minmax(0, auto); }
    .feedback { min-height: 19mm; }
    .signatures { display: grid; grid-template-columns: repeat(2, minmax(0, 1fr)); margin-top: 11px; gap: 12px; break-inside: avoid; text-align: center; }
    .signatures.side { grid-template-columns: repeat(3, minmax(0, 1fr)); }
    .signatures p { margin: 0; }
    .signatures .date { min-height: 1.4em; }
    .signatures strong { display: block; margin-top: 13mm; overflow-wrap: anywhere; }
    .signatures .below { grid-column: 1 / -1; }
    .cover { text-align: center; }
    .cover .school-logo { display: block; width: 34mm; height: 34mm; object-fit: contain; margin: 14mm auto 11mm; }
    .cover h1 { font-size: 19pt; }
    .cover h2 { font-size: 13pt; margin-top: 5mm; }
    .cover-identity { border-block: 1px solid #8c9eaa; padding: 5mm; margin: 14mm 0 7mm; }
    .cover-identity p { margin: 2mm 0; }
    .profile-section { margin-top: 10px; }
    .profile-section h2 { text-align: left; font-weight: bold; padding-bottom: 3px; border-bottom: 1px solid #a6b7c9; margin: 0 0 5px; }
    .profile-section dt { font-weight: normal; }
    .profile-section dl { grid-template-columns: minmax(0, 38%) minmax(0, 1fr); }
    .profile-section [data-empty] { color: #41576a; }
    .profile-footer { display: flex; flex-wrap: wrap; align-items: flex-end; justify-content: space-around; gap: 12px; margin-top: 12px; break-inside: avoid; text-align: center; }
    .profile-footer .signatures { display: block; margin: 0; }
    .photo { display: grid; place-content: center; text-align: center; width: 30mm; height: 40mm; border: 1px solid #8c9eaa; color: #41576a; font-size: 9pt; }
    .transfer th { font-size: 9pt; }
    .transfer td { height: 32mm; }
    .transfer-lines p { margin: 0 0 5px; }
    .transfer-lines dd { border-bottom: 1px dotted #8c9eaa; }
    .signature-line { display: block; margin-top: 7mm; border-bottom: 1px dotted #8c9eaa; }
    @media screen and (max-width: 690px) {
        .report-page { padding: 12px; }
        .identity { grid-template-columns: minmax(0, 1fr); }
        .report-table, .transfer-sheet { overflow-x: auto; }
        .report-table table, .transfer table { min-width: 510px; }
    }
    @media print {
        html { counter-reset: page {{ (int) $options['first_page'] - 1 }}; }
        body { background: white; }
        .toolbar { display: none; }
        .report-page { width: auto; min-height: 0; padding: 0; margin: 0; break-before: page; }
        .report-page:first-of-type { break-before: auto; }
        tr { break-inside: avoid; }
        .group { break-after: avoid; }
        .report-complements > .compact { break-inside: avoid; }
        thead th, .group th { print-color-adjust: exact; }
    }
</style>
