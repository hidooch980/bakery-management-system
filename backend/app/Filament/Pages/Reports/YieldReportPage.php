<?php

namespace App\Filament\Pages\Reports;

class YieldReportPage extends ReportPage
{
    protected static string $reportKey = 'yield';

    protected static ?string $slug = 'reports/yield';

    protected static ?string $navigationIcon = 'heroicon-o-beaker';

    protected static ?int $navigationSort = -27;
}
