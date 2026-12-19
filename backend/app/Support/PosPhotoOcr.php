<?php

namespace App\Support;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Http;

/**
 * خواندن خودکار تاریخ، تعداد نان، کل مبلغ و خیرات از روی عکس صفحهٔ
 * «گزارش از سامانه» دستگاه کارتخوان از طریق Cloudflare Workers AI.
 *
 * هر خطایی (تنظیم نبودن سرویس، قطعی یا خوانده نشدن بخشی از عکس) به‌جای
 * خطای ۵۰۰، نتیجهٔ قابل‌استفاده با پیام هشدار برمی‌گرداند تا ثبت دستی
 * همیشه کار کند.
 */
final class PosPhotoOcr
{
    /** قیمت پیش‌فرض هر نان به تومان وقتی قیمت نانوایی صفر است (۱۰۰٬۰۰۰ ریال). */
    public const DEFAULT_BREAD_PRICE_TOMAN = 10000;

    /**
     * @return array{
     *     report_date: ?string,
     *     bread_count: ?int,
     *     charity_rial: ?int,
     *     charity_toman: ?int,
     *     total_paid_rial: ?int,
     *     baker_payout_rial: ?int,
     *     math_verified: bool,
     *     warning: ?string
     * }
     */
    public static function parse(UploadedFile $photo): array
    {
        $url = trim((string) config('services.pos_ocr.url', ''));
        $secret = trim((string) config('services.pos_ocr.secret', ''));
        $timeout = max(5, (int) config('services.pos_ocr.timeout', 20));

        if ($url === '' || $secret === '') {
            return self::fallback('سرویس خواندن خودکار عکس فعال نیست؛ عددها را دستی وارد کنید.');
        }

        $bytes = @file_get_contents($photo->getRealPath() ?: $photo->getPathname());
        if ($bytes === false || $bytes === '') {
            return self::fallback('عکس قابل خواندن نبود؛ عددها را دستی وارد کنید.');
        }

        $mime = $photo->getMimeType() ?: 'image/jpeg';

        try {
            $response = Http::timeout($timeout)
                ->acceptJson()
                ->withHeaders(['X-Pos-Ocr-Secret' => $secret])
                ->post($url, [
                    'image_base64' => base64_encode($bytes),
                    'mime_type' => $mime,
                ]);
        } catch (\Throwable) {
            return self::fallback('خواندن خودکار عکس انجام نشد؛ عددها را دستی وارد کنید.');
        }

        if (! $response->successful()) {
            return self::fallback('خواندن خودکار عکس انجام نشد؛ عددها را دستی وارد کنید.');
        }

        $json = $response->json();
        if (! is_array($json) || ! ($json['ok'] ?? false) || ! is_array($json['data'] ?? null)) {
            return self::fallback('عددهای روی عکس خوانده نشد؛ لطفاً دستی وارد کنید.');
        }

        return self::evaluate($json['data']);
    }

    /**
     * داده‌های خام برگشتی از Worker را اعتبارسنجی و کنترل ریاضی می‌کند.
     *
     * @param  array<string, mixed>  $raw
     * @return array{
     *     report_date: ?string,
     *     bread_count: ?int,
     *     charity_rial: ?int,
     *     charity_toman: ?int,
     *     total_paid_rial: ?int,
     *     baker_payout_rial: ?int,
     *     math_verified: bool,
     *     warning: ?string
     * }
     */
    public static function evaluate(array $raw, ?Carbon $now = null): array
    {
        $today = ($now ?? now())->copy()->startOfDay();

        $reportDate = null;
        $dateWarning = null;
        $rawDate = is_string($raw['report_date_jalali'] ?? null) ? trim($raw['report_date_jalali']) : null;
        if ($rawDate !== null && $rawDate !== '') {
            $parsedDate = Jalali::parse($rawDate);
            if ($parsedDate !== null) {
                if ($parsedDate->copy()->startOfDay()->gte($today)) {
                    $dateWarning = 'تاریخ خوانده‌شده امروز یا آینده است؛ تاریخ را بررسی کنید.';
                } else {
                    $reportDate = $parsedDate->toDateString();
                }
            }
        }

        $breadCount = self::nonNegativeInt($raw['bread_count'] ?? null, 50000);
        $totalPaidRial = self::nonNegativeInt($raw['total_paid_rial'] ?? null);
        $charityRial = self::nonNegativeInt($raw['charity_rial'] ?? null);

        $charityToman = $charityRial !== null
            ? (int) round($charityRial / Money::RIAL_PER_TOMAN)
            : null;
        $bakerPayoutRial = $totalPaidRial !== null
            ? max(0, $totalPaidRial - ($charityRial ?? 0))
            : null;

        $unitPriceToman = PosDeviceReports::breadPrice();
        if ($unitPriceToman <= 0) {
            $unitPriceToman = self::DEFAULT_BREAD_PRICE_TOMAN;
        }
        $unitPriceRial = (int) round($unitPriceToman * Money::RIAL_PER_TOMAN);

        $mathVerified = false;
        $warning = null;

        if ($breadCount === null || $totalPaidRial === null) {
            $warning = $dateWarning ?? 'بخشی از عددهای عکس خوانده نشد؛ لطفاً بررسی و تکمیل کنید.';
        } elseif ($unitPriceRial > 0 && ($breadCount * $unitPriceRial) !== $totalPaidRial) {
            $warning = 'تعداد نان با مبلغ کل همخوانی ندارد؛ عددها را بررسی کنید.';
        } elseif ($charityRial !== null && $charityRial > $totalPaidRial) {
            $warning = 'مبلغ خیرات از مبلغ کل بیشتر است؛ عددها را بررسی کنید.';
        } elseif ($reportDate === null) {
            $warning = $dateWarning ?? 'تاریخ از روی عکس خوانده نشد؛ تاریخ را دستی انتخاب کنید.';
        } else {
            $mathVerified = true;
        }

        return [
            'report_date' => $reportDate,
            'bread_count' => $breadCount,
            'charity_rial' => $charityRial,
            'charity_toman' => $charityToman,
            'total_paid_rial' => $totalPaidRial,
            'baker_payout_rial' => $bakerPayoutRial,
            'math_verified' => $mathVerified,
            'warning' => $warning,
        ];
    }

    private static function nonNegativeInt(mixed $value, ?int $max = null): ?int
    {
        if ($value === null || $value === '') {
            return null;
        }
        if (is_int($value) || is_float($value)) {
            $n = (int) round($value);
        } elseif (is_string($value)) {
            $digits = preg_replace('/[^0-9]/', '', Jalali::toLatinDigits($value));
            if ($digits === '' || $digits === null) {
                return null;
            }
            $n = (int) $digits;
        } else {
            return null;
        }

        if ($n < 0 || ($max !== null && $n > $max)) {
            return null;
        }

        return $n;
    }

    /**
     * @return array{
     *     report_date: null,
     *     bread_count: null,
     *     charity_rial: null,
     *     charity_toman: null,
     *     total_paid_rial: null,
     *     baker_payout_rial: null,
     *     math_verified: false,
     *     warning: string
     * }
     */
    private static function fallback(string $warning): array
    {
        return [
            'report_date' => null,
            'bread_count' => null,
            'charity_rial' => null,
            'charity_toman' => null,
            'total_paid_rial' => null,
            'baker_payout_rial' => null,
            'math_verified' => false,
            'warning' => $warning,
        ];
    }
}
