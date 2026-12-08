<?php

namespace App\Filament\Pages\Reports;

class CardSystemReportPage extends ReportPage
{
    protected static string $reportKey = 'card-system';

    protected static ?string $slug = 'reports/card-system';

    protected static ?string $navigationIcon = 'heroicon-o-credit-card';

    protected static ?int $navigationSort = -26;
}
