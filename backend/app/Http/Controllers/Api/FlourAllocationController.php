<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\ChaneEntry;
use App\Models\FlourAllocation;
use App\Models\FlourAllocationPeriod;
use App\Models\Holiday;
use App\Support\AppCalendar;
use App\Support\DoughFormula;
use App\Support\FlourQuota;
use App\Support\Jalali;
use App\Support\Money;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class FlourAllocationController extends Controller
{
    use ApiResponse;

    public function index(): JsonResponse
    {
        $allocations = FlourAllocation::with('periods')
            ->orderByDesc('month_start')
            ->paginate(12)
            ->through(fn (FlourAllocation $a) => $this->payload($a));

        return $this->success($allocations);
    }

    /** The allocation covering today, with per-period usage. */
    public function current(): JsonResponse
    {
        $allocation = FlourAllocation::forDate(now());

        if (! $allocation) {
            return $this->success(null, 'برای این بازه سهمیه‌ای تعریف نشده است.');
        }

        return $this->success($this->payload($allocation, now()));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'month_start' => ['required', 'string', 'max:20'],
            // Quotas are issued in sacks; the weight is derived from them.
            'total_bags' => ['required', 'numeric', 'min:0'],
            // Flour carried over from earlier periods.
            'carryover_bags' => ['nullable', 'numeric', 'min:0'],
            'carryover_note' => ['nullable', 'string', 'max:255'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);

        $monthStart = Jalali::parseFlexible($data['month_start']);

        if ($monthStart === null) {
            throw ValidationException::withMessages([
                'month_start' => ['تاریخ نامعتبر است. قالب درست: ۱۴۰۵/۰۵/۰۱'],
            ]);
        }

        if (FlourAllocation::whereDate('month_start', $monthStart->toDateString())->exists()) {
            return $this->error('برای این ماه قبلاً سهمیه ثبت شده است.', 409);
        }

        $allocation = FlourAllocation::create([
            'month_start' => $monthStart,
            'month_label' => Jalali::monthLabel($monthStart),
            'total_bags' => $data['total_bags'],
            'carryover_bags' => $data['carryover_bags'] ?? 0,
            'carryover_note' => $data['carryover_note'] ?? null,
            'note' => $data['note'] ?? null,
        ]);

        $allocation->syncPeriods();

        return $this->success($this->payload($allocation->fresh('periods')), 'سهمیه ثبت شد.', 201);
    }

    public function update(Request $request, FlourAllocation $allocation): JsonResponse
    {
        $data = $request->validate([
            'total_bags' => ['sometimes', 'numeric', 'min:0'],
            'carryover_bags' => ['sometimes', 'numeric', 'min:0'],
            'carryover_note' => ['sometimes', 'nullable', 'string', 'max:255'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        $allocation->update($data);

        if (array_key_exists('total_bags', $data)) {
            $allocation->syncPeriods();
        }

        return $this->success($this->payload($allocation->fresh('periods')), 'سهمیه به‌روزرسانی شد.');
    }

    public function destroy(FlourAllocation $allocation): JsonResponse
    {
        $allocation->delete();

        return $this->success(null, 'سهمیه حذف شد.');
    }

    private function payload(FlourAllocation $allocation, $highlightDate = null): array
    {
        $current = $highlightDate ? $allocation->periodFor($highlightDate) : null;
        $balance = FlourQuota::balance();
        $balanceBags = FlourQuota::remainingBags();

        return [
            'id' => $allocation->id,
            'month_start' => $allocation->month_start?->toDateString(),
            'month_label' => $allocation->month_label,
            'total_bags' => (float) $allocation->total_bags,
            'total_kg' => (float) $allocation->total_kg,
            'carryover_bags' => (float) $allocation->carryover_bags,
            'carryover_kg' => (float) $allocation->carryover_kg,
            'carryover_note' => $allocation->carryover_note,
            'available_bags' => $allocation->available_bags,
            'available_kg' => $allocation->available_kg,
            'bag_weight_kg' => DoughFormula::fromBakery()->bagWeightKg,
            'note' => $allocation->note,
            'current_period_number' => $current?->period_number,
            // What the shop may actually still take. Quota rolls forward
            // — period after period, month after month — so the per-period
            // `remaining_kg` below is a fact about that fortnight, not the
            // headroom. Reading it as headroom understates it.
            'carried_balance' => $balance + ['remaining_bags' => $balanceBags],
            'periods' => $allocation->periods->map(fn ($p) => [
                'number' => $p->period_number,
                'label' => $p->label,
                'starts_on' => $p->starts_on?->toDateString(),
                'ends_on' => $p->ends_on?->toDateString(),
                'starts_on_display' => AppCalendar::date($p->starts_on),
                'ends_on_display' => AppCalendar::date($p->ends_on),
                'allocated_kg' => (float) $p->allocated_kg,
                'allocated_bags' => $allocation->bagsForPeriod($p),
                'working_days' => $p->working_days,
                'holiday_days' => $p->holiday_days,
                // سهم هر روز کاری از سهمیه همین دوره، با همان محاسبه پنل.
                'daily_pace_bags' => $this->inBags($p->daily_pace_kg),
                'used_kg' => $p->used_kg,
                'used_bags' => $this->inBags($p->used_kg),
                'remaining_kg' => $p->remaining_kg,
                'remaining_bags' => $this->inBags($p->remaining_kg),
                'usage_percent' => $p->usage_percent,
                'is_over' => $p->is_over,
                // The quota restated as nanino loaves, against what the card
                // reader actually sold. That reader is the only thing the
                // flour is ever measured against — chane counts move with
                // the day's shaping and settle nothing.
                'allocated_bread_count' => $p->allocated_bread_count,
                'card_bread_count' => $p->card_bread_count,
                'bread_remainder' => $p->bread_remainder,
                'card_amount' => $p->card_amount,
                'card_amount_formatted' => $p->card_amount_formatted,
                'is_current' => $current !== null && $current->id === $p->id,
            ]),
            'whole_period' => $this->wholePeriod($allocation, $current),
            // سهمیهٔ ماه در برابر آردی که واقعاً تحویل گرفته شده (خرید آرد در همان ماه شمسی).
            'receipt' => $allocation->receipt(),
            'daily_period' => $current ? $this->dailyPeriod($current, $highlightDate) : null,
        ];
    }

    /** نمای امروز از سهم دوره است؛ دوره یا اعتبار تازه‌ای در دفتر ساخته نمی‌شود. */
    private function dailyPeriod(FlourAllocationPeriod $period, $date): array
    {
        $holiday = Holiday::isHoliday($date);
        $daily = new FlourAllocationPeriod([
            'starts_on' => $date->copy()->startOfDay(),
            'ends_on' => $date->copy()->startOfDay(),
            'allocated_kg' => $holiday ? 0 : $period->daily_pace_kg,
        ]);
        $formula = DoughFormula::fromBakery();
        $allocated = (float) $daily->allocated_kg;
        $used = $daily->used_kg;
        $target = $formula->bagWeightKg > 0
            ? (int) round($allocated / $formula->bagWeightKg * $formula->naninoPerBag) : 0;
        $sold = $daily->card_bread_count;

        return [
            'date' => $date->toDateString(),
            'date_label' => AppCalendar::date($date),
            'period_label' => $period->label,
            'is_holiday' => $holiday,
            'allocated_bags' => $this->inBags($allocated),
            'allocated_kg' => $allocated,
            'used_bags' => $this->inBags($used),
            'used_kg' => $used,
            'remaining_bags' => $this->inBags($allocated - $used),
            'allocated_bread_count' => $target,
            'card_bread_count' => $sold,
            'bread_remainder' => $target - $sold,
            'card_amount_formatted' => $daily->card_amount_formatted,
            // چانه از تولید شمرده می‌شود تا فروش‌های چندردیفی آن را تکرار نکنند.
            'chane_count' => (int) ChaneEntry::whereBetween('created_at', [
                $date->copy()->startOfDay(), $date->copy()->endOfDay(),
            ])->sum('chane_count'),
            'source_note' => 'آمار کل نانوایی؛ فروش کارتخوان ثبت‌شده داخل اپ است، نه دریافت مستقیم از دستگاه.',
            'quota_note' => 'سهم روز کاری از سهمیه دوره است؛ مانده کل انبار و بدهی مالی نیست. معادل نان با ضریب فعلی محاسبه شده است.',
        ];
    }

    /**
     * The three delivery periods added up: 5th to 4th, the shop's own
     * month.
     *
     * The three answer "may I draw more this week"; this one answers "how
     * did the month go", and until now that had to be added up in someone's
     * head off three cards. Shaped exactly like a period so the app can
     * draw it with the same card rather than a second kind of thing.
     *
     * Every figure is summed from the periods rather than recomputed over
     * the window, so the total can never disagree with the cards above it —
     * which is the whole reason for showing it in the same place.
     */
    /**
     * A weight said in sacks, which is the unit the shop counts flour in.
     *
     * Derived here rather than in the app, so the sack size lives in one
     * place. Signed: an overrun reads as negative sacks remaining, which is
     * the honest way round.
     */
    private function inBags(float $kg): float
    {
        $bagWeight = DoughFormula::fromBakery()->bagWeightKg;

        return $bagWeight > 0 ? round($kg / $bagWeight, 2) : 0.0;
    }

    private function wholePeriod(FlourAllocation $allocation, ?FlourAllocationPeriod $current = null): ?array
    {
        $periods = $allocation->periods;

        if ($periods->isEmpty()) {
            return null;
        }

        $first = $periods->sortBy('period_number')->first();
        $last = $periods->sortByDesc('period_number')->first();

        $sum = fn (string $field) => round($periods->sum(fn ($p) => (float) $p->{$field}), 3);

        $allocated = $sum('allocated_kg');
        $used = $sum('used_kg');
        $workingDays = (int) $periods->sum('working_days');

        return [
            'number' => 0,
            'label' => 'کل دوره (۵ تا ۴ ماه بعد)',
            'starts_on' => $first->starts_on?->toDateString(),
            'ends_on' => $last->ends_on?->toDateString(),
            'starts_on_display' => AppCalendar::date($first->starts_on),
            'ends_on_display' => AppCalendar::date($last->ends_on),
            'allocated_kg' => $allocated,
            'working_days' => $workingDays,
            'holiday_days' => (int) $periods->sum('holiday_days'),
            // میانگین ماه از مجموع سهمیه و روزهای کاری است، نه میانگین سه میانگین.
            'daily_pace_bags' => $workingDays > 0 ? $this->inBags($allocated / $workingDays) : 0.0,
            'allocated_bags' => round($periods->sum(fn ($p) => $allocation->bagsForPeriod($p)), 2),
            'used_kg' => $used,
            'used_bags' => $this->inBags($used),
            'remaining_kg' => round($allocated - $used, 3),
            'remaining_bags' => $this->inBags($allocated - $used),
            'usage_percent' => $allocated > 0 ? round($used / $allocated * 100, 1) : 0.0,
            'is_over' => $used > $allocated,
            'allocated_bread_count' => (int) $periods->sum('allocated_bread_count'),
            'card_bread_count' => (int) $periods->sum('card_bread_count'),
            'bread_remainder' => $breadRemainder = (int) $periods->sum('bread_remainder'),
            'status' => $breadRemainder > 0 ? 'remaining' : ($breadRemainder < 0 ? 'over' : 'exact'),
            'breakdown' => $periods->sortBy('period_number')->values()->map(fn ($p) => [
                'number' => $p->period_number,
                'label' => $p->label,
                'allocated_bread_count' => $p->allocated_bread_count,
                'card_bread_count' => $p->card_bread_count,
                'bread_remainder' => $p->bread_remainder,
                'is_current' => $current !== null && $current->id === $p->id,
            ])->all(),
            'card_amount' => round($periods->sum(fn ($p) => (float) $p->card_amount), 2),
            'card_amount_formatted' => Money::format(
                round($periods->sum(fn ($p) => (float) $p->card_amount), 2)
            ),
            // Never the current one: it is the whole window, not the slice
            // the shop is drawing from today.
            'is_current' => false,
        ];
    }
}
