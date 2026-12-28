<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\BarghemanConnection;
use App\Models\PowerOutageSchedule;
use App\Support\BarghemanClient;
use App\Support\CurrentBakery;
use App\Support\PowerOutageSync;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

/**
 * مدیریت وضعیت و ساعت خاموشی برق مناطق در صفحهٔ اصلی مدیر.
 */
class PowerOutageController extends Controller
{
    private const TIMEZONE = 'Asia/Tehran';

    /**
     * نمایش وضعیت خاموشی همهٔ مناطق نانوایی جاری.
     * در اولین درخواست، دو منطقهٔ پیش‌فرض (هیدوچ و سیب) با وضعیت «بررسی نشده» ساخته می‌شوند.
     */
    public function index(): JsonResponse
    {
        $bakeryId = (int) CurrentBakery::id();

        return response()->json([
            'data' => $this->buildPayload($bakeryId),
        ]);
    }

    /**
     * ثبت یا به‌روزرسانی وضعیت خاموشی یک منطقه (دستی یا از برق من).
     */
    public function update(Request $request, string $areaKey): JsonResponse
    {
        $areaKey = trim($areaKey);
        if ($areaKey === '' || strlen($areaKey) > 40 || ! preg_match('/^[a-zA-Z0-9_-]+$/', $areaKey)) {
            throw ValidationException::withMessages([
                'area_key' => ['شناسهٔ منطقه نامعتبر است.'],
            ]);
        }

        $validated = $request->validate([
            'status' => ['required', 'string', Rule::in([
                PowerOutageSchedule::STATUS_UNKNOWN,
                PowerOutageSchedule::STATUS_NORMAL,
                PowerOutageSchedule::STATUS_SCHEDULED,
            ])],
            'outage_date' => ['nullable', 'date_format:Y-m-d'],
            'start_time' => ['nullable', 'required_if:status,scheduled', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'end_time' => ['nullable', 'required_if:status,scheduled', 'regex:/^([01]\d|2[0-3]):[0-5]\d$/'],
            'reason' => ['nullable', 'string', 'max:255'],
            'area_name' => ['nullable', 'string', 'max:100'],
            'bill_id' => ['nullable', 'string', 'max:32'],
            'source' => ['nullable', 'string', Rule::in([
                PowerOutageSchedule::SOURCE_MANUAL,
                PowerOutageSchedule::SOURCE_BARGHEMAN,
            ])],
        ], [
            'status.required' => 'وضعیت خاموشی الزامی است.',
            'status.in' => 'وضعیت خاموشی باید یکی از حالت‌های معتبر باشد.',
            'start_time.required_if' => 'در حالت خاموشی برنامه‌ریزی‌شده، ساعت شروع الزامی است.',
            'start_time.regex' => 'قالب ساعت شروع باید HH:MM باشد.',
            'end_time.required_if' => 'در حالت خاموشی برنامه‌ریزی‌شده، ساعت پایان الزامی است.',
            'end_time.regex' => 'قالب ساعت پایان باید HH:MM باشد.',
            'outage_date.date_format' => 'قالب تاریخ باید YYYY-MM-DD باشد.',
        ]);

        if ($validated['status'] === PowerOutageSchedule::STATUS_SCHEDULED) {
            if (strcmp((string) $validated['end_time'], (string) $validated['start_time']) <= 0) {
                throw ValidationException::withMessages([
                    'end_time' => ['ساعت پایان خاموشی باید بعد از ساعت شروع باشد.'],
                ]);
            }
        }

        $bakeryId = (int) CurrentBakery::id();
        $this->ensureDefaults($bakeryId);

        $nowTehran = Carbon::now(self::TIMEZONE);
        $todayStr = $nowTehran->toDateString();

        $existing = PowerOutageSchedule::where('bakery_id', $bakeryId)
            ->where('area_key', $areaKey)
            ->first();

        $defaultMeta = PowerOutageSchedule::DEFAULT_AREAS[$areaKey] ?? null;

        $isScheduled = $validated['status'] === PowerOutageSchedule::STATUS_SCHEDULED;

        $attributes = [
            'area_name' => $validated['area_name']
                ?? $existing?->area_name
                ?? $defaultMeta['area_name']
                ?? $areaKey,
            'bill_id' => array_key_exists('bill_id', $validated)
                ? $validated['bill_id']
                : ($existing?->bill_id ?? ($defaultMeta['bill_id'] ?? null)),
            'status' => $validated['status'],
            'outage_date' => $isScheduled ? ($validated['outage_date'] ?? $todayStr) : null,
            'start_time' => $isScheduled ? $validated['start_time'] : null,
            'end_time' => $isScheduled ? $validated['end_time'] : null,
            'reason' => $isScheduled ? ($validated['reason'] ?? null) : null,
            'source' => PowerOutageSchedule::SOURCE_MANUAL, // ثبت دستی هرگز خودش را برق من جا نمی‌زند
            'last_error' => null,
            'checked_at' => $validated['status'] === PowerOutageSchedule::STATUS_UNKNOWN ? null : $nowTehran->copy(),
            'updated_by' => $request->user()?->id,
        ];

        PowerOutageSchedule::updateOrCreate(
            ['bakery_id' => $bakeryId, 'area_key' => $areaKey],
            $attributes
        );

        return response()->json([
            'data' => $this->buildPayload($bakeryId),
        ]);
    }

    /**
     * استعلام زندهٔ امروز و فردا از سامانهٔ «برق من» با حساب مدیر.
     */
    public function refresh(Request $request, PowerOutageSync $sync): JsonResponse
    {
        $bakeryId = (int) CurrentBakery::id();
        $result = $sync->refreshBakery($bakeryId, $request->user()?->id);

        return response()->json([
            'data' => $this->buildPayload($bakeryId),
            'refreshed' => $result['refreshed'],
            'needs_connection' => $result['needs_connection'],
            'message' => $result['message'],
        ]);
    }

    /** تلاش دوبارهٔ استعلام فقط یک منطقه (مثلاً شهر سیب). */
    public function refreshArea(Request $request, PowerOutageSync $sync, string $areaKey): JsonResponse
    {
        $bakeryId = (int) CurrentBakery::id();
        $result = $sync->refreshBakery($bakeryId, $request->user()?->id, $areaKey);

        return response()->json([
            'data' => $this->buildPayload($bakeryId),
            'refreshed' => $result['refreshed'],
            'needs_connection' => $result['needs_connection'],
            'message' => $result['message'],
        ]);
    }

    /** فرستادن کد پیامکی «برق من» به شمارهٔ مدیر برای اتصال حساب خودش. */
    public function connectSendOtp(Request $request, BarghemanClient $client): JsonResponse
    {
        // ارقام فارسی/عربی و قالب +98 پیش از اعتبارسنجی عادی می‌شوند.
        $request->merge(['mobile' => BarghemanClient::normalizeMobile((string) $request->input('mobile', ''))]);
        $validated = $request->validate([
            'mobile' => ['required', 'string', 'regex:/^09\d{9}$/'],
        ], [
            'mobile.required' => 'شمارهٔ موبایل مدیر الزامی است.',
            'mobile.regex' => 'شمارهٔ موبایل باید با ۰۹ شروع شود و ۱۱ رقم باشد.',
        ]);

        try {
            $client->sendOtp($validated['mobile']);
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['mobile' => [$e->getMessage()]]);
        }

        return response()->json([
            'message' => 'کد پیامکی «برق من» فرستاده شد؛ کد را همین‌جا وارد کنید.',
        ]);
    }

