<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\PowerOutageSchedule;
use App\Support\CurrentBakery;
use Carbon\Carbon;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;
use Throwable;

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
            'source' => $validated['source'] ?? PowerOutageSchedule::SOURCE_MANUAL,
            'checked_at' => $validated['status'] === PowerOutageSchedule::STATUS_UNKNOWN ? null : $nowTehran->copy()->utc(),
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
     * تلاش برای استعلام زنده از سامانه «برق من».
     * اگر توکن تنظیم نشده باشد یا دسترسی ممکن نباشد، بدون خطای ۵۰۰ پیام روشن فارسی برمی‌گرداند.
     */
    public function refresh(Request $request): JsonResponse
    {
        $bakeryId = (int) CurrentBakery::id();
        $areas = $this->ensureDefaults($bakeryId);

        $token = trim((string) config('services.bargheman.token', ''));
        if ($token === '') {
            return response()->json([
                'data' => $this->buildPayload($bakeryId),
                'refreshed' => false,
                'message' => 'همگام‌سازی خودکار با سامانه «برق من» نیاز به تنظیم توکن (BARGHEMAN_TOKEN) و دسترسی از اینترنت ایران دارد. فعلاً می‌توانید وضعیت و ساعت خاموشی را به‌صورت دستی ثبت کنید.',
            ]);
        }

        $endpoint = (string) config('services.bargheman.url', 'https://uiapi.saapa.ir/api/ebills/PlannedBlackoutsReport');
        $timeout = max(3, (int) config('services.bargheman.timeout', 15));
        $nowTehran = Carbon::now(self::TIMEZONE);
        $todayStr = $nowTehran->toDateString();

        $updatedCount = 0;
        $errors = [];

        foreach ($areas as $area) {
            if (! $area->bill_id) {
                continue;
            }

            try {
                $response = Http::timeout($timeout)
                    ->withHeaders([
                        'Authorization' => 'Bearer '.$token,
                        'Accept' => 'application/json',
                    ])
                    ->post($endpoint, [
                        'bill_id' => $area->bill_id,
                        'from_date' => $todayStr,
                        'to_date' => $todayStr,
                    ]);

                if (! $response->successful()) {
                    $errors[] = $area->area_name;

                    continue;
                }

                $json = $response->json();
                $items = $this->extractBlackoutItems($json);
                $matched = $this->pickFirstValidBlackout($items);

                if ($matched !== null) {
                    $area->update([
                        'status' => PowerOutageSchedule::STATUS_SCHEDULED,
                        'outage_date' => $todayStr,
                        'start_time' => $matched['start_time'],
                        'end_time' => $matched['end_time'],
                        'reason' => $matched['reason'],
                        'source' => PowerOutageSchedule::SOURCE_BARGHEMAN,
                        'checked_at' => $nowTehran->copy()->utc(),
                        'updated_by' => $request->user()?->id,
                    ]);
                } else {
                    $area->update([
                        'status' => PowerOutageSchedule::STATUS_NORMAL,
                        'outage_date' => null,
                        'start_time' => null,
                        'end_time' => null,
                        'reason' => null,
                        'source' => PowerOutageSchedule::SOURCE_BARGHEMAN,
                        'checked_at' => $nowTehran->copy()->utc(),
                        'updated_by' => $request->user()?->id,
                    ]);
                }

                $updatedCount++;
            } catch (Throwable) {
                $errors[] = $area->area_name;
            }
        }

        if ($updatedCount === 0) {
            return response()->json([
                'data' => $this->buildPayload($bakeryId),
                'refreshed' => false,
                'message' => 'ارتباط با سامانه «برق من» برقرار نشد. می‌توانید وضعیت خاموشی را به‌صورت دستی ثبت کنید.',
            ]);
        }

        $message = $errors === []
            ? 'وضعیت خاموشی برق از سامانه «برق من» به‌روزرسانی شد.'
            : 'وضعیت برخی مناطق به‌روزرسانی شد، اما استعلام '.implode(' و ', $errors).' ناموفق بود.';

        return response()->json([
            'data' => $this->buildPayload($bakeryId),
            'refreshed' => true,
            'message' => $message,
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
            ];
        }

        if ($hasOutageToday) {
            $allNormalToday = false;
        }

        return [
            'areas' => $areas,
            'has_outage_today' => $hasOutageToday,
            'all_normal_today' => $allNormalToday,
            'last_checked_at' => $lastChecked?->toIso8601String(),
            'server_now' => $nowTehran->toIso8601String(),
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
     * استخراج فهرست خاموشی‌ها از پاسخ‌های مختلف سامانه «برق من».
     *
     * @return array<int, array<string, mixed>>
     */
    private function extractBlackoutItems(mixed $json): array
    {
        if (! is_array($json)) {
            return [];
        }

        $candidates = $json['data'] ?? $json['items'] ?? $json;
        if (! is_array($candidates)) {
            return [];
        }

        return array_values(array_filter($candidates, 'is_array'));
    }

    /**
     * یافتن اولین بازهٔ زمانی معتبر HH:MM در پاسخ سامانه «برق من».
     *
     * @param  array<int, array<string, mixed>>  $items
     * @return array{start_time: string, end_time: string, reason: ?string}|null
     */
    private function pickFirstValidBlackout(array $items): ?array
    {
        foreach ($items as $item) {
            $start = $this->normalizeTime(
                $item['outage_start_time']
                ?? $item['start_time']
                ?? $item['from_time']
                ?? null
            );
            $end = $this->normalizeTime(
                $item['outage_stop_time']
                ?? $item['outage_end_time']
                ?? $item['end_time']
                ?? $item['to_time']
                ?? null
            );

            if ($start !== null && $end !== null && strcmp($end, $start) > 0) {
                $reason = $item['reason_outage'] ?? $item['reason'] ?? $item['title'] ?? null;

                return [
                    'start_time' => $start,
                    'end_time' => $end,
                    'reason' => is_string($reason) && trim($reason) !== '' ? mb_substr(trim($reason), 0, 255) : null,
                ];
            }
        }

        return null;
    }

    private function normalizeTime(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }

        $trimmed = trim($value);
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $trimmed, $m)) {
            return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
        }

        return null;
    }
}
