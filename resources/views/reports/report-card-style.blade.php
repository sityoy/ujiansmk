<style>
        @page { size: A4 portrait; margin: 14mm; }
        * { box-sizing: border-box; }
        body { margin: 0; font: 10pt/1.38 Arial, sans-serif; color: #17233a; background: #eef2f7; }
        .toolbar, article { width: min(100%, 210mm); margin: 14px auto; padding: 14mm; background: white; }
        .toolbar { display: flex; align-items: center; flex-wrap: wrap; justify-content: space-between; gap: 12px; padding: 12px; }
        button { font: inherit; padding: 8px 12px; cursor: pointer; }
        .letterhead { border-bottom: 2px solid #1a416b; padding-bottom: 7px; margin-bottom: 13px; text-align: center; }
        .letterhead img { display: block; width: 100%; max-height: 32mm; object-fit: contain; }
        h1 { font-size: 14pt; text-align: center; margin: 0 0 3px; }
        h2 { font-size: 11pt; text-align: center; margin: 0 0 14px; }
        dl { display: grid; grid-template-columns: max-content 1fr; gap: 2px 10px; margin: 0 0 10px; }
        dt { font-weight: bold; } dd { margin: 0; }
        table { border-collapse: collapse; width: 100%; table-layout: fixed; }
        thead { display: table-header-group; }
        th, td { padding: 5px 7px; border: 1px solid #a6b7c9; overflow-wrap: anywhere; text-align: left; vertical-align: top; }
        thead th { background: #e6eef7; }
        .group th { background: #f4f7fa; }
        .score { text-align: center; }
        .report-complements { margin-top: 12px; }
        .report-complements h3 { font-size: 11pt; margin: 10px 0 4px; break-after: avoid; }
        .report-complements p { margin: 4px 0; }
        .note { white-space: pre-wrap; overflow-wrap: anywhere; }
        .summary { margin: 10px 0 4px; }
        .signature { margin: 14px 0 0 auto; width: 45%; text-align: center; break-inside: avoid; }
        .signature p { margin: 0; }
        .signature strong { display: block; margin-top: 16mm; }
        @media(max-width: 650px) { article { padding: 12px; } .report-table { overflow-x: auto; } table { min-width: 560px; } }
        @media print {
            body { background: white; }
            .toolbar { display: none; }
            article { width: auto; padding: 0; margin: 0; break-before: page; }
            article:first-of-type { break-before: auto; }
            table { min-width: 0; }
            tr { break-inside: avoid; }
            .group { break-after: avoid; }
        }
    </style>