    /**
     * تأیید کد پیامکی، ذخیرهٔ رمزنگاری‌شدهٔ توکن حساب مدیر و
     * استعلام فوری ساعت‌های امروز و فردا. خود کد ذخیره نمی‌شود.
     */
    public function connectVerifyOtp(Request $request, BarghemanClient $client, PowerOutageSync $sync): JsonResponse
    {
        $request->merge([
            'mobile' => BarghemanClient::normalizeMobile((string) $request->input('mobile', '')),
            'code' => BarghemanClient::normalizeDigits((string) $request->input('code', '')),
        ]);
        $validated = $request->validate([
            'mobile' => ['required', 'string', 'regex:/^09\d{9}$/'],
            'code' => ['required', 'string', 'regex:/^\d{4,8}$/'],
        ], [
            'mobile.required' => 'شمارهٔ موبایل مدیر الزامی است.',
            'mobile.regex' => 'شمارهٔ موبایل باید با ۰۹ شروع شود و ۱۱ رقم باشد.',
            'code.required' => 'کد پیامکی الزامی است.',
            'code.regex' => 'کد پیامکی را درست وارد کنید.',
        ]);

        try {
            $token = $client->verifyOtp($validated['mobile'], $validated['code']);
        } catch (\RuntimeException $e) {
            throw ValidationException::withMessages(['code' => [$e->getMessage()]]);
        }

        $bakeryId = (int) CurrentBakery::id();
        BarghemanConnection::withoutGlobalScope('bakery')->updateOrCreate(
            ['bakery_id' => $bakeryId],
            [
                'mobile' => $validated['mobile'],
                'token' => $token,
                'connected_at' => Carbon::now(self::TIMEZONE),
                'last_error' => null,
                'connected_by' => $request->user()?->id,
            ]
        );

        $result = $sync->refreshBakery($bakeryId, $request->user()?->id);

        return response()->json([
            'data' => $this->buildPayload($bakeryId),
            'refreshed' => $result['refreshed'],
            'needs_connection' => $result['needs_connection'],
            'message' => $result['refreshed']
                ? 'حساب «برق من» وصل شد و ساعت خاموشی امروز و فردا آمد.'
                : 'حساب «برق من» وصل شد؛ '.$result['message'],
        ]);
    }

