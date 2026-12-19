<?php

namespace App\Support;

use App\Models\BankAccount;
use App\Models\CashCount;
use App\Models\ChaneEntry;
use App\Models\DieselAllocation;
use App\Models\DoughEntry;
use App\Models\Expense;
use App\Models\FlourAllocation;
use App\Models\InventoryItem;
use App\Models\InventoryMovement;
use App\Models\Loan;
use App\Models\LoanPayment;
use App\Models\Purchase;
use App\Models\SalaryPayment;
use App\Models\Sale;
use App\Models\ShareSettlement;
use App\Models\StaffAdvance;
use App\Models\Subscription;
use App\Models\SupplierPayment;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Looks over the shop's own records and reports what does not add up.
 *
 * Every check here is arithmetic on data the system already holds — a
 * balance that went below zero, bread that does not account for the flour
 * it consumed, money a seller has not handed over. Nothing is guessed at.
 *
 * A fix is only offered automatically when applying it adds a new,
 * explained record. Anything that would edit history, settle a debt, or
 * paper over a missing document is left for a person to decide, because
 * the error is usually a missing entry rather than a wrong number.
 */
class IssueScanner
{
    /** How much of the log to read. A day of errors is far inside this. */
    private const LOG_TAIL_BYTES = 262144;

    /**
     * One error is a fact of life on any server — a crawler asking for a
     * path that does not exist, a request abandoned mid-flight. A handful
     * in one day is something breaking.
     */
    private const ERROR_ATTENTION_COUNT = 3;

    /**
     * How long a token must be idle before this counts as a missed prune.
     *
     * `tokens:prune-idle` closes anything unused for 30 days and is
     * scheduled nightly, so a token still here at 32 means at least two
     * nights went by without it running. The two spare days are there so
     * a token that crossed the line this morning is not read as a fault.
     */
    private const PRUNE_OVERDUE_DAYS = 32;

    /** @return Collection<int, SystemIssue> */
    public function scan(): Collection
    {
        $issues = collect([
            ...$this->negativeStock(),
            ...$this->missingSettings(),
            ...$this->lowStock(),
            ...$this->emptyStock(),
            ...$this->quotaOverrun(),
            ...$this->readerFigureNeverEntered(),
            ...$this->readerDisagreesWithUs(),
            ...$this->negativeBankBalance(),
            ...$this->sellerAccounts(),
            ...$this->unsettledShortfalls(),
            ...$this->tooMuchWaste(),
            ...$this->stalePending(),
            ...$this->longUnsettledSellers(),
            ...$this->tradingAtALoss(),
            ...$this->loanInstalmentDue(),
            ...$this->flourOutWithPartners(),
            ...$this->dieselRunningOut(),
            ...$this->monthlyObligations(),
            ...$this->expensesMostlyUncategorised(),
            ...$this->serverErrorsToday(),
            ...$this->nightlyMaintenanceNotRunning(),
            ...$this->noCashBox(),
            ...$this->noCardAccount(),
            ...$this->certificateRunningOut(),
            ...$this->subscriptionRunningOut(),
            ...$this->purchasesFiledTwice(),
            ...$this->drawerNotCounted(),
            ...$this->debtsGoingStale(),
            ...$this->flourArrivingUnrecorded(),
            ...$this->moneyThatMovedNowhere(),
        ]);

        // Worst first, so the page opens on what actually needs attention.
        $order = [
            SystemIssue::CRITICAL => 0,
            SystemIssue::WARNING => 1,
            SystemIssue::INFO => 2,
        ];

        return $issues->sortBy(fn (SystemIssue $i) => $order[$i->severity])->values();
    }

    /**
     * A stock balance below zero is impossible in the real world, so the
     * ledger is missing an inflow — almost always a purchase that was
     * never entered.
     */
    /**
     * Money the shop paid out that made no account any lighter.
     *
     * Every payment rule in this system ends the same way: name an account
     * or, when the shop has not said which bank it pays from, post
     * nowhere. That second half is deliberate — a payment sitting on the
     * wrong account is a figure that looks right and is not, while one
     * that posted nowhere is «a gap somebody can still go and look for».
     *
     * Nobody was looking. That sentence is written in four places in this
     * codebase as the reason the fallback is safe, and until now there was
     * no page anywhere that showed the gap. This is that page.
     *
     * What it cannot be is a guess at where the money went. It names the
     * payments and their total and asks the one person who knows.
     */
    private function moneyThatMovedNowhere(): array
    {
        // The amount each kind of payment actually moves. A payslip moves
        // its net pay, not its gross — the advances it recovers left the
        // bank when they were handed over.
        $sources = [
            'فیش حقوقی' => [SalaryPayment::query()->whereNotNull('paid_on'), 'net_amount'],
            'مساعده' => [StaffAdvance::query(), 'amount'],
            'هزینه' => [Expense::query(), 'amount'],
            'پرداخت به تأمین‌کننده' => [SupplierPayment::query(), 'amount'],
            // A repayment was left out of this list when it was written,
            // and it is the one kind the shop pays in the largest single
            // lumps. Its own test says so out loud — «پرداختی که هیچ
            // حسابی ندارد، پولی است که دفتر ندیده بیرون برود» — and
            // nothing was reading it.
            'قسط وام' => [LoanPayment::query(), 'amount'],
            // What was handed over at the door, not the invoice total —
            // the rest of a lorry is a debt to the mill, not a payment.
            'خرید' => [Purchase::query()->where('paid_amount', '>', 0), 'paid_amount'],
            // Dormant in this shop — «برداشت شرکا اصلا وجود ندارد» — and
            // listed anyway: the day one is written is exactly the day
            // nobody is watching for it.
            'سهم شرکا' => [ShareSettlement::query()->whereNotNull('paid_on'), 'amount'],
        ];

        $counts = [];
        $total = 0.0;

        foreach ($sources as $label => [$query, $column]) {
            // Counted and summed in the database, never read into memory:
            // this runs on every load of the issues page, and a shop with
            // a year of wages behind it would be hydrating every one of
            // them to add up a figure the database can add up itself.
            //
            // Asked through the relation rather than the morph column, so
            // it keeps working whatever the stored class name looks like.
            $row = $query->doesntHave('bankTransactions')
                ->selectRaw("COUNT(*) as n, COALESCE(SUM(ABS({$column})), 0) as total")
                ->first();

            if (! $row || (int) $row->n === 0) {
                continue;
            }

            $counts[] = (int) $row->n.' '.$label;
            $total += (float) $row->total;
        }

        if ($total <= 0) {
            return [];
        }

        $hasBank = BankAccount::mainBank() !== null;

        return [new SystemIssue(
            key: 'money-that-moved-nowhere',
            severity: SystemIssue::CRITICAL,
            title: 'پولی پرداخت شده که از هیچ حسابی کم نشده',
            detail: Money::format($total).' پرداخت شده ('
                .implode('، ', $counts).') ولی موجودی هیچ حسابی'
                .' به اندازهٔ آن پایین نیامده.',
            cause: $hasBank
                ? 'این ردیف‌ها وقتی ثبت شده‌اند که حسابِ پرداخت مشخص نبوده.'
                    .' حالا حساب هست، ولی ثبت بانکی فقط موقع ذخیرهٔ دوبارهٔ'
                    .' هر ردیف ساخته می‌شود.'
                : 'هیچ حساب بانکی‌ای به‌عنوان حساب اصلی مشخص نیست، پس سیستم'
                    .' نمی‌داند این پول از کجا رفته. عمداً حدس نمی‌زند:'
                    .' پرداختی که اشتباه در صندوق بنشیند عددی است که درست'
                    .' به نظر می‌رسد و نیست.',
            suggestion: $hasBank
                ? 'هر ردیف را باز کنید و حسابش را انتخاب کنید، یا برای'
                    .' مساعده و حقوق دستورهای advances:off-the-till و'
                    .' salaries:off-the-till را بزنید.'
                : 'حساب بانکی‌ای که از آن پرداخت می‌کنید را بسازید (یا فعال'
                    .' کنید) و تیک «پیش‌فرض» را به آن بدهید. صندوق نقد سر'
                    .' جای خودش می‌ماند.',
            url: $hasBank ? '/admin/staff-advances' : '/admin/bank-accounts',
            urlLabel: $hasBank ? 'دیدن پرداخت‌ها' : 'تعریف حساب',
            magnitude: $total,
        )];
    }

    private function negativeStock(): array
    {
        $issues = [];

        foreach (array_keys(InventoryItem::DEFAULTS) as $key) {
            $item = InventoryItem::ofKey($key);

            if ($item->balance >= 0) {
                continue;
            }

            $missing = abs($item->balance);

            $issues[] = new SystemIssue(
                key: "negative-stock-{$key}",
                severity: SystemIssue::CRITICAL,
                title: "موجودی {$item->name} منفی است",
                detail: 'دفتر انبار '.number_format($item->balance, 3).' '.$item->unit
                    .' نشان می‌دهد، که در واقعیت ممکن نیست.',
                cause: 'خروج ثبت شده اما ورودی متناظر آن ثبت نشده است —'
                    .' معمولاً فاکتور خریدی که وارد سیستم نشده.',
                suggestion: 'اگر خریدی انجام شده و ثبت نشده، آن را با تاریخ خودش ثبت کنید.'
                    .' اصلاح خودکار فقط کسری را صفر می‌کند و علت اصلی را برطرف نمی‌کند.',
                url: '/admin/inventory-items',
                urlLabel: 'ثبت ورودی انبار',
                magnitude: $missing,
                autoFix: function () use ($item, $missing) {
                    $item->move(
                        'in',
                        $missing,
                        'manual',
                        auth()->id(),
                        null,
                        'اصلاح خودکار کسری موجودی — ثبت‌نشده باقی ماندن یک ورودی.'
                            .' علت اصلی باید جداگانه بررسی شود.',
                    );

                    return "{$item->name}: ".number_format($missing, 3).' '.$item->unit.' ثبت شد';
                },
                autoFixLabel: 'صفر کردن کسری با ثبت یک تراکنش اصلاحی',
            );
        }

        return $issues;
    }

