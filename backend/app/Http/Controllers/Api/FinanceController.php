<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Expense;
use App\Models\Income;
use App\Models\MonthlyBudget;
use App\Models\Sale;
use App\Support\AppCalendar;
use App\Support\CurrentBakery;
use App\Support\FinancePnl;
use App\Support\Jalali;
use App\Support\Money;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\Rule;
use Illuminate\Http\Response;

/**
 * موج مالی صف: سود و زیان، شبیه‌ساز قیمت، بودجهٔ ماهانه، جستجوی سند،
 * مقایسهٔ ماه و شیفت، خروجی حسابدار و کلید کارت‌به‌کارت.
 */
class FinanceController extends Controller
{
    use ApiResponse;

    public function pnl(Request $request): JsonResponse
    {
        $data = $request->validate([
            'period' => ['nullable', Rule::in(['day', 'week', 'month'])],
        ]);
        $period = $data['period'] ?? 'month';

        $result = Cache::remember(
            'finance-pnl:'.CurrentBakery::id().':'.$period.':'.today()->toDateString(),
            60,
            fn () => FinancePnl::forPeriod($period),
        );

        return $this->success($result);
    }

    public function simulate(Request $request): JsonResponse
    {
        $data = $request->validate([
            'bread_price' => ['required', 'numeric', 'min:0'],
            'flour_bag_price' => ['required', 'numeric', 'min:0'],
        ], [
            'bread_price.required' => 'قیمت نان لازم است.',
            'flour_bag_price.required' => 'قیمت کیسهٔ آرد لازم است.',
        ]);

        return $this->success(FinancePnl::simulate(
            Money::toToman((float) $data['bread_price']),
            Money::toToman((float) $data['flour_bag_price']),
        ));
    }

    public function budget(): JsonResponse
    {
        return $this->success(FinancePnl::budgetStatus() ?? [
            'month_start' => Jalali::currentMonthRange()[0]->toDateString(),
            'month_label' => Jalali::monthLabel(Jalali::currentMonthRange()[0]),
            'budgets' => [],
            'overrun' => false,
        ]);
    }

    public function storeBudget(Request $request): JsonResponse
    {
        $data = $request->validate([
            'amount' => ['required', 'numeric', 'min:0'],
            'category' => ['nullable', Rule::in(array_keys(Expense::CATEGORIES))],
            'month_start' => ['nullable', 'string', 'max:20'],
        ]);
        $monthStart = isset($data['month_start'])
            ? Jalali::parseFlexible($data['month_start'])
            : Jalali::currentMonthRange()[0];
        if ($monthStart === null) {
            return $this->error('تاریخ ماه معتبر نیست.', 422);
        }
        // بودجه روی آغاز ماه شمسی می‌نشیند، هر روزی از ماه که گفته شود.
        $monthStart = Jalali::monthRangeFor($monthStart)[0];

        $budget = MonthlyBudget::query()->updateOrCreate(
            ['month_start' => $monthStart->toDateString(), 'category' => $data['category'] ?? null],
            ['amount' => Money::toToman((float) $data['amount']), 'created_by' => $request->user()->id],
        );

        return $this->success([
            'id' => $budget->id,
            'month_start' => $budget->month_start->toDateString(),
            'category' => $budget->category,
            'amount' => round((float) $budget->amount, 2),
            'status' => FinancePnl::budgetStatus(),
        ], 'بودجه ثبت شد.', 201);
    }

