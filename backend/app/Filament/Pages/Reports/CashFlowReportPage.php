<?php

namespace App\Filament\Pages\Reports;

class CashFlowReportPage extends ReportPage
{
    protected static string $reportKey = 'cashflow';

    protected static ?string $slug = 'reports/cashflow';

    protected static ?string $navigationIcon = 'heroicon-o-banknotes';

    protected static ?int $navigationSort = -21;
}