    /**
     * Several screens quietly stop working when a formula weight or the
     * bread price is missing, so an unset value is worth reporting before
     * someone wonders why a figure reads as a dash.
     */
    private function missingSettings(): array
    {
        $bakery = CurrentBakery::get();

        if (! $bakery) {
            return [];
        }

        $missing = collect([
            'normal_chane_weight_kg' => 'وزن چانه عادی',
            'nanino_chane_weight_kg' => 'وزن چانه نانینو',
            'bread_price' => 'قیمت نان',
        ])->filter(fn ($label, $field) => ! $bakery->{$field});

        if ($missing->isEmpty()) {
            return [];
        }

        return [new SystemIssue(
            key: 'missing-settings',
            severity: SystemIssue::WARNING,
            title: 'تنظیمات نانوایی ناقص است',
            detail: 'ثبت نشده: '.$missing->values()->implode('، ').'.',
            cause: 'این مقادیر هنگام راه‌اندازی وارد نشده‌اند.',
            suggestion: 'بدون این‌ها محاسبه چانه، مقایسه نانینو و اختلاف مالی'
                .' قابل انجام نیست و به‌جای عدد، خط تیره نمایش داده می‌شود.',
            url: '/admin/manage-bakery',
            urlLabel: 'تکمیل اطلاعات نانوایی',
            magnitude: (float) $missing->count(),
        )];
    }

    /**
     * Cash is being taken and no account can receive it.
     *
     * Three paths bank cash through `BankAccount::cashBox()` — a seller's
     * handover, a customer's collection, a counter sale of flour. Each of
     * them was losing the money until it was fixed, and each of them does
     * nothing at all when no account carries the flag. The same silence,
     * one step further along, which is why this is here rather than left
     * to somebody noticing a balance that never moves.
     *
     * Only raised once the shop is actually holding cash. On an empty
     * ledger it would be a setup checklist, and this page is read every
     * morning by somebody looking for real problems.
     */
    private function noCashBox(): array
    {
        if (BankAccount::cashBox()) {
            return [];
        }

        // What sellers are holding right now: money that has been taken
        // and will be handed over, with nowhere to land when it is.
        $held = round((float) Sale::query()
            ->whereNull('cash_settled_on')
            ->whereIn('payment_type', Sale::CASH_TYPES)
            ->sum('amount'), 2);

        if ($held <= 0) {
            return [];
        }

        return [new SystemIssue(
            key: 'no-cash-box',
            severity: SystemIssue::WARNING,
            title: 'هیچ حسابی به‌عنوان صندوق نقد تعیین نشده',
            detail: 'الان '.Money::format($held).' پول نقد دست فروشنده‌هاست،'
                .' و وقتی تحویل بدهند هیچ حسابی برای ثبتش وجود ندارد.',
            cause: 'در «حساب‌های بانکی» هیچ حسابی تیک «صندوق نقد» را ندارد.'
                .' تا این تیک نخورد، تسویهٔ نقدی فروشنده، وصول نسیهٔ نقدی و'
                .' فروش آرد نقدی هیچ‌کدام موجودی هیچ حسابی را تکان نمی‌دهند.',
            suggestion: 'حسابی که پول نقد مغازه در آن است را ویرایش کنید و'
                .' تیک «صندوق نقد» را بزنید. اگر چنین حسابی ندارید یکی بسازید'
                .' و موجودی اولیه‌اش را همان پولی بگذارید که واقعاً در صندوق'
                .' است. فقط یک حساب می‌تواند صندوق باشد.',
            url: '/admin/bank-accounts',
            urlLabel: 'تعیین صندوق نقد',
            magnitude: $held,
        )];
    }

    /**
     * Card takings with no bank to land in.
     *
     * The rule the owner set is that everything goes to the drawer except
     * the reader — «درامد کارتخوان فقط بره حساب سفید». Where the one
     * account is flagged as the drawer as well, there is no white account
     * to name, and rather than book card money as notes in the till the
     * system posts it nowhere. That is recoverable, and silent, so it is
     * said here instead.
     *
     * Only raised once the reader has actually taken money this month.
     */
    private function noCardAccount(): array
    {
        // The drawer first: a shop without one is already told so above,
        // and asking about the card account before that costs a question
        // or two depending on how many banks there are.
        if (! BankAccount::cashBox() || BankAccount::cardAccount()) {
            return [];
        }

        [$from, $to] = Jalali::currentMonthRange();

        $taken = round((float) Sale::query()
            ->whereIn('payment_type', Sale::BANKED_TYPES)
            ->whereBetween('created_at', [$from, $to])
            ->sum('amount'), 2);

        if ($taken <= 0) {
            return [];
        }

        return [new SystemIssue(
            key: 'no-card-account',
            severity: SystemIssue::WARNING,
            title: 'حسابی برای درآمد کارتخوان مشخص نیست',
            detail: 'این ماه '.Money::format($taken).' با کارتخوان گرفته شده'
                .' و هیچ حسابی برای ثبتش انتخاب نمی‌شود.',
            cause: 'تنها حساب فعال، خودش صندوق نقد است. پول کارتخوان در'
                .' صندوق ثبت نمی‌شود، چون آن‌وقت موجودی صندوق به اندازهٔ'
                .' هر فروش کارتی بیشتر از پول واقعی کشو نشان می‌داد.',
            suggestion: 'حساب بانکی‌ای که پول کارتخوان به آن می‌رسد را بسازید'
                .' (یا فعال کنید) و تیک «پیش‌فرض» را به آن بدهید. صندوق نقد'
                .' سر جای خودش می‌ماند.',
            url: '/admin/bank-accounts',
            urlLabel: 'تعریف حساب کارتخوان',
            magnitude: $taken,
        )];
    }

    private function lowStock(): array
    {
        $issues = [];

        foreach (array_keys(InventoryItem::DEFAULTS) as $key) {
            $item = InventoryItem::ofKey($key);

            // Negative stock is already reported, and more seriously, and
            // an empty one is reported by emptyStock() below.
            //
            // The threshold is named explicitly rather than left to
            // `is_low`: everything this issue says quotes a figure, so an
            // item with no line at all — the owner's or the default sack —
            // has nothing to say here.
            $threshold = $item->effective_low_threshold;

            if ($threshold === null || ! $item->is_low || $item->balance <= 0) {
                continue;
            }

            $issues[] = new SystemIssue(
                key: "low-stock-{$key}",
                severity: SystemIssue::WARNING,
                title: "موجودی {$item->name} به حد هشدار رسیده",
                // A line the owner drew is quoted back to him as a
                // threshold; the default one is quoted as what it is, so
                // he is not shown a figure he never entered as though he
                // had agreed to it.
                detail: number_format($item->balance, 2).' '.$item->unit
                    .($item->low_threshold_is_a_sack
                        ? ' باقی مانده — کمتر از یک کیسه ('
                            .number_format($threshold, 2).' '.$item->unit.').'
                        : ' باقی مانده (حد هشدار: '.number_format($threshold, 2).').'),
                cause: 'مصرف از تأمین جلو زده است.',
                suggestion: 'برای جلوگیری از توقف تولید، تأمین کنید.',
                url: '/admin/inventory-items',
                urlLabel: 'مشاهده انبار',
                // How far under the line, not the balance: a threshold
                // raised later must not read as the stock falling.
                magnitude: $threshold - (float) $item->balance,
            );
        }

        return $issues;
    }

    /**
     * Items that have run out.
     *
     * Apart from lowStock() because that one is about a line somebody drew
     * and most items here have no line drawn. This one needs no judgement:
     * the ledger says nothing is left.
     *
     * Only for items that have moved at least once. A shop opened last
     * week has zero of everything and no problem — it has not started. An
     * item that was stocked and is now at zero ran out, which is the thing
     * worth saying.
     */
    private function emptyStock(): array
    {
        $issues = [];

        foreach (array_keys(InventoryItem::DEFAULTS) as $key) {
            $item = InventoryItem::ofKey($key);

            if (! $item->is_empty || $item->balance < 0) {
                continue;
            }

            if (! $item->movements()->exists()) {
                continue;
            }

            $issues[] = new SystemIssue(
                key: "empty-stock-{$key}",
                severity: SystemIssue::CRITICAL,
                title: "موجودی {$item->name} تمام شده است",
                detail: 'چیزی در انبار باقی نمانده.',
                cause: 'مصرف شده و دوباره تأمین نشده است.',
                suggestion: 'تا تأمین نشود، هر کاری که به آن نیاز دارد متوقف می‌ماند.',
                url: '/admin/inventory-items',
                urlLabel: 'مشاهده انبار',
                magnitude: 1.0,
            );
        }

        return $issues;
    }

    /**
     * More flour through the ovens than the shop is entitled to.
     *
     * Measured against the **accumulated** entitlement. Quota rolls
     * forward — period after period, month after month — so a fortnight
     * that draws more than its own allocation is not an overrun if
     * earlier periods left enough behind; only a negative balance is.
     * Reported once, about the account, rather than once per period.
     */
    private function quotaOverrun(): array
    {
        $balance = FlourQuota::balance();

        // Against the accumulated entitlement, not one period's slice.
        // Quota rolls forward, so a period may quite properly draw more
        // than its own allocation on what earlier periods left behind;
        // the shop is only over when the whole account is.
        if ($balance['remaining'] >= 0) {
            return [];
        }

        $over = abs($balance['remaining']);

        return [new SystemIssue(
            key: 'quota-over',
            severity: SystemIssue::WARNING,
            title: 'مصرف آرد از سهمیه گذشته است',
            detail: Qty::flourBags($balance['used']).' مصرف در برابر '
                .Qty::flourBags($balance['allocated']).' سهمیهٔ انباشته،'
                .' یعنی '.Qty::flourBags($over).' بیشتر.',
            cause: 'مصرف بیش از برنامه، یا آردی که خارج از تولید از انبار رفته.',
            suggestion: 'اگر آرد امانی یا سنوات دارید ثبت کنید تا تراز درست شود.',
            url: '/admin/flour-allocations',
            urlLabel: 'مدیریت سهمیه',
            magnitude: $over,
        )];
    }

