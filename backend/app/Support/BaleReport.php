<?php

namespace App\Support;

use App\Models\Attendance;
use App\Models\Customer;
use App\Models\DoughEntry;
use App\Models\Expense;
use App\Models\InventoryItem;
use App\Models\NotificationSetting;
use App\Models\Sale;
use App\Support\Reports\Fa;
use App\Support\Reports\Figures;
use App\Support\Reports\StaffReport;
use Illuminate\Support\Carbon;

/**
 * گزارش‌های شبانه، هفتگی و ماهانهٔ بله، از همان ارقامی که پنل و اپ نشان می‌دهند.
 *
 * اسکریپت قدیمی بیرون از مخزن بود و از برنامه دور افتاده بود: فروش را به
 * تومان با برچسب «ریال» می‌نوشت (یک‌دهمِ رقم واقعی)، ارقام لاتین بود و
 * حضور کارکنان نداشت. اینجا مبلغ از Fa (یعنی Money) می‌آید، همهٔ ارقام
 * فارسی‌اند، و برای نانوایی‌ای که در آن بازه هیچ ثبتی ندارد چیزی ساخته
 * نمی‌شود.
 */
class BaleReport
{
    /** آیا در این بازه چیزی ثبت شده که گزارش ارزش فرستادن داشته باشد. */
    public static function hasData(Carbon $from, Carbon $to): bool
    {
        return Sale::query()->whereBetween('created_at', [$from, $to])->exists()
            || DoughEntry::query()->whereBetween('created_at', [$from, $to])->exists()
            || Expense::query()->whereBetween('spent_on', [$from->toDateString(), $to->toDateString()])->exists()
            || Attendance::query()->whereBetween('date', [$from->toDateString(), $to->toDateString()])->exists();
    }

    /** @return array{0: Carbon, 1: Carbon} */
    public static function rangeFor(string $kind, Carbon $now): array
    {
        return match ($kind) {
            'nightly' => [$now->copy()->startOfDay(), $now->copy()->endOfDay()],
            'weekly' => self::weekOf($now),
            default => Jalali::monthRangeFor($now),
        };
    }

    public static function nightly(Carbon $day): string
    {
        $from = $day->copy()->startOfDay();
        $to = $day->copy()->endOfDay();
        $journey = ReportSeries::itemJourney(InventoryItem::ofKey(InventoryItem::FLOUR), $from, $to);
        $flour = Ledger::flourSplit($from, $to);
        $m = Figures::money($from, $to);
        $sales = Figures::salesByType($from, $to);
        $prod = Figures::production($from, $to);
        $short = Figures::shortfallLoaves($sales);
        $moneyLoaves = Figures::totalLoaves($sales) - $sales['home']['loaves'] - $sales['charity']['loaves'] - $sales['waste']['loaves'] - $sales['shortfall']['loaves'];

        $lines = [
            '📋 گزارش شبانهٔ '.self::shop(),
            '📅 '.Jalali::longDate($day),
            '',
            '💰 فروش و پول',
            '• فروش نان: '.Fa::money($m['bread']).' ('.Fa::number($moneyLoaves).' نان)',
        ];
        if ($m['flour'] > 0) {
            $lines[] = '• فروش آرد: '.Fa::money($m['flour']);
        }
        if ($m['other'] > 0) {
            $lines[] = '• درآمد متفرقه: '.Fa::money($m['other']);
        }
        $lines[] = '• هزینهٔ ثبت‌شدهٔ امروز: '.Fa::money($m['recorded']);
        if ($m['purchases'] > 0) {
            $lines[] = '• فاکتور خرید امروز: '.Fa::money($m['purchases']);
        }
        if ($m['wages'] > 0) {
            $lines[] = '• حقوق پرداختی امروز: '.Fa::money($m['wages']);
        }
        $lines[] = '• سود تقریبی روز: '.Fa::money($m['profit']).' (درآمد − هزینه، فاکتور و حقوقِ امروز)';

        $lines[] = '';
        $lines[] = '🌾 آرد (کیسه)';
        $lines[] = '• موجودی اول روز: '.self::bags($journey['opening_bags']);
        $lines[] = '• ورودی: '.self::bags($journey['in_bags']);
        foreach ($journey['in'] as $row) {
            $lines[] = '   – '.$row['label'].': '.self::bags($row['bags']);
        }
        $lines[] = '• آرد خمیرگیری: '.self::bags($flour['dough_bags']).' • پاششی: '.self::bags($flour['spray_bags']);
        foreach ($journey['out'] as $row) {
            if (! in_array($row['reason'], ['production', 'spray'], true)) {
                $lines[] = '   – '.$row['label'].': '.self::bags($row['bags']);
            }
        }
        $lines[] = '• موجودی آخر روز: '.self::bags($journey['closing_bags']);

        $lines[] = '';
        $lines[] = '🍞 بازده و نان بی‌پول';
        $lines[] = $prod['per_bag'] === null
            ? '• امروز خمیری ثبت نشده'
            : '• چانه: '.Fa::number($prod['chane']).' از '.Fa::bags($prod['bags']).' = '.Fa::number($prod['per_bag'], 1).' در کیسه (فرمول '.Fa::number($prod['expected']).')';
        $lines[] = '• کسری: '.Fa::number($short).' نان • منزل: '.Fa::number($sales['home']['loaves']).' • خیرات: '.Fa::number($sales['charity']['loaves']).' • ضایعات: '.Fa::number($sales['waste']['loaves']);

        $lines[] = '';
        $lines[] = '💳 کارتخوان';
        $lines[] = '• فروش کارتخوان ثبت‌شده: '.Fa::money($sales['card']['amount']).' ('.Fa::number($sales['card']['loaves']).' نان)';
        $lines[] = NotificationSetting::current()->card_reader_check_enabled
            ? '• واریز کارتخوان: فردا ساعت ۱۱ با پیامک بانک مقایسه می‌شود'
            : '• بررسی خودکار واریز کارتخوان خاموش است';

        $att = Figures::attendanceOn($day);
        $lines[] = '';
        $lines[] = '👥 حضور کارکنان ('.Fa::number(count($att['present'])).' نفر)';
        foreach ($att['present'] as $p) {
            $lines[] = '• '.$p['name'].' — ورود '.($p['in'] ?? '—').($p['out'] ? '، خروج '.$p['out'] : '، خروج ثبت نشده');
        }
        if ($att['absent'] !== []) {
            $lines[] = '🚫 بدون ثبت حضور: '.implode('، ', $att['absent']);
        }
        $lines[] = $att['late'] === []
            ? '⏱️ تأخیر امروز: ندارد'
            : '⏱️ تأخیر: '.implode('، ', array_map(fn ($l) => $l['name'].' ('.$l['type'].'، '.Fa::number($l['minutes']).' دقیقه)', $att['late']));

        $lines[] = '';
        $lines[] = '🤝 آرد امانی همکاران (کیسه)';
        foreach (Customer::query()->partners()->orderBy('name')->get() as $partner) {
            $balance = PartnerStatement::balanceOf($partner);
            if (abs($balance) > 0.001) {
                $lines[] = '• '.trim($partner->name).': '.self::balance($balance);
            }
        }
        $lines = array_merge($lines, self::partnerTotals());

        return Fa::digits(implode("\n", $lines));
    }

