{{-- شیوه‌نامهٔ گزارش‌ها؛ بلوک style، چون پنل CSS ساخته‌شدهٔ خودمان را ندارد. --}}
<style>
    .rpt { direction: rtl; font-family: Vazirmatn, sans-serif; color: #1f2937; }
    .rpt-kpis { display: grid; grid-template-columns: repeat(auto-fill, minmax(190px, 1fr)); gap: 10px; margin-bottom: 14px; }
    .rpt-kpi { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 12px 14px; }
    .rpt-kpis-table { width: 100%; border-collapse: separate; border-spacing: 6px; margin-bottom: 8px; }
    .rpt-kpis-table .rpt-kpi { width: 25%; vertical-align: top; }
    .rpt-kpi-label { font-size: 12px; color: #6b7280; }
    .rpt-kpi-value { font-size: 19px; font-weight: 700; margin-top: 4px; }
    .rpt-kpi-note { font-size: 11px; color: #6b7280; margin-top: 3px; }
    .rpt-chg { font-size: 12px; margin-top: 3px; }
    .rpt-note { border-radius: 10px; padding: 10px 14px; margin-bottom: 10px; font-size: 13px; line-height: 1.9; }
    .rpt-note-info { background: #eff6ff; border: 1px solid #bfdbfe; color: #1e3a8a; }
    .rpt-note-warn { background: #fffbeb; border: 1px solid #fcd34d; color: #92400e; }
    .rpt-note-bad { background: #fef2f2; border: 1px solid #fca5a5; color: #991b1b; }
    .rpt-card { background: #fff; border: 1px solid #e5e7eb; border-radius: 12px; padding: 14px; margin-bottom: 14px; }
    .rpt-card-title { font-weight: 700; font-size: 15px; margin-bottom: 4px; }
    .rpt-card-note { font-size: 12px; color: #6b7280; margin-bottom: 8px; line-height: 1.8; }
    .rpt-table-wrap { overflow-x: auto; }
    .rpt-table { width: 100%; border-collapse: collapse; font-size: 12.5px; }
    .rpt-table th { background: #f9fafb; color: #4b5563; font-weight: 600; text-align: right; padding: 7px 8px; border-bottom: 1px solid #e5e7eb; white-space: nowrap; }
    .rpt-table td { padding: 7px 8px; border-bottom: 1px solid #f3f4f6; vertical-align: top; }
    .rpt-table tfoot td { font-weight: 700; background: #fffbeb; border-top: 2px solid #fcd34d; }
    .tone-pos { color: #15803d; } .tone-neg { color: #b91c1c; } .tone-warn { color: #b45309; } .tone-muted, .rpt-muted { color: #6b7280; }
    .rpt-chart svg { max-width: 100%; height: auto; }
    .rpt-legend { font-size: 12px; color: #4b5563; margin: 4px 0 8px; }
    .rpt-legend span { margin-left: 14px; } .rpt-legend i { display: inline-block; width: 10px; height: 10px; border-radius: 2px; margin-left: 4px; }
    .rpt-foot { font-size: 11px; margin-top: 6px; }
    .dark .rpt { color: #e5e7eb; }
    .dark .rpt-kpi, .dark .rpt-card { background: #111827; border-color: #374151; }
    .dark .rpt-table th { background: #1f2937; color: #d1d5db; } .dark .rpt-table td { border-color: #1f2937; }
    .dark .rpt-table tfoot td { background: #292524; }
    @media print {
        .fi-sidebar, .fi-topbar, .fi-header, .rpt-controls, .fi-sidebar-close-overlay { display: none !important; }
        .fi-main, .fi-main-ctn, .fi-page { padding: 0 !important; margin: 0 !important; max-width: none !important; }
        .rpt-card, .rpt-kpi { box-shadow: none !important; break-inside: avoid; }
        .rpt-table tr { break-inside: avoid; }
        @page { size: A4 landscape; margin: 10mm; }
    }
</style>