    /**
     * A bank or cash account showing less than nothing. Unlike stock this
     * is not impossible — an account can be overdrawn — but in a shop it
     * nearly always means a deposit was never entered.
     *
     * No automatic fix: inventing a deposit would hide the missing one.
     */
    /**
     * The card reader saw fewer loaves than the shop recorded.
     *
     * Next month's flour is worked out from what the national system saw,
     * not from what a seller wrote down, so this gap is not a bookkeeping
     * detail — it is flour the shop will not get and has no other warning
     * about until the allocation arrives short.
     *
     * Only reported in one direction. The reader seeing *more* than the
     * shop recorded costs nothing and usually means a sale entered late.
     *
     * Silent until somebody types the reader's figure in: a period nobody
     * has checked is not a period that agrees.
     */
    /**
     * A finished period whose reader figure nobody has typed in.
     *
     * `readerDisagreesWithUs()` below is deliberately silent on these — a
     * period nobody has checked is not a period that agrees — and that is
     * right. But being silent left nothing at all pointing at them: the
     * shop health command counts them, and the owner does not run the
     * shop health command. So the one check that could have caught a
     * shrinking quota stayed quiet for the exact periods it could not see.
     *
     * The cost is not bookkeeping. Next month's allocation is worked out
     * from the reader's number, not from what the shop wrote down, so a
     * period left unchecked is a month whose quota is decided without
     * anybody having looked. The shop finds out when the flour arrives
     * short, by which time the period is closed.
     *
     * Only periods that have ended. One still running has no final figure
     * to enter, and nagging about it would teach the owner to ignore the
     * row that matters.
     */
    private function readerFigureNeverEntered(): array
    {
        $issues = [];
        $today = now()->startOfDay();

        foreach (FlourAllocation::with('periods')->get() as $allocation) {
            $waiting = $allocation->periods
                ->filter(fn ($period) => $period->ends_on->lt($today))
                ->reject->is_checked_against_reader;

            if ($waiting->isEmpty()) {
                continue;
            }

            $names = $waiting->pluck('label')->filter()->implode('، ');

            $issues[] = new SystemIssue(
                key: "reader-unchecked-{$allocation->id}",
                severity: SystemIssue::WARNING,
                title: $waiting->count() === 1
                    ? "رقم سامانه برای «{$names}» وارد نشده"
                    : "رقم سامانه برای {$waiting->count()} دوره وارد نشده",
                detail: $waiting->count() === 1
                    ? 'این دوره تمام شده و رقم کارتخوان آن هنوز ثبت نشده است.'
                    : "دوره‌های تمام‌شده‌ای که رقمشان ثبت نشده: {$names}.",
                cause: 'رقم کارتخوان دستی وارد می‌شود و برای این دوره‌ها'
                    .' وارد نشده است.',
                suggestion: 'سهمیهٔ ماه بعد از روی رقم سامانه بسته می‌شود.'
                    .' تا وقتی وارد نشود، اگر ثبت ما بیشتر از سامانه باشد'
                    .' کسی خبردار نمی‌شود و سهمیه کمتر می‌آید.',
                url: '/admin/flour-allocations',
                urlLabel: 'سهمیه‌ها',
                // Periods waiting. Three unchecked is a worse blind spot
                // than one, and it grows the longer nobody types them in.
                magnitude: (float) $waiting->count(),
            );
        }

        return $issues;
    }

    private function readerDisagreesWithUs(): array
    {
        $issues = [];

        foreach (FlourAllocation::with('periods')->get() as $allocation) {
            foreach ($allocation->periods as $period) {
                $gap = $period->system_gap;

                if ($gap === null || $gap >= 0) {
                    continue;
                }

                $short = abs($gap);

                $issues[] = new SystemIssue(
                    key: "reader-gap-{$period->id}",
                    severity: SystemIssue::WARNING,
                    title: "سامانه در «{$period->label}» کمتر از ثبت ما دیده",
                    detail: 'ثبت ما '.number_format($period->card_bread_count)
                        .' نان کارتخوان است و سامانه '
                        .number_format((int) $period->system_bread_count)
                        .' نان — '.number_format($short).' نان اختلاف.',
                    cause: 'فروشی که با کارت انجام شده در سامانه ثبت نشده،'
                        .' یا فروشی که نقد بوده به اشتباه کارتی ثبت شده است.',
                    suggestion: 'سهمیهٔ ماه بعد از روی رقم سامانه بسته می‌شود،'
                        .' نه از روی ثبت ما؛ پیش از پایان ماه پیگیری کنید.',
                    url: '/admin/flour-allocations',
                    urlLabel: 'سهمیه‌ها',
                    // Loaves short. A period ten loaves out is not the same
                    // problem as one five hundred out.
                    magnitude: (float) $short,
                );
            }
        }

        return $issues;
    }

    /**
     * Every account with its balance, read once per scan.
     *
     * Two checks want this — the overdrawn one and the loan instalment —
     * and a second query for the second of them made the scan's question
     * count depend on which caches happened to be warm. The growth guard
     * caught it: 48 questions for a small shop and 47 for a large one,
     * which is not growth but is not a number anybody can reason about
     * either.
     *
     * @var Collection<int, BankAccount>|null
     */
    private $accountsWithBalance = null;

    /** @return Collection<int, BankAccount> */
    private function accountsWithBalance()
    {
        return $this->accountsWithBalance ??= BankAccount::query()->withBalance()->get();
    }

    private function negativeBankBalance(): array
    {
        $issues = [];

        foreach ($this->accountsWithBalance() as $account) {
            if ($account->balance >= 0) {
                continue;
            }

            $issues[] = new SystemIssue(
                key: "negative-bank-{$account->id}",
                severity: SystemIssue::WARNING,
                title: "موجودی «{$account->title}» منفی است",
                detail: 'مانده این حساب '.Money::format($account->balance).' است.',
                cause: 'برداشتی ثبت شده اما واریز متناظرش وارد نشده،'
                    .' یا مبلغی اشتباه ثبت شده است.',
                suggestion: 'گردش حساب را با دفتر واقعی مقایسه کنید.'
                    .' اگر واریزی جا مانده، آن را با تاریخ خودش ثبت کنید.',
                url: '/admin/bank-accounts',
                urlLabel: 'مشاهده حساب‌ها',
                magnitude: abs((float) $account->balance),
            );
        }

        return $issues;
    }

    /**
     * Every open sale, by the seller holding it. Read once and shared by
     * the two seller checks below, which between them were asking the
     * `sales` table three times for every seller on the staff list.
     *
     * @var Collection<int, Collection<int, Sale>>|null
     */
    private ?Collection $openSalesBySeller = null;

    /** @return Collection<int, Collection<int, Sale>> */
    private function openSalesBySeller(): Collection
    {
        return $this->openSalesBySeller ??= Sale::query()
            ->sellerAccountOutstanding()
            ->oldest('created_at')
            ->get()
            ->groupBy('user_id');
    }

    /** The people those sales belong to, in one question. */
    private function sellersHoldingMoney(): Collection
    {
        $ids = $this->openSalesBySeller()->keys()->all();

        return $ids === []
            ? collect()
            : User::query()->ofCurrentBakery()->whereIn('id', $ids)->get();
    }

    /** Money a seller is still holding, or a gap they have not answered for. */
    private function sellerAccounts(): array
    {
        $issues = [];

        foreach ($this->sellersHoldingMoney() as $seller) {
            $sales = $this->openSalesBySeller()->get($seller->id);

            $total = round($sales->sum(fn (Sale $s) => $s->seller_account_amount), 2);
            $difference = round($sales->sum(fn (Sale $s) => (float) $s->amount_difference), 2);

            $issues[] = new SystemIssue(
                key: "seller-account-{$seller->id}",
                severity: $difference != 0 ? SystemIssue::CRITICAL : SystemIssue::INFO,
                title: "حساب {$seller->name} تسویه نشده",
                detail: 'جمع '.Money::format($total).' در '.$sales->count().' فقره'
                    .($difference != 0
                        ? '، شامل اختلاف مالی '.Money::format($difference)
                        : '.'),
                cause: $difference != 0
                    ? 'مبلغ ثبت‌شده با تعداد نان فروخته‌شده نمی‌خواند.'
                    : 'پول نقد هنوز تحویل نشده است.',
                suggestion: $difference != 0
                    ? 'پیش از تسویه، علت اختلاف را با فروشنده روشن کنید.'
                    : 'پس از دریافت وجه، حساب را تسویه کنید.',
                url: '/admin/sales',
                urlLabel: 'تسویه حساب فروشنده',
                magnitude: $total,
            );
        }

        return $issues;
    }

    /**
     * A seller carrying the shop's money for longer than a week.
     *
     * The plain unsettled-account notice above says what is owed; this says
     * how long it has been owed, which is the part that turns an ordinary
     * balance into a problem. A day or two is the normal rhythm of the
     * shop — a fortnight is money nobody is chasing.
     */
    private function longUnsettledSellers(): array
    {
        // The shop's rule is settle by month end, so anything still open
        // from a month already finished is late by the shop's own standard
        // rather than by a number this scanner invented. A week is kept as
        // the softer warning inside the current month.
        [$monthStart] = Jalali::currentMonthRange();
        $limit = now()->subDays(7);

        $sellers = $this->sellersHoldingMoney();
        $owedBySeller = SellerSettlement::outstandingForMany($sellers);

        $issues = [];

        foreach ($sellers as $seller) {
            // Loaded oldest first, so the head of the list is the oldest debt.
            $sales = $this->openSalesBySeller()->get($seller->id);

            $oldest = $sales->first();

            if (! $oldest) {
                continue;
            }

            // Inside the current month a week is the threshold; across a
            // month end there is none, because the month end was the
            // deadline. A sale on the 29th is late on the 1st.
            if ($oldest->created_at->gte($monthStart) && $oldest->created_at->gt($limit)) {
                continue;
            }

            $days = (int) $oldest->created_at->diffInDays(now());
            $total = round($sales->sum(fn (Sale $s) => $s->seller_account_amount), 2);
            $owed = $owedBySeller[$seller->id];

            // Carried past a month end the shop said it would settle by.
            $fromLastMonth = $oldest->created_at->lt($monthStart);

            $issues[] = new SystemIssue(
                key: "seller-account-stale-{$seller->id}",
                severity: $fromLastMonth || $days >= 14
                    ? SystemIssue::CRITICAL
                    : SystemIssue::WARNING,
                title: $fromLastMonth
                    ? "حساب {$seller->name} از ماه گذشته تسویه نشده"
                    : "حساب {$seller->name} {$days} روز است تسویه نشده",
                detail: 'قدیمی‌ترین بدهی از '.AppCalendar::date($oldest->created_at)
                    .' مانده — '.number_format($owed['loaves']).' نان، '
                    .Money::format($total).'.',
                cause: 'پول فروش نزد فروشنده مانده و به صندوق نرسیده است.',
                suggestion: $fromLastMonth
                    ? 'قرار بود تا پایان ماه تسویه شود؛ حساب ماه گذشته هنوز باز است.'
                    : ($days >= 14
                        ? 'همین امروز پیگیری کنید؛ دو هفته برای پول نقد نزد یک نفر زیاد است.'
                        : 'از فروشنده بخواهید تا پایان ماه تسویه کند.'),
                url: '/admin/sales',
                urlLabel: 'تسویه حساب فروشنده',
                magnitude: (float) $days,
            );
        }

        return $issues;
    }