    /** جستجو و فیلتر سند مالی: نام، مبلغ، بازه، نوع. */
    public function search(Request $request): JsonResponse
    {
        $data = $request->validate([
            'q' => ['nullable', 'string', 'max:100'],
            'type' => ['nullable', Rule::in(['expense', 'income', 'sale'])],
            'min_amount' => ['nullable', 'numeric', 'min:0'],
            'max_amount' => ['nullable', 'numeric', 'min:0'],
            'from' => ['nullable', 'string', 'max:20'],
            'to' => ['nullable', 'string', 'max:20'],
        ]);
        $from = isset($data['from']) ? Jalali::parseFlexible($data['from']) : null;
        $to = isset($data['to']) ? Jalali::parseFlexible($data['to']) : null;
        $q = $data['q'] ?? null;
        $min = isset($data['min_amount']) ? Money::toToman((float) $data['min_amount']) : null;
        $max = isset($data['max_amount']) ? Money::toToman((float) $data['max_amount']) : null;
        $type = $data['type'] ?? null;

        $rows = collect();
        if ($type === null || $type === 'expense') {
            $rows = $rows->concat(Expense::query()
                ->when($q, fn ($w) => $w->where(fn ($x) => $x->where('title', 'like', "%{$q}%")
                    ->orWhere('note', 'like', "%{$q}%")))
                ->when($min !== null, fn ($w) => $w->where('amount', '>=', $min))
                ->when($max !== null, fn ($w) => $w->where('amount', '<=', $max))
                ->when($from, fn ($w) => $w->whereDate('spent_on', '>=', $from->toDateString()))
                ->when($to, fn ($w) => $w->whereDate('spent_on', '<=', $to->toDateString()))
                ->latest('spent_on')->limit(100)->get()
                ->map(fn (Expense $e) => [
                    'type' => 'expense', 'id' => $e->id, 'title' => $e->title,
                    'category' => $e->category, 'amount' => round((float) $e->amount, 2),
                    'amount_formatted' => Money::format($e->amount),
                    'date' => $e->spent_on?->toDateString(),
                    'date_display' => AppCalendar::date($e->spent_on),
                    'receipt_photo_path' => $e->receipt_photo_path,
                ]));
        }
        if ($type === null || $type === 'income') {
            $rows = $rows->concat(Income::query()
                ->when($q, fn ($w) => $w->where(fn ($x) => $x->where('title', 'like', "%{$q}%")
                    ->orWhere('note', 'like', "%{$q}%")))
                ->when($min !== null, fn ($w) => $w->where('amount', '>=', $min))
                ->when($max !== null, fn ($w) => $w->where('amount', '<=', $max))
                ->when($from, fn ($w) => $w->whereDate('received_on', '>=', $from->toDateString()))
                ->when($to, fn ($w) => $w->whereDate('received_on', '<=', $to->toDateString()))
                ->latest('received_on')->limit(100)->get()
                ->map(fn (Income $i) => [
                    'type' => 'income', 'id' => $i->id, 'title' => $i->title,
                    'category' => $i->category, 'amount' => round((float) $i->amount, 2),
                    'amount_formatted' => Money::format($i->amount),
                    'date' => $i->received_on?->toDateString(),
                    'date_display' => AppCalendar::date($i->received_on),
                ]));
        }
        if ($type === null || $type === 'sale') {
            $rows = $rows->concat(Sale::query()->with('customer:id,name')
                ->when($q, fn ($w) => $w->where(fn ($x) => $x->where('note', 'like', "%{$q}%")
                    ->orWhereHas('customer', fn ($c) => $c->where('name', 'like', "%{$q}%"))))
                ->when($min !== null, fn ($w) => $w->where('amount', '>=', $min))
                ->when($max !== null, fn ($w) => $w->where('amount', '<=', $max))
                ->when($from, fn ($w) => $w->where('created_at', '>=', $from->startOfDay()))
                ->when($to, fn ($w) => $w->where('created_at', '<=', $to->endOfDay()))
                ->latest()->limit(100)->get()
                ->map(fn (Sale $s) => [
                    'type' => 'sale', 'id' => $s->id,
                    'title' => $s->customer?->name ?? (Sale::PAYMENT_LABELS[$s->payment_type] ?? $s->payment_type),
                    'category' => $s->payment_type, 'amount' => round((float) $s->amount, 2),
                    'amount_formatted' => Money::format($s->amount),
                    'date' => $s->created_at->toDateString(),
                    'date_display' => AppCalendar::date($s->created_at),
                    'paid_stamp' => $s->settled_on !== null ? 'پرداخت شد' : null,
                ]));
        }

        return $this->success([
            'rows' => $rows->sortByDesc('date')->values(),
            'currency' => Money::currency(),
        ]);
    }

