<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Attendance;
use App\Models\ChaneEntry;
use App\Models\Customer;
use App\Models\DoughEntry;
use App\Models\InventoryItem;
use App\Models\LeaveRequest;
use App\Models\OvenBatch;
use App\Models\PhoneOrder;
use App\Models\ProductionNote;
use App\Models\Sale;
use App\Models\User;
use App\Models\WorkStart;
use App\Support\AppCalendar;
use App\Support\AuditReason;
use App\Support\CurrentBakery;
use App\Support\DoughFormula;
use App\Support\Jalali;
use App\Support\Money;
use App\Support\SaleRecorder;
use App\Support\Sms;
use App\Traits\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * ریزهای صف در همهٔ قسمت‌ها: فروش سریع و برگشت آن، نان آماده، تایمر
 * استراحت خمیر، انحراف وزن چانه، شمارش تنور، یادداشت شاطر، ورود آرد
 * با کارخانه و عکس، مواد، تأخیر و اضافه‌کاری، مرخصی، سفارش تلفنی،
 * سهمیهٔ روزانهٔ مشتری ثابت و رسید بدهی برای اشتراک.
 */
class SmallItemsController extends Controller
{
    use ApiResponse;

    /** تعدادهای فروش سریع که اپ با یک لمس می‌فرستد. */
    public const QUICK_COUNTS = [1, 2, 4, 10];

    // ---------- فروش ----------

    public function readyStock(): JsonResponse
    {
        $batches = ChaneEntry::query()->whereDate('created_at', today())->get(['id', 'chane_count']);
        $shaped = (int) $batches->sum('chane_count');
        $sold = $batches->isEmpty()
            ? 0
            : (int) Sale::query()->whereIn('chane_entry_id', $batches->pluck('id'))->sum('bread_count');

        return $this->success([
            'ready_bread' => max(0, $shaped - $sold),
            'shaped_today' => $shaped,
            'sold_today' => $sold,
            'quick_counts' => self::QUICK_COUNTS,
            'bread_price' => (float) (CurrentBakery::get()?->bread_price ?? 0),
            'currency' => Money::currency(),
        ]);
    }

    /**
     * فروش سریع سرِ پیشخوان روی چانهٔ امروز. با قفل ردیف روی چانه‌های
     * امروز اجرا می‌شود تا فروش هم‌زمان از یک دسته دوبار کم نکند و
     * هرگز روی دستهٔ تمام‌شده ننشیند.
     */
    public function quickSale(Request $request): JsonResponse
    {
        $data = $request->validate([
            'bread_count' => ['required', 'integer', 'min:1', 'max:100000'],
            'payment_type' => ['nullable', Rule::in(['cash', 'card', 'credit', 'schools', 'charity'])],
            'customer_id' => ['nullable', Rule::exists('customers', 'id')->where('bakery_id', CurrentBakery::id())],
            'amount' => ['nullable', 'numeric', 'min:0'],
            'note' => ['nullable', 'string', 'max:500'],
        ], ['bread_count.required' => 'تعداد نان لازم است.']);

        $requested = (int) $data['bread_count'];

        $result = DB::transaction(function () use ($data, $requested, $request) {
            $batches = ChaneEntry::query()
                ->whereDate('created_at', today())
                ->orderBy('id')
                ->lockForUpdate()
                ->get();

            if ($batches->isEmpty()) {
                return ['error' => 'امروز چانه‌ای ثبت نشده است؛ اول چانه ثبت کنید.'];
            }

            $soldByBatch = Sale::query()
                ->whereIn('chane_entry_id', $batches->pluck('id'))
                ->selectRaw('chane_entry_id, SUM(bread_count) as sold')
                ->groupBy('chane_entry_id')
                ->pluck('sold', 'chane_entry_id');

            $totalShaped = (int) $batches->sum('chane_count');
            $totalSold = (int) $soldByBatch->sum();
            $totalReady = max(0, $totalShaped - $totalSold);

            // اولین دستهٔ امروز که به اندازهٔ کافی نان باقی‌مانده دارد
            // انتخاب می‌شود؛ روی دستهٔ تمام‌شده هرگز فروش نمی‌نشیند.
            $chane = null;
            foreach ($batches as $batch) {
                $remaining = max(0, (int) $batch->chane_count - (int) ($soldByBatch[$batch->id] ?? 0));
                if ($remaining >= $requested) {
                    $chane = $batch;
                    break;
                }
            }

            if ($chane === null) {
                return ['error' => sprintf(
                    'نان آمادهٔ امروز %d عدد است و %d عدد خواسته شده.',
                    $totalReady,
                    $requested,
                )];
            }

            $sales = SaleRecorder::record($chane, [[
                'payment_type' => $data['payment_type'] ?? 'cash',
                'bread_count' => $requested,
                'amount' => isset($data['amount']) ? Money::toToman((float) $data['amount']) : null,
                'customer_id' => $data['customer_id'] ?? null,
                'consumed_by_user_id' => null,
                'note' => $data['note'] ?? null,
            ]], $request->user()->id);

            return [
                'sale' => $sales[0],
                'ready_bread' => max(0, $totalReady - $requested),
            ];
        });

        if (isset($result['error'])) {
            return $this->error($result['error'], 422);
        }

        return $this->success($result, 'فروش سریع ثبت شد.', 201);
    }

