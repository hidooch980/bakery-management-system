<?php

namespace App\Filament\Pages\Reports;

class ExpenseReportPage extends ReportPage
{
    protected static string $reportKey = 'expenses';

    protected static ?string $slug = 'reports/expenses';

    protected static ?string $navigationIcon = 'heroicon-o-receipt-percent';

    protected static ?int $navigationSort = -28;
}
