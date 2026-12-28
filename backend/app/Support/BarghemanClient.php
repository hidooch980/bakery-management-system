<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use RuntimeException;
use Throwable;

/**
 * مشتری سامانهٔ رسمی «برق من» (ساپا) با حساب خود مدیر.
 *
 * مسیر قانونی همین است: مدیر با شمارهٔ خودش کد پیامکی می‌گیرد،
 * توکن حساب خودش روی سرور رمزنگاری‌شده می‌نشیند و استعلام خاموشی
 * با همان توکن انجام می‌شود. هیچ دورزدن، کپچا یا ورود به حساب
 * دیگری در کار نیست.
 */
class BarghemanClient
{
    private string $baseUrl;

    private int $timeout;

    public function __construct()
    {
        $this->baseUrl = rtrim((string) config('services.bargheman.base_url', 'https://uiapi2.saapa.ir'), '/');
        $this->timeout = max(3, (int) config('services.bargheman.timeout', 15));
    }

    /** فرستادن کد پیامکی ورود به شمارهٔ مدیر. */
    public function sendOtp(string $mobile): void
    {
        $response = $this->post('/api/otp/sendCode', ['mobile' => $mobile]);
        if (! $response->successful()) {
            throw new RuntimeException('فرستادن کد پیامکی «برق من» ناموفق بود؛ شماره را بررسی کنید و دوباره تلاش کنید.');
        }
    }

    /**
     * تأیید کد پیامکی و گرفتن توکن حساب مدیر.
     * خود کد هرگز ذخیره یا ثبت نمی‌شود.
     */
    public function verifyOtp(string $mobile, string $code): string
    {
        $response = $this->post('/api/otp/verifyCode', [
            'mobile' => $mobile,
            'code' => $code,
        ]);
        if (! $response->successful()) {
            throw new RuntimeException('کد پیامکی «برق من» تأیید نشد؛ کد تازه بگیرید و دوباره تلاش کنید.');
        }
        $token = self::extractToken($response->json());
        if ($token === null) {
            throw new RuntimeException('ورود به «برق من» انجام شد ولی توکنی برنگشت؛ دوباره تلاش کنید.');
        }

        return $token;
    }

    /**
     * خاموشی‌های برنامه‌ریزی‌شدهٔ یک شناسه قبض از امروز تا فردا.
     *
     * سامانه تاریخ شمسی «۱۴۰۵/۱۰/۰۷» می‌خواهد و همان قالب را در
     * outage_date برمی‌گرداند؛ تبدیل هر دو طرف همین‌جا انجام می‌شود.
     *
     * @return array<int, array{date: string, start_time: string, end_time: string, reason: ?string, address: ?string}>
     */
    public function plannedBlackouts(string $token, string $billId, Carbon $from, Carbon $to): array
    {
        $response = $this->post('/api/ebills/PlannedBlackoutsReport', [
            'bill_id' => $billId,
            'from_date' => Jalali::toLatinDigits((string) Jalali::date($from)),
            'to_date' => Jalali::toLatinDigits((string) Jalali::date($to)),
        ], $token);

        if ($response->status() === 401 || $response->status() === 403) {
            throw new BarghemanAuthExpired;
        }
        if (! $response->successful()) {
            throw new RuntimeException('استعلام خاموشی از «برق من» ناموفق بود.');
        }

        return self::parseBlackouts($response->json());
    }