    /** قطع اتصال حساب «برق من» و پاک‌کردن توکن ذخیره‌شده. */
    public function disconnect(): JsonResponse
    {
        $bakeryId = (int) CurrentBakery::id();
        BarghemanConnection::withoutGlobalScope('bakery')
            ->where('bakery_id', $bakeryId)
            ->update(['token' => null, 'connected_at' => null, 'last_error' => null]);

        return response()->json([
            'data' => $this->buildPayload($bakeryId),
            'message' => 'اتصال «برق من» قطع شد.',
        ]);
    }

    /**
     * ساخت خروجی استاندارد برای اپ موبایل با عادی‌سازی خاموشی‌های روزهای گذشته.
     *
     * @return array<string, mixed>
     */
    private function buildPayload(int $bakeryId): array
    {
        $rows = $this->ensureDefaults($bakeryId);
        $nowTehran = Carbon::now(self::TIMEZONE);
        $todayStr = $nowTehran->toDateString();

        $areas = [];
        $hasOutageToday = false;
        $allNormalToday = $rows->isNotEmpty();
        $lastChecked = null;

        foreach ($rows as $row) {
            $outageDateStr = $row->outage_date?->toDateString();
            $checkedTehran = $row->checked_at?->copy()->setTimezone(self::TIMEZONE);

            if ($checkedTehran !== null && ($lastChecked === null || $checkedTehran->gt($lastChecked))) {
                $lastChecked = $checkedTehran;
            }

            // خاموشی برنامه‌ریزی‌شده‌ای که تاریخش پیش از امروز باشد، خاموشی امروز حساب نمی‌شود.
            $isPastScheduled = $row->status === PowerOutageSchedule::STATUS_SCHEDULED
                && $outageDateStr !== null
                && $outageDateStr < $todayStr;

            $isToday = $row->status === PowerOutageSchedule::STATUS_SCHEDULED
                && $outageDateStr === $todayStr
                && $row->start_time !== null
                && $row->end_time !== null;

            if ($isToday) {
                $hasOutageToday = true;
            }

            $isCheckedNormalToday = $row->status === PowerOutageSchedule::STATUS_NORMAL
                && $checkedTehran !== null
                && $checkedTehran->toDateString() === $todayStr;

            if (! $isCheckedNormalToday) {
                $allNormalToday = false;
            }

            $areas[] = [
                'area_key' => $row->area_key,
                'area_name' => $row->area_name,
                'bill_id' => $row->bill_id,
                'status' => $isPastScheduled ? PowerOutageSchedule::STATUS_UNKNOWN : $row->status,
                'outage_date' => $isPastScheduled ? null : $outageDateStr,
                'start_time' => $isPastScheduled ? null : $row->start_time,
                'end_time' => $isPastScheduled ? null : $row->end_time,
                'reason' => $isPastScheduled ? null : $row->reason,
                'source' => $row->source,
                'checked_at' => $checkedTehran?->toIso8601String(),
                'is_today' => $isToday,
                'sync_error' => $row->last_error,
                'sync_attempted_at' => $row->last_attempt_at?->copy()->setTimezone(self::TIMEZONE)->toIso8601String(),
                'bill_in_account' => $row->bill_in_account,
                'windows' => $this->upcomingWindows($row, $todayStr),
                'tomorrow' => $this->windowsOn($row, $nowTehran->copy()->addDay()->toDateString()),
            ];
        }

        if ($hasOutageToday) {
            $allNormalToday = false;
        }

        $areas = $this->collapseSibAreas($areas);


        $connection = BarghemanConnection::withoutGlobalScope('bakery')
            ->where('bakery_id', $bakeryId)->first();
        $connected = ($connection !== null && $connection->isConnected())
            || trim((string) config('services.bargheman.token', '')) !== '';

        return [
            'areas' => $areas,
            'has_outage_today' => $hasOutageToday,
            'all_normal_today' => $allNormalToday,
            'last_checked_at' => $lastChecked?->toIso8601String(),
            // چک خودکار هر ساعت سرِ ساعت انجام می‌شود (power-outages:refresh).
            'next_check_at' => $nowTehran->copy()->addHour()->startOfHour()->toIso8601String(),
            // اگر بیش از یک ساعت از آخرین بررسی گذشته، داده کهنه است و
            // کارت باید صادقانه همین را بگوید، نه اینکه تازه جا بزند.
            'is_stale' => $connected && ($lastChecked === null || $lastChecked->lt($nowTehran->copy()->subMinutes(60))),
            'server_now' => $nowTehran->toIso8601String(),
            'connection' => [
                'connected' => $connected,
                'mobile' => $connection?->mobile,
                'connected_at' => $connection?->connected_at?->copy()->setTimezone(self::TIMEZONE)->toIso8601String(),
                'last_error' => $connection?->last_error,
            ],
            'alert' => $this->buildAlert($rows, $nowTehran),
            'planning_hint' => $this->buildPlanningHint($rows, $nowTehran),
        ];
    }

