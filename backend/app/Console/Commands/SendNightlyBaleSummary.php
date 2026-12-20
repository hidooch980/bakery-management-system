<?php

namespace App\Console\Commands;

use App\Console\Concerns\ForEachBakery;
use App\Models\Sale;
use App\Models\User;
use App\Support\Jalali;
use App\Support\ManagerAlert;
use App\Support\Reports\Fa;
use App\Support\Reports\Figures;
use App\Support\SellerSettlement;
use Illuminate\Console\Command;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Morilog\Jalali\Jalalian;

/**
 * خلاصهٔ شبانهٔ فروش و ماندهٔ فروشندگان به بله (رایگان، بدون ارسال پیامک).
 *
 * در روزهای تعطیل نانوایی (۱۵ و ۲۵ هر ماه شمسی) اگر فروشی ثبت نشده باشد
 * پیامی ارسال نمی‌شود. برای جلوگیری از ارسال تکراری در یک روز، کلید یکتای
 * روزانه در کش ثبت می‌شود.
 */
class SendNightlyBaleSummary extends Command
{
    use ForEachBakery;

    /** روزهای تعطیل ثابت هر ماه شمسی. */
    public const CLOSED_JALALI_DAYS = [15, 25];

    protected $signature = 'bale:nightly-summary
        {--ref= : تاریخ مرجع (Y-m-d)}
        {--force : ارسال بدون بررسی ارسال تکراری}';

    protected $description = 'ارسال خلاصهٔ شبانهٔ فروش و ماندهٔ فروشندگان به بله';

    public function handle(): int
    {
        $day = $this->option('ref')
            ? Carbon::parse((string) $this->option('ref'), 'Asia/Tehran')->setTime(21, 30)
            : now('Asia/Tehran');

        $jalaliDay = Jalalian::fromCarbon($day)->getDay();
        $isClosedDay = in_array($jalaliDay, self::CLOSED_JALALI_DAYS, true);
        $from = $day->copy()->startOfDay();
        $to = $day->copy()->endOfDay();
        $dayKey = $day->toDateString();

        $this->forEachBakery(function ($bakery) use ($day, $from, $to, $dayKey, $isClosedDay) {
            $cacheKey = "bale:nightly-summary:{$bakery->id}:{$dayKey}";
            if (! $this->option('force') && Cache::has($cacheKey)) {
                $this->line($bakery->name.': already sent today');

                return;
            }

            $salesCount = Sale::query()->whereBetween('created_at', [$from, $to])->count();

            if ($isClosedDay && $salesCount === 0) {
                $this->line($bakery->name.': closed day with no sales — skipped');

                return;
            }

            $openSellers = User::query()
                ->ofCurrentBakery()
                ->role('seller')
                ->where('is_active', true)
                ->get()
                ->map(fn (User $seller) => [
                    'name' => $seller->name,
                    'balance' => SellerSettlement::balanceFor($seller)['balance'],
                ])
                ->filter(fn (array $row) => $row['balance'] > 0)
                ->values();

            if ($salesCount === 0 && $openSellers->isEmpty()) {
                $this->line($bakery->name.': no sales and no open seller balances — skipped');

                return;
            }

            $byType = Figures::salesByType($from, $to);
            $cashAmount = (float) ($byType['cash']['amount'] ?? 0);
            $cardAmount = (float) ($byType['card']['amount'] ?? 0);
            $creditAmount = (float) ($byType['credit']['amount'] ?? 0)
                + (float) ($byType['school']['amount'] ?? 0);
            $totalAmount = (float) array_sum(array_column($byType, 'amount'));
            $totalLoaves = Figures::totalLoaves($byType);

            $lines = [
                '🌙 خلاصهٔ شبانهٔ '.$bakery->name,
                '📅 '.Jalali::longDate($day),
                '',
                '🥖 فروش نان امروز: '.Fa::number($totalLoaves).' عدد — '.Fa::money($totalAmount),
                '• نقدی: '.Fa::money($cashAmount).' | کارتخوان: '.Fa::money($cardAmount),
            ];

            if ($creditAmount > 0) {
                $lines[] = '• نسیه و مدارس: '.Fa::money($creditAmount);
            }

            $lines[] = '';
            if ($openSellers->isEmpty()) {
                $lines[] = '👤 ماندهٔ فروشندگان: همه تسویه هستند.';
            } else {
                $lines[] = '👤 ماندهٔ باز فروشندگان:';
                foreach ($openSellers as $seller) {
                    $lines[] = '• '.$seller['name'].': '.Fa::money($seller['balance']);
                }
            }

            $text = Fa::digits(implode("\n", $lines));

            if (ManagerAlert::send($text)) {
                Cache::put($cacheKey, true, now()->addHours(24));
                $this->line($bakery->name.': sent');
            } else {
                $this->line($bakery->name.': not sent (Bale not configured)');
            }
        });

        return self::SUCCESS;
    }
}
