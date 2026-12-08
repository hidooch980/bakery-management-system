<?php

namespace App\Filament\Pages\Reports;

class SellerReportPage extends ReportPage
{
    protected static string $reportKey = 'sellers';

    protected static ?string $slug = 'reports/sellers';

    protected static ?string $navigationIcon = 'heroicon-o-shopping-bag';

    protected static ?int $navigationSort = -23;
}
