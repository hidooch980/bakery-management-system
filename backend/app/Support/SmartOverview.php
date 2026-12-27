<?php

namespace App\Support;

use App\Models\DoughEntry;
use App\Models\Holiday;
use App\Models\InventoryItem;
use App\Models\Sale;
use Illuminate\Support\Carbon;

/**
 * موج هوشمندسازی: پیش‌بینی فردا، هشدارها، پیشنهاد شیفت و گزارش مدیر.
 *
 * همه از سابقهٔ واقعی همین مغازه حساب می‌شود. منبع هوایی در سامانه
 * تنظیم نشده، پس هوا در پیش‌بینی نیست و همین در مبنا گفته می‌شود؛
 * عددی برای هوا ساخته نمی‌شود.
 */
final class SmartOverview
{
    public static function overview(): array
    {
        $forecast = self::forecastTomorrow();
        $alerts = self::alerts();

        return [
            'forecast_tomorrow' => $forecast,
            'alerts' => $alerts,
            'shift_suggestion' => self::shiftSuggestion(),
            'manager_summary' => self::managerSummary($forecast, $alerts),
            'currency' => Money::currency(),
        ];
    }

    /** نان فروخته‌شدهٔ هر روز در بازه: [Y-m-d => تعداد] */
    private static function breadByDay(Carbon $from, Carbon $to): array
    {
        return Sale::query()
            ->whereIn('payment_type', FinancePnl::SOLD_TYPES)
            ->whereBetween('created_at', [$from->copy()->startOfDay(), $to->copy()->endOfDay()])
            ->get(['bread_count', 'created_at'])
            ->groupBy(fn (Sale $s) => $s->created_at->toDateString())
            ->map(fn ($rows) => (int) $rows->sum('bread_count'))
            ->all();
    }

    public static function forecastTomorrow(): array
    {
        $tomorrow = today()->addDay();
        $history = self::breadByDay(today()->subDays(56), today()->subDay());
        $holidays = Holiday::query()
            ->whereBetween('date', [today()->subDays(56)->toDateString(), $tomorrow->toDateString()])
            ->pluck('date')
            ->map(fn ($d) => Carbon::parse($d)->toDateString())
            ->flip();
        $tomorrowIsHoliday = $holidays->has($tomorrow->toDateString());

        // نمونه‌های همان روز هفته در هشت هفتهٔ اخیر.
        $sameWeekday = [];
        $holidayDays = [];
        foreach ($history as $date => $bread) {
            if ($bread <= 0) {
                continue;
            }
            if (Carbon::parse($date)->dayOfWeek === $tomorrow->dayOfWeek) {
                $sameWeekday[] = $bread;
            }
            if ($holidays->has($date)) {
                $holidayDays[] = $bread;
            }
        }

        $samples = $sameWeekday;
        $basisParts = [];
        if ($tomorrowIsHoliday && count($holidayDays) >= 2) {
            $samples = $holidayDays;
            $basisParts[] = 'فردا تعطیل ثبت شده و میانگین '.count($holidayDays).' روز تعطیل اخیر مبناست';
        } elseif ($samples !== []) {
            $basisParts[] = 'میانگین '.count($samples).' روز هم‌هفتهٔ اخیر';
            if ($tomorrowIsHoliday) {
                $basisParts[] = 'فردا تعطیل است ولی سابقهٔ تعطیل کافی نیست';
            }
        }

        if ($samples === []) {
            // سابقهٔ کم یعنی پیش‌بینی نیست، نه عدد حدسی.
            $all = array_filter($history, fn ($b) => $b > 0);
            if ($all === []) {
                return [
                    'date' => $tomorrow->toDateString(),
                    'date_jalali' => Jalali::longDate($tomorrow),
                    'bread_count' => null,
                    'dough_kg' => null,
                    'flour_bags' => null,
                    'confidence' => 'low',
                    'basis' => 'سابقهٔ فروش کافی برای پیش‌بینی نیست؛ دادهٔ هوا هم در سامانه تنظیم نشده است.',
                    'weather' => null,
                ];
            }
            $samples = array_values($all);
            $basisParts[] = 'میانگین '.count($samples).' روز فروش اخیر (روز هم‌هفته سابقه ندارد)';
        }

        $bread = (int) round(array_sum($samples) / count($samples));
        $mean = array_sum($samples) / count($samples);
        $variance = array_sum(array_map(fn ($s) => ($s - $mean) ** 2, $samples)) / count($samples);
        $spread = $mean > 0 ? sqrt($variance) / $mean : 1;
        $confidence = count($samples) >= 4 && $spread <= 0.25 ? 'high'
            : (count($samples) >= 2 && $spread <= 0.5 ? 'medium' : 'low');

        $formula = DoughFormula::fromBakery();
        $chaneWeight = $formula->normalChaneWeightKg ?: 0.43;
        $doughKg = round($bread * $chaneWeight, 1);
        // کیسهٔ آرد لازم از بازده خمیر هر کیسه، وارونهٔ فرمول تولید.
        $doughPerBag = $formula->shapeableKg(1);
        $bags = $doughPerBag > 0 ? round($doughKg / $doughPerBag, 2) : null;

        $basisParts[] = 'بدون دادهٔ هوا (منبعی تنظیم نشده)';

        return [
            'date' => $tomorrow->toDateString(),
            'date_jalali' => Jalali::longDate($tomorrow),
            'is_holiday' => $tomorrowIsHoliday,
            'bread_count' => $bread,
            'dough_kg' => $doughKg,
            'flour_bags' => $bags,
            'confidence' => $confidence,
            'basis' => implode('؛ ', $basisParts).'.',
            'weather' => null,
        ];
    }