    /**
     * The shop spending more than it takes, this Jalali month.
     *
     * Read from the ledger rather than counted here, so it cannot disagree
     * with the financial report. Only raised once there is enough of the
     * month behind it to mean anything: a loss on the second of the month
     * is usually just a delivery paid for before the bread it becomes.
     */
    private function tradingAtALoss(): array
    {
        // The shop's own month, the 5th to the 4th, because that is the
        // cycle the flour quota runs on and the one the report headlines.
        // The two must not answer «how did the month go» differently.
        [$from, $to] = Jalali::currentQuotaPeriod();

        // A week in, so a single large purchase at the start of the month
        // does not raise an alarm every time. Measured from the start of
        // the month forwards: the other way round Carbon returns a negative
        // and the check never fires at all.
        if ($from->copy()->startOfDay()->diffInDays(now()) < 7) {
            return [];
        }

        $income = Ledger::totalIncome($from, $to);
        $expenses = Ledger::totalExpenses($from, $to);
        $loss = round($expenses - $income, 2);

        if ($loss <= 0) {
            return [];
        }

        return [new SystemIssue(
            key: 'trading-at-a-loss-'.$from->format('Y-m'),
            severity: SystemIssue::WARNING,
            title: 'این ماه بیش از درآمد خرج شده',
            detail: 'درآمد '.Money::format($income).' در برابر هزینه '
                .Money::format($expenses).' — اختلاف '.Money::format($loss).'.',
            cause: 'هزینه‌های ثبت‌شده و حقوق پرداختی از فروش ماه بیشتر است.',
            suggestion: 'اگر خرید عمده‌ای انجام شده طبیعی است؛ وگرنه'
                .' گزارش مالی را برای یافتن هزینه‌ی غیرمنتظره ببینید.',
            url: '/admin/reports',
            urlLabel: 'گزارش مالی',
            magnitude: $loss,
        )];
    }

    /**
     * Flour lent to a partner bakery and not yet returned.
     *
     * The shop lends and borrows sacks with the bakeries around it, which
     * is ordinary and not a debt in money — but the sacks are the shop's,
     * and the store is short by exactly what is out. On 2026-08-17 that was
     * 76 sacks across two partners, the oldest fifteen days old, and
     * nothing anywhere said so: the seller's cash gets chased, and flour
     * worth more than most of those balances did not.
     *
     * Counted per partner rather than per lending, because what the owner
     * needs is a name and a number, not four rows about the same person.
     *
     * Net of what the shop borrowed back, because flour goes both ways and
     * both directions are the same conversation: نانوایی کنت held twenty
     * sacks of the shop's while the shop held twelve of theirs, and the
     * only figure either of them would recognise is eight. The counting
     * lives in PartnerLedger so this warning and the partner report can
     * never quote the owner two different numbers.
     */
    private function flourOutWithPartners(): array
    {
        $issues = [];

        foreach (PartnerLedger::positions() as $partner) {
            if (! $partner->isOverdue()) {
                continue;
            }

            $net = round($partner->netBags(), 1);

            // With nothing coming the other way the net *is* what went
            // out, so the sentence says how it went out — «۵۶ کیسه در ۲
            // نوبت» — rather than repeating a total twice.
            $detail = ($partner->offsetLabel() === null
                ? $partner->lentLabel()
                : Qty::format($net, 1).' کیسه')
                .'، '.$partner->ageLabel().'.';

            // The working, shown only where the netting changed the
            // answer, so the ordinary case stays one short sentence.
            if ($offset = $partner->offsetLabel()) {
                $detail .= ' ('.$offset.')';
            }

            $issues[] = new SystemIssue(
                key: "consignment-open-{$partner->key}",
                severity: SystemIssue::WARNING,
                title: "آرد امانی نزد {$partner->name} برنگشته",
                detail: $detail,
                cause: $partner->dateIsApproximate
                    ? 'آرد به نانوایی همکار داده شده و هنوز پس نیامده است. روزِ'
                        .' تحویلش ثبت نشده، پس این ردیف می‌تواند بسیار قدیمی‌تر از'
                        .' تاریخش باشد.'
                    : 'آرد به نانوایی همکار داده شده و هنوز پس نیامده است.',
                suggestion: 'اگر برگشته، در بخش آرد امانی تسویه‌اش کنید تا انبار درست شود؛'
                    .' وگرنه پیگیری کنید — این کیسه‌ها از موجودی شما کم شده‌اند.'
                    .($partner->phone ? ' تلفن: '.$partner->phone : ' شمارهٔ تماس این همکار در سیستم نیست.'),
                url: '/admin/partner-report',
                urlLabel: 'گزارش همکاران',
                // Sacks, which is what the shop counts them in and what
                // grows if more go out to the same partner.
                magnitude: $net,
            );
        }

        return $issues;
    }

    /**
     * A loan instalment that has come due, or is about to.
     *
     * The shop pays its machine loan in one transfer on the 10th of each
     * month, and until now nothing anywhere said so — the loan page knew
     * the date and nobody was looking at the loan page. A missed bank
     * instalment costs a penalty and, worse, is the kind of thing that is
     * noticed a month late.
     *
     * Warned about a week out rather than on the day, because the money
     * has to be in the account before the transfer, not after.
     */
    /**
     * The shop's own subscription, before it lapses rather than after.
     *
     * A bakery that pays for this should be told it is running out while
     * there is still time to pay — not on the morning it stops. The
     * certificate check is the same shape and for the same reason.
     *
     * A shop with no subscription row at all gets nothing: that is every
     * shop that was here before any of this was sold, starting with the
     * one this was built for, and telling its owner he owes somebody
     * money would be both wrong and alarming.
     */
    private function subscriptionRunningOut(): array
    {
        $bakeryId = CurrentBakery::id();

        if ($bakeryId === null) {
            return [];
        }

        $term = Subscription::currentFor($bakeryId);

        if ($term === null) {
            return [];
        }

        $left = $term->days_left;

        // Three weeks, the same warning the certificate gets: long
        // enough to pay without hurrying, short enough that the notice
        // is still about this month.
        if ($left > 21) {
            return [];
        }

        $lapsed = $left < 0;
        $days = abs($left);

        return [new SystemIssue(
            key: 'subscription-running-out',
            severity: $lapsed ? SystemIssue::CRITICAL : SystemIssue::WARNING,
            title: $lapsed
                ? 'اشتراک این نانوایی تمام شده است'
                : 'اشتراک این نانوایی رو به پایان است',
            detail: 'اشتراک تا '.AppCalendar::date($term->ends_on)
                .match (true) {
                    $lapsed => " اعتبار داشت — {$days} روز گذشته.",
                    $left === 0 => ' اعتبار دارد — امروز آخرین روز است.',
                    default => " اعتبار دارد — {$days} روز مانده.",
                },
            cause: $lapsed
                ? 'دورهٔ پرداخت‌شده به پایان رسیده و دورهٔ تازه‌ای ثبت نشده است.'
                : 'دورهٔ پرداخت‌شده رو به پایان است.',
            suggestion: 'برای تمدید با فروشندهٔ سامانه تماس بگیرید.'
                // Said out loud, because the question anybody reads this
                // asking is «does the shop stop tomorrow», and leaving
                // it unanswered is how a warning becomes a panic.
                .' تا وقتی دورهٔ تازه ثبت نشده، کار مغازه متوقف نمی‌شود.',
        )];
    }

    private function loanInstalmentDue(): array
    {
        $issues = [];
        $soon = now()->addDays(7);

        // «حساب سفید» — the instalment comes off the bank, which is the
        // rule LoanPayment itself follows. Asking about the drawer would
        // answer a question nobody asked.
        //
        // Found in the collection the scan has already loaded rather than
        // queried again: mainBank() picks the same row by the same rule,
        // and a second query here is what made the question count depend
        // on the shop's state.
        $bank = BankAccount::mainBankAmong($this->accountsWithBalance());

        $available = $bank === null ? null : (float) $bank->balance;

        foreach (Loan::outstanding()->withPaid()->get() as $loan) {
            $due = $loan->next_due_on;

            if ($due === null || $due->gt($soon)) {
                continue;
            }

            $overdue = $loan->is_overdue;
            $days = (int) abs($due->diffInDays(now()));

            $issues[] = new SystemIssue(
                key: "loan-due-{$loan->id}",
                severity: $overdue ? SystemIssue::CRITICAL : SystemIssue::WARNING,
                title: match (true) {
                    $overdue => "قسط «{$loan->title}» عقب افتاده است",
                    $days === 0 => "قسط «{$loan->title}» امروز سررسید است",
                    default => "قسط «{$loan->title}» نزدیک است",
                },
                // Says the date has passed, not why. The check cannot tell
                // an unpaid instalment from a paid one nobody entered, and
                // claiming the second when it is the first sends the owner
                // looking for a bank entry that was never there.
                detail: 'قسط '.Money::format((float) $loan->instalment_amount)
                    .' سررسید '.$loan->next_due_on_display
                    .match (true) {
                        $overdue => " — {$days} روز از سررسید گذشته.",
                        // «۰ روز مانده» is not something anyone says.
                        $days === 0 => ' — امروز سررسید است.',
                        default => " — {$days} روز مانده.",
                    }
                .' تا امروز '.$loan->paid_formatted.' پرداخت شده،'
                .' مانده‌ی وام '.$loan->remaining_formatted.'.',
                cause: $overdue
                    ? 'یا قسط پرداخت نشده، یا پرداخت شده و در سامانه ثبت نشده است.'
                    : 'موعد ماهانه‌ی این وام نزدیک شده است.',
                // It used to end «مطمئن شوید موجودی حساب کافی است» — asking
                // the owner to go and look up a figure this very scan has
                // already read. A prompt to check something the shop knows
                // is a prompt that gets put off, and a loan instalment put
                // off is the one that earns a penalty.
                //
                // Saying it outright turns the line from a reminder into a
                // decision: the money is there and this is five minutes, or
                // it is not and that is the real problem.
                suggestion: ($overdue
                    ? 'اگر پرداخت شده آن را ثبت کنید تا مانده‌ی وام درست بماند؛'
                        .' وگرنه پیش از جریمه پرداخت کنید.'
                    : 'پیش از سررسید، پرداخت را برنامه‌ریزی کنید.')
                    .$this->whetherTheMoneyIsThere($available, (float) $loan->instalment_amount),
                url: '/admin/loans',
                urlLabel: 'وام‌ها',
                // Days late. A loan a month overdue is a different problem
                // from one a day overdue, so an answer about the second
                // must not cover the first. Not yet due counts as zero.
                magnitude: $overdue ? (float) $days : 0.0,
            );
        }

        return $issues;
    }