    /**
     * اطمینان از وجود دو منطقهٔ پیش‌فرض برای نانوایی جاری (بدون ساخت دادهٔ خاموشی جعلی).
     *
     * @return Collection<int, PowerOutageSchedule>
     */
    private function ensureDefaults(int $bakeryId): Collection
    {
        foreach (PowerOutageSchedule::DEFAULT_AREAS as $areaKey => $meta) {
            PowerOutageSchedule::firstOrCreate(
                ['bakery_id' => $bakeryId, 'area_key' => $areaKey],
                [
                    'area_name' => $meta['area_name'],
                    'bill_id' => $meta['bill_id'],
                    'status' => PowerOutageSchedule::STATUS_UNKNOWN,
                    'source' => PowerOutageSchedule::SOURCE_MANUAL,
                ]
            );
        }

        $order = array_flip(array_keys(PowerOutageSchedule::DEFAULT_AREAS));

        return PowerOutageSchedule::where('bakery_id', $bakeryId)
            ->orderBy('id')
            ->get()
            ->sortBy(fn (PowerOutageSchedule $row) => $order[$row->area_key] ?? 999)
            ->values();
    }

    /**
     * هر دو شناسهٔ سیب استعلام می‌شوند؛ هرکدام جواب داد همان «شهر سیب» است.
     * جواب یعنی بازهٔ خاموشی برگشته یا قبض در حساب تأیید و بررسی موفق بوده.
     * اگر فقط یکی جواب داده، دیگری از کارت حذف می‌شود تا تکراریِ مرده
     * گیج‌کننده نباشد؛ اگر هر دو جواب داده‌اند هر دو با برچسب ۱ و ۲ می‌مانند؛
     * اگر هیچ‌کدام هنوز جواب نداده، هر دو با خطای صادقانه دیده می‌شوند.
     */
    private function collapseSibAreas(array $areas): array
    {
        $answered = [];
        foreach ($areas as $area) {
            if (! in_array($area['area_key'], ['sib', 'sib2'], true)) {
                continue;
            }
            $hasWindows = ! empty($area['windows']);
            $confirmed = ($area['bill_in_account'] ?? null) === true
                && empty($area['sync_error'])
                && ! empty($area['checked_at']);
            if ($hasWindows || $confirmed) {
                $answered[] = $area['area_key'];
            }
        }

        if (count($answered) !== 1) {
            return $areas;
        }

        $winner = $answered[0];
        $result = [];
        foreach ($areas as $area) {
            if (in_array($area['area_key'], ['sib', 'sib2'], true)) {
                if ($area['area_key'] !== $winner) {
                    continue;
                }
                $area['area_name'] = 'شهر سیب';
            }
            $result[] = $area;
        }

        return $result;
    }

