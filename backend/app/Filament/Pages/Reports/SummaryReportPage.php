<?php

namespace App\Filament\Pages\Reports;

class SummaryReportPage extends ReportPage
{
    protected static string $reportKey = 'summary';

    protected static ?string $slug = 'reports/summary';

    protected static ?string $navigationIcon = 'heroicon-o-presentation-chart-line';

    protected static ?int $navigationSort = -30;
}
