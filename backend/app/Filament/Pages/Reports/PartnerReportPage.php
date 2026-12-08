<?php

namespace App\Filament\Pages\Reports;

class PartnerReportPage extends ReportPage
{
    protected static string $reportKey = 'partners';

    protected static ?string $slug = 'reports/partners';

    protected static ?string $navigationIcon = 'heroicon-o-arrows-right-left';

    protected static ?int $navigationSort = -22;
}
