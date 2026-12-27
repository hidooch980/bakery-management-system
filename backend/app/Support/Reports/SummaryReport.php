<?php

namespace App\Support\Reports;

use App\Models\Expense;
use App\Models\InventoryItem;
use App\Models\Loan;
use App\Models\SalaryPayment;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Ledger;
use App\Support\ReportSeries;

/** خلاصهٔ هر دوره با مقایسه: درآمد، هزینه به دسته، سود، فروش، آرد، بازده، کارتخوان. */
class SummaryReport extends Report
{
    public static function key(): string
    {
        return 'summary';
    }

    public static function title(): string
    {
        return 'خلاصهٔ دوره';
    }

    public static function subtitle(): string
    {
        return 'درآمد، هزینه، سود، فروش، آرد و بازده در یک نگاه، با مقایسه با دورهٔ قبل.';
    }

    public static function build(ReportPeriod $period, bool $compare = true, array $options = []): array
    {
        $doc = self::doc($period, $compare);
        $prev = $compare ? $period->previous() : null;
        [$f, $t] = [$period->from, $period->to];

        $m = Figures::money($f, $t);
        $pm = $prev ? Figures::money($prev->from, $prev->to) : null;
        $sales = Figures::salesByType($f, $t);
        $ps = $prev ? Figures::salesByType($prev->from, $prev->to) : null;
        $prod = Figures::production($f, $t);
        $pp = $prev ? Figures::production($prev->from, $prev->to) : null;
        $flour = Ledger::flourSplit($f, $t);
        $short = Figures::shortfallLoaves($sales);
        $pshort = $ps ? Figures::shortfallLoaves($ps) : null;

        $doc->kpi('درآمد', Fa::money($m['income']), $m['income'], $pm['income'] ?? null)
            ->kpi('هزینه', Fa::money($m['expenses']), $m['expenses'], $pm['expenses'] ?? null, false, 'ثبت‌شده + حقوق پرداختی + فاکتور خرید')
            ->kpi('سود', Fa::money($m['profit']), $m['profit'], $pm['profit'] ?? null, true, null, $m['profit'] < 0 ? Cell::NEG : Cell::POS)
            ->kpi('کارتخوان', Fa::money($sales['card']['amount']), $sales['card']['amount'], $ps['card']['amount'] ?? null, true, Fa::number($sales['card']['loaves']).' نان')
            ->kpi('آرد خمیرشده', Fa::bags($flour['dough_bags']), (float) $flour['dough_bags'], $pp ? (float) Ledger::flourSplit($prev->from, $prev->to)['dough_bags'] : null)
            ->kpi('چانه در هر کیسه', $prod['per_bag'] === null ? '—' : Fa::number($prod['per_bag'], 1), $prod['per_bag'], $pp['per_bag'] ?? null, true,
                $prod['expected'] ? 'فرمول: '.Fa::number($prod['expected']) : null,
                ($prod['ratio'] !== null && $prod['ratio'] < 90) ? Cell::WARN : null)
            ->kpi('کسری نان', Fa::number($short).' نان', $short, $pshort, false, null, $short > 0 ? Cell::WARN : null);

        $cats = Figures::expensesByCategory($f, $t);
        $pcats = $prev ? Figures::expensesByCategory($prev->from, $prev->to) : [];

        // تحلیل هوشمند دوره: بیشترین تغییر، هشدار «سایر»، میانگین روزانه و پیش‌بینی پایان دوره.
        if ($prev && $pm !== null) {
            $topExpenseLabel = null;
            $topExpenseDelta = 0.0;
            foreach (Expense::categoryLabels() as $key => $label) {
                if ($key === Expense::OWNER_DRAWING) {
                    continue;
                }
                $delta = ($cats[$key]['total'] ?? 0) - ($pcats[$key]['total'] ?? 0);
                if ($delta > $topExpenseDelta) {
                    $topExpenseDelta = $delta;
                    $topExpenseLabel = $label;
                }
            }
            $profitPct = Fa::change($m['profit'], $pm['profit']);
            $parts = [];
            if ($profitPct !== null && abs($profitPct) >= 0.1) {
                $dir = $profitPct > 0 ? 'رشد' : 'کاهش';
                $parts[] = 'سود نسبت به دورهٔ قبل '.Fa::percent(abs($profitPct)).' '.$dir.' داشته';
            }
            if ($topExpenseLabel !== null && $topExpenseDelta > 0) {
                $parts[] = 'بیشترین رشد هزینه در دستهٔ «'.$topExpenseLabel.'» (+'.Fa::money($topExpenseDelta).') بوده است';
            }
            if ($parts !== []) {
                $doc->note('تحلیل هوشمند: '.implode('؛ ', $parts).'.', ($profitPct !== null && $profitPct < -10) ? 'warn' : 'info');
            }
        }

        $otherTotal = (float) ($cats['other']['total'] ?? 0);
        if ($m['recorded'] > 0 && $otherTotal > 0) {
            $otherShare = round(($otherTotal / $m['recorded']) * 100, 1);
            if ($otherShare >= 25) {
                $doc->note('هشدار دسته‌بندی: '.Fa::percent($otherShare).' از هزینه‌های ثبت‌شده ('.Fa::money($otherTotal).') در دستهٔ «سایر» ثبت شده؛ تفکیک آن تحلیل هزینه را دقیق‌تر می‌کند.', 'warn');
            }
        }

        if (in_array($period->kind, [ReportPeriod::MONTH, ReportPeriod::QUOTA], true) && now()->between($f, $t)) {
            $elapsed = max(1, (int) $f->copy()->startOfDay()->diffInDays(today()) + 1);
            $totalDays = max($elapsed, $period->days());
            if ($totalDays > $elapsed && ($m['income'] > 0 || $m['expenses'] > 0)) {
                $dailyIncome = $m['income'] / $elapsed;
                $dailyProfit = $m['profit'] / $elapsed;
                $projIncome = $dailyIncome * $totalDays;
                $projProfit = $dailyProfit * $totalDays;
                $doc->note(
                    'میانگین روزانه (روز '.Fa::number($elapsed).' از '.Fa::number($totalDays).'): درآمد '.Fa::money($dailyIncome)
                    .' و سود '.Fa::money($dailyProfit).' — پیش‌بینی پایان دوره با روند فعلی: درآمد '.Fa::money($projIncome)
                    .' و سود '.Fa::money($projProfit).'.',
                    $projProfit < 0 ? 'warn' : 'info'
                );
            }
        }

        // دو مبنای حقوق: پرداخت‌شده در این دوره، و مربوط به ماهِ کارِ همین دوره.
        $accrued = Figures::wagesAccrued($f, $t);
        $profitAccrued = round($m['income'] - $m['recorded'] - $m['purchases'] - $accrued, 2);
        if (abs($accrued - $m['wages']) > 1) {
            $doc->note('حقوق پرداخت‌شده در این دوره '.Fa::money($m['wages']).' است، ولی حقوقِ مربوط به همین دوره (بر پایهٔ ماهِ فیش) '
                .Fa::money($accrued).'. سود با حقوقِ همین دوره: '.Fa::money($profitAccrued).'. هر دو در جدول «سود با دو مبنای حقوق» آمده‌اند.', 'warn');
        }
        if ($m['owner_drawing'] > 0) {
            $doc->note('برداشت مالک در این دوره: '.Fa::money($m['owner_drawing']).' — از سود کم نشده است.');
        }

        // درآمد و هزینه، ردیف‌به‌ردیف با دورهٔ قبل.
        $line = fn (string $label, float $now, ?float $before, bool $upGood = true, ?string $tone = null) => [
            Cell::text($label, $tone), Cell::money($now), $prev ? Cell::money($before ?? 0) : Cell::text('—'),
            $prev ? Cell::change($now, (float) $before, $upGood) : Cell::text('—'),
        ];
        $rows = [
            $line('فروش نان', $m['bread'], $pm['bread'] ?? null),
            $line('فروش آرد', $m['flour'], $pm['flour'] ?? null),
            $line('درآمد متفرقه', $m['other'], $pm['other'] ?? null),
            $line('جمع درآمد', $m['income'], $pm['income'] ?? null, true, Cell::POS),
        ];
        foreach (Expense::categoryLabels() as $key => $label) {
            if ($key === Expense::OWNER_DRAWING) {
                continue;
            }
            $now = $cats[$key]['total'] ?? 0;
            $before = $pcats[$key]['total'] ?? 0;
            if ($now > 0 || $before > 0) {
                $rows[] = $line('هزینه — '.$label, $now, $before, false);
            }
        }
        $rows[] = $line('حقوق پرداختی', $m['wages'], $pm['wages'] ?? null, false);
        $rows[] = $line('فاکتورهای خرید', $m['purchases'], $pm['purchases'] ?? null, false);
        $rows[] = $line('جمع هزینه', $m['expenses'], $pm['expenses'] ?? null, false, Cell::NEG);
        $doc->section('درآمد و هزینه', ['', 'این دوره', 'دورهٔ قبل', 'تغییر'], $rows,
            $line('سود', $m['profit'], $pm['profit'] ?? null));

        // جمع‌بندی مطالبات، بدهی‌ها و وام‌ها (وضعیت امروز — یک منبع واحد با تراز مالی).
        $customerDebt = round((float) Sale::query()->outstanding()->sum('amount'), 2);
        $supplierDebt = round((float) Supplier::query()->get()->sum(fn (Supplier $s) => max(0, $s->balance)), 2);
        $loansRemaining = round((float) Loan::query()->outstanding()->get()->sum(fn (Loan $l) => $l->remaining), 2);
        $netPosition = round($customerDebt - $supplierDebt - $loansRemaining, 2);
        $doc->section('طلب، بدهی و وام‌ها (وضعیت امروز)', ['عنوان', 'مبلغ'], [
            [Cell::text('طلب از مشتریان'), Cell::money($customerDebt, $customerDebt > 0 ? Cell::POS : null)],
            [Cell::text('بدهی به تأمین‌کنندگان'), Cell::money($supplierDebt, $supplierDebt > 0 ? Cell::NEG : null)],
            [Cell::text('ماندهٔ وام‌ها'), Cell::money($loansRemaining, $loansRemaining > 0 ? Cell::NEG : null)],
        ], [Cell::text('خالص طلب و تعهدات'), Cell::signedMoney($netPosition)],
            'ماندهٔ جاری امروز (نسیهٔ وصول‌نشده، بدهی تأمین‌کنندگان و ماندهٔ وام‌های فعال).');

        // سود با دو مبنای حقوق، و بدون حقوق مالک — تصمیمِ مبنا با مالک است.
        $ownerIds = User::role('admin')->pluck('id');
        $ownerPaid = round((float) SalaryPayment::paid()->whereIn('user_id', $ownerIds)
            ->whereBetween('paid_on', [$f->toDateString(), $t->toDateString()])->sum('net_amount'), 2);
        $doc->section('سود با دو مبنای حقوق', ['مبنا', 'حقوق', 'سود'], [
            [Cell::text('حقوقِ پرداخت‌شده در این دوره (نقدی)'), Cell::money($m['wages']), Cell::signedMoney($m['profit'])],
            [Cell::text('حقوقِ مربوط به همین دوره (بر پایهٔ ماه فیش)'), Cell::money($accrued), Cell::signedMoney($profitAccrued)],
            [Cell::text('نقدی، بدون حقوق مالک'), Cell::money($m['wages'] - $ownerPaid), Cell::signedMoney($m['profit'] + $ownerPaid)],
        ], null, 'اینکه حقوق مالک هزینهٔ نانوایی است یا برداشت، هنوز تصمیم نشده؛ هر دو نشان داده می‌شود.');

        // نان به نوع فروش.
        $rows = [];
        foreach ($sales as $type => $row) {
            if ($row['loaves'] === 0 && ($ps[$type]['loaves'] ?? 0) === 0) {
                continue;
            }
            $rows[] = [
                Cell::text($row['label']), Cell::number($row['loaves']), Cell::money($row['amount']),
                $ps ? Cell::number($ps[$type]['loaves']) : Cell::text('—'),
                $ps ? Cell::change($row['loaves'], $ps[$type]['loaves'], ! in_array($type, ['shortfall', 'waste'], true)) : Cell::text('—'),
            ];
        }
        $doc->section('نان به نوع فروش', ['نوع', 'نان', 'مبلغ', 'نان دورهٔ قبل', 'تغییر'], $rows,
            [Cell::text('جمع'), Cell::number(Figures::totalLoaves($sales)), Cell::money(array_sum(array_column($sales, 'amount'))),
                $ps ? Cell::number(Figures::totalLoaves($ps)) : Cell::text('—'), Cell::text('')]);

        // آرد و بازده.
        $journey = ReportSeries::itemJourney(InventoryItem::ofKey(InventoryItem::FLOUR), $f, $t);
        $doc->section('آرد و بازده', ['', 'مقدار'], [
            [Cell::text('موجودی اول دوره'), Cell::bags($journey['opening_bags'])],
            [Cell::text('ورودی'), Cell::bags($journey['in_bags'])],
            [Cell::text('آرد خمیرگیری'), Cell::bags($flour['dough_bags'])],
            [Cell::text('آرد پاششی'), Cell::bags($flour['spray_bags'])],
            [Cell::text('کل خروجی'), Cell::bags($journey['out_bags'])],
            [Cell::text('موجودی آخر دوره'), Cell::bags($journey['closing_bags'])],
            [Cell::text('چانهٔ ثبت‌شده'), Cell::number($prod['chane'])],
            [Cell::text('چانه در هر کیسه (فرمول '.Fa::number($prod['expected']).')'), Cell::number($prod['per_bag'] ?? 0, 1, ($prod['ratio'] ?? 100) < 90 ? Cell::WARN : null)],
            [Cell::text('چانهٔ کمتر از فرمول'), Cell::number($prod['missing_chane'] ?? 0, 0, ($prod['missing_chane'] ?? 0) > 0 ? Cell::WARN : null)],
        ], null, 'آرد به کیسه؛ ورودی شامل خرید و آرد امانیِ دریافتی است.');

        // روند درآمد و هزینه.
        $series = ReportSeries::financial($f, $t, $period->granularity() === 'day' && $period->days() > 31 ? 'week' : $period->granularity());
        if ($series->count() > 1) {
            $doc->chart('روند درآمد و هزینه', [
                'type' => 'bars',
                'labels' => $series->pluck('label')->map(fn ($l) => Fa::digits($l))->all(),
                'series' => [
                    ['name' => 'درآمد', 'values' => $series->pluck('income')->map(fn ($v) => Fa::moneyRaw($v))->all()],
                    ['name' => 'هزینه', 'values' => $series->pluck('expense')->map(fn ($v) => Fa::moneyRaw($v))->all()],
                ],
            ]);
        }

        return $doc->toArray();
    }
}
