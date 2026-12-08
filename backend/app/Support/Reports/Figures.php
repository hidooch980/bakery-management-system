<?php

namespace App\Support\Reports;

use App\Models\Attendance;
use App\Models\ChaneEntry;
use App\Models\DoughEntry;
use App\Models\Expense;
use App\Models\Holiday;
use App\Models\SalaryPayment;
use App\Models\Sale;
use App\Models\User;
use App\Models\WorkStart;
use App\Support\DoughFormula;
use App\Support\Ledger;
use App\Support\PeriodBuckets;
use Illuminate\Support\Carbon;

/**
 * پرسش‌های مشترکی که چند گزارش و پیام بله از داده می‌پرسند، یک‌جا.
 *
 * همه به تومانِ ذخیره‌شده‌اند؛ تبدیل به ریال کار Fa و Cell است.
 */
final class Figures
{
    /** نان به نوع فروش: تعداد، مبلغ و کسریِ ثبت‌شده روی همان ردیف‌ها. */
    public static function salesByType(Carbon $from, Carbon $to, ?int $userId = null): array
    {
        $rows = Sale::query()
            ->whereBetween('created_at', [$from, $to])
            ->when($userId, fn ($q) => $q->where('user_id', $userId))
            ->selectRaw('payment_type, sum(bread_count) loaves, sum(amount) amount, sum(shortfall_count) short')
            ->groupBy('payment_type')
            ->toBase()
            ->get();

        $out = [];
        foreach (Sale::PAYMENT_LABELS as $type => $label) {
            $row = $rows->firstWhere('payment_type', $type);
            $out[$type] = [
                'label' => $label,
                'loaves' => (int) ($row->loaves ?? 0),
                'amount' => round((float) ($row->amount ?? 0), 2),
                'short' => (int) ($row->short ?? 0),
            ];
        }

        return $out;
    }

    /** نانِ کسری: ردیف‌های «کسری» به‌علاوهٔ کسریِ ثبت‌شده روی بقیهٔ ردیف‌ها. */
    public static function shortfallLoaves(array $byType): int
    {
        $total = $byType['shortfall']['loaves'] ?? 0;
        foreach ($byType as $type => $row) {
            if ($type !== 'shortfall') {
                $total += $row['short'];
            }
        }

        return (int) $total;
    }

    public static function totalLoaves(array $byType): int
    {
        return (int) array_sum(array_column($byType, 'loaves'));
    }

    /**
     * خمیر و چانه: کیسهٔ خمیرشده، چانهٔ معادل (نانینو با وزن خودش به
     * چانهٔ معمولی تبدیل می‌شود، مثل بازده کارکنان) و چانه در هر کیسه
     * در برابر فرمول نانوایی.
     */
    public static function production(Carbon $from, Carbon $to): array
    {
        $formula = DoughFormula::fromBakery();
        $bags = (float) DoughEntry::query()->whereBetween('created_at', [$from, $to])->sum('bag_count');
        $batches = (int) DoughEntry::query()->whereBetween('created_at', [$from, $to])->count();
        $chane = ChaneEntry::query()->whereBetween('created_at', [$from, $to])
            ->selectRaw('coalesce(sum(chane_count),0) c, coalesce(sum(nanino_weight_kg),0) n')
            ->toBase()->first();

        $normalWeight = (float) ($formula->normalChaneWeightKg ?? 0);
        $equivalent = (float) $chane->c + ($normalWeight > 0 ? (float) $chane->n / $normalWeight : 0);
        $expected = (float) ($formula->normalChaneCount(1) ?: 0);
        $perBag = $bags > 0 ? round($equivalent / $bags, 1) : null;

        return [
            'bags' => round($bags, 2),
            'batches' => $batches,
            'chane' => (int) round($equivalent),
            'per_bag' => $perBag,
            'expected' => $expected,
            'ratio' => ($perBag !== null && $expected > 0) ? round($perBag / $expected * 100, 1) : null,
            // چانه‌ای که باید با فرمول درمی‌آمد و نیامد.
            'missing_chane' => ($expected > 0 && $bags > 0) ? (int) max(0, round($expected * $bags - $equivalent)) : null,
        ];
    }

    /** ستون‌های دوره، با برچسب فارسی. */
    public static function buckets(Carbon $from, Carbon $to, string $granularity): array
    {
        return array_map(fn (array $b) => $b + ['label_fa' => Fa::digits($b['label'])],
            PeriodBuckets::build($from, $to, $granularity));
    }

    /** هزینهٔ ثبت‌شده به دسته (بدون برداشت مالک، که هزینهٔ نانوایی نیست). */
    public static function expensesByCategory(Carbon $from, Carbon $to): array
    {
        return Expense::query()
            ->whereBetween('spent_on', [$from->toDateString(), $to->toDateString()])
            ->selectRaw('category, sum(amount) total, count(*) n')
            ->groupBy('category')
            ->toBase()->get()
            ->mapWithKeys(fn ($r) => [$r->category => ['total' => round((float) $r->total, 2), 'count' => (int) $r->n]])
            ->all();
    }