    /**
     * خواندن بازه‌ها از پاسخ سامانه؛ قالب واقعی:
     * data: [{outage_date, outage_start_time, outage_stop_time, reason_outage, outage_address}]
     * قالب‌های نزدیک دیگر هم پذیرفته می‌شوند تا تغییر جزئی سامانه،
     * استعلام را بی‌صدا خراب نکند.
     *
     * @return array<int, array{date: string, start_time: string, end_time: string, reason: ?string, address: ?string}>
     */
    public static function parseBlackouts(mixed $json): array
    {
        if (! is_array($json)) {
            throw new RuntimeException('پاسخ سامانهٔ «برق من» خوانا نبود.');
        }
        $items = $json['data'] ?? $json['items'] ?? null;
        if (! is_array($items)) {
            // پاسخ نامفهوم هرگز «بدون خاموشی» حساب نمی‌شود.
            throw new RuntimeException('پاسخ سامانهٔ «برق من» خوانا نبود.');
        }

        $windows = [];
        foreach ($items as $item) {
            if (! is_array($item)) {
                continue;
            }
            $date = self::parseOutageDate($item['outage_date'] ?? $item['date'] ?? null);
            $start = self::normalizeTime($item['outage_start_time'] ?? $item['start_time'] ?? $item['from_time'] ?? null);
            $end = self::normalizeTime($item['outage_stop_time'] ?? $item['outage_end_time'] ?? $item['end_time'] ?? $item['to_time'] ?? null);
            if ($date === null || $start === null || $end === null || strcmp($end, $start) <= 0) {
                continue;
            }
            $reason = $item['reason_outage'] ?? $item['reason'] ?? $item['title'] ?? null;
            $address = $item['outage_address'] ?? $item['address'] ?? null;
            $windows[] = [
                'date' => $date,
                'start_time' => $start,
                'end_time' => $end,
                'reason' => is_string($reason) && trim($reason) !== '' ? mb_substr(trim($reason), 0, 255) : null,
                'address' => is_string($address) && trim($address) !== '' ? mb_substr(trim($address), 0, 255) : null,
            ];
        }

        usort($windows, fn ($a, $b) => [$a['date'], $a['start_time']] <=> [$b['date'], $b['start_time']]);

        // بازهٔ تکراری سامانه دوبار نشان داده نمی‌شود.
        return array_values(array_unique($windows, SORT_REGULAR));
    }

    /** یافتن توکن در پاسخ ورود، هرجا که سامانه گذاشته باشدش. */
    public static function extractToken(mixed $json): ?string
    {
        if (! is_array($json)) {
            return null;
        }
        foreach (['token', 'access_token', 'accessToken', 'bearer_token'] as $key) {
            if (isset($json[$key]) && is_string($json[$key]) && trim($json[$key]) !== '') {
                return trim($json[$key]);
            }
        }
        foreach ($json as $value) {
            if (is_array($value) && ($found = self::extractToken($value)) !== null) {
                return $found;
            }
        }

        return null;
    }

    private function post(string $path, array $payload, ?string $token = null)
    {
        try {
            $request = Http::timeout($this->timeout)->acceptJson();
            if ($token !== null) {
                $request = $request->withToken($token);
            }

            return $request->post($this->baseUrl.$path, $payload);
        } catch (Throwable) {
            throw new RuntimeException('ارتباط با سامانهٔ «برق من» برقرار نشد؛ اینترنت سرور را بررسی کنید.');
        }
    }

    /** تاریخ خاموشی شمسی یا میلادی سامانه به تاریخ میلادی ذخیره‌سازی. */
    private static function parseOutageDate(mixed $value): ?string
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }
        $latin = strtr(trim($value), ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']);

        return Jalali::parseFlexible($latin)?->toDateString();
    }

    private static function normalizeTime(mixed $value): ?string
    {
        if (! is_string($value)) {
            return null;
        }
        $latin = strtr(trim($value), ['۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4', '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9']);
        if (preg_match('/^([01]?\d|2[0-3]):([0-5]\d)(?::[0-5]\d)?$/', $latin, $m)) {
            return sprintf('%02d:%02d', (int) $m[1], (int) $m[2]);
        }

        return null;
    }
}

/** توکن حساب مدیر منقضی شده و ورود پیامکی تازه لازم است. */
class BarghemanAuthExpired extends RuntimeException
{
    public function __construct()
    {
        parent::__construct('اتصال «برق من» منقضی شده است؛ مدیر باید دوباره با کد پیامکی وصل شود.');
    }
}