    /** برگشت آخرین فروش با دلیل؛ ردیف می‌ماند و از جمع‌ها بیرون می‌رود. */
    public function undoLastSale(Request $request): JsonResponse
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:3', 'max:500'],
            'sale_id' => ['nullable', 'integer'],
        ], ['reason.required' => 'دلیل برگشت فروش لازم است.']);

        $isManager = $request->user()->can('manage-finance');
        // فقط فروش‌های امروز قابل برگشت سریع‌اند تا هرگز فروش روز قبل باطل نشود.
        $sale = Sale::query()
            ->whereDate('created_at', today())
            ->when(! $isManager, fn ($q) => $q->where('user_id', $request->user()->id))
            ->when(isset($data['sale_id']), fn ($q) => $q->whereKey($data['sale_id']))
            ->latest('id')->first();
        if ($sale === null) {
            return $this->error('فروشی برای برگشت پیدا نشد.', 404);
        }
        if ($sale->settled_on !== null || $sale->cash_settled_on !== null) {
            return $this->error('این فروش تسویه شده است و برگشت نمی‌خورد؛ اصلاحش با مدیر است.', 422);
        }

        AuditReason::during('برگشت فروش: '.$data['reason'], function () use ($sale, $data, $request) {
            $sale->forceFill([
                'voided_at' => now(),
                'void_reason' => $data['reason'],
                'voided_by' => $request->user()->id,
            ])->save();
        });

        $chane = $sale->chaneEntry;
        if ($chane !== null) {
            SaleRecorder::refreshBatchShortfall($chane);
            if (Sale::query()->where('chane_entry_id', $chane->id)->doesntExist()) {
                $chane->update(['status' => 'pending']);
            }
        }

        return $this->success([
            'sale_id' => $sale->id,
            'bread_count' => (int) $sale->bread_count,
            'amount' => round((float) $sale->amount, 2),
            'void_reason' => $data['reason'],
            'voided_at' => $sale->voided_at->toIso8601String(),
        ], 'آخرین فروش برگشت خورد.');
    }

    /** جستجوی مشتری نسیه با چند حرف نام یا آغاز شمارهٔ موبایل. */
    public function customerSearch(Request $request): JsonResponse
    {
        $q = trim((string) $request->query('q', ''));
        if (mb_strlen($q) < 2) {
            return $this->success(['customers' => []]);
        }
        $digits = preg_replace('/\D+/', '', Sms::latinDigits($q));

        $customers = Customer::query()->active()
            ->where(fn ($w) => $w->where('name', 'like', "%{$q}%")
                ->when($digits !== '', fn ($x) => $x->orWhere('phone', 'like', $digits.'%')
                    ->orWhere('phone', 'like', '%'.$digits.'%')))
            ->orderBy('name')->limit(20)->get()
            ->map(fn (Customer $c) => [
                'id' => $c->id,
                'name' => $c->name,
                'phone' => $c->phone,
                'type' => $c->type,
                'credit_limit' => $c->credit_limit !== null ? round((float) $c->credit_limit, 2) : null,
                'credit_due_days' => $c->credit_due_days,
                'daily_quota' => $c->daily_quota,
                'debt' => round((float) Sale::query()->outstanding()
                    ->where('customer_id', $c->id)->sum('amount'), 2),
            ]);

        return $this->success(['customers' => $customers, 'currency' => Money::currency()]);
    }

    /** سهمیهٔ روزانهٔ مشتری‌های ثابت و ماندهٔ امروز هرکدام. */
    public function dailyQuota(): JsonResponse
    {
        $rows = Customer::query()->active()->whereNotNull('daily_quota')
            ->orderBy('name')->get()
            ->map(function (Customer $c) {
                $taken = (int) Sale::query()->where('customer_id', $c->id)
                    ->whereDate('created_at', today())->sum('bread_count');

                return [
                    'customer_id' => $c->id,
                    'name' => $c->name,
                    'phone' => $c->phone,
                    'daily_quota' => (int) $c->daily_quota,
                    'taken_today' => $taken,
                    'remaining_today' => max(0, (int) $c->daily_quota - $taken),
                ];
            });

        return $this->success(['customers' => $rows]);
    }

    /** رسید بدهی برای چاپ یا اشتراک؛ نشان «پرداخت شد» روی سند تسویه‌شده. */
    public function debtReceipt(Customer $customer): JsonResponse
    {
        $lines = Sale::query()->where('customer_id', $customer->id)
            ->whereIn('payment_type', Sale::DEBT_TYPES)
            ->latest('id')->limit(100)->get();
        $open = $lines->whereNull('settled_on');
        $total = round((float) $open->sum('amount'), 2);

        $textLines = $open->map(fn (Sale $s) => sprintf(
            '%s — %d نان — %s%s',
            AppCalendar::date($s->created_at),
            (int) $s->bread_count,
            Money::format($s->amount),
            $s->due_on ? ' (سررسید '.AppCalendar::date($s->due_on).')' : '',
        ))->all();
        $shareText = 'رسید بدهی '.$customer->name."\n"
            .implode("\n", $textLines)
            ."\nجمع بدهی: ".Money::format($total);

        return $this->success([
            'customer' => ['id' => $customer->id, 'name' => $customer->name, 'phone' => $customer->phone],
            'total_debt' => $total,
            'total_debt_formatted' => Money::format($total),
            'credit_limit' => $customer->credit_limit !== null ? round((float) $customer->credit_limit, 2) : null,
            'lines' => $lines->map(fn (Sale $s) => [
                'id' => $s->id,
                'date_display' => AppCalendar::date($s->created_at),
                'bread_count' => (int) $s->bread_count,
                'amount' => round((float) $s->amount, 2),
                'amount_formatted' => Money::format($s->amount),
                'due_on' => $s->due_on?->toDateString(),
                'due_display' => $s->due_on ? AppCalendar::date($s->due_on) : null,
                'is_overdue' => $s->settled_on === null
                    && (($s->due_on && $s->due_on->isPast())
                        || ($s->due_on === null && $s->created_at->lt(today()->subDays(30)))),
                'paid_stamp' => $s->settled_on !== null ? 'پرداخت شد' : null,
                'settled_display' => $s->settled_on ? AppCalendar::date($s->settled_on) : null,
            ])->values(),
            'share_text' => $shareText,
            'currency' => Money::currency(),
        ]);
    }

    // ---------- خمیر و چانه ----------

    /** تایمر استراحت خمیرِ در انتظار چانه‌گیری. */
    public function doughRestTimer(): JsonResponse
    {
        $dough = DoughEntry::query()->where('status', 'pending')->latest('id')->first();
        if ($dough === null) {
            return $this->success(['pending' => false]);
        }
        $restMinutes = (int) ($dough->rest_minutes
            ?? CurrentBakery::get()?->dough_rest_minutes ?? 60);
        $readyAt = $dough->created_at->copy()->addMinutes($restMinutes);

        return $this->success([
            'pending' => true,
            'dough_entry_id' => $dough->id,
            'bag_count' => (int) $dough->bag_count,
            'started_at' => $dough->created_at->toIso8601String(),
            'rest_minutes' => $restMinutes,
            'ready_at' => $readyAt->toIso8601String(),
            'remaining_seconds' => max(0, (int) now()->diffInSeconds($readyAt, false)),
            'is_ready' => now()->gte($readyAt),
        ]);
    }

    /** وزن واقعی چانه و انحرافش از استاندارد تنظیمات. */
    public function chaneActualWeight(Request $request, ChaneEntry $chane): JsonResponse
    {
        $data = $request->validate([
            'actual_chane_weight_kg' => ['required', 'numeric', 'min:0.01', 'max:5'],
        ], ['actual_chane_weight_kg.required' => 'وزن واقعی چانه لازم است.']);

        $chane->update(['actual_chane_weight_kg' => $data['actual_chane_weight_kg']]);
        $standard = DoughFormula::fromBakery()->normalChaneWeightKg;
        $tolerance = (float) (CurrentBakery::get()?->chane_weight_tolerance_percent ?? 5);
        $deviation = $standard
            ? round(((float) $data['actual_chane_weight_kg'] - $standard) / $standard * 100, 1)
            : null;

        return $this->success([
            'chane_entry_id' => $chane->id,
            'actual_chane_weight_kg' => (float) $data['actual_chane_weight_kg'],
            'standard_chane_weight_kg' => $standard,
            'deviation_percent' => $deviation,
            'tolerance_percent' => $tolerance,
            'is_deviant' => $deviation !== null && abs($deviation) > $tolerance,
        ], 'وزن واقعی چانه ثبت شد.');
    }

    // ---------- تنور و یادداشت شاطر ----------

    public function ovenBatches(): JsonResponse
    {
        $batches = OvenBatch::query()->whereDate('started_at', today())
            ->orderBy('started_at')->get()
            ->map(fn (OvenBatch $b) => $this->ovenPayload($b));

        return $this->success([
            'batches' => $batches,
            'total_bread_today' => (int) $batches->sum('bread_count'),
            'batch_count_today' => $batches->count(),
        ]);
    }

    public function storeOvenBatch(Request $request): JsonResponse
    {
        $data = $request->validate([
            'bread_count' => ['required', 'integer', 'min:1', 'max:100000'],
            'started_at' => ['nullable', 'date'],
            'exited_at' => ['nullable', 'date'],
            'note' => ['nullable', 'string', 'max:500'],
        ], ['bread_count.required' => 'تعداد نان این بار پخت لازم است.']);

        $batch = OvenBatch::query()->create([
            'user_id' => $request->user()->id,
            'bread_count' => $data['bread_count'],
            'started_at' => isset($data['started_at']) ? Carbon::parse($data['started_at']) : now(),
            'exited_at' => isset($data['exited_at']) ? Carbon::parse($data['exited_at']) : null,
            'note' => $data['note'] ?? null,
        ]);

        return $this->success($this->ovenPayload($batch), 'بار پخت ثبت شد.', 201);
    }

    public function exitOvenBatch(Request $request, OvenBatch $ovenBatch): JsonResponse
    {
        $data = $request->validate(['exited_at' => ['nullable', 'date']]);
        $ovenBatch->update([
            'exited_at' => isset($data['exited_at']) ? Carbon::parse($data['exited_at']) : now(),
        ]);

        return $this->success($this->ovenPayload($ovenBatch->fresh()), 'خروج از تنور ثبت شد.');
    }

    private function ovenPayload(OvenBatch $b): array
    {
        return [
            'id' => $b->id,
            'bread_count' => (int) $b->bread_count,
            'started_at' => $b->started_at->toIso8601String(),
            'exited_at' => $b->exited_at?->toIso8601String(),
            'note' => $b->note,
        ];
    }

    public function storeProductionNote(Request $request): JsonResponse
    {
        $data = $request->validate([
            'note' => ['required', 'string', 'max:500'],
            'context' => ['nullable', Rule::in(['shater', 'flour', 'water', 'salt', 'other'])],
        ], ['note.required' => 'متن یادداشت لازم است.']);

        $note = ProductionNote::query()->create([
            'user_id' => $request->user()->id,
            'context' => $data['context'] ?? 'shater',
            'note' => $data['note'],
        ]);

        return $this->success([
            'id' => $note->id,
            'context' => $note->context,
            'note' => $note->note,
            'created_at' => $note->created_at->toIso8601String(),
        ], 'یادداشت ثبت شد.', 201);
    }

    public function productionNotes(): JsonResponse
    {
        $notes = ProductionNote::query()->with('user:id,name')->latest('id')->limit(50)->get()
            ->map(fn (ProductionNote $n) => [
                'id' => $n->id,
                'context' => $n->context,
                'note' => $n->note,
                'user' => $n->user?->only(['id', 'name']),
                'created_at' => $n->created_at->toIso8601String(),
                'created_display' => AppCalendar::dateTime($n->created_at),
            ]);

        return $this->success(['notes' => $notes]);
    }

    // ---------- انبار و آرد ----------

    /** ورود کیسهٔ آرد با کارخانه و تاریخ و عکس رسید؛ مصرف از خمیر خودکار است. */
    public function flourEntry(Request $request): JsonResponse
    {
        $data = $request->validate([
            'bags' => ['required', 'numeric', 'min:0.01', 'max:10000'],
            'factory_name' => ['nullable', 'string', 'max:255'],
            'received_on' => ['nullable', 'string', 'max:20'],
            'note' => ['nullable', 'string', 'max:500'],
            'photo' => ['nullable', 'image', 'mimes:jpeg,jpg,png,webp', 'max:10240'],
        ], ['bags.required' => 'تعداد کیسه لازم است.']);

        $item = InventoryItem::ofKey(InventoryItem::FLOUR);
        $bagWeight = $item->bagWeightKg();
        if ($bagWeight <= 0) {
            return $this->error('وزن کیسهٔ آرد در تنظیمات ثبت نشده است.', 422);
        }
        $receivedOn = isset($data['received_on'])
            ? Jalali::parseFlexible($data['received_on']) : today();
        if ($receivedOn === null) {
            return $this->error('تاریخ تحویل معتبر نیست.', 422);
        }

        $photoPath = null;
        if ($request->hasFile('photo')) {
            $file = $request->file('photo');
            $ext = strtolower($file->getClientOriginalExtension() ?: 'jpg');
            $photoPath = $file->storeAs(
                'delivery-receipts/'.CurrentBakery::id(),
                'flour-'.Str::uuid().'.'.$ext,
                'local',
            );
        }

        $movement = $item->move(
            'in',
            round((float) $data['bags'] * $bagWeight, 3),
            'purchase',
            $request->user()->id,
            null,
            $data['note'] ?? null,
        );
        $movement->forceFill([
            'factory_name' => $data['factory_name'] ?? null,
            'received_on' => $receivedOn->toDateString(),
            'receipt_photo_path' => $photoPath,
        ])->saveQuietly();

        $fresh = InventoryItem::ofKey(InventoryItem::FLOUR);

        return $this->success([
            'movement_id' => $movement->id,
            'bags' => (float) $data['bags'],
            'factory_name' => $data['factory_name'] ?? null,
            'received_on' => $receivedOn->toDateString(),
            'receipt_photo_path' => $photoPath,
            'balance_kg' => $fresh->balance,
            'balance_bags' => $fresh->balance_bags,
            'low_threshold_kg' => $fresh->low_threshold !== null ? (float) $fresh->low_threshold : null,
            'is_low' => $fresh->is_low,
        ], 'ورود آرد ثبت شد.', 201);
    }

    /** موجودی آرد و مواد (خمیرمایه و نمک) با هشدار کمبود. */
    public function materials(): JsonResponse
    {
        $items = collect(array_keys(InventoryItem::DEFAULTS))->map(function (string $key) {
            $item = InventoryItem::ofKey($key);

            return [
                'key' => $key,
                'name' => $item->name,
                'balance_kg' => $item->balance,
                'balance_bags' => $item->balance_bags,
                'bag_weight_kg' => $item->bagWeightKg(),
                'low_threshold_kg' => $item->low_threshold !== null ? (float) $item->low_threshold : null,
                'is_low' => $item->is_low,
                'is_empty' => $item->is_empty,
            ];
        });

        return $this->success([
            'items' => $items,
            'alerts' => $items->where('is_low', true)
                ->map(fn ($i) => $i['name'].' کم است: '.number_format($i['balance_kg'], 1).' کیلوگرم مانده.')
                ->values(),
        ]);
    }

    // ---------- حضور کارکنان ----------

    /** تأخیر و اضافه‌کاری امروز برای مدیر. */
    public function attendanceTodaySummary(): JsonResponse
    {
        $attendances = Attendance::query()->with('user:id,name')
            ->whereDate('date', today())->get();
        $lateByUser = WorkStart::query()->whereDate('date', today())->get()
            ->groupBy('user_id')
            ->map(fn ($rows) => (int) $rows->sum('late_minutes'));

        $rows = User::ofCurrentBakery()->orderBy('name')->get()
            ->map(function (User $person) use ($attendances, $lateByUser) {
                $attendance = $attendances->firstWhere('user_id', $person->id);
                $worked = $attendance?->worked_minutes;

                return [
                    'user_id' => $person->id,
                    'name' => $person->name,
                    'checked_in_at' => $attendance?->checked_in_at?->toIso8601String(),
                    'checked_out_at' => $attendance?->checked_out_at?->toIso8601String(),
                    'worked_minutes' => $worked,
                    'late_minutes' => (int) ($lateByUser[$person->id] ?? 0),
                    // اضافه‌کاری یعنی کار بیش از هشت ساعت؛ فرض در پاسخ گفته می‌شود.
                    'overtime_minutes' => $worked !== null ? max(0, $worked - 480) : null,
                ];
            });

        return $this->success([
            'date' => today()->toDateString(),
            'date_jalali' => Jalali::longDate(today()),
            'standard_minutes' => 480,
            'staff' => $rows,
        ]);
    }

    // ---------- مرخصی ----------

    public function storeLeaveRequest(Request $request): JsonResponse
    {
        $data = $request->validate([
            'from_date' => ['required', 'string', 'max:20'],
            'to_date' => ['required', 'string', 'max:20'],
            'reason' => ['nullable', 'string', 'max:500'],
        ]);
        $from = Jalali::parseFlexible($data['from_date']);
        $to = Jalali::parseFlexible($data['to_date']);
        if ($from === null || $to === null || $to->lt($from)) {
            return $this->error('بازهٔ مرخصی معتبر نیست.', 422);
        }

        $leave = LeaveRequest::query()->create([
            'user_id' => $request->user()->id,
            'from_date' => $from->toDateString(),
            'to_date' => $to->toDateString(),
            'reason' => $data['reason'] ?? null,
            'status' => 'pending',
        ]);

        return $this->success($this->leavePayload($leave), 'درخواست مرخصی ثبت شد.', 201);
    }

    public function myLeaveRequests(Request $request): JsonResponse
    {
        return $this->success([
            'requests' => LeaveRequest::query()->where('user_id', $request->user()->id)
                ->latest('id')->limit(50)->get()->map(fn ($l) => $this->leavePayload($l)),
        ]);
    }

    public function leaveRequests(): JsonResponse
    {
        return $this->success([
            'requests' => LeaveRequest::query()->with('user:id,name')
                ->latest('id')->limit(100)->get()->map(fn ($l) => $this->leavePayload($l)),
        ]);
    }

    public function decideLeaveRequest(Request $request, LeaveRequest $leaveRequest): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['approved', 'rejected'])],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        if ($leaveRequest->status !== 'pending') {
            return $this->error('این درخواست قبلاً بررسی شده است.', 409);
        }
        $leaveRequest->update([
            'status' => $data['status'],
            'decided_by' => $request->user()->id,
            'decided_at' => now(),
        ]);

        return $this->success(
            $this->leavePayload($leaveRequest->fresh()),
            $data['status'] === 'approved' ? 'مرخصی تأیید شد.' : 'مرخصی رد شد.',
        );
    }

    private function leavePayload(LeaveRequest $l): array
    {
        return [
            'id' => $l->id,
            'user_id' => $l->user_id,
            'user_name' => $l->user?->name,
            'from_date' => $l->from_date->toDateString(),
            'to_date' => $l->to_date->toDateString(),
            'from_display' => AppCalendar::date($l->from_date),
            'to_display' => AppCalendar::date($l->to_date),
            'reason' => $l->reason,
            'status' => $l->status,
            'decided_at' => $l->decided_at?->toIso8601String(),
        ];
    }

    // ---------- سفارش تلفنی ----------

    public function phoneOrders(Request $request): JsonResponse
    {
        $orders = PhoneOrder::query()
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->orderBy('scheduled_at')->limit(100)->get();

        return $this->success([
            'orders' => $orders->map(fn (PhoneOrder $o) => $this->orderPayload($o)),
            // یادآوری: سفارش‌های در انتظارِ یک ساعت آینده.
            'reminders' => $orders
                ->filter(fn (PhoneOrder $o) => $o->status === 'pending'
                    && $o->scheduled_at->between(now()->subMinutes(30), now()->addHour()))
                ->map(fn (PhoneOrder $o) => $this->orderPayload($o))->values(),
        ]);
    }

    public function storePhoneOrder(Request $request): JsonResponse
    {
        $data = $request->validate([
            'customer_id' => ['nullable', 'exists:customers,id'],
            'customer_name' => ['required_without:customer_id', 'nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:20'],
            'bread_count' => ['required', 'integer', 'min:1', 'max:100000'],
            'scheduled_at' => ['required', 'date'],
            'note' => ['nullable', 'string', 'max:500'],
        ], [
            'bread_count.required' => 'تعداد نان سفارش لازم است.',
            'scheduled_at.required' => 'ساعت سفارش لازم است.',
        ]);

        $customer = isset($data['customer_id']) ? Customer::find($data['customer_id']) : null;
        $order = PhoneOrder::query()->create([
            'customer_id' => $customer?->id,
            'customer_name' => $data['customer_name'] ?? $customer?->name,
            'phone' => $data['phone'] ?? $customer?->phone,
            'bread_count' => $data['bread_count'],
            'scheduled_at' => Carbon::parse($data['scheduled_at']),
            'note' => $data['note'] ?? null,
            'status' => 'pending',
            'created_by' => $request->user()->id,
        ]);

        return $this->success($this->orderPayload($order), 'سفارش تلفنی ثبت شد.', 201);
    }

    /**
     * آماده‌شدن سفارش و پیامک آن. پیامک فقط وقتی «فرستاده شد» است که
     * سرویس‌دهنده‌ای تنظیم شده باشد؛ وگرنه صادقانه not_sent می‌ماند.
     */
    public function readyPhoneOrder(PhoneOrder $phoneOrder): JsonResponse
    {
        if ($phoneOrder->status === 'done' || $phoneOrder->status === 'cancelled') {
            return $this->error('این سفارش بسته شده است.', 409);
        }
        $sent = false;
        if ($phoneOrder->phone) {
            $sent = Sms::sendReport(
                $phoneOrder->phone,
                sprintf(
                    'سفارش %d نان شما در نانوایی آماده است.',
                    (int) $phoneOrder->bread_count,
                ),
            );
        }
        $phoneOrder->update([
            'status' => 'ready',
            'reminded_at' => now(),
            'sms_status' => $sent ? 'sent' : 'not_sent',
        ]);

        return $this->success(
            $this->orderPayload($phoneOrder->fresh()),
            $sent ? 'سفارش آماده شد و پیامک فرستاده شد.' : 'سفارش آماده شد؛ پیامک فرستاده نشد (سرویس پیامک تنظیم نیست).',
        );
    }

    public function updatePhoneOrderStatus(Request $request, PhoneOrder $phoneOrder): JsonResponse
    {
        $data = $request->validate([
            'status' => ['required', Rule::in(['pending', 'ready', 'done', 'cancelled'])],
        ]);
        $phoneOrder->update(['status' => $data['status']]);

        return $this->success($this->orderPayload($phoneOrder->fresh()), 'وضعیت سفارش به‌روز شد.');
    }

    private function orderPayload(PhoneOrder $o): array
    {
        return [
            'id' => $o->id,
            'customer_id' => $o->customer_id,
            'customer_name' => $o->customer_name,
            'phone' => $o->phone,
            'bread_count' => (int) $o->bread_count,
            'scheduled_at' => $o->scheduled_at->toIso8601String(),
            'scheduled_display' => AppCalendar::dateTime($o->scheduled_at),
            'note' => $o->note,
            'status' => $o->status,
            'sms_status' => $o->sms_status,
            'reminded_at' => $o->reminded_at?->toIso8601String(),
        ];
    }
}
