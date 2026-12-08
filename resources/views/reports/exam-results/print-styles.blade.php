<style>
    @page { size: A4 landscape; margin: 10mm; }
    * { box-sizing: border-box; }
    body { margin: 0 auto; max-width: 1600px; padding: 0 16px; font: 12px/1.45 Arial, sans-serif; color: #0f172a; }
    .toolbar { display: flex; flex-wrap: wrap; align-items: center; justify-content: space-between; gap: 8px; padding: 10px 14px; margin-bottom: 12px; color: white; background: #0f172a; }
    .toolbar button { border: 0; border-radius: 6px; padding: 8px 14px; background: #34d399; font-weight: 700; cursor: pointer; }
    .result-filters { display: flex; align-items: center; flex-wrap: wrap; min-width: 0; gap: 8px; }
    .result-filters select { max-width: 100%; padding: 7px 10px; border: 1px solid #94a3b8; border-radius: 6px; color: white; background: #1e293b; }
    .result-filters { flex: 1 1 27rem; }
    .result-field { display: flex; align-items: center; flex-wrap: wrap; gap: .35rem; min-width: 0; }
    .result-field select { min-width: 0; font: inherit; }
    @media screen and (max-width: 600px) {
        .result-filters { align-items: stretch; }
        .result-field { flex: 1 1 100%; }
        .result-field select { width: 100%; }
    }
    .results-heading { padding-top: 12px; }
    .letterhead { width: 100%; max-height: 30mm; object-fit: contain; margin-bottom: 5mm; }
    h1 { margin: 0; text-align: center; font-size: 16px; }
    .meta { margin: 4mm 0; display: grid; grid-template-columns: 30mm 1fr 30mm 1fr; gap: 2mm; }
    table { width: 100%; border-collapse: collapse; table-layout: fixed; }
    th, td { border: 1px solid #94a3b8; padding: 3px 4px; text-align: center; vertical-align: top; }
    th { background: #e2e8f0; font-size: 11px; }
    .row-number { width: 3%; }
    .identifier { width: 10%; }
    .student-name { width: 17%; }
    .average { width: 7%; }
    .rank { width: 4%; }
    .score-heading { font-size: 10px; overflow-wrap: anywhere; }
    .final-score { background: #f1f5f9; font-weight: 700; }
    .note, .pending { font-size: 10px; color: #475569; }
    .pending { display: block; }
    .name { text-align: left; }
    tr { break-inside: avoid; }
    .signature { width: 60mm; margin: 7mm 0 0 auto; text-align: center; line-height: 1.5; break-inside: avoid; }
    .print-results { display: none; font-size: 11px; }
    .document-export .print-results { display: block; }
    .print-results table { overflow-wrap: anywhere; }
    .print-results thead { display: table-header-group; }
    .print-results .print-identity { width: 26%; }
    .print-results .print-subject { width: 22%; }
    .print-results .print-average { width: 9%; }
    .print-results .print-rank { width: 7%; }
    .print-results tr.student-start td { border-top: 1.5px solid #64748b; }
    .print-results tr.student-alt td:not(.final-score) { background: #f8fafc; }
    .print-results small { display: block; color: #475569; }
    .screen-results { --student-name-width: 11rem; }
    .screen-results h1 { text-align: left; }
    .screen-results p { margin: 4px 0 8px; }
    .screen-results .note { font-size: 12px; }
    .results-scroll { max-height: 70vh; overflow: auto; border: 1px solid #94a3b8; }
    .results-scroll:focus-visible { outline: 2px solid #2563eb; outline-offset: 2px; }
    .screen-results table {
        width: max(100%, calc(var(--student-name-width) + 10rem + var(--score-columns) * 4.5rem));
        border-collapse: separate;
        border-spacing: 0;
    }
    .screen-results :is(th, td) { border-width: 0 1px 1px 0; }
    .screen-results thead { position: sticky; z-index: 2; top: 0; }
    .screen-results .row-number { width: 2.25rem; }
    .screen-results .student-name { width: var(--student-name-width); }
    .screen-results .average { width: 4.75rem; }
    .screen-results .rank { width: 3rem; }
    .screen-results .name { position: sticky; left: 0; }
    .screen-results th.name { z-index: 1; }
    .screen-results td.name { background: #fff; z-index: 1; }
    .screen-results tr:nth-child(even) td.name { background: #f8fafc; }
    .screen-results .student-id { display: block; font-size: 10px; color: #475569; }
    @media (max-width: 600px) {
        body { padding: 0 8px; }
        .screen-results { --student-name-width: 8.5rem; }
    }
    @media screen {
        .all-results .print-results + .print-results { margin-top: 2rem; }
        .all-results .print-results > .print-table-wrap { overflow-x: auto; }
        .all-results .print-results table { min-width: 44rem; }
    }
    @media print {
        body { padding: 0; }
        .toolbar, .screen-results { display: none; }
        .print-results { display: block; }
        .all-results .print-results + .print-results { break-before: page; }
    }
</style>
