<?php

namespace App\Support\Reports;

use App\Models\Attendance;
use App\Models\Bakery;
use App\Models\SalaryPayment;
use App\Models\StaffAdjustment;
use App\Models\StaffAdvance;
use App\Models\User;
use App\Models\WorkStart;
use App\Support\Jalali;
use App\Support\Money;

/**
 * کارکنان: حضور، غیبت، تأخیر، جریمه، مساعده و حقوق — هر نفر در هر دوره.
 *
 * حقوق دو بار نشان داده می‌شود: «حقوقِ همین دوره» بر پایهٔ ماهِ فیش، و
 * «پرداخت‌شده در این دوره» بر پایهٔ روز پرداخت. مالک (نقش مدیر) جدا و
 * بیرون از جمع کارکنان است؛ اینکه حقوق او هزینه است یا برداشت، با مالک.
 */
class StaffReport extends Report
{
    public static function key(): string
    {
        return 'staff';
    }

    public static function title(): string
    {
        return 'کارکنان';
    }

    public static function subtitle(): string
    {
        return 'حضور، غیبت، تأخیر، جریمه، مساعده و حقوق — هر نفر در هر دوره.';
    }

    public static function build(ReportPeriod $period, bool $compare = true, array $options = []): array
    {
        $doc = self::doc($period, $compare);
        [$f, $t] = [$period->from, $period->to];
        [$df, $dt] = [$f->toDateString(), $t->toDateString()];
        $work = Figures::workingDays($f, $t);

        $rows = [];
        $sum = array_fill_keys(['att', 'late', 'lateMin', 'pen', 'adv', 'gross', 'ded', 'advDed', 'net', 'paid', 'unpaid', 'open'], 0.0);
        $ownerRows = [];
        foreach (Figures::staff($f, $t) as $user) {
            $r = self::person($user, $df, $dt);
            $owner = Figures::isOwner($user);
            $absent = $owner ? null : max(0, $work['working'] - $r['att']);

            $row = [
                Cell::text($user->name.($owner ? ' (مالک)' : ''), $owner ? Cell::MUTED : null),
                Cell::text(Fa::number($r['att']).' / '.Fa::number($work['working'])),
                $absent === null ? Cell::text('—') : Cell::number($absent, 0, $absent > 0 ? Cell::WARN : null),
                Cell::number($r['late'], 0, $r['late'] > 0 ? Cell::WARN : null),
                Cell::number($r['lateMin']),
                Cell::money($r['pen'], $r['pen'] > 0 ? Cell::NEG : null),
                Cell::money($r['reward']),
                Cell::money($r['adv']),
                Cell::money($r['gross']),
                Cell::money($r['ded']),
                Cell::money($r['advDed']),
                $r['slips'] === 0 ? Cell::text('فیش ندارد', Cell::WARN) : Cell::money($r['net']),
                Cell::money($r['paid']),
                Cell::money($r['unpaid'], $r['unpaid'] > 0 ? Cell::WARN : null),
                Cell::money($r['open'], $r['open'] > 0 ? Cell::WARN : null),
            ];

            if ($owner) {
                $ownerRows[] = $row;

                continue;
            }
            $rows[] = $row;
            foreach ($sum as $k => $v) {
                $sum[$k] += $r[$k];
            }
        }

        $columns = ['نام', 'حضور / روز کاری', 'غیبت', 'روز تأخیر', 'دقیقهٔ تأخیر', 'جریمه', 'پاداش', 'مساعدهٔ گرفته‌شده',
            'حقوق پایه (فیش)', 'کسورات', 'کسر مساعده', 'خالص فیش', 'پرداخت‌شده در دوره', 'فیش پرداخت‌نشده', 'مساعدهٔ برنگشته'];

        $paidInPeriod = round((float) SalaryPayment::paid()->whereBetween('paid_on', [$df, $dt])
            ->whereNotIn('user_id', User::role('admin')->pluck('id'))->sum('net_amount'), 2);

        $doc->kpi('حضور ثبت‌شده', Fa::number($sum['att']).' نفر‌روز', null, null, true,
            Fa::number($work['working']).' روز کاری ('.Fa::number($work['holidays']).' تعطیل)')
            ->kpi('روزهای تأخیر', Fa::number($sum['late']), null, null, false, null, $sum['late'] > 0 ? Cell::WARN : null)
            ->kpi('جریمه', Fa::money($sum['pen']))
            ->kpi('مساعدهٔ داده‌شده', Fa::money($sum['adv']))
            ->kpi('حقوقِ همین دوره (خالص فیش)', Fa::money($sum['net']), null, null, true, 'بر پایهٔ ماهِ فیش')
            ->kpi('پرداخت‌شده در دوره', Fa::money($paidInPeriod), null, null, true, 'بر پایهٔ روز پرداخت');

        $staffCount = count($rows);
        if ($work['working'] > 0 && $staffCount > 0) {
            $expectedDays = $staffCount * $work['working'];
            $coverage = round(($sum['att'] / $expectedDays) * 100, 1);
            if ($sum['late'] > 0) {
                $doc->note(
                    'تحلیل هوشمند کارکنان: '.Fa::number($sum['late']).' روز تأخیر (مجموع '.Fa::number($sum['lateMin']).' دقیقه) ثبت شده و پوشش حضور '.Fa::percent($coverage).' است.',
                    'warn'
                );
            } elseif ($sum['att'] > 0 && $coverage < 80) {
                $doc->note(
                    'تحلیل هوشمند کارکنان: پوشش حضور ثبت‌شده در این دوره '.Fa::percent($coverage).' ('.Fa::number($sum['att']).' از '.Fa::number($expectedDays).' نفر‌روز) است.',
                    'warn'
                );
            }
        }

        $bakery = Bakery::query()->first();
        $doc->note('تأخیر فقط از «شروع چانه» و «شروع پخت» حساب می‌شود (ساعت مجاز: چانه '
            .Fa::digits(substr((string) ($bakery?->chane_start_deadline ?? WorkStart::DEFAULT_DEADLINES[WorkStart::CHANE] ?? '—'), 0, 5)).'، پخت '
            .Fa::digits(substr((string) ($bakery?->baking_start_deadline ?? WorkStart::DEFAULT_DEADLINES[WorkStart::BAKING] ?? '—'), 0, 5))
            .'). برای هر نفر ساعت شروع جداگانه تعریف نشده است؛ ورود حضور، تأخیر حساب نمی‌شود.');
        if (abs($sum['net'] - $paidInPeriod) > 1) {
            $doc->note('حقوقِ همین دوره ('.Fa::money($sum['net']).') با پرداختِ این دوره ('.Fa::money($paidInPeriod)
                .') فرق دارد؛ معمولاً حقوق هر ماه اول ماه بعد پرداخت می‌شود. هر دو ستون در جدول آمده‌اند.', 'warn');
        }

        $foot = [Cell::text('جمع کارکنان (بدون مالک)'), Cell::number($sum['att']), Cell::text(''), Cell::number($sum['late']), Cell::number($sum['lateMin']),
            Cell::money($sum['pen']), Cell::text(''), Cell::money($sum['adv']), Cell::money($sum['gross']), Cell::money($sum['ded']), Cell::money($sum['advDed']),
            Cell::money($sum['net']), Cell::money($sum['paid']), Cell::money($sum['unpaid']), Cell::money($sum['open'])];
        $doc->section('هر نفر در این دوره', $columns, $rows, $foot,
            'حقوق از فیش‌هایی که شروع دوره‌شان در این بازه است؛ «پرداخت‌شده در دوره» فیش‌هایی است که در این بازه پرداخت شده‌اند. مبالغ به '.Money::label().'.', null, 'people');

        if ($ownerRows !== []) {
            $doc->section('مالک (جدا از جمع کارکنان)', $columns, $ownerRows, null,
                'حقوق مالک در جمع کارکنان نیست. اینکه هزینهٔ نانوایی حساب شود یا برداشت مالک، هنوز تصمیم نشده است.');
        }

        // کارنامهٔ ماه‌به‌ماهِ یک نفر.
        $personId = (int) ($options['person'] ?? 0);
        $person = $personId ? User::find($personId) : null;
        if ($person) {
            $rows = [];
            $cursor = Jalali::monthRangeFor($t)[0];
            for ($i = 0; $i < 6; $i++) {
                [$mf, $mt] = Jalali::monthRangeFor($cursor);
                $r = self::person($person, $mf->toDateString(), $mt->toDateString());
                $rows[] = [Cell::text(Fa::digits((string) Jalali::monthLabel($mf))), Cell::number($r['att']), Cell::number($r['late']),
                    Cell::money($r['pen']), Cell::money($r['adv']), Cell::money($r['net']), Cell::money($r['paid'])];
                $cursor = $mf->copy()->subDay();
            }
            $doc->section('کارنامهٔ ۶ ماه — '.$person->name, ['ماه', 'حضور', 'روز تأخیر', 'جریمه', 'مساعده', 'خالص فیش', 'پرداخت‌شده در ماه'], $rows);
        }

        // فهرست افراد برای انتخاب کارنامه در اپ.
        $doc->options([
            'people' => User::query()->where('is_active', true)->orderBy('name')->get(['id', 'name'])
                ->map(fn (User $u) => ['id' => $u->id, 'name' => $u->name])->all(),
            'person' => $person?->id,
        ]);

        return $doc->toArray();
    }