    /** @return array<int, array{type: string, level: string, message: string}> */
    public static function alerts(): array
    {
        $alerts = [];

        // مصرف آرد غیرعادی: آرد به‌ازای هر نان، هفتهٔ اخیر در برابر چهار هفتهٔ قبل.
        $flourPerBread = function (Carbon $from, Carbon $to): ?float {
            $bread = array_sum(self::breadByDay($from, $to));
            $bags = (float) DoughEntry::query()->whereBetween('created_at', [$from->startOfDay(), $to->endOfDay()])->sum('bag_count');
            if ($bread <= 0 || $bags <= 0) {
                return null;
            }

            return $bags * DoughFormula::fromBakery()->bagWeightKg / $bread;
        };
        $recent = $flourPerBread(today()->subDays(6), today());
        $before = $flourPerBread(today()->subDays(34), today()->subDays(7));
        if ($recent !== null && $before !== null && $before > 0 && $recent > $before * 1.15) {
            $alerts[] = [
                'type' => 'abnormal_flour_use',
                'level' => 'warning',
                'message' => sprintf(
                    'مصرف آرد به‌ازای هر نان در هفتهٔ اخیر %s٪ بیشتر از چهار هفتهٔ قبل است.',
                    number_format(($recent / $before - 1) * 100, 0),
                ),
            ];
        }

        // افت فروش: میانگین روزانهٔ هفتهٔ اخیر در برابر سه هفتهٔ قبل.
        $recentDays = self::breadByDay(today()->subDays(6), today());
        $beforeDays = self::breadByDay(today()->subDays(27), today()->subDays(7));
        $avg = fn (array $days) => $days === [] ? null : array_sum($days) / max(1, count(array_filter($days, fn ($b) => $b > 0)));
        $recentAvg = $avg($recentDays);
        $beforeAvg = $avg($beforeDays);
        if ($recentAvg !== null && $beforeAvg !== null && $beforeAvg > 0 && $recentAvg < $beforeAvg * 0.8) {
            $alerts[] = [
                'type' => 'sales_drop',
                'level' => 'warning',
                'message' => sprintf(
                    'فروش روزانهٔ هفتهٔ اخیر %s٪ کمتر از سه هفتهٔ قبل است.',
                    number_format((1 - $recentAvg / $beforeAvg) * 100, 0),
                ),
            ];
        }

        // بدهی عقب‌افتاده: سررسید گذشته یا بیش از سی روز مانده.
        $overdue = Sale::query()->outstanding()
            ->where(function ($q) {
                $q->where(fn ($w) => $w->whereNotNull('due_on')->whereDate('due_on', '<', today()))
                    ->orWhere(fn ($w) => $w->whereNull('due_on')->where('created_at', '<', today()->subDays(30)));
            })
            ->get();
        if ($overdue->isNotEmpty()) {
            $alerts[] = [
                'type' => 'overdue_debt',
                'level' => 'critical',
                'message' => sprintf(
                    '%d سند نسیه عقب افتاده است؛ جمع آن %s.',
                    $overdue->count(),
                    Money::format($overdue->sum('amount')),
                ),
            ];
        }

        // نزدیک‌شدن پایان سهمیهٔ آرد با نرخ مصرف اخیر.
        $quotaBags = FlourQuota::remainingBags();
        $burn = Outlook::flourBurnPerDay();
        if ($quotaBags !== null && $burn !== null && $burn['perDay'] > 0) {
            $daysLeft = FlourQuota::remainingKg() / $burn['perDay'];
            if ($daysLeft <= 7) {
                $alerts[] = [
                    'type' => 'flour_quota_ending',
                    'level' => $daysLeft <= 3 ? 'critical' : 'warning',
                    'message' => sprintf(
                        'سهمیهٔ آرد با مصرف اخیر حدود %s روز دیگر تمام می‌شود (%s کیسه مانده).',
                        number_format(max(0, $daysLeft), 0),
                        number_format($quotaBags, 1),
                    ),
                ];
            }
        }

        // کمبود آرد و مواد (خمیرمایه، نمک) بر اساس آستانهٔ خود مغازه.
        foreach (array_keys(InventoryItem::DEFAULTS) as $key) {
            $item = InventoryItem::ofKey($key);
            if ($item->is_low) {
                $alerts[] = [
                    'type' => $key === InventoryItem::FLOUR ? 'low_flour' : 'low_material',
                    'level' => $item->is_empty ? 'critical' : 'warning',
                    'message' => sprintf(
                        '%s کم است: %s کیلوگرم مانده%s.',
                        $item->name,
                        number_format($item->balance, 1),
                        $item->balance_bags !== null ? ' ('.number_format($item->balance_bags, 1).' کیسه)' : '',
                    ),
                ];
            }
        }

        // عبور از بودجهٔ ماهانه.
        $budget = FinancePnl::budgetStatus();
        if ($budget !== null && $budget['overrun']) {
            foreach ($budget['budgets'] as $row) {
                if ($row['overrun']) {
                    $alerts[] = [
                        'type' => 'budget_overrun',
                        'level' => 'warning',
                        'message' => sprintf(
                            'هزینهٔ «%s» این ماه از بودجه گذشت: %s از %s.',
                            $row['category_label'],
                            Money::format($row['spent']),
                            Money::format($row['budget']),
                        ),
                    ];
                }
            }
        }

        return $alerts;
    }

