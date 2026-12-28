<?php

namespace App\Support;

use Carbon\Carbon;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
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
        $response = $this->post('/api/otp/sendCode', ['mobile' => self::normalizeMobile($mobile)]);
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
            'mobile' => self::normalizeMobile($mobile),
            'code' => self::normalizeDigits($code),
        ]);
        if (! $response->successful()) {
            throw new RuntimeException('کد پیامکی «برق من» تأیید نشد؛ کد اشتباه یا منقضی شده است. کد تازه بگیرید و دوباره تلاش کنید.');
        }
        $token = self::extractToken($response->json());
        if ($token === null) {
            throw new RuntimeException('کد پیامکی درست بود ولی سامانهٔ «برق من» توکن ورود برنگرداند؛ چند دقیقه بعد دوباره تلاش کنید.');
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
            throw new BarghemanAreaException(self::apiErrorMessage($response->json(), $response->status()));
        }

        return self::parseBlackouts($response->json());
    }

    /**
     * شناسهٔ قبض‌های ثبت‌شده در حساب مدیر (GetBills).
     *
     * استعلام خاموشی قبضی که در حساب نیست ممکن است بی‌صدا خالی یا
     * خطا برگردد؛ برای همین پیش از استعلام، بودن هر قبض در حساب
     * بررسی می‌شود تا دلیل به‌روزنشدن یک منطقه دقیق معلوم باشد.
     *
     * @return array<int, string>
     */
    public function accountBillIds(string $token): array
    {
        try {
            $response = Http::timeout($this->timeout)->acceptJson()
                ->withToken($token)
                ->get($this->baseUrl.'/api/ebills/GetBills');
        } catch (Throwable) {
            throw new RuntimeException('ارتباط با سامانهٔ «برق من» برقرار نشد؛ اینترنت سرور را بررسی کنید.');
        }
        if ($response->status() === 401 || $response->status() === 403) {
            throw new BarghemanAuthExpired;
        }
        if (! $response->successful()) {
            throw new BarghemanAreaException(self::apiErrorMessage($response->json(), $response->status()));
        }

        $billIds = self::extractBillIds($response->json());
        if ($billIds === []) {
            // فقط شکل پاسخ ثبت می‌شود، نه مقدارها؛ تا اگر سامانه قالب
            // تازه‌ای داد، از روی کلیدها بشود شناختش، بی‌آنکه دادهٔ
            // شخصی یا توکن وارد لاگ شود.
            Log::info('bargheman.getbills.no_bill_id_recognized', [
                'shape' => self::responseShape($response->json()),
            ]);
        }

        return $billIds;
    }

    /** افزودن یک شناسهٔ قبض به حساب مدیر (AddBill). */
    public function addBillToAccount(string $token, string $billId): void
    {
        $response = $this->post('/api/ebills/AddBill', [
            'bill_id' => self::normalizeBillId($billId),
        ], $token);
        if ($response->status() === 401 || $response->status() === 403) {
            throw new BarghemanAuthExpired;
        }
        if (! $response->successful()) {
            throw new BarghemanAreaException(self::apiErrorMessage($response->json(), $response->status()));
        }
    }

    /** شناسهٔ قبض را به ۱۳ رقم لاتین تمیز تبدیل می‌کند؛ نامعتبر یعنی null. */
    public static function normalizeBillId(?string $billId): ?string
    {
        if ($billId === null) {
            return null;
        }
        $digits = self::normalizeDigits($billId);

        return preg_match('/^\d{13}$/', $digits) ? $digits : null;
    }

    /**
     * یافتن شناسهٔ قبض‌ها در پاسخ GetBills، هرجا و با هر قالبی که
     * سامانه گذاشته باشدشان.
     *
     * سامانه ممکن است شناسه را با کلیدی جز bill_id (مثل id یا code
     * یا ebillId)، به‌صورت عدد، با ارقام فارسی/عربی، با صفر اول، یا
     * چسبیده و تقسیم‌شده در یک رشته برگرداند؛ برای همین همهٔ مقدارهای
     * پاسخ در هر عمقی اسکن می‌شوند و هر توالی ۱۳ رقمی شناسهٔ قبض
     * حساب می‌شود، نه فقط مقدار چند کلید مشخص.
     *
     * @return array<int, string>
     */
    public static function extractBillIds(mixed $json): array
    {
        $found = [];
        $walk = function (mixed $node) use (&$walk, &$found): void {
            if (is_array($node)) {
                foreach ($node as $value) {
                    $walk($value);
                }

                return;
            }
            if (! is_string($node) && ! is_int($node) && ! is_float($node)) {
                return;
            }
            foreach (self::billIdsInValue((string) $node) as $billId) {
                if (! in_array($billId, $found, true)) {
                    $found[] = $billId;
                }
            }
        };
        $walk($json);

        return $found;
    }

    /**
     * شناسه‌های قبض نهفته در یک مقدار: ارقام فارسی/عربی لاتین
     * می‌شوند، جداکننده‌های میان رقم‌ها برداشته می‌شوند و هر توالی
     * ۱۳ رقمی (با صفر اولِ اضافه هم) برداشته می‌شود.
     *
     * @return array<int, string>
     */
    private static function billIdsInValue(string $value): array
    {
        $latin = strtr($value, [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);
        // جداکنندهٔ میان رقم‌ها (فاصله، خط تیره، اسلش) شناسهٔ
        // تقسیم‌شده را یکی می‌کند، بی‌آنکه رقم‌های دو عدد جدا به هم بچسبند.
        $joined = (string) preg_replace('/(?<=\d)[\s\-_\/]+(?=\d)/', '', $latin);

        $ids = [];
        if (preg_match_all('/(?<!\d)0*(\d{13})(?!\d)/', $joined, $matches)) {
            foreach ($matches[1] as $digits) {
                $ids[] = $digits;
            }
        }

        return $ids;
    }

    /**
     * شکل پاسخ برای تشخیص امن: فقط کلیدها و نوع مقدارها، هرگز خود
     * مقدارها؛ توکن و دادهٔ شخصی وارد لاگ نمی‌شود.
     *
     * @return array<int, string>
     */
    public static function responseShape(mixed $json, string $prefix = '', int $depth = 0): array
    {
        if (! is_array($json) || $depth > 4) {
            return [$prefix.':'.get_debug_type($json)];
        }
        $shape = [];
        foreach ($json as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (is_array($value)) {
                $shape = [...$shape, ...self::responseShape($value, $path, $depth + 1)];
            } else {
                $shape[] = $path.':'.get_debug_type($value);
            }
            if (count($shape) >= 60) {
                break;
            }
        }

        return array_slice(array_unique($shape), 0, 60);
    }

    /** پیام خطای خود سامانه، اگر در پاسخ باشد؛ وگرنه پیام روشن فارسی با کد وضعیت. */
    public static function apiErrorMessage(mixed $json, int $status): string
    {
        $message = null;
        $walk = function (mixed $node) use (&$walk, &$message): void {
            if ($message !== null || ! is_array($node)) {
                return;
            }
            foreach ($node as $key => $value) {
                if (is_string($key)
                    && in_array(strtolower($key), ['message', 'error', 'errormessage', 'error_message', 'title'], true)
                    && is_string($value) && trim($value) !== '') {
                    $message = mb_substr(trim($value), 0, 200);

                    return;
                }
                if (is_array($value)) {
                    $walk($value);
                }
            }
        };
        $walk($json);

        return $message !== null
            ? 'سامانهٔ «برق من» خطا داد: '.$message
            : 'استعلام خاموشی از «برق من» ناموفق بود (کد '.$status.').';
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
        // پاسخ خطادار با وضعیت ۲۰۰ (success/status منفی) هرگز خالیِ
        // «بدون خاموشی» حساب نمی‌شود، حتی اگر data خالی همراهش باشد.
        $successFlag = $json['success'] ?? $json['isSuccess'] ?? $json['is_success'] ?? null;
        $statusFlag = $json['status'] ?? null;
        if ($successFlag === false || $statusFlag === false
            || (is_int($statusFlag) && $statusFlag >= 400)) {
            $apiMessage = self::apiErrorMessage($json, 200);
            if (preg_match('/منقضی|وارد شوید|مجدداً وارد|unauthori[sz]ed|token.*expir|expir.*token/iu', $apiMessage)) {
                throw new BarghemanAuthExpired;
            }
            throw new BarghemanAreaException($apiMessage === 'استعلام خاموشی از «برق من» ناموفق بود (کد 200).'
                ? 'سامانهٔ «برق من» برای این شناسه قبض پاسخ ناموفق داد.'
                : $apiMessage);
        }
        $items = $json['data'] ?? $json['items'] ?? null;
        if (! is_array($items)) {
            // سامانه گاهی انقضای ورود را با وضعیت ۲۰۰ و پیام خطا می‌گوید؛
            // آن حالت باید اتصال دوباره بخواهد، نه خطای بی‌پایان ساعتی.
            $apiMessage = self::apiErrorMessage($json, 200);
            if (preg_match('/منقضی|وارد شوید|مجدداً وارد|unauthori[sz]ed|token.*expir|expir.*token/iu', $apiMessage)) {
                throw new BarghemanAuthExpired;
            }
            // پاسخ نامفهوم هرگز «بدون خاموشی» حساب نمی‌شود؛ اگر سامانه
            // پیام خطا داده، همان دلیل دقیق روی کارت منطقه می‌نشیند.
            throw new BarghemanAreaException(self::apiErrorMessage($json, 200) === 'استعلام خاموشی از «برق من» ناموفق بود (کد 200).'
                ? 'پاسخ سامانهٔ «برق من» خوانا نبود.'
                : self::apiErrorMessage($json, 200));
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

        if ($items !== [] && $windows === []) {
            // سامانه بازه فرستاده ولی هیچ‌کدام خوانا نیست؛ این «بدون
            // خاموشی» نیست، پاسخ خوانا نبوده است.
            throw new BarghemanAreaException('پاسخ سامانهٔ «برق من» خوانا نبود؛ بازهٔ خاموشی با قالب شناخته‌شده برنگشت.');
        }

        usort($windows, fn ($a, $b) => [$a['date'], $a['start_time']] <=> [$b['date'], $b['start_time']]);

        // بازهٔ تکراری سامانه دوبار نشان داده نمی‌شود.
        return array_values(array_unique($windows, SORT_REGULAR));
    }

    /**
     * یافتن توکن در پاسخ ورود، هرجا که سامانه گذاشته باشدش.
     *
     * سامانهٔ ساپا توکن را با کلید `Token` (حرف بزرگ) برمی‌گرداند؛
     * مقایسهٔ کلیدها بدون حساسیت به بزرگی و کوچکی حروف انجام می‌شود
     * تا `Token` و `token` و `AccessToken` همه خوانده شوند.
     */
    public static function extractToken(mixed $json): ?string
    {
        if (! is_array($json)) {
            return null;
        }
        $tokenKeys = ['token', 'access_token', 'accesstoken', 'bearer_token', 'bearertoken'];
        foreach ($json as $key => $value) {
            if (is_string($key) && in_array(strtolower($key), $tokenKeys, true)
                && is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }
        foreach ($json as $value) {
            if (is_array($value) && ($found = self::extractToken($value)) !== null) {
                return $found;
            }
        }

        return null;
    }

    /** ارقام فارسی و عربی و فاصله و خط تیره را به ارقام لاتین تمیز تبدیل می‌کند. */
    public static function normalizeDigits(string $value): string
    {
        $latin = strtr(trim($value), [
            '۰' => '0', '۱' => '1', '۲' => '2', '۳' => '3', '۴' => '4',
            '۵' => '5', '۶' => '6', '۷' => '7', '۸' => '8', '۹' => '9',
            '٠' => '0', '١' => '1', '٢' => '2', '٣' => '3', '٤' => '4',
            '٥' => '5', '٦' => '6', '٧' => '7', '٨' => '8', '٩' => '9',
        ]);

        return (string) preg_replace('/[\s\-()]+/u', '', $latin);
    }

    /** شمارهٔ موبایل را به قالب 09xxxxxxxxx درمی‌آورد (+98 و 0098 و 98 پذیرفته می‌شوند). */
    public static function normalizeMobile(string $mobile): string
    {
        $digits = self::normalizeDigits($mobile);
        if (str_starts_with($digits, '+98')) {
            $digits = '0'.substr($digits, 3);
        } elseif (str_starts_with($digits, '0098')) {
            $digits = '0'.substr($digits, 4);
        } elseif (str_starts_with($digits, '98') && strlen($digits) === 12) {
            $digits = '0'.substr($digits, 2);
        }

        return $digits;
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

/** خطای استعلام یک منطقه؛ پیامش عیناً روی کارت همان منطقه نشان داده می‌شود. */
class BarghemanAreaException extends RuntimeException {}
