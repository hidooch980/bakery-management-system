<?php

namespace App\Jobs;

use App\Support\CurrentBakery;
use App\Support\FinancePnl;
use App\Support\SmartOverview;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Cache;

/**
 * تازه‌کردن کش گزارش‌های سنگین در صف، بعد از همگام‌سازی آفلاین یا
 * ثبت‌های انبوه؛ تا درخواست بعدی مدیر منتظر حساب‌وکتاب نماند.
 */
class RefreshReportCache implements ShouldQueue
{
    use Queueable;

    public function __construct(public ?int $bakeryId = null) {}

    public function handle(): void
    {
        if ($this->bakeryId === null) {
            return;
        }

        CurrentBakery::for($this->bakeryId, function (): void {
            foreach (['day', 'week', 'month'] as $period) {
                Cache::put(
                    'finance-pnl:'.$this->bakeryId.':'.$period.':'.today()->toDateString(),
                    FinancePnl::forPeriod($period),
                    60,
                );
            }
            Cache::put(
                'smart-overview:'.$this->bakeryId.':'.today()->toDateString(),
                SmartOverview::overview(),
                60,
            );
        });
    }
}
