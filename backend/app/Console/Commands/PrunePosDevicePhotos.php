<?php

namespace App\Console\Commands;

use App\Models\PosDeviceReport;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

/**
 * عکس گزارش‌های دستگاه کارتخوانِ قدیمی‌تر از ۳ ماه را پاک می‌کند.
 *
 * فقط فایل عکس می‌رود؛ ردیف، تعداد نان و خیرات می‌ماند تا گزارش‌ها و
 * جمع‌ها عوض نشوند. همهٔ نانوایی‌ها با هم.
 */
class PrunePosDevicePhotos extends Command
{
    /** عکس تا چند روز (بر اساس تاریخ گزارش) نگه داشته می‌شود. */
    public const KEEP_DAYS = 90;

    protected $signature = 'pos-device-reports:prune-photos {--days='.self::KEEP_DAYS.'}';

    protected $description = 'حذف عکس گزارش‌های دستگاه کارتخوانِ قدیمی‌تر از ۳ ماه (عددها می‌مانند)';

    public function handle(): int
    {
        $days = max(1, (int) $this->option('days'));
        $cutoff = today()->subDays($days)->toDateString();
        $disk = Storage::disk('local');
        $pruned = 0;

        PosDeviceReport::query()->acrossBakeries()
            ->whereNotNull('photo_path')
            ->whereDate('report_date', '<', $cutoff)
            ->chunkById(200, function ($reports) use ($disk, &$pruned) {
                foreach ($reports as $report) {
                    $disk->delete($report->photo_path);
                    $report->forceFill(['photo_path' => null])->saveQuietly();
                    $pruned++;
                }
            });

        $this->info("{$pruned} عکس گزارش دستگاه پاک شد.");

        return self::SUCCESS;
    }
}