    /** ارقام یک نفر در یک بازه. */
    public static function person(User $user, string $df, string $dt): array
    {
        $att = (int) Attendance::query()->where('user_id', $user->id)->whereBetween('date', [$df, $dt])->distinct()->count('date');
        $late = WorkStart::query()->where('user_id', $user->id)->whereBetween('date', [$df, $dt])->where('is_late', true);
        $adjust = StaffAdjustment::query()->where('user_id', $user->id)->whereBetween('occurred_on', [$df, $dt])->whereNull('waived_at');
        $slips = SalaryPayment::query()->where('user_id', $user->id)->whereBetween('period_start', [$df, $dt])->get();

        return [
            'att' => $att,
            'late' => (int) (clone $late)->distinct()->count('date'),
            'lateMin' => (int) (clone $late)->sum('late_minutes'),
            // جریمهٔ تأخیر هم با LateDeduction به همین جدول می‌آید؛ جدا جمع نمی‌شود.
            'pen' => round((float) (clone $adjust)->where('kind', StaffAdjustment::PENALTY)->sum('amount'), 2),
            'reward' => round((float) (clone $adjust)->where('kind', StaffAdjustment::REWARD)->sum('amount'), 2),
            'adv' => round((float) StaffAdvance::query()->where('user_id', $user->id)->whereBetween('paid_on', [$df, $dt])->sum('amount'), 2),
            'slips' => $slips->count(),
            'gross' => round((float) $slips->sum('base_amount'), 2),
            'ded' => round((float) $slips->sum('deduction') + (float) $slips->sum('bread_deduction'), 2),
            'advDed' => round((float) $slips->sum('advance_deduction'), 2),
            'net' => round((float) $slips->sum('net_amount'), 2),
            'unpaid' => round((float) $slips->whereNull('paid_on')->sum('net_amount'), 2),
            'paid' => round((float) SalaryPayment::paid()->where('user_id', $user->id)->whereBetween('paid_on', [$df, $dt])->sum('net_amount'), 2),
            'open' => round((float) StaffAdvance::query()->where('user_id', $user->id)->get()->sum(fn (StaffAdvance $a) => $a->outstanding), 2),
        ];
    }
}