    /** مقایسهٔ مالی ماه‌ها و شیفت‌ها (صبح/عصر بر اساس ساعت ثبت فروش). */
    public function compare(Request $request): JsonResponse
    {
        $months = [];
        $cursor = Jalali::currentMonthRange()[0];
        for ($i = 0; $i < 6; $i++) {
            [$from, $to] = Jalali::monthRangeFor($cursor);
            $to = $to->isFuture() ? today()->endOfDay() : $to;
            $months[] = [
                'month_label' => Jalali::monthLabel($from),
                'from' => $from->toDateString(),
                'to' => $to->toDateString(),
                'revenue' => round(\App\Support\Ledger::totalIncome($from, $to), 2),
                'expenses' => round(\App\Support\Ledger::totalExpenses($from, $to), 2),
                'net' => round(\App\Support\Ledger::profit($from, $to), 2),
            ];
            $cursor = $from->copy()->subDay();
        }

        $shiftSales = Sale::query()
            ->whereIn('payment_type', FinancePnl::SOLD_TYPES)
            ->whereBetween('created_at', [today()->subDays(29)->startOfDay(), today()->endOfDay()])
            ->get(['bread_count', 'amount', 'created_at']);
        $shifts = ['morning' => ['bread_count' => 0, 'amount' => 0.0, 'transactions' => 0],
            'evening' => ['bread_count' => 0, 'amount' => 0.0, 'transactions' => 0]];
        foreach ($shiftSales as $sale) {
            $key = (int) $sale->created_at->format('G') < 14 ? 'morning' : 'evening';
            $shifts[$key]['bread_count'] += (int) $sale->bread_count;
            $shifts[$key]['amount'] += (float) $sale->amount;
            $shifts[$key]['transactions']++;
        }
        foreach ($shifts as $key => $row) {
            $shifts[$key]['amount'] = round($row['amount'], 2);
        }

        return $this->success([
            'months' => array_reverse($months),
            'shifts_last_30_days' => $shifts,
            'currency' => Money::currency(),
        ]);
    }

    /** خروجی حسابدار: CSV با تاریخ شمسی و مبلغ ویرگول‌دار در ستون جدا. */
    public function exportCsv(Request $request): Response
    {
        $from = Jalali::parseFlexible($request->query('from')) ?? Jalali::currentMonthRange()[0];
        $to = Jalali::parseFlexible($request->query('to')) ?? today();

        $out = fopen('php://temp', 'r+');
        fwrite($out, "\xEF\xBB\xBF"); // تا اکسل فارسی را درست بخواند
        fputcsv($out, ['نوع سند', 'تاریخ شمسی', 'عنوان', 'دسته', 'مبلغ', 'مبلغ ویرگول‌دار', 'توضیح']);
        Expense::query()
            ->whereBetween('spent_on', [$from->toDateString(), $to->toDateString()])
            ->orderBy('spent_on')->each(function (Expense $e) use ($out) {
                fputcsv($out, ['هزینه', Jalali::date($e->spent_on), $e->title,
                    Expense::categoryLabels()[$e->category] ?? $e->category,
                    (float) $e->amount, Money::format($e->amount), $e->note]);
            });
        Income::query()
            ->whereBetween('received_on', [$from->toDateString(), $to->toDateString()])
            ->orderBy('received_on')->each(function (Income $i) use ($out) {
                fputcsv($out, ['درآمد', Jalali::date($i->received_on), $i->title,
                    Income::CATEGORIES[$i->category] ?? $i->category,
                    (float) $i->amount, Money::format($i->amount), $i->note]);
            });
        Sale::query()->with('customer:id,name')
            ->whereBetween('created_at', [$from->startOfDay(), $to->endOfDay()])
            ->orderBy('created_at')->each(function (Sale $s) use ($out) {
                fputcsv($out, ['فروش نان', Jalali::date($s->created_at),
                    $s->customer?->name ?? '', Sale::PAYMENT_LABELS[$s->payment_type] ?? $s->payment_type,
                    (float) $s->amount, Money::format($s->amount), $s->note]);
            });
            rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="bakery-finance-'
                .$from->toDateString().'-'.$to->toDateString().'.csv"',
        ]);
    }

    /** کلید کارت‌به‌کارت خودمان؛ مدیر روشن و خاموش می‌کند. */
    public function cardToCard(): JsonResponse
    {
        return $this->success([
            'enabled' => (bool) (CurrentBakery::get()?->card_to_card_enabled ?? false),
            'note' => 'خاموش یعنی هیچ پیامک بانکی ثبت نمی‌شود.',
        ]);
    }

    public function updateCardToCard(Request $request): JsonResponse
    {
        $data = $request->validate(['enabled' => ['required', 'boolean']]);
        $bakery = CurrentBakery::get();
        $bakery?->update(['card_to_card_enabled' => $data['enabled']]);

        return $this->success(
            ['enabled' => (bool) $data['enabled']],
            $data['enabled'] ? 'کارت‌به‌کارت روشن شد.' : 'کارت‌به‌کارت خاموش شد؛ پیامکی ثبت نمی‌شود.',
        );
    }
}
