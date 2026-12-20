<?php

namespace App\Console\Commands;

use App\Console\Concerns\ForEachBakery;
use App\Models\Expense;
use App\Support\Jalali;
use App\Support\ManagerAlert;
use App\Support\Reports\Fa;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Morilog\Jalali\Jalalian;

/**
 * یادآور پایان ماه برای پرداخت بیمهٔ سرجمع به بله (رایگان، بدون پیامک).
 *
 * در روزهای ۲۶ تا ۲۸ هر ماه شمسی بررسی می‌کند آیا بیمهٔ سرجمع (با تأخیر
 * دوماهه) در این ماه ثبت شده است یا نه؛ و حداکثر یک‌بار در هر ماه شمسی
 * یادآوری می‌فرستد تا دو ماه بیمه روی هم نیفتد.
 */
class RemindMonthlyInsurance extends Command
{
    use ForEachBakery;

    /** روزهای شمسی مجاز برای ارسال یادآور پایان ماه. */
    public const REMINDER_JALALI_DAYS = [26, 27, 28];

    protected $signature = 'bale:insurance-reminder
        {--ref= : تاریخ مرجع (Y-m-d)}
        {--force : ارسال بدون بررسی روز ماه یا ارسال تکراری}';

    protected $description = 'یادآور پایان ماه برای بیمهٔ سرجمع به بله';

    public function handle(): int
    {
        $day = $this->option('ref')
            ? Carbon::parse((string) $this->option('ref'), 'Asia/Tehran')->setTime(10, 0)
            : now('Asia/Tehran');

        $jalaliDay = Jalalian::fromCarbon($day)->getDay();
        if (! $this->option('force') && ! in_array($jalaliDay, self::REMINDER_JALALI_DAYS, true)) {
            $this->line('not reminder window (Jalali day '.$jalaliDay.')');

            return self::SUCCESS;
        }

        [$thisStart, $thisEnd] = Jalali::monthRangeFor($day);
        [$oneAgoStart] = Jalali::monthRangeFor($thisStart->copy()->subDay());
        [$dueMonthStart, $dueMonthEnd] = Jalali::monthRangeFor($oneAgoStart->copy()->subDay());
        $dueLabel = Jalali::monthLabel($dueMonthStart);
        $currentMonthKey = $thisStart->toDateString();

        $this->forEachBakery(function ($bakery) use ($thisStart, $thisEnd, $dueMonthStart, $dueMonthEnd, $dueLabel, $currentMonthKey) {
            $cacheKey = "bale:insurance-reminder:{$bakery->id}:{$currentMonthKey}";
            if (! $this->option('force') && Cache::has($cacheKey)) {
                $this->line($bakery->name.': already reminded this month');

                return;
            }

            $alreadyPaid = Expense::query()
                ->where('category', 'insurance')
                ->where(function ($query) use ($thisStart, $thisEnd, $dueMonthStart, $dueMonthEnd) {
                    $query->whereBetween('spent_on', [$thisStart->toDateString(), $thisEnd->toDateString()])
                        ->orWhereBetween('covered_month', [$dueMonthStart->toDateString(), $dueMonthEnd->toDateString()]);
                })
                ->exists();

            if ($alreadyPaid) {
                $this->line($bakery->name.': insurance already paid');

                return;
            }

            $lines = [
                '🛡️ یادآوری بیمهٔ سرجمع — '.$bakery->name,
                '• بیمهٔ ماه '.$dueLabel.' هنوز در این ماه ثبت نشده است.',
                '• لطفاً پیش از پایان ماه پرداخت و ثبت کنید تا دو ماه بیمه روی هم نیفتد.',
            ];

            $text = Fa::digits(implode("\n", $lines));

            if (ManagerAlert::send($text)) {
                Cache::put($cacheKey, true, now()->addDays(35));
                $this->line($bakery->name.': sent for '.$dueLabel);
            } else {
                $this->line($bakery->name.': not sent (Bale not configured)');
            }
        });

        return self::SUCCESS;
    }
}
