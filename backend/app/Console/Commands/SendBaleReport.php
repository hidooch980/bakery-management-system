<?php

namespace App\Console\Commands;

use App\Console\Concerns\ForEachBakery;
use App\Models\BaleSetting;
use App\Support\BaleReport;
use App\Support\ManagerAlert;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;

/**
 * گزارش شبانه، هفتگی و ماهانهٔ بله، از داخل مخزن.
 *
 * در routes/console.php با گزینهٔ --scheduled زمان‌بندی شده است، و با آن
 * گزینه برای هر نانوایی فقط وقتی می‌فرستد که کلید «ارسال خودکار گزارش‌ها»
 * در تنظیمات بله روشن باشد. آن کلید خاموش شروع می‌شود، چون کران قدیمیِ
 * سرور هنوز همین گزارش‌ها را می‌فرستد و روشن کردن هر دو یعنی دو پیام.
 */
class SendBaleReport extends Command
{
    use ForEachBakery;

    protected $signature = 'reports:bale
        {kind : nightly, weekly or monthly}
        {--ref= : report as if it were this date (Y-m-d)}
        {--print : print instead of sending}
        {--force : send the monthly report even if today is not the month end}
        {--scheduled : only for bakeries whose «scheduled reports» switch is on}';

    protected $description = 'گزارش شبانه، هفتگی یا ماهانه به بله';

    public function handle(): int
    {
        $kind = (string) $this->argument('kind');
        if (! in_array($kind, ['nightly', 'weekly', 'monthly'], true)) {
            $this->error('kind must be nightly, weekly or monthly');

            return self::INVALID;
        }

        $day = $this->option('ref') ? Carbon::parse($this->option('ref'))->setTime(22, 0) : now();

        if ($kind === 'monthly' && ! $this->option('force') && ! BaleReport::isMonthEnd($day)) {
            $this->line('not the last day of the month');

            return self::SUCCESS;
        }

        $this->forEachBakery(function ($bakery) use ($kind, $day) {
            if ($this->option('scheduled') && ! BaleSetting::current()->scheduled_reports_enabled) {
                $this->line($bakery->name.': switch off — not sent');

                return;
            }

            [$from, $to] = BaleReport::rangeFor($kind, $day);
            if (! BaleReport::hasData($from, $to)) {
                // نانوایی‌ای که هیچ ثبتی ندارد، گزارشِ پر از صفر نمی‌گیرد.
                $this->line($bakery->name.': nothing recorded — not sent');

                return;
            }

            $text = $kind === 'nightly' ? BaleReport::nightly($day) : BaleReport::period($kind, $day);

            if ($this->option('print')) {
                $this->line($text);

                return;
            }

            $this->line($bakery->name.': '.(ManagerAlert::send($text) ? 'sent' : 'not sent (Bale not set up)'));
        });

        return self::SUCCESS;
    }
}