    /** پیشنهاد شیفت از ساعت‌های ثبت فروش چهار هفتهٔ اخیر. */
    public static function shiftSuggestion(): array
    {
        $sales = Sale::query()
            ->whereIn('payment_type', FinancePnl::SOLD_TYPES)
            ->whereBetween('created_at', [today()->subDays(27)->startOfDay(), today()->endOfDay()])
            ->get(['bread_count', 'created_at']);

        if ($sales->isEmpty()) {
            return [
                'peak_hours' => [],
                'suggested_sellers_peak' => null,
                'suggested_sellers_offpeak' => null,
                'basis' => 'سابقهٔ فروشی برای پیشنهاد شیفت نیست.',
            ];
        }

        $byHour = [];
        $days = [];
        foreach ($sales as $sale) {
            $hour = (int) $sale->created_at->format('G');
            $byHour[$hour] = ($byHour[$hour] ?? 0) + (int) $sale->bread_count;
            $days[$sale->created_at->toDateString()] = true;
        }
        $dayCount = max(1, count($days));
        $perDay = collect($byHour)->map(fn ($bread) => round($bread / $dayCount, 1))->sortDesc();
        $peakBread = (float) $perDay->first();
        $peakHours = $perDay->filter(fn ($bread) => $bread >= $peakBread * 0.6)->keys()
            ->map(fn ($h) => (int) $h)->sort()->values()->all();

        // هر فروشنده در ساعت شلوغ حدود ۱۵۰ نان را روان می‌فروشد؛
        // این فرض در مبنا گفته می‌شود تا مدیر بتواند اصلاحش کند.
        $sellersPeak = max(1, (int) ceil($peakBread / 150));
        $offpeakBread = (float) $perDay->median();

        return [
            'peak_hours' => $peakHours,
            'peak_bread_per_hour' => $peakBread,
            'suggested_sellers_peak' => $sellersPeak,
            'suggested_sellers_offpeak' => max(1, (int) ceil($offpeakBread / 150)),
            'basis' => sprintf(
                'ساعت‌های ثبت فروش %d روز اخیر؛ هر فروشنده حدود ۱۵۰ نان در ساعت فرض شده است.',
                $dayCount,
            ),
        ];
    }

    private static function managerSummary(array $forecast, array $alerts): string
    {
        $todayBread = array_sum(self::breadByDay(today(), today()));
        $lastWeekSameDay = self::breadByDay(today()->subDays(7), today()->subDays(7));
        $lastWeekBread = (int) array_sum($lastWeekSameDay);
        $waste = (int) Sale::query()
            ->where('payment_type', 'waste')
            ->whereBetween('created_at', [today()->subDays(6)->startOfDay(), today()->endOfDay()])
            ->sum('bread_count');

        $parts = [sprintf('امروز %s نان فروخته شد', number_format($todayBread))];
        if ($lastWeekBread > 0) {
            $change = ($todayBread - $lastWeekBread) / $lastWeekBread * 100;
            $parts[] = sprintf(
                'در برابر %s نانِ همین روز هفتهٔ قبل (%s%s٪)',
                number_format($lastWeekBread),
                $change >= 0 ? '+' : '',
                number_format($change, 0),
            );
        }
        if ($forecast['bread_count'] !== null) {
            $parts[] = sprintf(
                'پیش‌بینی فردا حدود %s نان و %s کیلوگرم خمیر است',
                number_format($forecast['bread_count']),
                number_format($forecast['dough_kg'], 0),
            );
        }
        $parts[] = sprintf('ضایعات هفتهٔ اخیر %s نان بود', number_format($waste));
        $parts[] = $alerts === []
            ? 'هشداری نیست'
            : count($alerts).' هشدار هست: '.$alerts[0]['message'];

        return implode('؛ ', $parts).'.';
    }
}