    /**
     * Whether the bank can cover an instalment, said rather than implied.
     *
     * Nothing at all when the shop has no bank the scan can name: a shop
     * with two accounts and no default picked would otherwise be told a
     * figure that is only one of them, and a wrong number about money is
     * worse than no number.
     */
    private function whetherTheMoneyIsThere(?float $available, float $instalment): string
    {
        if ($available === null) {
            return '';
        }

        $short = round($instalment - $available, 2);

        if ($short > 0) {
            return ' موجودی حساب سفید '.Money::format($available)
                .' است — '.Money::format($short).' کم دارید.';
        }

        return ' موجودی حساب سفید '.Money::format($available).' است و کفایت می‌کند.';
    }

    /**
     * The month's diesel quota nearly gone, or already overdrawn.
     *
     * An oven that runs dry mid-bake loses the batch in it and the batch
     * behind it, so this is worth saying while there is still time to order
     * rather than at the end of the month with the rest of the figures.
     */
    private function dieselRunningOut(): array
    {
        $quota = DieselAllocation::current();

        if (! $quota) {
            return [];
        }

        $remaining = $quota->remaining_litres;

        // An empty tank stops the oven; an exhausted quota only stops the
        // next delivery. The first is worth saying even in a month with
        // quota left to draw.
        if ($quota->is_tank_empty && $quota->delivered_litres > 0) {
            return [new SystemIssue(
                key: "diesel-tank-empty-{$quota->id}",
                severity: SystemIssue::CRITICAL,
                title: 'سوخت تحویلی این ماه مصرف شده',
                detail: number_format($quota->delivered_litres, 0).' لیتر تحویل گرفته‌اید و '
                    .number_format($quota->consumed_litres, 0).' لیتر بابت '
                    .number_format($quota->bags_baked, 0).' کیسه پخت مصرف شده.',
                cause: 'مصرف تخمینی بر پایه‌ی '
                    .rtrim(rtrim(number_format((float) ($quota->litres_per_bag ?? 0), 2), '0'), '.')
                    .' لیتر برای هر کیسه آرد است.',
                suggestion: $quota->remaining_litres > 0
                    ? number_format($quota->remaining_litres, 0)
                        .' لیتر از سهمیه‌ی ماه باقی است — تحویل بعدی را هماهنگ کنید.'
                    : 'سهمیه‌ی ماه هم تمام شده؛ برای ادامه‌ی کار سوخت آزاد لازم است.',
                url: '/admin/diesel-deliveries',
                urlLabel: 'تحویل گازوئیل',
                // Litres taken, which only climbs within a period. Not
                // used_percent: that is capped at 100, so it cannot tell
                // 'just over' from 'far over'.
                magnitude: (float) $quota->delivered_litres,
            )];
        }

        // Comfortable on quota: nothing more to say.
        if (! $quota->is_overdrawn && $quota->used_percent < 80) {
            return [];
        }

        return [new SystemIssue(
            key: "diesel-running-out-{$quota->id}",
            severity: $quota->is_overdrawn ? SystemIssue::CRITICAL : SystemIssue::WARNING,
            title: $quota->is_overdrawn
                ? 'سهمیه گازوئیل این ماه تمام شده'
                : 'سهمیه گازوئیل رو به اتمام است',
            detail: $quota->is_overdrawn
                ? number_format(abs($remaining), 0).' لیتر بیش از سهمیه تحویل گرفته شده.'
                : number_format($remaining, 0).' لیتر مانده — '
                    .$quota->used_percent.'٪ سهمیه مصرف شده.',
            cause: 'تحویل‌های ثبت‌شده به سقف سهمیه ماه رسیده است.',
            suggestion: $quota->is_overdrawn
                ? 'برای ادامه‌ی کار باید سوخت آزاد تهیه شود یا سهمیه اضافه گرفته شود.'
                : 'پیش از تمام شدن، تحویل بعدی را هماهنگ کنید.',
            url: '/admin/diesel-allocations',
            urlLabel: 'سهمیه گازوئیل',
            magnitude: (float) $quota->delivered_litres,
        )];
    }

    /**
     * Bread sold all month and not one wage recorded anywhere.
     *
     * Wages are the largest running cost a bakery has. When none are
     * recorded, every profit figure the panel prints is overstated by the
     * whole payroll, and it is overstated silently — the reports have no
     * way to know the difference between a month with no wages and a
     * month whose wages were never entered.
     */
    /**
     * The two things this shop owes every month, and whether they are in.
     *
     * Wages at the end of the Jalali month, insurance before it —
     * «پایان هر ماه پرداخت حقوق», «پرداخت بیمه هم قبل پایان ماه هست».
     *
     * The old check fired the moment anything was sold, which meant it
     * shouted «حقوق این ماه ثبت نشده» as CRITICAL from the shop's first
     * day of trading — twenty-two days before its first payday had even
     * arrived. That is not a warning, it is noise wearing a warning's
     * colour, and it is exactly what teaches an owner to stop reading the
     * page.
     *
     * So: nothing is said until the thing is actually due. Insurance is
     * chased in the last five days of the month, wages once the month has
     * closed on them. Both go quiet the moment a payment is recorded,
     * whether as a payslip or as an expense in its own category — this
     * shop has paid wages both ways.
     */
    /**
     * The two things this shop owes every month, and whether they are in.
     *
     * Wages at the end of the Jalali month, insurance before it —
     * «پایان هر ماه پرداخت حقوق», «پرداخت بیمه هم قبل پایان ماه هست».
     *
     * The old check fired the moment anything was sold, which meant it
     * shouted «حقوق این ماه ثبت نشده» as CRITICAL from the shop's first
     * day of trading, three weeks before its first payday arrived. That is
     * noise wearing a warning's colour, and it is what teaches an owner to
     * stop reading the page.
     *
     * Two months are looked at, and that is the whole trick. Chasing only
     * the current one cannot work: a payment due at month end is never
     * late while the month is running, and the moment it ends the calendar
     * rolls and the countdown starts again at thirty. Wages would have
     * gone unmentioned forever. So the month in progress is checked for
     * what is coming, and the one just gone for what never arrived.
     */
    private function monthlyObligations(): array
    {
        [$thisStart, $thisEnd] = Jalali::currentMonthRange();
        [$lastStart, $lastEnd] = Jalali::monthRangeFor($thisStart->copy()->subDay());
        [$twoAgoStart, $twoAgoEnd] = Jalali::monthRangeFor($lastStart->copy()->subDay());
        [$threeAgoStart, $threeAgoEnd] = Jalali::monthRangeFor($twoAgoStart->copy()->subDay());

        $daysLeft = (int) now()->startOfDay()->diffInDays($thisEnd->copy()->startOfDay(), false);

        return [
            // Insurance is paid with a 2-month lag: last month's payment
            // covered 3 months ago, and this month's payment covers 2 months ago.
            ...$this->obligation('insurance', 'حق بیمه', $threeAgoStart, $threeAgoEnd, '/admin/expenses', null, $lastStart, $lastEnd),
            ...$this->obligation('wages', 'حقوق کارکنان', $lastStart, $lastEnd, '/admin/salary-payments'),

            // And the month in progress, once its own due date is near.
            // Insurance is paid before the month closes, so five days out
            // is while there is still time to pay it; wages fall on the
            // last day itself.
            ...($daysLeft <= 5
                ? $this->obligation('insurance', 'حق بیمه', $twoAgoStart, $twoAgoEnd, '/admin/expenses', $daysLeft, $thisStart, $thisEnd)
                : []),
            ...($daysLeft <= 0
                ? $this->obligation('wages', 'حقوق کارکنان', $thisStart, $thisEnd, '/admin/salary-payments', $daysLeft)
                : []),
        ];
    }

    /**
     * One monthly obligation for one month.
     *
     * [$daysLeft] given means the month is still running and this is a
     * heads-up; absent means the month has closed and the payment never
     * came, which is the serious one.
     *
     * @return array<int, SystemIssue>
     */
    private function obligation(
        string $key,
        string $label,
        $from,
        $to,
        string $url,
        ?int $daysLeft = null,
        $dueFrom = null,
        $dueTo = null,
    ): array {
        // Nothing traded in that month: nothing to conclude about what it
        // owes. This is what keeps a shop's first weeks quiet.
        if (Sale::whereBetween('created_at', [$from, $to])->count() === 0) {
            return [];
        }

        if ($key === 'wages') {
            // Check payslips by period_start (the working month they pay for),
            // not paid_on (which may be a day or two into the next month).
            $recorded = SalaryPayment::paid()
                ->whereBetween('period_start', [$from->toDateString(), $to->toDateString()])
                ->exists();

            if (! $recorded) {
                $recorded = Expense::where('category', 'salary')
                    ->whereBetween('spent_on', [$from->toDateString(), $to->toDateString()])
                    ->exists();
            }
        } else {
            $recorded = Expense::where('category', 'insurance')
                ->where(function ($q) use ($from, $to, $dueFrom, $dueTo) {
                    $q->whereBetween('covered_month', [$from->toDateString(), $to->toDateString()]);
                    if ($dueFrom !== null && $dueTo !== null) {
                        $q->orWhere(function ($legacy) use ($dueFrom, $dueTo) {
                            $legacy->whereNull('covered_month')
                                ->whereBetween('spent_on', [$dueFrom->toDateString(), $dueTo->toDateString()]);
                        });
                    }
                })
                ->exists();
        }

        if ($recorded) {
            return [];
        }

        $overdue = $daysLeft === null;
        $month = Jalali::monthLabel($from);

        return [new SystemIssue(
            key: "monthly-{$key}-".$from->format('Y-m'),
            severity: $overdue ? SystemIssue::CRITICAL : SystemIssue::WARNING,
            title: $overdue
                ? "{$label} {$month} پرداخت نشده"
                : "{$label} این ماه نزدیک است",
            detail: $overdue
                ? "ماه {$month} تمام شده و {$label} آن در سامانه ثبت نشده است."
                : "{$daysLeft} روز تا پایان ماه مانده و {$label} هنوز ثبت نشده است.",
            cause: $overdue
                ? 'یا پرداخت نشده، یا پرداخت شده و وارد سامانه نشده است.'
                : 'موعد ماهانه‌ی این پرداخت نزدیک شده است.',
            suggestion: $overdue
                ? 'تا وقتی ثبت نشود، سود گزارش‌شده به همان اندازه بیشتر از واقعیت است.'
                : 'پیش از پایان ماه پرداخت و ثبتش کنید.',
            url: $url,
            urlLabel: $label,
            // Days past the month's end, so an answer about a payment a day
            // late does not cover the same one a month late.
            magnitude: $overdue
                ? (float) max(0, (int) $to->copy()->startOfDay()->diffInDays(now()->startOfDay()))
                : 0.0,
        )];
    }

