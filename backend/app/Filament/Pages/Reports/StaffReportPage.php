<?php

namespace App\Filament\Pages\Reports;

class StaffReportPage extends ReportPage
{
    protected static string $reportKey = 'staff';

    protected static ?string $slug = 'reports/staff';

    protected static ?string $navigationIcon = 'heroicon-o-user-group';

    protected static ?int $navigationSort = -25;
}
