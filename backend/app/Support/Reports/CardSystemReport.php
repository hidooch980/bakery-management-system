<?php

namespace App\Support\Reports;

use App\Models\BankSms;
use App\Models\FlourAllocationPeriod;
use App\Models\NotificationSetting;
use App\Support\Jalali;

/**
 * کارتخوان ↔ سامانه (نانینو) ↔ سهمیه، هر دورهٔ ۱۰ روزه.
 *
 * سهمیهٔ ماه بعد از روی رقم سامانه بسته می‌شود؛ دوره‌ای که تمام شده و
 * رقم سامانه‌اش وارد نشده، با برچسب قرمز «وارد نشده» نشان داده می‌شود.
 */
class CardSystemReport extends Report
{
    public static function key(): string
    {
        return 'card-system';
    }

    public static function title(): string
    {
        return 'کارتخوان و سامانه';
    }

    public static function subtitle(): string
    {
        return 'سهمیه، نان کارتخوانِ ثبت‌شده و رقم سامانه، هر ۱۰ روز کنار هم.';
    }

    public static function permission(): string
    {
        return 'view-all-reports';
    }

    public static function build(ReportPeriod $period, bool $compare = true, array $options = []): array
    {
        $doc = self::doc($period, $compare);
        [$f, $t] = [$period->from, $period->to];

        $periods = FlourAllocationPeriod::query()->with('allocation')
            ->whereDate('starts_on', '<=', $t->toDateString())
            ->whereDate('ends_on', '>=', $f->toDateString())
            ->orderBy('starts_on')->get();

        $rows = [];
        $missing = 0;
        $ended = 0;
        $card = 0;
        $quota = 0;
        foreach ($periods as $p) {
            $isEnded = $p->ends_on->copy()->endOfDay()->isPast();
            $isRunning = ! $isEnded && $p->starts_on->copy()->startOfDay()->isPast();
            $ended += $isEnded ? 1 : 0;
            $card += $p->card_bread_count;
            $quota += $p->allocated_bread_count;

            if ($p->system_bread_count !== null) {
                $status = Cell::text('وارد شده', Cell::POS);
                $gap = $p->system_gap;
                $gapCell = Cell::number($gap, 0, $gap < 0 ? Cell::NEG : ($gap > 0 ? Cell::WARN : Cell::POS));
            } elseif ($isEnded) {
                $missing++;
                $status = Cell::text('رقم سامانه وارد نشده', Cell::NEG);
                $gapCell = Cell::text('نامعلوم', Cell::WARN);
            } else {
                $status = Cell::text($isRunning ? 'در جریان' : 'نیامده', Cell::MUTED);
                $gapCell = Cell::text('—', Cell::MUTED);
            }
            $remainder = $p->bread_remainder;

            $rows[] = [
                Cell::text(Fa::digits((string) ($p->allocation?->month_label ?? ''))),
                Cell::text(Fa::digits((string) $p->label)),
                Cell::text(Fa::digits(Jalali::date($p->starts_on).' تا '.Jalali::date($p->ends_on))),
                Cell::number($p->allocated_bread_count),
                Cell::number($p->card_bread_count),
                $p->system_bread_count === null ? Cell::text('—', Cell::MUTED) : Cell::number($p->system_bread_count),
                $gapCell,
                Cell::number($remainder, 0, $remainder < 0 ? Cell::POS : null),
                $status,
            ];
        }

        $sms = BankSms::query()->where('kind', 'pos_group')
            ->whereBetween('received_at', [$f, $t->copy()->addDay()->endOfDay()])
            ->selectRaw('status, count(*) n, sum(amount) a')->groupBy('status')->toBase()->get()->keyBy('status');
        $smsTotal = (int) $sms->sum('n');
        $smsMatched = (int) (($sms['matched']->n ?? 0) + ($sms['confirmed']->n ?? 0));
        $sales = Figures::salesByType($f, $t);

        $doc->kpi('دوره‌های بدون رقم سامانه', Fa::number($missing).' از '.Fa::number($ended), null, null, true, 'فقط دوره‌های تمام‌شده', $missing > 0 ? Cell::NEG : Cell::POS)
            ->kpi('نان کارتخوانِ ثبت‌شده', Fa::number($card), null, null, true, 'در دوره‌های ۱۰ روزهٔ این بازه')
            ->kpi('سهمیهٔ نان همان دوره‌ها', Fa::number($quota))
            ->kpi('پیامک واریز کارتخوان', Fa::number($smsMatched).' تطبیق از '.Fa::number($smsTotal), null, null, true, null,
                $smsTotal > 0 && $smsMatched < $smsTotal ? Cell::WARN : null);

        if ($missing > 0) {
            $doc->note('برای '.Fa::number($missing).' دورهٔ تمام‌شده رقم سامانه وارد نشده است. سهمیهٔ ماه بعد از روی رقم سامانه بسته می‌شود؛ تا وارد نشود، اگر سامانه کمتر از ثبت ما دیده باشد کسی خبردار نمی‌شود. رقم را در «سهمیهٔ آرد» برای هر دوره وارد کنید.', 'bad');
        }

        $doc->section('سهمیه ↔ ثبت ما ↔ سامانه، هر ۱۰ روز', ['ماه', 'دوره', 'بازه', 'سهمیهٔ نان', 'کارتخوان ثبت ما', 'سامانه', 'سامانه منهای ما', 'ماندهٔ سهمیه', 'وضعیت'], $rows, null,
            'ماندهٔ منفی (سبز) یعنی بیشتر از سهمیه فروخته شده؛ اختلاف منفی یعنی سامانه کمتر از ثبت ما دیده است.');

        $labels = ['pending' => 'در انتظار', 'ambiguous' => 'مبهم', 'matched' => 'تطبیق خودکار', 'confirmed' => 'تأییدشده', 'ignored' => 'نادیده'];
        $rows = [];
        foreach ($labels as $status => $label) {
            if (isset($sms[$status])) {
                $rows[] = [Cell::text($label, in_array($status, ['matched', 'confirmed'], true) ? Cell::POS : ($status === 'ignored' ? Cell::WARN : null)),
                    Cell::number($sms[$status]->n), Cell::money($sms[$status]->a)];
            }
        }
        $setting = NotificationSetting::current();
        $doc->section('کارتخوان ↔ واریز بانک (پیامک روز بعد)', ['وضعیت پیامک', 'تعداد', 'مبلغ'], $rows,
            [Cell::text('فروش کارتخوانِ ثبت‌شده در بازه'), Cell::number($sales['card']['loaves'], 0, null, ' نان'), Cell::money($sales['card']['amount'])],
            'بررسی خودکار کارتخوان: '.($setting->card_reader_check_enabled ? 'روشن' : 'خاموش')
            .'. واریز کارتخوان هر روز با پیامک بانکِ صبح روز بعد مقایسه می‌شود.');

        return $doc->toArray();
    }
}
