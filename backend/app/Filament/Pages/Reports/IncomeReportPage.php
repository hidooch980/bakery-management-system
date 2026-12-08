<?php

namespace App\Filament\Pages\Reports;

class IncomeReportPage extends ReportPage
{
    protected static string $reportKey = 'income';

    protected static ?string $slug = 'reports/income';

    protected static ?string $navigationIcon = 'heroicon-o-arrow-trending-up';

    protected static ?int $navigationSort = -29;
}