    /** @param 'weekly'|'monthly' $kind */
    public static function period(string $kind, Carbon $now): string
    {
        [$from, $to] = self::rangeFor($kind, $now);
        if ($kind === 'weekly') {
            $previous = [$from->copy()->subDays(7), $to->copy()->subDays(7)];
            $title = '📊 گزارش هفتگی';
            $previousName = 'هفتهٔ قبل';
        } else {
            $previous = Jalali::monthRangeFor($from->copy()->subDay());
            $title = '📊 گزارش ماهانه ('.Jalali::monthLabel($from).')';
            $previousName = 'ماه قبل';
        }

        $a = self::stats($from, $to);
        $b = self::stats(...$previous);
        $money = fn (float $v) => Fa::money($v);
        $count = fn (float $v) => Fa::number($v);
        $bags = fn (float $v) => Fa::bags($v);
        $one = fn (float $v) => Fa::number($v, 1);

        $lines = [
            $title.' '.self::shop(),
            '📅 '.Jalali::date($from).' تا '.Jalali::date($to),
            '(مقایسه با '.$previousName.': '.Jalali::date($previous[0]).' تا '.Jalali::date($previous[1]).')',
            '',
            '💰 پول',
            self::compare('درآمد کل', $a['income'], $b['income'], $money),
            self::compare('فروش نان', $a['amount'], $b['amount'], $money),
            self::compare('هزینهٔ کل', $a['expenses'], $b['expenses'], $money),
            self::compare('سود', $a['profit'], $b['profit'], $money),
            self::compare('فروش کارتخوان', $a['card'], $b['card'], $money),
        ];
        if ($kind === 'monthly' && abs($a['accrued'] - $a['wages']) > 1) {
            $lines[] = '⚠️ حقوق پرداخت‌شده در این ماه '.Fa::money($a['wages']).'، ولی حقوقِ مربوط به همین ماه '.Fa::money($a['accrued'])
                .'. سود با حقوقِ همین ماه: '.Fa::money($a['income'] - $a['expenses'] + $a['wages'] - $a['accrued']);
        }
        $lines = array_merge($lines, [
            '',
            '🍞 نان و بازده',
            self::compare('تعداد نان', $a['bread'], $b['bread'], $count),
            self::compare('چانه در هر کیسه', (float) $a['per_bag'], (float) $b['per_bag'], $one),
            self::compare('کسری نان', $a['short'], $b['short'], $count),
            '',
            '🌾 آرد (کیسه)',
            self::compare('ورودی', $a['in'], $b['in'], $bags),
            self::compare('آرد خمیرگیری', $a['dough'], $b['dough'], $bags),
            self::compare('آرد پاششی', $a['spray'], $b['spray'], $bags),
            self::compare('فروش آرد', $a['sold'], $b['sold'], $bags),
            '',
            '👥 کارکنان',
            '• حضور ثبت‌شده: '.Fa::number($a['att']).' نفر‌روز • روز تأخیر: '.Fa::number($a['late']).' • جریمه: '.Fa::money($a['pen']),
            '• مساعده: '.Fa::money($a['adv']).' • حقوق پرداختی: '.Fa::money($a['wages']),
        ]);

        return Fa::digits(implode("\n", array_merge($lines, self::partnerTotals())));
    }