    /**
     * Expenses piled into the catch-all category.
     *
     * "Other" is where an expense goes when nobody chose a category, and
     * an expense report made mostly of it cannot answer what the money
     * went on — which is the only question the report exists to answer.
     */
    private function expensesMostlyUncategorised(): array
    {
        $from = now()->subDays(90)->toDateString();

        $total = (float) Expense::where('spent_on', '>=', $from)->sum('amount');

        if ($total <= 0) {
            return [];
        }

        $other = (float) Expense::where('spent_on', '>=', $from)
            ->where('category', 'other')
            ->sum('amount');

        $share = (int) round($other / $total * 100);

        if ($share < 50) {
            return [];
        }

        return [new SystemIssue(
            key: 'expenses-mostly-other',
            severity: SystemIssue::WARNING,
            title: 'بیشتر هزینه‌ها در دسته‌ی «سایر» ثبت شده',
            detail: $share.'٪ از هزینه‌های سه ماه گذشته ('
                .Money::format($other).') بدون دسته‌بندی ثبت شده است.',
            cause: 'هنگام ثبت هزینه، دسته‌ی مناسب انتخاب نشده است.',
            suggestion: 'دسته‌ی این هزینه‌ها را اصلاح کنید تا گزارش هزینه‌ها معنا پیدا کند.',
            url: '/admin/expenses',
            urlLabel: 'هزینه‌ها',
            magnitude: (float) $share,
        )];
    }

    /**
     * Waste past what an ordinary week loses.
     *
     * «ضایعات» costs nobody, which is exactly why it is watched. It was
     * added so a seller closing a burnt batch would not have to pay for
     * the oven out of their wages — and the same property that makes it
     * fair makes it the obvious place to bury a theft.
     *
     * So it is not policed by making it expensive, which would undo the
     * point. It is policed by being visible: a fortnight where more than
     * [WASTE_ATTENTION_RATIO] of the bread was written off is said out
     * loud, with the figure, and a person decides what it means. An oven
     * with a bad thermostat and a seller helping themselves look the same
     * from here, and this issue does not pretend to tell them apart — it
     * says how much, and that somebody should look.
     */
    private function tooMuchWaste(): array
    {
        $from = now()->subDays(13)->startOfDay();

        $sales = Sale::whereBetween('created_at', [$from, now()])->get();
        $baked = (int) $sales->sum('bread_count');

        // A fortnight with almost no baking makes a percentage that swings
        // on a single loaf. Nothing is said until there is a fortnight
        // worth judging.
        if ($baked < self::WASTE_MIN_LOAVES) {
            return [];
        }

        $wasted = (int) $sales->where('payment_type', Sale::WASTE_TYPE)->sum('bread_count');
        $ratio = $wasted / $baked;

        if ($ratio < self::WASTE_ATTENTION_RATIO) {
            return [];
        }

        return [new SystemIssue(
            key: 'waste-high',
            severity: SystemIssue::WARNING,
            title: 'ضایعات دو هفتهٔ اخیر بالاست',
            detail: number_format($wasted).' نان از '.number_format($baked)
                .' نان ثبت‌شده ضایعات خورده — '
                .TodayAnswer::digits(round($ratio * 100, 1)).'٪.',
            // Two very different things look identical from here, and
            // saying which would be a guess dressed as a finding.
            cause: 'یا مشکلی در پخت هست، یا نانی که ضایعات ثبت شده ضایعات نبوده.',
            suggestion: 'چند فقره را با فروشنده و شاطر مرور کنید.'
                .' ضایعات به حساب کسی نمی‌رود، پس تنها جایی که دیده می‌شود همین‌جاست.',
            url: '/admin/sales',
            urlLabel: 'مرور فروش‌ها',
            magnitude: (float) $wasted,
        )];
    }

    /** Above this share of a fortnight's bread, waste is worth saying. */
    private const WASTE_ATTENTION_RATIO = 0.05;

    /** Below this, a fortnight is too small to take a percentage of. */
    private const WASTE_MIN_LOAVES = 500;

    private function unsettledShortfalls(): array
    {
        $sales = Sale::query()->shortfallOutstanding()->get();

        if ($sales->isEmpty()) {
            return [];
        }

        return [new SystemIssue(
            key: 'unsettled-shortfalls',
            severity: SystemIssue::WARNING,
            title: 'کسری نان تسویه‌نشده وجود دارد',
            detail: $sales->count().' فروش با مجموع '
                .number_format((int) $sales->sum('shortfall_count')).' نان کسری'
                .' ('.Money::format((float) $sales->sum('shortfall_amount')).').',
            cause: 'تعداد نان ثبت‌شده در فروش، از تعداد چانه آن دسته کمتر بوده است.',
            suggestion: 'اگر کسری توجیه دارد (ضایعات یا نان مصرفی) تسویه کنید،'
                .' وگرنه از فروشنده پیگیری شود.',
            url: '/admin/sales',
            urlLabel: 'بررسی کسری‌ها',
            magnitude: (float) $sales->sum('shortfall_count'),
        )];
    }

    /**
     * Dough kneaded days ago and never shaped, or chane never sold. Both
     * are perishable, so a stale record usually means a step was skipped
     * rather than that the goods are still sitting there.
     */
    private function stalePending(): array
    {
        $issues = [];
        $cutoff = now()->subDay();

        $dough = DoughEntry::pending()->where('created_at', '<', $cutoff)->count();

        if ($dough > 0) {
            $issues[] = new SystemIssue(
                key: 'stale-dough',
                severity: SystemIssue::WARNING,
                title: 'خمیر ثبت‌شده بدون چانه مانده است',
                detail: "{$dough} دسته خمیر بیش از یک روز است که چانه‌گیری نشده.",
                cause: 'چانه‌گیری انجام شده اما ثبت نشده، یا خمیر ضایع شده است.',
                suggestion: 'خمیر ماندگار نیست؛ اگر چانه گرفته شده آن را ثبت کنید'
                    .' تا موجودی خمیر انبار درست بماند.',
                url: '/admin/dough-entries',
                urlLabel: 'مشاهده خمیرها',
                magnitude: (float) $dough,
            );
        }

        $chane = ChaneEntry::pending()->where('created_at', '<', $cutoff)->count();

        if ($chane > 0) {
            $issues[] = new SystemIssue(
                key: 'stale-chane',
                severity: SystemIssue::WARNING,
                title: 'چانه فروخته‌نشده مانده است',
                detail: "{$chane} دسته چانه بیش از یک روز است که فروش آن ثبت نشده.",
                cause: 'فروش انجام شده اما ثبت نشده است.',
                suggestion: 'فروش ثبت‌نشده باعث می‌شود درآمد روز کمتر از واقع دیده شود.',
                url: '/admin/sales',
                urlLabel: 'ثبت فروش',
                magnitude: (float) $chane,
            );
        }

        return $issues;
    }

    /**
     * How many times the server itself failed today.
     *
     * Every kind of failure this application expects has a message: a
     * validation error, a stock shortfall, a permission refused. What has
     * no message anywhere is the kind nobody expected — those go to
     * `storage/logs/laravel.log`, which on a shop floor is nowhere. The
     * phone was blind the same way until today, and it cost five releases
     * of guessing.
     *
     * So it is counted here, on the page the owner already reads. Not the
     * stack trace and not the file: those belong to whoever fixes it, and
     * putting them in front of a baker is noise. The number and the hour
     * are the part that turns «کار نکرد» into a question with an answer.
     *
     * Read, never written. Recording this in the database would mean a
     * write on exactly the path that is already failing, and a database
     * that is itself the problem would then swallow its own report.
     */
    /**
     * Where the log for a given day actually is.
     *
     * `laravel.log` is only the name the `single` driver uses. This shop
     * runs the `daily` driver, which writes `laravel-YYYY-MM-DD.log` — so
     * the fixed name found nothing, `is_readable` returned false, and the
     * detector reported «no errors» every single day whatever had
     * happened. A detector that cannot fire is worse than no detector,
     * because its silence is read as good news.
     *
     * Both names are tried rather than the configuration being consulted:
     * the channel can be a stack of several, and the question here is only
     * which file exists.
     */
    /**
     * The nightly jobs are not running.
     *
     * Four commands are scheduled in `routes/console.php`, and every one of
     * them depends on a single line of cron calling `schedule:run`. If that
     * line is absent — and this shop's documented crontab calls
     * `backup:database` directly, without it — then nothing else scheduled
     * has ever run: idle sessions are never closed and idempotency keys
     * are never cleared. Nothing anywhere would say so. The schedule is
     * written down, it looks correct, and it does nothing.
     *
     * So the *consequence* is measured rather than the cron line, which
     * cannot be seen from here anyway. A token idle past the prune
     * threshold is standing evidence, and it is true whatever the cause:
     * cron missing, the command failing, or permissions. It is the
     * security half that matters — an abandoned key is exactly the one
     * whose loss nobody notices.
     */
    private function nightlyMaintenanceNotRunning(): array
    {
        if (! Schema::hasTable('personal_access_tokens')) {
            return [];
        }

        $cutoff = now()->subDays(self::PRUNE_OVERDUE_DAYS);

        $stale = DB::table('personal_access_tokens')
            ->whereRaw('COALESCE(last_used_at, created_at) < ?', [$cutoff])
            ->count();

        if ($stale === 0) {
            return [];
        }

        return [new SystemIssue(
            key: 'nightly-maintenance-not-running',
            severity: SystemIssue::WARNING,
            title: 'کارهای شبانهٔ سرور اجرا نمی‌شوند',
            detail: $stale.' دسترسی که بیش از '.self::PRUNE_OVERDUE_DAYS
                .' روز استفاده نشده هنوز باز است.',
            cause: 'بستن این دسترسی‌ها هر شب زمان‌بندی شده، ولی ظاهراً'
                .' اجرا نمی‌شود — این‌ها باید شب‌های قبل بسته می‌شدند.',
            suggestion: 'روی سرور بررسی کنید که خط cron مربوط به'
                .' «schedule:run» وجود دارد. تا آن موقع، دستی:'
                .' php artisan tokens:prune-idle',
            url: null,
            urlLabel: null,
            magnitude: (float) $stale,
        )];
    }

