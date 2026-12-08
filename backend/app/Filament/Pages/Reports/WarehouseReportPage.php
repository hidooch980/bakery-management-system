<?php

namespace App\Filament\Pages\Reports;

class WarehouseReportPage extends ReportPage
{
    protected static string $reportKey = 'warehouse';

    protected static ?string $slug = 'reports/warehouse';

    protected static ?string $navigationIcon = 'heroicon-o-archive-box';

    protected static ?int $navigationSort = -24;
}
