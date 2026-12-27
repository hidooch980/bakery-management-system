<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\DuplicateRecord;
use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\Expense;
use App\Support\BankFeeRecorder;
use App\Support\Jalali;
use App\Support\CurrentBakery;
use App\Support\Money;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ExpenseController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $expenses = Expense::with('user:id,name')
            ->when($request->query('category'), fn ($q, $c) => $q->where('category', $c))
            ->when($request->query('from'), fn ($q, $d) => $q->whereDate('spent_on', '>=', Jalali::parseFlexible($d) ?? $d))
            ->when($request->query('to'), fn ($q, $d) => $q->whereDate('spent_on', '<=', Jalali::parseFlexible($d) ?? $d))
            ->latest('spent_on')
            ->paginate(20)
            ->through(fn (Expense $e) => $this->payload($e));

        return $this->success($expenses);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'category' => ['required', Rule::in(array_keys(Expense::CATEGORIES))],
            'title' => ['required', 'string', 'max:255'],
            'amount' => ['required', 'numeric', 'min:0'],
            'spent_on' => ['nullable', 'string', 'max:20'],
            'covered_month' => ['nullable', 'string', 'max:20'],
            'note' => ['nullable', 'string', 'max:500'],
            'bank_account_id' => ['nullable', 'exists:bank_accounts,id'],
            // Says the money came out of the till instead. Without it the
            // shop's own account is assumed, because that is where the card
            // takings sit and where the shop pays from.
            'paid_in_cash' => ['nullable', 'boolean'],
            // «بله، واقعاً دو بار پرداختیم.» The same cost paid twice in a
            // day happens; the same receipt typed twice is commoner. The
            // first attempt is refused with the twin named, and this is
            // how the second says it was read.
            'force' => ['nullable', 'boolean'],
            // عکس رسید هزینه (گاز، برق، تعمیر، حمل آرد و مانند آن).
            'receipt_photo' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:10240'],
            ...BankFeeRecorder::rules(),
        ]);

        if ($data['category'] !== Expense::BANK_FEE) {
            BankFeeRecorder::assertAllowed(
                $data['bank_fee'] ?? null,
                $this->accountFor($data),
                paidInCash: (bool) ($data['paid_in_cash'] ?? false),
            );
        }

        try {
            $expense = $this->record($request, $data);
        } catch (DuplicateRecord $e) {
            return response()->json([
                'success' => false,
                'message' => 'همین هزینه امروز یک بار ثبت شده: '.$e->twin->describe()
                    .'. اگر واقعاً دو بار پرداخت شده، دوباره با تأیید ثبت کنید.',
                'data' => ['duplicate_of' => $e->twin->getKey()],
            ], 409);
        }

        return $this->success($this->payload($expense), 'هزینه ثبت شد.', 201);
    }

    /**
     * Writes the cost and refuses it in the same transaction.
     *
     * It used to commit the row, look for a twin, and delete the row again
     * when it found one — which left a created-and-deleted pair in the
     * audit trail with the admin's name on both, and let two identical
     * submissions arriving together each find the other and each delete
     * itself, so neither was recorded at all.
     *
     * @param  array<string, mixed>  $data
     */
    private function record(Request $request, array $data): Expense
    {
        return DB::transaction(function () use ($request, $data) {
            $expense = Expense::create([
                'user_id' => $request->user()->id,
                'category' => $data['category'],
                'title' => $data['title'],
                // Typed in whatever unit the shop is set to, stored in Toman.
                // Without this a shop working in Rial had its costs saved ten
                // times over: the figure went in raw and came back out through
                // the display conversion, one zero longer every time it was read.
                'amount' => Money::toToman($data['amount']),
                // Accepts either a Jalali date or a Gregorian one; defaults to today.
                'spent_on' => Jalali::parseFlexible($data['spent_on'] ?? null) ?? now(),
                'covered_month' => $this->parseCoveredMonth($data['covered_month'] ?? null),
                'note' => $data['note'] ?? null,
                // An expense recorded from the app never named an account, so it
                // never came off the bank — the panel defaulted it and the app
                // did not, and the same expense meant two different things
                // depending on where it was typed.
                'bank_account_id' => $this->accountFor($data),
                'receipt_photo_path' => $this->storeReceiptPhoto($request),
            ]);

            if (! ($data['force'] ?? false) && $twin = $expense->twin()) {
                throw new DuplicateRecord($twin);
            }

            // اگر خودِ ردیف کارمزد بانکی نباشد، کارمزد انتقال جداگانه روی همان حساب ثبت می‌شود.
            if ($expense->category !== Expense::BANK_FEE) {
                BankFeeRecorder::record(
                    $data['bank_fee'] ?? null,
                    $request->user()->id,
                    $expense->bank_account_id,
                    $expense->spent_on,
                    'کارمزد بانکی — '.$expense->title,
                    source: $expense,
                );
            }

            return $expense;
        });
    }

    public function update(Request $request, Expense $expense): JsonResponse
    {
        $data = $request->validate([
            // Retired keys are accepted on an edit and refused on a create:
            // a delivery filed as an expense before purchases existed has
            // to stay correctable, and nothing new belongs there.
            'category' => ['sometimes', Rule::in(array_keys(Expense::categoryLabels()))],
            'title' => ['sometimes', 'string', 'max:255'],
            'amount' => ['sometimes', 'numeric', 'min:0'],
            'spent_on' => ['sometimes', 'string', 'max:20'],
            'covered_month' => ['sometimes', 'nullable', 'string', 'max:20'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'bank_account_id' => ['sometimes', 'nullable', 'exists:bank_accounts,id'],
            'receipt_photo' => ['sometimes', 'nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:10240'],
            // دلیل ویرایش سند مالی در رد حسابرسی نوشته می‌شود.
            'edit_reason' => ['sometimes', 'nullable', 'string', 'max:500'],
        ]);

        if (
            isset($data['category'])
            && $data['category'] !== $expense->category
            && $expense->bank_fee_source_type !== null
        ) {
            throw ValidationException::withMessages([
                'category' => ['دستهٔ کارمزد بانکیِ متصل به پرداخت قابل تغییر نیست.'],
            ]);
        }

        if (isset($data['spent_on'])) {
            $data['spent_on'] = Jalali::parseFlexible($data['spent_on']) ?? $expense->spent_on;
        }

        if (array_key_exists('covered_month', $data)) {
            $data['covered_month'] = $this->parseCoveredMonth($data['covered_month']);
        }

        if (isset($data['amount'])) {
            $data['amount'] = Money::toToman($data['amount']);
        }

        unset($data['receipt_photo'], $data['edit_reason']);
        if ($request->hasFile('receipt_photo')) {
            $data['receipt_photo_path'] = $this->storeReceiptPhoto($request);
        }
        $expense->update($data);

        return $this->success($this->payload($expense->fresh()), 'هزینه به‌روزرسانی شد.');
    }

    public function destroy(Expense $expense): JsonResponse
    {
        $expense->delete();

        return $this->success(null, 'هزینه حذف شد.');
    }

    public function categories(): JsonResponse
    {
        return $this->success(
            collect(Expense::CATEGORIES)->map(fn ($label, $value) => [
                'value' => $value,
                'label' => $label,
            ])->values()
        );
    }

    /**
     * Monthly lump-sum insurance tracker (separate from salaries, 2-month lag).
     *
     * Each month's payment covers the insurance from two Jalali months earlier.
     */
    public function insuranceSummary(): JsonResponse
    {
        [$thisStart] = Jalali::currentMonthRange();
        [$oneAgoStart] = Jalali::monthRangeFor($thisStart->copy()->subDay());
        [$dueMonthStart] = Jalali::monthRangeFor($oneAgoStart->copy()->subDay());

        $expenses = Expense::with('user:id,name')
            ->where('category', 'insurance')
            ->whereNotNull('covered_month')
            ->orderByDesc('spent_on')
            ->get();

        $byMonth = [];
        foreach ($expenses as $expense) {
            [$mStart] = Jalali::monthRangeFor($expense->covered_month);
            $key = $mStart->toDateString();
            // Keep the latest payment if more than one row covers the same month.
            if (! isset($byMonth[$key])) {
                $byMonth[$key] = $expense;
            }
        }

        // Start from the earliest recorded covered_month or 6 months before current month.
        $cursor = $thisStart->copy();
        for ($i = 0; $i < 6; $i++) {
            [$cursor] = Jalali::monthRangeFor($cursor->copy()->subDay());
        }

        if ($expenses->isNotEmpty()) {
            $earliest = $expenses->min('covered_month');
            if ($earliest !== null) {
                [$earliestStart] = Jalali::monthRangeFor($earliest);
                if ($earliestStart->lt($cursor)) {
                    $cursor = $earliestStart;
                }
            }
        }

        $months = [];
        $walk = $cursor->copy();
        $guard = 0;
        while ($walk->lte($thisStart) && $guard < 36) {
            [$mStart, $mEnd] = Jalali::monthRangeFor($walk);
            $key = $mStart->toDateString();
            $expense = $byMonth[$key] ?? null;

            if ($expense !== null) {
                $status = 'paid';
                $statusLabel = 'پرداخت‌شده';
            } elseif ($mStart->lt($dueMonthStart)) {
                $status = 'overdue';
                $statusLabel = 'عقب‌افتاده';
            } elseif ($mStart->equalTo($dueMonthStart)) {
                $status = 'due';
                $statusLabel = 'سررسید این ماه';
            } else {
                $status = 'upcoming';
                $statusLabel = 'هنوز سررسید نشده';
            }

            $months[] = [
                'month_start' => $key,
                'month_jalali' => Jalali::date($mStart),
                'month_label' => Jalali::monthLabel($mStart),
                'status' => $status,
                'status_label' => $statusLabel,
                'expense' => $expense ? $this->payload($expense) : null,
            ];

            $walk = $mEnd->copy()->addDay()->startOfDay();
            $guard++;
        }

        // Default to the oldest unpaid overdue/due month, or the 2-month-lag month if caught up.
        $defaultRow = collect($months)->first(
            fn (array $m) => in_array($m['status'], ['overdue', 'due'], true)
        );
        $defaultJalali = $defaultRow['month_jalali'] ?? Jalali::date($dueMonthStart);
        $defaultLabel = $defaultRow['month_label'] ?? Jalali::monthLabel($dueMonthStart);

        return $this->success([
            'current_month_jalali' => Jalali::date($thisStart),
            'current_month_label' => Jalali::monthLabel($thisStart),
            'due_month_jalali' => Jalali::date($dueMonthStart),
            'due_month_label' => Jalali::monthLabel($dueMonthStart),
            'default_month_jalali' => $defaultJalali,
            'default_month_label' => $defaultLabel,
            'months' => $months,
        ]);
    }

    /**
     * Parses and normalizes a covered_month value to the 1st of its Jalali month.
     */
    private function parseCoveredMonth(?string $value): ?Carbon
    {
        if (blank($value)) {
            return null;
        }

        $parsed = Jalali::parseFlexible($value);
        if ($parsed === null) {
            throw ValidationException::withMessages([
                'covered_month' => ['ماه بیمه نامعتبر است. قالب درست: ۱۴۰۵/۰۵/۰۱'],
            ]);
        }

        [$monthStart] = Jalali::monthRangeFor($parsed);

        return $monthStart;
    }

    /**
     * Which account the money left, or null when it came out of the till.
     *
     * Everything the shop takes on the reader lands in one account and
     * everything it pays goes out of the same one, so that account is the
     * assumption. Naming one overrides it; saying it was cash clears it.
     *
     * @param  array<string, mixed>  $data
     */
    private function accountFor(array $data): ?int
    {
        if (array_key_exists('bank_account_id', $data) && $data['bank_account_id'] !== null) {
            return (int) $data['bank_account_id'];
        }

        // «از صندوق» یک جواب است، نه جوابِ نداده.
        //
        // تا امروز یعنی هیچ حساب: دیزل و کرایه و باربری که نقد پرداخت
        // می‌شد از کشو بیرون می‌رفت و دفتر همچنان آن را در کشو می‌دید.
        // همان اشتباهی که برای فیش حقوقی پیدا شد، بعد مساعده، بعد پرداخت
        // به کارخانه — و اینجا از همه پرتکرارتر، چون هزینهٔ روزمرهٔ مغازه
        // همین‌هاست.
        if (filter_var($data['paid_in_cash'] ?? false, FILTER_VALIDATE_BOOLEAN)) {
            return BankAccount::cashBox()?->id;
        }

        // mainBank() و نه defaultAccount(): تیکِ «پیش‌فرض» می‌تواند روی
        // خودِ صندوق بنشیند، و آن‌وقت هزینه‌ای که با کارت پرداخت شده از
        // کشو بیرون می‌رود. کشو به اندازهٔ همان هزینه کم می‌خواند و بانک
        // دست‌نخورده می‌ماند — و تنها راه پیدا شدنش شمردنِ اسکناس‌هاست.
        //
        // بدتر از آن: defaultAccount() وقتی هیچ حسابی «پیش‌فرض» نباشد
        // اولین حسابِ فعال را برمی‌دارد، که معمولاً همان صندوق است چون
        // اول از همه ساخته می‌شود.
        //
        // همان چیزی که فرمِ حقوق را وادار کرد کشو را وعده بدهد، و همان
        // چیزی که خریدِ تریلی را اصلاح کرد.
        return BankAccount::mainBank()?->id;
    }

    /** عکس رسید روی دیسک خصوصی همان نانوایی می‌نشیند. */
    private function storeReceiptPhoto(Request $request): ?string
    {
        if (! $request->hasFile('receipt_photo')) {
            return null;
        }
        $file = $request->file('receipt_photo');
        $ext = strtolower($file->getClientOriginalExtension() ?: 'jpg');

        return $file->storeAs(
            'expense-receipts/'.CurrentBakery::id(),
            Str::uuid().'.'.$ext,
            'local',
        );
    }

    private function payload(Expense $expense): array
    {
        return [
            'id' => $expense->id,
            'category' => $expense->category,
            'category_label' => $expense->category_label,
            'title' => $expense->title,
            // In the display unit, matching what was typed and what every
            // other endpoint returns. Handing back the stored Toman figure
            // put the wrong number into the edit form of a Rial shop.
            'amount' => Money::convert($expense->amount),
            'amount_formatted' => Money::format($expense->amount),
            'spent_on' => $expense->spent_on?->toDateString(),
            'spent_on_jalali' => $expense->spent_on_jalali,
            'covered_month' => $expense->covered_month?->toDateString(),
            'covered_month_jalali' => $expense->covered_month_jalali,
            'covered_month_label' => $expense->covered_month_label,
            'bank_account_id' => $expense->bank_account_id,
            'is_linked_bank_fee' => $expense->bank_fee_source_type !== null,
            'note' => $expense->note,
            'receipt_photo_path' => $expense->receipt_photo_path,
            'user' => $expense->relationLoaded('user') ? $expense->user?->only(['id', 'name']) : null,
        ];
    }
}