    private function logPathFor(string $date): ?string
    {
        $dir = rtrim((string) config('logging.issue_scan_dir', storage_path('logs')), '/');

        foreach (["laravel-{$date}.log", 'laravel.log'] as $name) {
            $path = $dir.'/'.$name;

            if (is_readable($path)) {
                return $path;
            }
        }

        return null;
    }

    private function serverErrorsToday(): array
    {
        $today = now()->format('Y-m-d');
        $path = $this->logPathFor($today);

        if ($path === null) {
            return [];
        }

        $size = filesize($path);

        if ($size === false || $size === 0) {
            return [];
        }

        // The tail only. A log left to grow for months must not be read
        // into memory to answer «did anything break today».
        $read = min($size, self::LOG_TAIL_BYTES);
        $handle = fopen($path, 'rb');

        if ($handle === false) {
            return [];
        }

        fseek($handle, -$read, SEEK_END);
        $tail = fread($handle, $read) ?: '';
        fclose($handle);

        $count = 0;
        $last = null;

        foreach (explode("\n", $tail) as $line) {
            if (! str_starts_with($line, '['.$today)) {
                continue;
            }

            if (! str_contains($line, '.ERROR:') && ! str_contains($line, '.CRITICAL:')) {
                continue;
            }

            $count++;
            $last = $line;
        }

        if ($count < self::ERROR_ATTENTION_COUNT) {
            return [];
        }

        // The hour, not the trace. «چه ساعتی» is answerable from the shop
        // floor and narrows it more than a class name would.
        $hour = $last !== null && preg_match('/\d{2}:\d{2}/', $last, $m) ? $m[0] : null;

        return [new SystemIssue(
            key: 'server-errors-today',
            severity: SystemIssue::WARNING,
            title: 'سیستم امروز چند بار خطا داده',
            detail: $count.' خطا از ابتدای امروز'
                .($hour !== null ? '، آخری ساعت '.$hour : '').'.',
            cause: 'این‌ها خطاهای پیش‌بینی‌نشده‌اند، نه پیغام‌های معمول برنامه.',
            suggestion: 'اگر جایی از برنامه درست کار نمی‌کند، احتمالاً همین‌جاست.'
                .' متن کامل در '.$path.' روی سرور است.',
            url: null,
            urlLabel: null,
            magnitude: (float) $count,
        )];
    }

    /** Days of certificate left below which the issues page says so. */
    public const CERTIFICATE_WARN_DAYS = 21;

    /**
     * The HTTPS certificate is about to lapse.
     *
     * certbot renews it every sixty days, and when it cannot — the
     * challenge path missing from nginx, a firewall, an expired account —
     * it fails quietly and the site works right up until the day it does
     * not. Twenty-one days is a renewal that has already been missed at
     * least once, which is the moment somebody should look, not the
     * morning the phones stop connecting.
     *
     * Read from the file, not fetched over the network: the server asking
     * itself through Arvan would be reading the CDN's certificate.
     */
    private function certificateRunningOut(): array
    {
        $path = (string) config('bakery.tls_certificate');

        if ($path === '') {
            return [];
        }

        $parsed = is_readable($path)
            ? @openssl_x509_parse((string) file_get_contents($path))
            : false;
        $expires = is_array($parsed) ? ($parsed['validTo_time_t'] ?? null) : null;

        // Nothing readable, or something that is not a certificate. Silence
        // is right on a machine that has no certbot at all — every
        // developer's — and wrong on the shop's server, where it would
        // read exactly like a healthy certificate. certbot's own directory
        // is what tells the two apart.
        if (! is_int($expires)) {
            return $this->certificateNotWhereItShouldBe($path);
        }

        $left = (int) floor(($expires - now()->getTimestamp()) / 86400);

        if ($left > self::CERTIFICATE_WARN_DAYS) {
            return [];
        }

        $expired = $left < 0;

        return [new SystemIssue(
            key: 'certificate-running-out',
            severity: $left <= 7 ? SystemIssue::CRITICAL : SystemIssue::WARNING,
            title: $expired
                ? 'گواهی HTTPS منقضی شده'
                : 'گواهی HTTPS تا '.$left.' روز دیگر تمام می‌شود',
            detail: 'تاریخ انقضا: '.AppCalendar::date(Carbon::createFromTimestamp($expires)).'.'
                .($expired
                    ? ' الان آدرس https:// مغازه برای گوشی‌ها و مرورگرها خطا می‌دهد.'
                    : ' تمدید خودکار باید سی روز مانده انجام می‌شد و نشده.'),
            cause: 'certbot نتوانسته گواهی را تمدید کند — معمولاً چون مسیر'
                .' /.well-known/acme-challenge/ در nginx نیست، یا پورت ۸۰ از'
                .' بیرون بسته است.',
            suggestion: 'روی سرور: sudo certbot renew --dry-run — خطایش می‌گوید'
                .' چه چیزی جلوی تمدید را گرفته. بعد از رفع، sudo certbot renew.',
            url: null,
            urlLabel: null,
            magnitude: (float) max(0, self::CERTIFICATE_WARN_DAYS - $left),
        )];
    }

    /** How far back twins are looked for. Older ones are in a closed month. */
    public const DUPLICATE_PURCHASE_DAYS = 60;

    /**
     * Two invoices from the same mill, on the same day, for the same money.
     *
     * The API refuses the second one now; these are the ones that got in
     * before it did, or came through the panel. Each pair is one line with
     * the later invoice linked, because that is the one to delete — and
     * deleting it gives the sacks and the money back on its own.
     *
     * Two queries whatever the size of the shop: one for the groups, one
     * for the rows in them.
     */
    private function purchasesFiledTwice(): array
    {
        $since = now()->subDays(self::DUPLICATE_PURCHASE_DAYS)->toDateString();

        $groups = Purchase::query()
            ->select('supplier_id', 'purchased_on', 'amount')
            ->where('purchased_on', '>=', $since)
            ->where('amount', '>', 0)
            ->groupBy('supplier_id', 'purchased_on', 'amount')
            ->havingRaw('COUNT(*) > 1')
            ->get();

        if ($groups->isEmpty()) {
            return [];
        }

        $rows = Purchase::query()
            ->with('supplier')
            ->where('purchased_on', '>=', $since)
            ->where(function ($q) use ($groups) {
                foreach ($groups as $g) {
                    $q->orWhere(fn ($w) => $w
                        ->where('supplier_id', $g->supplier_id)
                        ->whereDate('purchased_on', $g->purchased_on)
                        ->where('amount', $g->amount));
                }
            })
            ->orderBy('id')
            ->get()
            ->groupBy(fn (Purchase $p) => $p->supplier_id.'|'.$p->purchased_on->toDateString().'|'.$p->amount);

        $issues = [];

        foreach ($rows as $pair) {
            $first = $pair->first();
            $later = $pair->last();

            $issues[] = new SystemIssue(
                key: 'duplicate-purchase-'.$later->id,
                severity: SystemIssue::WARNING,
                title: 'خرید از '.($first->supplier?->name ?? 'تأمین‌کننده').' '
                    .$pair->count().' بار ثبت شده',
                detail: AppCalendar::date($first->purchased_on).'، هر بار '
                    .Money::format((float) $first->amount).' — فاکتورهای #'
                    .$pair->pluck('id')->implode('، #').'.',
                cause: 'یک فاکتور دو بار وارد شده — معمولاً یک بار سر بار و یک بار'
                    .' از روی کاغذ. انبار و بدهی تأمین‌کننده هر دو دو برابر خوانده‌اند.',
                suggestion: 'اگر واقعاً یک خرید بوده، فاکتور دوم را حذف کنید؛ حذف،'
                    .' کیسه‌ها و پول را خودش برمی‌گرداند. اگر واقعاً دو بار خریده‌اید،'
                    .' در یادداشتِ یکی بنویسید تا دوباره پرسیده نشود.',
                url: '/admin/purchases/'.$later->id.'/edit',
                urlLabel: 'فاکتور دوم',
                magnitude: (float) $first->amount,
            );
        }

        return $issues;
    }

    /**
     * The configured certificate is missing or unreadable on a server that
     * plainly has certbot.
     *
     * The usual cause is a renewal that opened a new lineage — certbot
     * writes `example.com-0001` rather than overwriting when the old
     * configuration is in the way — and the shop then serves the old
     * certificate until it lapses, while this check reads a path nothing
     * writes to any more.
     *
     * @return array<int, SystemIssue>
     */
    private function certificateNotWhereItShouldBe(string $path): array
    {
        // Two levels up from .../live/<name>/fullchain.pem — and it has to
        // actually be that. Accepting any directory two levels up made
        // every developer's /tmp/whatever.pem into «certbot is here», and
        // the warning listed the contents of /tmp back at them.
        $live = dirname($path, 2);

        if (basename($live) !== 'live' || ! is_dir($live) || ! is_readable($live)) {
            return [];
        }

        $names = array_values(array_filter(
            scandir($live) ?: [],
            fn ($entry) => ! in_array($entry, ['.', '..', 'README'], true)
                && is_dir($live.'/'.$entry),
        ));

        // An empty live directory is certbot installed and managing
        // nothing — a fresh server, or one whose certificates were
        // removed. There is no other name to point at, so there is
        // nothing useful to say.
        if ($names === []) {
            return [];
        }

        return [new SystemIssue(
            key: 'certificate-not-found',
            severity: SystemIssue::WARNING,
            title: 'گواهی HTTPS آنجا که باید باشد نیست',
            detail: 'مسیر تنظیم‌شده: '.$path
                .' — ولی آنچه هست: '.implode('، ', $names).'.',
            cause: 'معمولاً تمدید، گواهی را زیر نام تازه‌ای نوشته (مثل'
                .' name-0001) و این مسیر دیگر به‌روز نمی‌شود. تا وقتی این'
                .' درست نشود، هشدارِ «نزدیک انقضا» هم هیچ‌وقت داده نمی‌شود:'
                .' سیستم فایلی را می‌خواند که کسی دیگر عوضش نمی‌کند.',
            suggestion: 'روی سرور «sudo certbot certificates» بزنید تا نام'
                .' درست را ببینید، بعد BAKERY_TLS_CERTIFICATE را در .env'
                .' همان بگذارید — و تنظیمات nginx را هم با همان نام یکی کنید.',
            url: null,
            urlLabel: null,
            magnitude: 0.0,
        )];
    }

