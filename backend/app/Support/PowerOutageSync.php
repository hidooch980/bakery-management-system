<?php

namespace App\Support;

use App\Models\BarghemanConnection;
use App\Models\PowerOutageSchedule;
use Carbon\Carbon;
use RuntimeException;

/**
 * همگام‌سازی ساعت خاموشی همهٔ مناطق یک نانوایی با سامانهٔ «برق من».
 *
 * هم دکمهٔ «بررسی آنلاین» در اپ و هم زمان‌بندی ساعتی سرور از همین
 * مسیر می‌روند تا رفتارشان یکی باشد. امروز و فردا با هم گرفته
 * می‌شوند؛ نبودن بازه یعنی «بدون خاموشی» فقط وقتی استعلام واقعاً
 * موفق بوده، و شکست استعلام هرگز وضعیت قبلی را پاک نمی‌کند.
 */
class PowerOutageSync
{
    private const TIMEZONE = 'Asia/Tehran';

    public function __construct(private BarghemanClient $client) {}

    /**
     * @return array{refreshed: bool, message: string, needs_connection: bool}
     */
    public function refreshBakery(int $bakeryId, ?int $userId = null, ?string $onlyAreaKey = null): array
    {
        $connection = BarghemanConnection::withoutGlobalScope('bakery')
            ->where('bakery_id', $bakeryId)->first();
        $token = $connection?->token ?: trim((string) config('services.bargheman.token', ''));

        if (! $token) {
            return [
                'refreshed' => false,
                'needs_connection' => true,
                'message' => 'برای چک آنلاین خاموشی، مدیر یک بار حساب «برق من» خودش را با کد پیامکی وصل کند؛ بعد از آن ساعت‌ها خودکار می‌آیند.',
            ];
        }

        $areas = $this->ensureDefaults($bakeryId);
        if ($onlyAreaKey !== null) {
            $areas = $areas->where('area_key', $onlyAreaKey)->values();
        }
        $now = Carbon::now(self::TIMEZONE);
        $today = $now->copy()->startOfDay();
        $tomorrow = $today->copy()->addDay();

        // بودن هر قبض در حساب مدیر بررسی می‌شود؛ قبضِ نیست، اول با
        // AddBill افزوده می‌شود. اگر باز هم در حساب نبود، دلیل دقیق
        // روی کارت همان منطقه می‌نشیند و منطقهٔ دیگر به‌روز می‌شود.
        $accountBillIds = null;
        try {
            $accountBillIds = $this->client->accountBillIds($token);
            if ($accountBillIds === []) {
                // پاسخ GetBills خوانا نبود یا حسابی خالی است؛ استعلام
                // مستقیم را سد نمی‌کنیم و خطای هر منطقه جدا ثبت می‌شود.
                $accountBillIds = null;
            }
        } catch (BarghemanAuthExpired $e) {
            if ($connection !== null) {
                $connection->update(['token' => null, 'last_error' => $e->getMessage()]);
            }

            return ['refreshed' => false, 'needs_connection' => true, 'message' => $e->getMessage()];
        } catch (RuntimeException) {
            // GetBills شکست خورد؛ استعلام مستقیم هنوز ممکن است کار کند.
            $accountBillIds = null;
        }

        $updated = 0;
        $errors = [];

        foreach ($areas as $area) {
            $billId = BarghemanClient::normalizeBillId($area->bill_id);
            if ($billId === null) {
                $message = 'شناسهٔ قبض '.$area->area_name.' معتبر نیست (باید ۱۳ رقم باشد)؛ شناسهٔ درست را از روی قبض وارد کنید.';
                $area->update(['last_error' => $message, 'last_attempt_at' => $now->copy(), 'bill_in_account' => null]);
                $errors[] = $area->area_name;

                continue;
            }
            if ($area->bill_id !== $billId) {
                $area->update(['bill_id' => $billId]);
            }

            $billMissingFromAccount = false;
            if ($accountBillIds !== null && ! in_array($billId, $accountBillIds, true)) {
                try {
                    $this->client->addBillToAccount($token, $billId);
                    $rechecked = $this->client->accountBillIds($token);
                    if ($rechecked !== []) {
                        $accountBillIds = $rechecked;
                    }
                    if ($accountBillIds === []) {
                        // پاسخ GetBills خوانا نبود یا حسابی خالی است؛ استعلام
                        // مستقیم را سد نمی‌کنیم و خطای هر منطقه جدا ثبت می‌شود.
                        $accountBillIds = null;
                    }
                } catch (BarghemanAuthExpired $e) {
                    if ($connection !== null) {
                        $connection->update(['token' => null, 'last_error' => $e->getMessage()]);
                    }

                    return ['refreshed' => false, 'needs_connection' => true, 'message' => $e->getMessage()];
                } catch (RuntimeException) {
                    // افزودن خودکار نشد؛ پایین با بررسی دوباره معلوم می‌شود.
                }
                // نبودن قبض در فهرست حساب، استعلام مستقیم را سد نمی‌کند:
                // سامانه برای شناسهٔ قبض درست حتی بدون ثبت در حساب هم
                // خاموشی را می‌دهد (هیدوچ همین‌طور کار می‌کرد) و فهرست
                // GetBills ممکن است ناقص خوانده شود. فقط اگر استعلام
                // مستقیم هم شکست خورد، این نکته به دلیل خطا افزوده می‌شود.
                $billMissingFromAccount = ! in_array($billId, $accountBillIds ?? [], true);
                if ($billMissingFromAccount) {
                    $area->update(['bill_in_account' => false]);
                }
            }

            try {
                // خطای گذرای سامانه یک بار خودکار دوباره تلاش می‌شود؛
                // مدیر نباید برای خطای موقت دکمه بزند.
                try {
                    $windows = $this->client->plannedBlackouts($token, $billId, $today, $tomorrow);
                } catch (BarghemanAuthExpired $e) {
                    throw $e;
                } catch (RuntimeException) {
                    $windows = $this->client->plannedBlackouts($token, $billId, $today, $tomorrow);
                }
            } catch (BarghemanAuthExpired $e) {
                $area->update(['last_error' => $e->getMessage(), 'last_attempt_at' => $now->copy()]);
                if ($connection !== null) {
                    $connection->update(['token' => null, 'last_error' => $e->getMessage()]);
                }

                return ['refreshed' => false, 'needs_connection' => true, 'message' => $e->getMessage()];
            } catch (RuntimeException $e) {
                // دلیل دقیق همین منطقه ذخیره می‌شود؛ وضعیت قبلی پاک نمی‌شود.
                $message = $e->getMessage();
                if ($billMissingFromAccount) {
                    $message .= ' شناسهٔ قبض '.$area->area_name.' در حساب «برق من» شما هم نیست و خودکار اضافه نشد؛ در اپ «برق من» آن را به اشتراک‌هایتان اضافه کنید.';
                }
                $area->update(['last_error' => $message, 'last_attempt_at' => $now->copy()]);
                $errors[] = $area->area_name;

                continue;
            }

            $todayWindows = array_values(array_filter($windows, fn ($w) => $w['date'] === $today->toDateString()));
            $first = $todayWindows[0] ?? null;

            $area->update([
                'status' => $first !== null
                    ? PowerOutageSchedule::STATUS_SCHEDULED
                    : PowerOutageSchedule::STATUS_NORMAL,
                'outage_date' => $first['date'] ?? null,
                'start_time' => $first['start_time'] ?? null,
                'end_time' => $first['end_time'] ?? null,
                'reason' => $first['reason'] ?? null,
                'windows' => $windows,
                'source' => PowerOutageSchedule::SOURCE_BARGHEMAN,
                'checked_at' => $now->copy(),
                'last_error' => null,
                'last_attempt_at' => $now->copy(),
                'bill_in_account' => $accountBillIds === null ? $area->bill_in_account : ! $billMissingFromAccount,
                'updated_by' => $userId,
            ]);
            $updated++;
        }

        if ($updated === 0) {
            $firstError = $areas->first()?->fresh()?->last_error;
            if ($connection !== null) {
                $connection->update(['last_error' => $firstError ?: 'ارتباط با سامانهٔ «برق من» برقرار نشد.']);
            }

            return [
                'refreshed' => false,
                'needs_connection' => false,
                'message' => $firstError ?: 'ارتباط با سامانهٔ «برق من» برقرار نشد؛ وضعیت قبلی دست نخورده ماند و می‌توانید دستی ثبت کنید.',
            ];
        }

        if ($connection !== null) {
            $connection->update([
                'last_success_at' => $now->copy(),
                'last_error' => $errors === [] ? null : 'استعلام '.implode(' و ', $errors).' ناموفق بود؛ دلیل روی کارت همان منطقه نوشته شده است.',
            ]);
        }

        return [
            'refreshed' => true,
            'needs_connection' => false,
            'message' => $errors === []
                ? 'ساعت خاموشی امروز و فردا از سامانهٔ «برق من» به‌روزرسانی شد.'
                : 'ساعت برخی مناطق به‌روزرسانی شد، اما '.implode(' و ', $errors).' به‌روز نشد؛ دلیل روی کارت همان منطقه نوشته شده است.',
        ];
    }

    /** ساخت دو منطقهٔ پیش‌فرض اگر هنوز ساخته نشده‌اند. */
    public function ensureDefaults(int $bakeryId)
    {
        foreach (PowerOutageSchedule::DEFAULT_AREAS as $areaKey => $meta) {
            PowerOutageSchedule::withoutGlobalScope('bakery')->firstOrCreate(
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

        return PowerOutageSchedule::withoutGlobalScope('bakery')
            ->where('bakery_id', $bakeryId)
            ->orderBy('id')->get()
            ->sortBy(fn (PowerOutageSchedule $row) => $order[$row->area_key] ?? 999)
            ->values();
    }
}
