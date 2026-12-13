<?php

namespace App\Console\Commands;

use App\Console\Concerns\ForEachBakery;
use App\Models\BaleSetting;
use App\Support\CurrentBakery;
use App\Support\ManagerAlert;
use App\Support\TrendAlert;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;

/**
 * اگر بازده یا کسری سه هفتهٔ کامل پشت سر هم بدتر شده باشد، یک بار در بله خبر می‌دهد.
 *
 * شنبه صبح برای هفته‌های کامل تا جمعهٔ پیش اجرا می‌شود. مثل گزارش‌های
 * زمان‌بندی‌شدهٔ بله، در routes/console.php با --scheduled آمده و با آن
 * گزینه تا کلید «ارسال خودکار گزارش‌ها» روشن نباشد چیزی نمی‌فرستد.
 * --print (یا --dry-run) فقط پیام را نشان می‌دهد؛ چیزی نمی‌فرستد و به کلید
 * هم کاری ندارد، تا مالک پیش از روشن کردنش بتواند پیام را ببیند.
 */
class SendTrendAlert extends Command
{
    use ForEachBakery;

    protected $signature = 'reports:trend-alert
        {--ref= : act as if today were this date (Y-m-d)}
        {--print : show the message instead of sending}
        {--dry-run : same as --print}
        {--scheduled : only for bakeries whose «scheduled reports» switch is on}';

    protected $description = 'اگر بازده یا کسری سه هفته پشت سر هم بدتر شده باشد در بله خبر می‌دهد';

    public function handle(): int
    {
        $ref = $this->option('ref') ? Carbon::parse($this->option('ref')) : now();
        $preview = $this->option('print') || $this->option('dry-run');

        $this->forEachBakery(function ($bakery) use ($ref, $preview) {
            if (! $preview && $this->option('scheduled') && ! BaleSetting::current()->scheduled_reports_enabled) {
                $this->line($bakery->name.': switch off — not sent');

                return;
            }

            $found = TrendAlert::evaluate($ref);
            if ($found === null) {
                $this->line($bakery->name.': no worsening trend');

                return;
            }

            $text = TrendAlert::message($found);
            if ($preview) {
                $this->line($text);

                return;
            }

            // یک هفته یک بار، حتی اگر فرمان دوباره اجرا شود.
            $key = 'trend-alert:'.CurrentBakery::id().':'.$found['week_end']->toDateString();
            if (Cache::has($key)) {
                $this->line($bakery->name.': already sent for this week');

                return;
            }

            $sent = ManagerAlert::send($text);
            if ($sent) {
                Cache::put($key, true, now()->addDays(60));
            }
            $this->line($bakery->name.': '.($sent ? 'sent' : 'not sent (Bale not set up)'));
        });

        return self::SUCCESS;
    }
}