    /** How long a till may go uncounted before it is worth saying. */
    public const COUNT_OVERDUE_DAYS = 14;

    /**
     * Nobody has counted the notes in a fortnight.
     *
     * The ledger cannot find its own errors: change given from the drawer,
     * a sale typed at the wrong price, a handover half remembered — each
     * leaves both sides agreeing about a figure that is not what is in the
     * till. Only counting finds those, and only counting soon enough that
     * somebody still remembers the day.
     *
     * Silent on a shop that has never counted and holds nothing, and on
     * one with no till flagged — that shop is told about the till itself,
     * above, and two lines about the same missing thing is nagging.
     */
    private function drawerNotCounted(): array
    {
        $till = BankAccount::cashBox();

        if (! $till) {
            return [];
        }

        $held = round((float) $till->balance, 2);

        if ($held <= 0) {
            return [];
        }

        $last = CashCount::where('bank_account_id', $till->id)->latest('counted_at')->first();
        $days = $last
            ? (int) $last->counted_at->startOfDay()->diffInDays(now()->startOfDay())
            : null;

        if ($days !== null && $days < self::COUNT_OVERDUE_DAYS) {
            return [];
        }

        return [new SystemIssue(
            key: 'drawer-not-counted',
            severity: SystemIssue::INFO,
            title: $last === null
                ? 'صندوق تا حالا شمرده نشده'
                : $days.' روز است صندوق شمرده نشده',
            detail: 'دفتر می‌گوید '.Money::format($held).' در صندوق است'
                .($last === null
                    ? ' — ولی هیچ‌وقت با پول واقعی کشو مقایسه نشده.'
                    : '. آخرین شمارش: '.AppCalendar::date($last->counted_at).'.'),
            cause: 'دفتر خطای خودش را پیدا نمی‌کند: پول خردی که از همان کشو'
                .' داده می‌شود، فروشی که با قیمت اشتباه ثبت شده، تحویلی که'
                .' نصفه یادت مانده — هر کدام دو طرف دفتر را با هم جور'
                .' می‌گذارد و با کشو نه.',
            suggestion: 'یک بار پول کشو را بشمارید و در «شمارش صندوق» وارد'
                .' کنید. اختلافی که همان شب دیده شود سؤالی است که هنوز جواب'
                .' دارد؛ همان اختلاف آخر ماه فقط یک عدد است.',
            url: '/admin/cash-counts',
            urlLabel: 'شمارش صندوق',
            magnitude: $held,
        )];
    }

    /**
     * چند روز است آرد مصرف می‌شود و هیچ خریدی ثبت نشده.
     *
     * ۱۴۰۵/۰۶/۲۳ انبار شمرده شد و دفتر ۸ کیسه کم داشت. نگاه به دفتر آرد
     * نشان داد این بار اول نبوده: پنج بار موجودی دستی بالا برده شده بود،
     * جمعاً ۲۳۶ کیسه — و هر پنج بار در یک جهت. در برابر ۵۵۷ کیسه خرید
     * ثبت‌شدهٔ کل تاریخ مغازه، یعنی حدود یک‌سوم آردی که آمده هیچ‌وقت
     * به‌عنوان خرید وارد نشده.
     *
     * اصلاح موجودی این را حل نمی‌کند، پنهانش می‌کند. خریدی که ثبت نشود سه
     * عدد را هم‌زمان دروغ می‌گوید: موجودی انبار، بدهی به کارخانه، و بهای
     * تمام‌شدهٔ نان. دو تای آخر با شمردن انبار هم پیدا نمی‌شوند.
     *
     * سنجه، مصرف است نه تقویم: مغازه‌ای که این هفته خمیر نزده، دلیلی
     * ندارد خرید ثبت کرده باشد.
     */
    public const PURCHASE_GAP_DAYS = 12;

    public const PURCHASE_GAP_LOUD_DAYS = 25;

    private function flourArrivingUnrecorded(): array
    {
        $flour = InventoryItem::ofKey(InventoryItem::FLOUR);

        if (! $flour) {
            return [];
        }

        $since = now()->subDays(self::PURCHASE_GAP_DAYS);

        // یک کوئری برای هر دو سؤال، نه دو تا.
        //
        // این اسکنر هر بار که صفحهٔ «امروز» باز می‌شود اجرا می‌شود و یک
        // تست نگه می‌داردش که تعدادش با بزرگ‌تر شدن مغازه بالا نرود. دو
        // پرسش جدا از یک جدول، همان دو کوئری است که آن تست برای پیدا
        // کردنش نوشته شده.
        $row = InventoryMovement::query()
            ->where('inventory_item_id', $flour->getKey())
            ->selectRaw(
                'SUM(CASE WHEN direction = ? AND reason IN (?, ?) AND created_at >= ?'
                .' THEN quantity ELSE 0 END) AS used_kg,'
                .' MAX(CASE WHEN reason = ? THEN created_at END) AS last_purchase_at',
                ['out', 'production', 'flour_sale', $since, 'purchase'],
            )
            ->first();

        $usedKg = (float) ($row->used_kg ?? 0);

        // مصرف، یعنی مغازه کار کرده. بدون این، مغازه‌ای که تعطیل بوده هم
        // هر روز یادآوری می‌گرفت.
        if ($usedKg <= 0) {
            return [];
        }

        $lastPurchaseAt = $row->last_purchase_at
            ? Carbon::parse($row->last_purchase_at)
            : null;

        if ($lastPurchaseAt && $lastPurchaseAt->gt($since)) {
            return [];
        }

        $days = $lastPurchaseAt
            ? (int) $lastPurchaseAt->startOfDay()->diffInDays(now()->startOfDay())
            : null;

        $bag = (float) (CurrentBakery::get()?->flour_bag_weight_kg ?: 40);
        $usedBags = $bag > 0 ? $usedKg / $bag : 0;

        return [new SystemIssue(
            key: 'flour-purchase-gap',
            severity: $days === null || $days >= self::PURCHASE_GAP_LOUD_DAYS
                ? SystemIssue::WARNING
                : SystemIssue::INFO,
            title: $days === null
                ? 'هیچ خرید آردی ثبت نشده'
                : $days.' روز است خرید آرد ثبت نشده',
            detail: 'در '.self::PURCHASE_GAP_DAYS.' روز گذشته حدود '
                .number_format($usedBags, 1).' کیسه آرد مصرف شده'
                .($days === null
                    ? ' و هیچ خریدی در دفتر نیست.'
                    : '. آخرین خرید ثبت‌شده: '
                        .AppCalendar::date($lastPurchaseAt).'.'),
            cause: 'آرد بدون ثبت فاکتور وارد انبار شده — تحویلی که گرفته شده'
                .' و در سیستم وارد نشده.',
            suggestion: 'فاکتورهای ثبت‌نشده را وارد کنید. اصلاح موجودی انبار'
                .' این را درست نمی‌کند: خریدی که ثبت نشود، هم بدهی به'
                .' کارخانه را کمتر نشان می‌دهد هم بهای تمام‌شدهٔ نان را، و'
                .' آن دو با شمردن انبار پیدا نمی‌شوند.',
            url: '/admin/purchases',
            urlLabel: 'فاکتورهای خرید',
            magnitude: $usedBags,
        )];
    }

    /**
     * How long an unpaid credit sale may sit before the morning page says
     * so, and how long before it says so loudly.
     *
     * The debts screen already calls thirty days overdue, and thirty days
     * is ordinary here: the schools settle on their own month. Sixty is
     * late, and by four months a debt is usually not going to be paid
     * without somebody going and asking.
     */
    public const DEBT_STALE_DAYS = 60;

    public const DEBT_LOST_DAYS = 120;

    /**
     * A school or office whose oldest unpaid bread has been waiting.
     *
     * Everything else somebody is owed is watched from this page — the
     * cash a seller is holding, a partner's flour, a loan instalment
     * coming due. Money owed by the buyers was not, and it is the one
     * that goes quiet on its own: a debt list is a screen somebody has to
     * decide to open, and nobody opens it to look for bad news.
     *
     * One line per customer, because chasing a debt is a conversation
     * with one school about one number rather than about nine receipts.
     */
    private function debtsGoingStale(): array
    {
        $sales = Sale::query()
            ->outstanding()
            ->whereNotNull('customer_id')
            ->with('customer:id,name,phone')
            ->get()
            ->groupBy('customer_id');

        $issues = [];

        foreach ($sales as $customerId => $lines) {
            $oldest = $lines->min('created_at');
            $days = (int) $oldest->startOfDay()->diffInDays(now()->startOfDay());

            if ($days < self::DEBT_STALE_DAYS) {
                continue;
            }

            $amount = round((float) $lines->sum('amount'), 2);
            $customer = $lines->first()->customer;
            $name = $customer?->name ?? 'مشتری';
            $lost = $days >= self::DEBT_LOST_DAYS;

            $issues[] = new SystemIssue(
                key: "customer-debt-stale-{$customerId}",
                severity: $lost ? SystemIssue::WARNING : SystemIssue::INFO,
                title: $name.' '.$days.' روز است تسویه نکرده',
                detail: Money::format($amount).' در '.$lines->count()
                    .' فاکتور، قدیمی‌ترینش '.AppCalendar::date($oldest).'.',
                cause: $lost
                    ? 'نسیه‌ای که چهار ماه بماند معمولاً بدون رفتن و خواستن'
                        .' وصول نمی‌شود — و هرچه بیشتر بماند، سخت‌تر.'
                    : 'نسیه‌ای که از ماه خودش گذشته باشد، خودش وصول نمی‌شود.',
                suggestion: 'با '.$name.' تماس بگیرید'
                    .($customer?->phone ? ' — '.$customer->phone : ' (شمارهٔ تماسش در سیستم نیست)')
                    .'. وقتی پرداخت شد، در «مشتریان» تسویه‌اش کنید تا از'
                    .' این فهرست برود.',
                // The debts table lives on the customers page — there is
                // no page of its own, and a link to one that does not
                // exist is the silent kind of broken.
                url: '/admin/customers',
                urlLabel: 'مشتریان و طلب‌ها',
                magnitude: $amount,
            );
        }

        return $issues;
    }
}