    /** بازه‌های امروز و فردای یک منطقه از ستون windows. */
    private function upcomingWindows(PowerOutageSchedule $row, string $todayStr): array
    {
        $windows = is_array($row->windows) ? $row->windows : [];

        return array_values(array_filter(
            $windows,
            fn ($w) => is_array($w) && ($w['date'] ?? '') >= $todayStr
        ));
    }

    /** بازه‌های یک روز مشخص؛ خالی یعنی آن روز خاموشی ثبت نشده است. */
    private function windowsOn(PowerOutageSchedule $row, string $dateStr): array
    {
        return array_values(array_filter(
            $this->upcomingWindows($row, $dateStr),
            fn ($w) => ($w['date'] ?? '') === $dateStr
        ));
    }

    /**
     * هشدار نزدیک‌ترین خاموشی امروز؛ اپ با آن شمارش معکوس و
     * هشدار قبل از قطعی را نشان می‌دهد.
     */
    private function buildAlert($rows, Carbon $nowTehran): ?array
    {
        $todayStr = $nowTehran->toDateString();
        $nowHm = $nowTehran->format('H:i');
        $best = null;

        foreach ($rows as $row) {
            foreach ($this->windowsOn($row, $todayStr) as $window) {
                if ($window['end_time'] <= $nowHm) {
                    continue;
                }
                $candidate = [
                    'area_name' => $row->area_name,
                    'start_time' => $window['start_time'],
                    'end_time' => $window['end_time'],
                    'ongoing' => $window['start_time'] <= $nowHm,
                ];
                if ($best === null || $candidate['start_time'] < $best['start_time']) {
                    $best = $candidate;
                }
            }
            // ثبت دستی امروز هم هشدار دارد، حتی اگر windows خالی باشد.
            if ($row->status === PowerOutageSchedule::STATUS_SCHEDULED
                && $row->outage_date?->toDateString() === $todayStr
                && $row->start_time !== null && $row->end_time !== null
                && $row->end_time > $nowHm) {
                $candidate = [
                    'area_name' => $row->area_name,
                    'start_time' => $row->start_time,
                    'end_time' => $row->end_time,
                    'ongoing' => $row->start_time <= $nowHm,
                ];
                if ($best === null || $candidate['start_time'] < $best['start_time']) {
                    $best = $candidate;
                }
            }
        }

        return $best;
    }

    /** پیشنهاد برنامهٔ خمیر و پخت بر اساس نزدیک‌ترین خاموشی. */
    private function buildPlanningHint($rows, Carbon $nowTehran): ?string
    {
        $alert = $this->buildAlert($rows, $nowTehran);
        if ($alert !== null) {
            return $alert['ongoing']
                ? 'برق '.$alert['area_name'].' تا ساعت '.$alert['end_time'].' خاموش است؛ خمیر بعدی را بعد از وصل‌شدن برق بزنید.'
                : 'خاموشی '.$alert['area_name'].' ساعت '.$alert['start_time'].' تا '.$alert['end_time'].' است؛ پخت را پیش از آن تمام کنید و خمیر بعدی را بعد از ساعت '.$alert['end_time'].' بزنید.';
        }

        $tomorrowStr = $nowTehran->copy()->addDay()->toDateString();
        foreach ($rows as $row) {
            $tomorrow = $this->windowsOn($row, $tomorrowStr);
            if ($tomorrow !== []) {
                $w = $tomorrow[0];

                return 'فردا خاموشی '.$row->area_name.' ساعت '.$w['start_time'].' تا '.$w['end_time'].' است؛ برنامهٔ خمیر فردا را با همین ساعت بچینید.';
            }
        }

        return null;
    }
}
