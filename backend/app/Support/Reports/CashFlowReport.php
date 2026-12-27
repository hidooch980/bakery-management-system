<?php

namespace App\Support\Reports;

use App\Models\BankAccount;
use App\Models\Expense;
use App\Models\Loan;
use App\Models\SalaryPayment;
use App\Models\Supplier;
use App\Models\User;
use App\Support\BalanceSheet;
use App\Support\Jalali;
use App\Support\Ledger;
use App\Support\PartnerStatement;
use Illuminate\Support\Carbon;

/**
 * پول امروز و پیش‌بینی چند هفتهٔ آینده.
 *
 * همهٔ فرض‌ها روی صفحه نوشته می‌شوند. سه چیزی که مالک هنوز تصمیم نگرفته
 * (حقوق مالک، دورهٔ بیمه، روز حقوق) تصمیم گرفته نمی‌شوند: پیش‌بینی پایه
 * بدون حقوق مالک و بدون بیمه است و دو حالت دیگر کنارش نشان داده می‌شود.
 */
class CashFlowReport extends Report
{
    /** هزینه‌هایی که «جاری» حساب نمی‌شوند: یا جدا پیش‌بینی می‌شوند یا هزینهٔ نانوایی نیستند. */
    private const NOT_RUNNING = ['other', 'owner_drawing', 'insurance', 'salary', 'flour', 'salt', 'dough'];

    public static function key(): string
    {
        return 'cashflow';
    }

    public static function title(): string
    {
        return 'پول و پیش‌بینی';
    }

    public static function subtitle(): string
    {
        return 'بانک، صندوق، وام و بدهی‌ها امروز — و اینکه چند هفتهٔ آینده پول کم می‌آید یا نه.';
    }

    public static function ignoresPeriod(): bool
    {
        return true;
    }