    /** Whether today is the last day of its Jalali month. */
    public static function isMonthEnd(Carbon $day): bool
    {
        return Jalali::monthRangeFor($day)[1]->isSameDay($day);
    }

    private static function stats(Carbon $from, Carbon $to): array
    {
        $journey = ReportSeries::itemJourney(InventoryItem::ofKey(InventoryItem::FLOUR), $from, $to);
        $flour = Ledger::flourSplit($from, $to);
        $m = Figures::money($from, $to);
        $sales = Figures::salesByType($from, $to);
        $prod = Figures::production($from, $to);
        $out = collect($journey['out'])->keyBy('reason');
        $staff = ['att' => 0, 'late' => 0, 'pen' => 0.0, 'adv' => 0.0];
        foreach (Figures::staff($from, $to) as $user) {
            if (Figures::isOwner($user)) {
                continue;
            }
            $r = StaffReport::person($user, $from->toDateString(), $to->toDateString());
            $staff['att'] += $r['att'];
            $staff['late'] += $r['late'];
            $staff['pen'] += $r['pen'];
            $staff['adv'] += $r['adv'];
        }

        return $staff + [
            'income' => $m['income'],
            'amount' => $m['bread'],
            'expenses' => $m['expenses'],
            'profit' => $m['profit'],
            'wages' => $m['wages'],
            'accrued' => Figures::wagesAccrued($from, $to),
            'card' => $sales['card']['amount'],
            'bread' => (float) (Figures::totalLoaves($sales) - $sales['home']['loaves'] - $sales['charity']['loaves'] - $sales['waste']['loaves'] - $sales['shortfall']['loaves']),
            'per_bag' => $prod['per_bag'],
            'short' => (float) Figures::shortfallLoaves($sales),
            'in' => (float) ($journey['in_bags'] ?? 0),
            'dough' => (float) $flour['dough_bags'],
            'spray' => (float) $flour['spray_bags'],
            'sold' => (float) ($out->get('flour_sale')['bags'] ?? 0),
        ];
    }

    private static function partnerTotals(): array
    {
        $totals = PartnerStatement::totals();

        return [
            '',
            'جمع طلب ما: '.self::bags($totals['owed_to_us']).' کیسه ('.Fa::number($totals['partners_owing']).' نفر)',
            'جمع بدهی ما: '.self::bags($totals['we_owe']).' کیسه ('.Fa::number($totals['partners_owed']).' نفر)',
            'خالص: '.self::balance($totals['net']).($totals['net'] == 0.0 ? '' : ' کیسه'),
        ];
    }

    private static function balance(float $bags): string
    {
        return $bags > 0.001 ? 'طلب ما '.self::bags($bags)
            : ($bags < -0.001 ? 'بدهی ما '.self::bags(abs($bags)) : 'تسویه');
    }

    private static function compare(string $label, float $now, float $before, callable $format): string
    {
        $change = $now - $before;
        $percent = abs($before) > 0.001
            ? ' ('.($change >= 0 ? '+' : '−').Fa::number(abs($change) / abs($before) * 100, 1).'٪)'
            : '';
        $trend = abs($change) < 0.001 ? 'بدون تغییر' : (($change > 0 ? '▲ ' : '▼ ').$format(abs($change)).$percent);

        return '• '.$label.': '.$format($now).' | قبل: '.$format($before).' | '.$trend;
    }

    private static function bags(?float $value): string
    {
        return str_replace('.', '٫', PartnerStatement::bags((float) $value));
    }

    /** @return array{0: Carbon, 1: Carbon} شنبه تا جمعهٔ هفته‌ای که این روز در آن است */
    private static function weekOf(Carbon $now): array
    {
        $from = $now->copy()->startOfDay()->subDays(($now->dayOfWeek + 1) % 7);

        return [$from, $from->copy()->addDays(6)->endOfDay()];
    }

    private static function shop(): string
    {
        return (string) (CurrentBakery::get()?->name ?? '');
    }
}