    /**
     * کارکنانی که گزارش کارکنان و بله دربارهٔ‌شان حرف می‌زنند: فعال‌ها، به‌علاوهٔ
     * هر کسی که در این بازه حضور یا حقوق داشته.
     */
    public static function staff(Carbon $from, Carbon $to)
    {
        $ids = Attendance::query()->whereBetween('date', [$from->toDateString(), $to->toDateString()])->pluck('user_id')
            ->merge(SalaryPayment::query()->whereBetween('period_start', [$from->toDateString(), $to->toDateString()])->pluck('user_id'))
            ->unique()->all();

        return User::query()
            ->where(fn ($q) => $q->where('is_active', true)->orWhereIn('id', $ids))
            ->with('roles')
            ->orderBy('id')
            ->get()
            ->filter(fn (User $u) => $u->roles->isNotEmpty());
    }

    public static function isOwner(User $user): bool
    {
        return $user->hasRole('admin');
    }

    /** روزهای کاری بازه: همهٔ روزها منهای تعطیلی‌های ثبت‌شدهٔ نانوایی. */
    public static function workingDays(Carbon $from, Carbon $to): array
    {
        $end = $to->isFuture() ? now()->endOfDay() : $to;
        $days = $end->lt($from) ? 0 : (int) $from->copy()->startOfDay()->diffInDays($end->copy()->startOfDay()) + 1;
        $holidays = $days > 0 ? Holiday::query()
            ->whereBetween('date', [$from->toDateString(), $end->toDateString()])
            ->distinct()->count('date') : 0;

        return ['days' => $days, 'holidays' => $holidays, 'working' => max(0, $days - $holidays)];
    }

    /** حضور یک روز: چه کسانی آمدند، کی، و چه کسانی ثبت حضور نداشتند. */
    public static function attendanceOn(Carbon $day): array
    {
        $records = Attendance::query()->with('user:id,name')
            ->whereDate('date', $day->toDateString())
            ->orderBy('checked_in_at')->get();

        $present = $records->map(fn (Attendance $a) => [
            'name' => $a->user?->name ?? '—',
            'in' => $a->checked_in_at ? Carbon::parse($a->checked_in_at)->format('H:i') : null,
            'out' => $a->checked_out_at ? Carbon::parse($a->checked_out_at)->format('H:i') : null,
        ])->all();

        $presentIds = $records->pluck('user_id')->all();
        $absent = User::query()->where('is_active', true)->with('roles')->get()
            ->filter(fn (User $u) => $u->roles->isNotEmpty() && ! $u->hasRole('admin') && ! in_array($u->id, $presentIds, true))
            ->pluck('name')->values()->all();

        $late = WorkStart::query()->with('user:id,name')
            ->whereDate('date', $day->toDateString())->where('is_late', true)->get()
            ->map(fn (WorkStart $w) => [
                'name' => $w->user?->name ?? '—',
                'type' => WorkStart::TYPES[$w->type] ?? $w->type,
                'minutes' => (int) $w->late_minutes,
            ])->all();

        return compact('present', 'absent', 'late');
    }

    /** هزینه‌ها همان تعریف Ledger: ثبت‌شده + حقوق پرداختی + فاکتور خرید. */
    public static function money(Carbon $from, Carbon $to): array
    {
        $income = Ledger::incomeBreakdown($from, $to);
        $recorded = Ledger::recordedExpenses($from, $to);
        $wages = Ledger::paidSalaries($from, $to);
        $purchases = Ledger::purchases($from, $to);
        $expenses = round($recorded + $wages + $purchases, 2);

        return [
            'income' => $income['total'],
            'bread' => $income['bread'],
            'flour' => $income['flour'],
            'other' => $income['other'],
            'recorded' => $recorded,
            'wages' => $wages,
            'purchases' => $purchases,
            'expenses' => $expenses,
            'profit' => round($income['total'] - $expenses, 2),
            'owner_drawing' => Ledger::ownerDrawings($from, $to),
        ];
    }

    /**
     * حقوقِ مربوط به ماهِ کار (بر پایهٔ شروع دورهٔ فیش)، در برابر حقوقِ
     * پرداخت‌شده در این بازه. هر دو نشان داده می‌شوند؛ کدام مبنای سود باشد
     * تصمیم مالک است.
     */
    public static function wagesAccrued(Carbon $from, Carbon $to): float
    {
        return round((float) SalaryPayment::query()
            ->whereBetween('period_start', [$from->toDateString(), $to->toDateString()])
            ->sum('net_amount'), 2);
    }
}
