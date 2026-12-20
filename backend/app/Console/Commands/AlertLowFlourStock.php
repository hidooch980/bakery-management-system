<?php

namespace App\Console\Commands;

use App\Console\Concerns\ForEachBakery;
use App\Models\InventoryItem;
use App\Support\ManagerAlert;
use App\Support\Outlook;
use App\Support\OwnerHome;
use App\Support\Reports\Fa;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Cache;

/**
 * هشدار کم شدن موجودی آرد انبار به بله (رایگان، بدون ارسال پیامک).
 *
 * از همان آستانهٔ خانهٔ مدیر (low_threshold یا ۴۰ کیسه) استفاده می‌کند.
 * برای جلوگیری از ارسال تکراری هنگام پایین ماندن موجودی، ۲۴ ساعت فاصلهٔ
 * خنک‌سازی دارد و به محض پر شدن دوبارهٔ انبار این قفل خودکار پاک می‌شود.
 */
class AlertLowFlourStock extends Command
{
    use ForEachBakery;

    protected $signature = 'bale:low-flour-alert
        {--force : ارسال بدون محدودیت فاصلهٔ زمانی}';

    protected $description = 'هشدار کم شدن موجودی آرد به بله';

    public function handle(): int
    {
        $this->forEachBakery(function ($bakery) {
            $flour = InventoryItem::ofKey(InventoryItem::FLOUR);
            $bagWeight = $flour->bagWeightKg();
            if ($bagWeight <= 0) {
                return;
            }

            $kg = max(0.0, (float) $flour->balance);
            $bags = round($kg / $bagWeight, 1);
            $limitBags = $flour->low_threshold !== null
                ? round((float) $flour->low_threshold / $bagWeight, 1)
                : (float) OwnerHome::FLOUR_LOW_BAGS;

            $cacheKey = "bale:low-flour-alert:{$bakery->id}";

            if ($bags >= $limitBags) {
                Cache::forget($cacheKey);
                $this->line($bakery->name.': flour ok ('.$bags.' bags)');

                return;
            }

            if (! $this->option('force') && Cache::has($cacheKey)) {
                $this->line($bakery->name.': low flour alert on cooldown');

                return;
            }

            $lines = [
                '🌾 هشدار کمبود آرد — '.$bakery->name,
                '• موجودی فعلی: '.Fa::number($bags, 1).' کیسه ('.Fa::number($kg, 0).' کیلوگرم)',
                '• آستانهٔ هشدار: '.Fa::number($limitBags, 1).' کیسه',
            ];

            $burn = Outlook::flourBurnPerDay();
            if ($burn !== null && $burn['perDay'] > 0 && $kg > 0) {
                $daysLeft = round($kg / $burn['perDay'], 1);
                $lines[] = '• برآورد کفایت: حدود '.Fa::number($daysLeft, 1).' روز';
            }

            $lines[] = 'لطفاً برای سفارش آرد اقدام کنید.';

            $text = Fa::digits(implode("\n", $lines));

            if (ManagerAlert::send($text)) {
                Cache::put($cacheKey, true, now()->addHours(24));
                $this->line($bakery->name.': sent ('.$bags.' bags)');
            } else {
                $this->line($bakery->name.': not sent (Bale not configured)');
            }
        });

        return self::SUCCESS;
    }
}