    public static function build(ReportPeriod $period, bool $compare = true, array $options = []): array
    {
        $weeks = max(1, min(12, (int) ($options['weeks'] ?? 4)));
        $today = today();
        $end = $today->copy()->addDays($weeks * 7 - 1)->endOfDay();
        $horizon = ReportPeriod::custom($today, $end);
        $doc = new Doc(self::key(), self::title(), $horizon, null, self::subtitle());

        $accounts = BankAccount::query()->where('is_active', true)->orderByDesc('is_default')->get();
        $bank = round((float) $accounts->where('is_cash_box', false)->sum(fn (BankAccount $a) => $a->balance), 2);
        $cash = round((float) $accounts->where('is_cash_box', true)->sum(fn (BankAccount $a) => $a->balance), 2);
        $opening = $bank + $cash;

        // مبناها.
        $last28 = Ledger::totalIncome($today->copy()->subDays(28)->startOfDay(), $today->copy()->subDay()->endOfDay());
        $weeklyIncome = round($last28 / 4, 2);
        $since = $today->copy()->subDays(90);
        $running = (float) Expense::query()->whereBetween('spent_on', [$since->toDateString(), $today->toDateString()])
            ->whereNotIn('category', self::NOT_RUNNING)->sum('amount');
        $weeklyRunning = round($running / (90 / 7), 2);
        $weeklyPurchases = round(Ledger::purchases($since, $today->copy()->endOfDay()) / (90 / 7), 2);
        $owners = User::role('admin')->pluck('id');
        $staffSalaries = round((float) User::query()->where('is_active', true)->whereNotIn('id', $owners)->sum('monthly_salary'), 2);
        $ownerSalary = round((float) User::query()->whereIn('id', $owners)->where('is_active', true)->sum('monthly_salary'), 2);
        $payDay = self::usualPayDay();
        $lastInsurance = Expense::query()->where('category', 'insurance')->orderByDesc('spent_on')->first();
        $suppliers = Supplier::query()->get()->map(fn (Supplier $s) => ['name' => $s->name, 'owed' => max(0, $s->balance)])->filter(fn ($s) => $s['owed'] > 0)->values();
        $supplierDebt = round((float) $suppliers->sum('owed'), 2);
        $sheet = collect(BalanceSheet::build()['assets'])->keyBy('key');
        $sellerHeld = (float) ($sheet['seller_holdings']['amount'] ?? 0);
        $customerDebt = (float) ($sheet['customer_debt']['amount'] ?? 0);

        // رویدادهای دار خروجی در افق.
        $loanEvents = [];
        foreach (Loan::query()->outstanding()->get() as $loan) {
            if (! $loan->first_due_on || (float) $loan->instalment_amount <= 0) {
                continue;
            }
            $left = (int) max(0, ceil($loan->remaining / (float) $loan->instalment_amount));
            for ($i = 0; $i < $left; $i++) {
                $due = $loan->first_due_on->copy()->addMonths($loan->instalments_paid + $i);
                if ($due->gt($end)) {
                    break;
                }
                $loanEvents[] = ['date' => $due->lt($today) ? $today->copy() : $due, 'label' => 'قسط '.$loan->title.($due->lt($today) ? ' (معوق)' : ''),
                    'amount' => min((float) $loan->instalment_amount, $loan->remaining)];
            }
        }
        $wageDays = self::jalaliDaysInRange($today, $end, $payDay);
        $insuranceMonthly = $lastInsurance ? self::jalaliDaysInRange($today, $end, (int) Jalali::format($lastInsurance->spent_on, 'd')) : [];

        $rows = [];
        $balance = $opening;
        $closing = ['base' => $opening, 'owner' => $opening, 'insurance' => $opening];
        $labels = ['امروز'];
        $values = [Fa::moneyRaw($opening)];
        for ($w = 0; $w < $weeks; $w++) {
            $ws = $today->copy()->addDays($w * 7)->startOfDay();
            $we = $ws->copy()->addDays(6)->endOfDay();
            $in = [['فروش (میانگین ۲۸ روز)', $weeklyIncome]];
            $out = [['هزینهٔ جاری (میانگین ۹۰ روز)', $weeklyRunning], ['فاکتور خرید (میانگین ۹۰ روز)', $weeklyPurchases]];
            if ($w === 0) {
                if ($sellerHeld > 0) {
                    $in[] = ['تحویل پول نزد فروشنده', $sellerHeld];
                }
                if ($supplierDebt > 0) {
                    $out[] = ['بدهی تأمین‌کنندگان', $supplierDebt];
                }
            }
            foreach ($loanEvents as $e) {
                if ($e['date']->between($ws, $we)) {
                    $out[] = [$e['label'].' ('.Fa::digits((string) Jalali::date($e['date'])).')', $e['amount']];
                }
            }
            $wagesThisWeek = count(array_filter($wageDays, fn (Carbon $d) => $d->between($ws, $we)));
            if ($wagesThisWeek > 0 && $staffSalaries > 0) {
                $out[] = ['حقوق کارکنان (روز '.Fa::number($payDay).' ماه)', $staffSalaries * $wagesThisWeek];
            }
            $insThisWeek = count(array_filter($insuranceMonthly, fn (Carbon $d) => $d->between($ws, $we)));

            $ti = array_sum(array_column($in, 1));
            $to = array_sum(array_column($out, 1));
            $balance += $ti - $to;
            $closing['base'] = $balance;
            $closing['owner'] += $ti - $to - ($ownerSalary * $wagesThisWeek);
            $closing['insurance'] += $ti - $to - (($lastInsurance ? (float) $lastInsurance->amount : 0) * $insThisWeek);

            $list = fn (array $items) => implode('، ', array_map(fn ($x) => $x[0].': '.Fa::money($x[1], false), $items));
            $rows[] = [
                Cell::text(Fa::digits(Jalali::date($ws).' تا '.Jalali::date($we))),
                Cell::text($list($in), Cell::MUTED), Cell::text($list($out), Cell::MUTED),
                Cell::signedMoney($ti - $to), Cell::money($balance, $balance < 0 ? Cell::NEG : null),
            ];
            $labels[] = Fa::digits((string) Jalali::format($ws, 'm/d'));
            $values[] = Fa::moneyRaw($balance);
        }

        $doc->kpi('بانک', Fa::money($bank))
            ->kpi('صندوق نقد', Fa::money($cash))
            ->kpi('بدهی تأمین‌کنندگان', Fa::money($supplierDebt), null, null, true, null, $supplierDebt > 0 ? Cell::NEG : null)
            ->kpi('ماندهٔ وام‌ها', Fa::money(Loan::query()->outstanding()->get()->sum(fn (Loan $l) => $l->remaining)))
            ->kpi('پیش‌بینی پایان '.Fa::number($weeks).' هفته', Fa::money($closing['base']), null, null, true, 'بدون حقوق مالک و بدون بیمه', $closing['base'] < 0 ? Cell::NEG : null)
            ->kpi('اگر حقوق مالک هم پرداخت شود', Fa::money($closing['owner']), null, null, true, 'حقوق مالک: '.Fa::money($ownerSalary).' در ماه', $closing['owner'] < 0 ? Cell::NEG : null)
            ->kpi('اگر بیمه ماهانه باشد', Fa::money($closing['insurance']), null, null, true,
                $lastInsurance ? 'آخرین بیمه: '.Fa::money($lastInsurance->amount) : 'بیمه‌ای ثبت نشده', $closing['insurance'] < 0 ? Cell::NEG : null);

        if ($closing['base'] < 0) {
            $doc->note('هشدار نقدینگی: با روند فعلی، موجودی نقد در پایان '.Fa::number($weeks).' هفته به '.Fa::money($closing['base']).' می‌رسد؛ مدیریت هزینه‌ها یا پیگیری وصول مطالبات پیشنهاد می‌شود.', 'bad');
        } elseif ($closing['base'] < $opening) {
            $doc->note('تحلیل هوشمند: جریان نقدی خالص در '.Fa::number($weeks).' هفتهٔ آینده منفی است (کاهش '.Fa::money($opening - $closing['base']).' نسبت به امروز).', 'warn');
        }

        $doc->note('این پیش‌بینی است نه قطعی. فروش = میانگین ۲۸ روز گذشته؛ هزینهٔ جاری = میانگین ۹۰ روز بدون «سایر»، برداشت مالک، بیمه و خرید آرد؛ حقوق کارکنان = حقوق ماهانهٔ ثبت‌شدهٔ کارکنان فعال در روز '
            .Fa::number($payDay).' هر ماه شمسی (روز معمول پرداخت‌های قبلی). حقوق مالک و بیمه در پیش‌بینی پایه نیستند و دو حالتشان جدا آمده است.');

        $doc->section('موجودی پیش‌بینی‌شده', [], [], null, null, ['type' => 'line', 'labels' => $labels, 'series' => [['name' => 'موجودی', 'values' => $values]], 'reference' => 0]);
        $doc->section('جریان پول هفته‌به‌هفته', ['هفته', 'ورودی', 'خروجی', 'خالص', 'موجودی پایان هفته'], $rows);

        $doc->section('حساب‌ها', ['حساب', 'شماره', 'نوع', 'موجودی'], $accounts->map(fn (BankAccount $a) => [
            Cell::text($a->title), Cell::text($a->is_cash_box ? '—' : Fa::mask($a->account_number ?: $a->card_number, 0, 4)),
            Cell::text($a->is_cash_box ? 'صندوق' : 'بانک'), Cell::money($a->balance, $a->balance < 0 ? Cell::NEG : null),
        ])->all(), [Cell::text('جمع'), Cell::text(''), Cell::text(''), Cell::money($opening)]);

        $obligations = [];
        foreach ($suppliers as $s) {
            $obligations[] = [Cell::text('تأمین‌کننده — '.$s['name']), Cell::money($s['owed'], Cell::NEG), Cell::text('بدهی ما')];
        }
        foreach (Loan::query()->outstanding()->get() as $l) {
            $obligations[] = [Cell::text('وام — '.$l->title), Cell::money($l->remaining, Cell::NEG),
                Cell::text('قسط '.Fa::money($l->instalment_amount).($l->next_due_on ? '، بعدی '.Fa::digits((string) Jalali::date($l->next_due_on)) : ''))];
        }
        $unpaid = (float) SalaryPayment::query()->whereNull('paid_on')->sum('net_amount');
        if ($unpaid > 0) {
            $obligations[] = [Cell::text('فیش حقوقِ پرداخت‌نشده'), Cell::money($unpaid, Cell::NEG), Cell::text('بدهی ما')];
        }
        $obligations[] = [Cell::text('طلب از مدارس و مشتریان'), Cell::money($customerDebt, Cell::POS), Cell::text('طلب ما')];
        $obligations[] = [Cell::text('پول نزد فروشندگان'), Cell::money($sellerHeld, $sellerHeld > 0 ? Cell::WARN : null), Cell::text('طلب ما')];
        $flourOwed = PartnerStatement::totals();
        $obligations[] = [Cell::text('آرد امانی نزد همکاران'), Cell::bags($flourOwed['owed_to_us']), Cell::text('طلب ما (کیسه)')];
        $doc->section('بدهی‌ها و طلب‌ها', ['طرف', 'مبلغ', 'توضیح'], $obligations);

        return $doc->options(['weeks' => $weeks])->toArray();
    }

    /** روز معمول پرداخت حقوق در ماه شمسی، از پرداخت‌های ۹۰ روز اخیر؛ بدون سابقه ۱. */
    private static function usualPayDay(): int
    {
        $days = SalaryPayment::paid()->where('paid_on', '>=', today()->subDays(90)->toDateString())->pluck('paid_on')
            ->map(fn ($d) => (int) Jalali::format($d, 'd'))->countBy()->sortDesc();

        return (int) ($days->keys()->first() ?? 1);
    }

    /** @return array<int, Carbon> روز $day هر ماه شمسی که در بازه می‌افتد */
    private static function jalaliDaysInRange(Carbon $from, Carbon $to, int $day): array
    {
        $out = [];
        $cursor = Jalali::monthRangeFor($from)[0];
        while ($cursor->lte($to)) {
            [$ms, $me] = Jalali::monthRangeFor($cursor);
            $d = $ms->copy()->addDays(max(0, min($day, 29) - 1));
            if ($d->between($from->copy()->startOfDay(), $to) && $d->lte($me)) {
                $out[] = $d;
            }
            $cursor = $me->copy()->addDay()->startOfDay();
        }

        return $out;
    }
}
