<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BankAccount;
use App\Models\SalaryPayment;
use App\Models\SalaryPaymentRequest;
use App\Models\Sale;
use App\Models\StaffAdjustment;
use App\Models\StaffAdvance;
use App\Models\StaffAdvanceRequest;
use App\Models\User;
use App\Support\AppCalendar;
use App\Support\BankFeeRecorder;
use App\Support\Jalali;
use App\Support\Money;
use App\Support\SameBakery;
use App\Support\SellerDebtFromSalary;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class SalaryController extends Controller
{
    use ApiResponse;

    public function index(Request $request): JsonResponse
    {
        $payments = SalaryPayment::with(['user:id,name', 'bankAccount:id,title'])
            ->when($request->query('user_id'), fn ($q, $id) => $q->where('user_id', $id))
            ->when($request->query('status') === 'paid', fn ($q) => $q->paid())
            ->when($request->query('status') === 'unpaid', fn ($q) => $q->unpaid())
            ->latest('period_start')
            ->paginate(20)
            ->through(fn (SalaryPayment $p) => $this->payload($p));

        return $this->success($payments);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'user_id' => ['required', 'exists:users,id'],
            'period_start' => ['required', 'string', 'max:20'],
            'base_amount' => ['required', 'numeric', 'min:0'],
            'bonus' => ['nullable', 'numeric', 'min:0'],
            'deduction' => ['nullable', 'numeric', 'min:0'],
            'paid_on' => ['nullable', 'string', 'max:20'],
            'bank_account_id' => ['nullable', 'exists:bank_accounts,id'],
            'note' => ['nullable', 'string', 'max:500'],
            'recover_advances' => ['sometimes', 'boolean'],
            'recover_bread' => ['sometimes', 'boolean'],
            'recover_seller_debt' => ['sometimes', 'boolean'],
            ...BankFeeRecorder::rules(),
        ]);

        $this->validateGross($data);
        SameBakery::or404(User::findOrFail($data['user_id']));
        $parsedPeriod = Jalali::parseFlexible($data['period_start']);

        if ($parsedPeriod === null) {
            throw ValidationException::withMessages([
                'period_start' => ['تاریخ دوره نامعتبر است. قالب درست: ۱۴۰۵/۰۵/۰۱'],
            ]);
        }

        // Always normalize to the 1st of the chosen Jalali month so every
        // slip for the same month shares one canonical period_start.
        [$periodStart, $periodEnd] = Jalali::monthRangeFor($parsedPeriod);

        // Salaries apply at the end of each Jalali month: refuse a month
        // that has not yet reached its last day.
        if (now()->startOfDay()->lt($periodEnd->copy()->startOfDay())) {
            $monthLabel = Jalali::monthLabel($periodStart);

            throw ValidationException::withMessages([
                'period_start' => ["حقوق {$monthLabel} از روز آخر {$monthLabel} قابل پرداخت است."],
            ]);
        }

        // One payment per employee per period keeps the payroll unambiguous.
        $exists = SalaryPayment::where('user_id', $data['user_id'])
            ->whereDate('period_start', $periodStart->toDateString())
            ->exists();

        if ($exists) {
            return $this->error('برای این کارمند در این دوره قبلاً حقوق ثبت شده است.', 409);
        }

        $paidOn = Jalali::parseFlexible($data['paid_on'] ?? null);
        BankFeeRecorder::assertAllowed(
            $data['bank_fee'] ?? null,
            isset($data['bank_account_id']) ? (int) $data['bank_account_id'] : null,
            forbiddenReason: $paidOn === null
                ? 'برای فیش حقوقی پرداخت‌نشده، کارمزد بانکی قابل ثبت نیست.'
                : null,
        );

        $payment = DB::transaction(function () use ($data, $periodStart, $paidOn, $request) {
            $payment = SalaryPayment::create([
                'user_id' => $data['user_id'],
                'period_start' => $periodStart,
                'period_label' => Jalali::monthLabel($periodStart),
                'base_amount' => Money::toToman($data['base_amount']),
                'bonus' => Money::toToman($data['bonus'] ?? 0),
                'deduction' => Money::toToman($data['deduction'] ?? 0),
                'paid_on' => $paidOn,
                'bank_account_id' => $data['bank_account_id'] ?? null,
                'note' => $data['note'] ?? null,
                'recover_advances' => $data['recover_advances'] ?? true,
                'recover_bread' => $data['recover_bread'] ?? true,
                // فقط برای فروشنده و فقط وقتی صریحاً روشن شده باشد.
                'recover_seller_debt' => ($data['recover_seller_debt'] ?? false)
                    && SellerDebtFromSalary::isSeller(User::find($data['user_id'])),
            ]);

            // کارمزد انتقال حقوق جداگانه به نام هزینهٔ «کارمزد بانکی» ثبت می‌شود.
            BankFeeRecorder::record(
                $data['bank_fee'] ?? null,
                $request->user()->id,
                $payment->bank_account_id,
                $payment->paid_on ?? now(),
                trim('کارمزد بانکی — حقوق '.($payment->user?->name ?? '')),
                source: $payment,
            );

            return $payment;
        });

        return $this->success($this->payload($payment), 'حقوق ثبت شد.', 201);
    }

    public function update(Request $request, SalaryPayment $salary): JsonResponse
    {
        $data = $request->validate([
            'base_amount' => ['sometimes', 'numeric', 'min:0'],
            'bonus' => ['sometimes', 'numeric', 'min:0'],
            'deduction' => ['sometimes', 'numeric', 'min:0'],
            'paid_on' => ['sometimes', 'nullable', 'string', 'max:20'],
            'bank_account_id' => ['sometimes', 'nullable', 'exists:bank_accounts,id'],
            'note' => ['sometimes', 'nullable', 'string', 'max:500'],
            'recover_advances' => ['sometimes', 'boolean'],
            'recover_bread' => ['sometimes', 'boolean'],
            'recover_seller_debt' => ['sometimes', 'boolean'],
            'edit_reason' => ['sometimes', 'nullable', 'string', 'max:300'],
        ]);

        if (($data['recover_seller_debt'] ?? false) && ! SellerDebtFromSalary::isSeller($salary->user)) {
            $data['recover_seller_debt'] = false;
        }

        // «اصلاح: …» دلیل اصلاح است، نه یادداشت فیش (نسخه‌های قبلی اپ آن را
        // در note می‌فرستادند). دلیل در تاریخچه می‌نشیند و یادداشت فیش می‌ماند.
        if (isset($data['note']) && preg_match('/^اصلاح:\s*(.*)$/us', $data['note'], $m)) {
            $data['edit_reason'] ??= trim($m[1]);
            unset($data['note']);
        }
        if (! empty($data['edit_reason'])) {
            // ردِ تغییر دلیل را از همین درخواست می‌خواند.
            $request->merge(['edit_reason' => trim($data['edit_reason'])]);
        }
        unset($data['edit_reason']);

        $this->validateGross($data, $salary);
        if (array_key_exists('paid_on', $data)) {
            $data['paid_on'] = Jalali::parseFlexible($data['paid_on']);
        }

        foreach (['base_amount', 'bonus', 'deduction'] as $field) {
            if (isset($data[$field])) {
                $data[$field] = Money::toToman($data[$field]);
            }
        }

        DB::transaction(fn () => $salary->update($data));

        return $this->success($this->payload($salary->fresh()), 'حقوق به‌روزرسانی شد.');
    }

    /** Marks an outstanding salary as paid today, from an account. */
    public function markPaid(Request $request, SalaryPayment $salary): JsonResponse
    {
        if ($salary->is_paid) {
            return $this->error('این حقوق قبلاً پرداخت شده است.', 409);
        }

        $data = $request->validate([
            'bank_account_id' => ['sometimes', 'nullable', 'exists:bank_accounts,id'],
            ...BankFeeRecorder::rules(),
        ]);

        $payAccountId = array_key_exists('bank_account_id', $data)
            ? ($data['bank_account_id'] !== null ? (int) $data['bank_account_id'] : null)
            : $salary->bank_account_id;
        BankFeeRecorder::assertAllowed($data['bank_fee'] ?? null, $payAccountId);

        // پرداخت فیش و کارمزد بانکی هر دو در یک تراکنش ثبت می‌شوند.
        DB::transaction(function () use ($salary, $data, $request) {
            $salary->update([
                'paid_on' => now(),
                'bank_account_id' => array_key_exists('bank_account_id', $data)
                    ? $data['bank_account_id']
                    : $salary->bank_account_id,
            ]);

            BankFeeRecorder::record(
                $data['bank_fee'] ?? null,
                $request->user()->id,
                $salary->bank_account_id,
                $salary->paid_on ?? now(),
                trim('کارمزد بانکی — حقوق '.($salary->user?->name ?? '')),
                source: $salary,
            );
        });

        return $this->success($this->payload($salary->fresh()), 'پرداخت ثبت شد.');
    }

    public function destroy(SalaryPayment $salary): JsonResponse
    {
        $salary->delete();

        return $this->success(null, 'رکورد حقوق حذف شد.');
    }

    /** The signed-in employee's own payslips. */
    public function mine(Request $request): JsonResponse
    {
        $payments = SalaryPayment::where('user_id', $request->user()->id)
            ->latest('period_start')
            ->paginate(20)
            ->through(fn (SalaryPayment $p) => $this->payload($p));

        return $this->success($payments);
    }

    /**
     * What this person is owed, in one call, for the card on their home
     * screen.
     *
     * Their pay was visible to everyone but them. The one whose month is
     * about to be short is the one who most needs to know by how much, and
     * asking the office is how a wrong figure survives for months.
     *
     * Two different truths are reported rather than one blended one:
     * payslips already issued and not yet paid, which is what the shop owes
     * outright; and what is left of this month's wage after the advances
     * drawn against it, which is a forecast and is labelled as one. Adding
     * them together would produce a number that is neither.
     */
    public function mySummary(Request $request): JsonResponse
    {
        $user = $request->user();

        $salary = $user->monthly_salary === null ? null : (float) $user->monthly_salary;
        $outstanding = StaffAdvance::outstandingFor($user->id);
        $breadOwed = Sale::staffBreadOutstandingFor($user->id);

        $unpaid = SalaryPayment::where('user_id', $user->id)
            ->unpaid()
            ->get(['net_amount']);

        $unpaidTotal = (float) $unpaid->sum('net_amount');

        // Floored at zero: an advance larger than a month's wage is not a
        // negative wage, it is recovered over as many months as it takes —
        // which is what the payslip itself does.
        // Bread taken home counts here too. It is the same kind of debt as
        // an advance — value already had, settled out of the month's pay —
        // and a card that showed one and hid the other would tell somebody
        // they had more coming than they do.
        $owed = $outstanding + $breadOwed;

        $remaining = $salary === null ? null : max(0.0, $salary - $owed);
        $carriesOver = $salary !== null && $owed > $salary;

        return $this->success([
            // Through AppCalendar, not Jalali outright: the shop chooses its
            // calendar, and a card headed with a month it does not use is a
            // label for the wrong month.
            'period_label' => AppCalendar::monthLabel(now()),

            'monthly_salary' => $salary === null ? null : Money::convert($salary),
            'monthly_salary_formatted' => $salary === null ? null : Money::format($salary),

            'advance_outstanding' => Money::convert($outstanding),
            'advance_outstanding_formatted' => Money::format($outstanding),

            'bread_outstanding' => Money::convert($breadOwed),
            'bread_outstanding_formatted' => Money::format($breadOwed),

            'unpaid_payslips_total' => Money::convert($unpaidTotal),
            'unpaid_payslips_total_formatted' => Money::format($unpaidTotal),
            'unpaid_payslips_count' => $unpaid->count(),

            'remaining' => $remaining === null ? null : Money::convert($remaining),
            'remaining_formatted' => $remaining === null ? null : Money::format($remaining),
            'carries_over' => $carriesOver,

            // One open request at a time, so the card can say so instead of
            // offering a button the server is going to refuse.
            'has_pending_request' => StaffAdvanceRequest::where('user_id', $user->id)
                ->where('status', StaffAdvanceRequest::PENDING)
                ->exists(),

            // And whether he has asked to be paid for the month, so the
            // card offers to ask rather than letting him ask twice.
            'has_pending_salary_request' => SalaryPaymentRequest::where('user_id', $user->id)
                ->pending()
                ->exists(),

            'summary' => $this->summarise($salary, $outstanding, $remaining, $unpaidTotal, $carriesOver),
        ]);
    }

    /**
     * The same figures said in a sentence.
     *
     * A row of numbers is read by whoever already knows what they mean. The
     * person this is for may not, and a wage they cannot read is a wage they
     * still have to ask about.
     */
    private function summarise(
        ?float $salary,
        float $outstanding,
        ?float $remaining,
        float $unpaidTotal,
        bool $carriesOver,
    ): string {
        if ($unpaidTotal > 0) {
            return 'فیش حقوقی پرداخت‌نشده دارید: '.Money::format($unpaidTotal).'.';
        }

        if ($salary === null) {
            return 'حقوق ماهانه شما هنوز ثبت نشده است. از مدیر بخواهید ثبتش کند.';
        }

        // None of these say "this month". This shop issues no payslips, so
        // an advance is not settled at month end — it stands as a debt and
        // is still being deducted long after the month it was taken in.
        // Saying "this month" would blame the current month for money drawn
        // in an earlier one, and promise a settlement that never comes.
        if ($outstanding <= 0) {
            return 'بدهی علی‌الحسابی ندارید.';
        }

        if ($carriesOver) {
            return 'بدهی علی‌الحساب شما از حقوق یک ماه بیشتر است.';
        }

        return 'اگر امروز تسویه شود، '.Money::format($remaining).' به شما می‌رسد.';
    }

    /**
     * Staff list with their configured monthly pay, to pre-fill the form.
     *
     * The outstanding advance comes with it. The payslip has always taken
     * advances off — but it did so on the server, after the button was
     * pressed, and the phone had no way of knowing. So a wage was confirmed
     * at one figure and stored at another, and from where the owner sat the
     * advances simply were not being deducted.
     */
    public function employees(): JsonResponse
    {
        $fallback = BankAccount::mainBank()?->id;

        [$monthFrom, $monthUntil] = Jalali::currentMonthRange();

        $users = User::ofCurrentBakery()->where('is_active', true)
            ->get(['id', 'name', 'monthly_salary']);

        $adjustments = $users->mapWithKeys(fn (User $u) => [
            $u->id => StaffAdjustment::monthFor($u->id, $monthFrom, $monthUntil),
        ]);

        $requests = SalaryPaymentRequest::pending()
            ->whereBetween('period_start', [$monthFrom, $monthUntil])
            ->get(['user_id', 'created_at'])
            ->mapWithKeys(fn (SalaryPaymentRequest $r) => [$r->user_id => $r->days_waiting]);

        $users = $users
            ->map(function (User $u) use ($fallback, $adjustments, $requests) {
                $outstanding = StaffAdvance::outstandingFor($u->id);
                $breadOwed = Sale::staffBreadOutstandingFor($u->id);
                $isSeller = SellerDebtFromSalary::isSeller($u);
                $sellerDebt = $isSeller ? SellerDebtFromSalary::outstandingFor($u) : 0.0;

                return [
                    'id' => $u->id,
                    'name' => $u->name,
                    'monthly_salary' => Money::convert($u->monthly_salary),
                    'monthly_salary_formatted' => Money::format($u->monthly_salary),
                    'advance_outstanding' => Money::convert($outstanding),
                    'advance_outstanding_formatted' => Money::format($outstanding),
                    // So the payroll sheet can show the same deduction the
                    // server is about to make, rather than a net the owner
                    // never saw before pressing the button.
                    'bread_outstanding' => Money::convert($breadOwed),
                    'bread_outstanding_formatted' => Money::format($breadOwed),
                    // «تسویهٔ بدهی فروشنده از این حقوق»: فقط فروشنده، و کلید پیش‌فرض خاموش است.
                    'is_seller' => $isSeller,
                    'seller_debt_outstanding' => Money::convert($sellerDebt),
                    'seller_debt_outstanding_formatted' => Money::format($sellerDebt),
                    // Where this person's money has come from before, so the
                    // sheet opens on an answer instead of a question. A wage
                    // paid from no account records the cost and moves
                    // nothing, and the account is the field most likely to be
                    // skipped at the end of a long month.
                    'suggested_bank_account_id' => $this->lastAccountFor($u->id) ?? $fallback,
                    // This month's rewards and penalties, so the sheet
                    // opens on a total that was arrived at rather than
                    // remembered at the end of a long month.
                    //
                    // Suggested, not applied: the server does not add these
                    // during save. A wage confirmed at one figure and
                    // stored at another is the bug this shop spent
                    // 2026-08-17 finding, and it came from exactly that
                    // shape of helpfulness.
                    'suggested_bonus' => Money::convert($adjustments[$u->id]['reward'] ?? 0),
                    'suggested_bonus_formatted' => Money::format($adjustments[$u->id]['reward'] ?? 0),
                    'suggested_deduction' => Money::convert($adjustments[$u->id]['penalty'] ?? 0),
                    'suggested_deduction_formatted' => Money::format($adjustments[$u->id]['penalty'] ?? 0),
                    'adjustment_count' => $adjustments[$u->id]['count'] ?? 0,
                    // Whether this person has asked to be paid, and how
                    // long ago. The shop went three weeks without writing a
                    // payslip and nobody had a way to say so except in
                    // person; a row that says «۴ روز پیش درخواست داد» is
                    // that, in writing.
                    'has_requested' => isset($requests[$u->id]),
                    'requested_days_ago' => $requests[$u->id] ?? null,
                ];
            });

        return $this->success($users);
    }

    /**
     * The account this person's money last came out of.
     *
     * A wage before an advance, because a wage is the closer precedent —
     * but either is a better guess than none, and both beat the shop
     * default when the two disagree.
     */
    private function lastAccountFor(int $userId): ?int
    {
        $fromWage = SalaryPayment::where('user_id', $userId)
            ->whereNotNull('bank_account_id')
            ->latest('paid_on')
            ->value('bank_account_id');

        return $fromWage ?? StaffAdvance::where('user_id', $userId)
            ->whereNotNull('bank_account_id')
            ->latest('paid_on')
            ->value('bank_account_id');
    }

    /** کسورات دستی نباید فیش منفی بسازند. */
    private function validateGross(array $data, ?SalaryPayment $salary = null): void
    {
        $base = $data['base_amount'] ?? Money::convert($salary?->base_amount ?? 0);
        $bonus = $data['bonus'] ?? Money::convert($salary?->bonus ?? 0);
        $deduction = $data['deduction'] ?? Money::convert($salary?->deduction ?? 0);
        if ((float) $deduction > (float) $base + (float) $bonus) {
            throw ValidationException::withMessages(['deduction' => ['کسورات از حقوق و پاداش بیشتر است.']]);
        }
    }

    public function payload(SalaryPayment $payment): array
    {
        return [
            'id' => $payment->id,
            'user' => $payment->relationLoaded('user') ? $payment->user?->only(['id', 'name']) : null,
            'period_start' => $payment->period_start?->toDateString(),
            // The Jalali form too, because that is the one the phone knows
            // the period by. Deciding who has already been paid off the
            // newest label on file marks everyone paid last month as paid
            // this month, and the payroll locks itself the first time a
            // second month comes around.
            'period_start_jalali' => Jalali::date($payment->period_start),
            'period_label' => $payment->period_label,
            // In the display unit, matching what was typed. The stored
            // figures are Toman; handing those back put the wrong numbers
            // into a Rial shop's edit form.
            'base_amount' => Money::convert($payment->base_amount),
            'bonus' => Money::convert($payment->bonus),
            'deduction' => Money::convert($payment->deduction),
            'advance_deduction' => Money::convert($payment->advance_deduction),
            'advance_deduction_formatted' => Money::format($payment->advance_deduction),
            'bread_deduction' => Money::convert($payment->bread_deduction),
            'bread_deduction_formatted' => Money::format($payment->bread_deduction),
            'recover_advances' => $payment->recover_advances,
            'recover_bread' => $payment->recover_bread,
            'recover_seller_debt' => (bool) $payment->recover_seller_debt,
            'seller_debt_deduction' => Money::convert($payment->seller_debt_deduction ?? 0),
            'seller_debt_deduction_formatted' => Money::format($payment->seller_debt_deduction ?? 0),
            'net_amount' => Money::convert($payment->net_amount),
            'net_amount_formatted' => Money::format($payment->net_amount),
            'bank_account_id' => $payment->bank_account_id,
            'bank_account_title' => $payment->bankAccount?->title,
            'paid_on' => $payment->paid_on?->toDateString(),
            'paid_on_jalali' => Jalali::date($payment->paid_on),
            'is_paid' => $payment->is_paid,
            'note' => $payment->note,
        ];
    }
}
