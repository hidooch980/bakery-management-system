<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;

/**
 * قفل هوشمند برای هر حساب کاربری (به‌جای محدودیت صرفاً بر پایهٔ IP).
 *
 * پنج تلاش ناموفق پشت‌سرهم، همان حساب را برای ۱۰ دقیقه قفل می‌کند و
 * تعداد تلاش‌های باقی‌مانده یا زمان باقی‌ماندهٔ قفل را شفاف برمی‌گرداند.
 * کلید بر اساس نام کاربری/شمارهٔ یکسان‌شده ساخته می‌شود تا ۰۹۱۵ و +98915
 * یک حساب شمرده شوند.
 */
final class LoginLockout
{
    public const MAX_ATTEMPTS = 5;

    public const LOCKOUT_SECONDS = 600;

    public const LOCKOUT_MINUTES = 10;

    public static function keyFor(string $login): string
    {
        $credentials = LoginName::credentials($login);
        $field = array_key_first($credentials);
        $value = mb_strtolower((string) reset($credentials));

        return hash('sha256', $field.':'.$value);
    }

    /** ثانیه‌های باقی‌مانده از قفل؛ اگر قفل نیست، صفر. */
    public static function retryAfterSeconds(string $login): int
    {
        $lockedUntil = Cache::get(self::lockKey($login));

        if (! is_int($lockedUntil)) {
            return 0;
        }

        $remaining = $lockedUntil - now()->getTimestamp();

        if ($remaining <= 0) {
            Cache::forget(self::lockKey($login));

            return 0;
        }

        return $remaining;
    }

    public static function isLocked(string $login): bool
    {
        return self::retryAfterSeconds($login) > 0;
    }

    /**
     * یک تلاش ناموفق ثبت می‌کند.
     *
     * @return array{locked: bool, attempts: int, remaining: int, retry_after_seconds: int}
     */
    public static function recordFailure(string $login): array
    {
        $already = self::retryAfterSeconds($login);

        if ($already > 0) {
            return [
                'locked' => true,
                'attempts' => self::MAX_ATTEMPTS,
                'remaining' => 0,
                'retry_after_seconds' => $already,
            ];
        }

        $attemptsKey = self::attemptsKey($login);
        $attempts = ((int) Cache::get($attemptsKey, 0)) + 1;

        if ($attempts >= self::MAX_ATTEMPTS) {
            $lockedUntil = now()->addSeconds(self::LOCKOUT_SECONDS)->getTimestamp();
            Cache::put(self::lockKey($login), $lockedUntil, self::LOCKOUT_SECONDS);
            Cache::forget($attemptsKey);

            return [
                'locked' => true,
                'attempts' => $attempts,
                'remaining' => 0,
                'retry_after_seconds' => self::LOCKOUT_SECONDS,
            ];
        }

        Cache::put($attemptsKey, $attempts, self::LOCKOUT_SECONDS);

        return [
            'locked' => false,
            'attempts' => $attempts,
            'remaining' => self::MAX_ATTEMPTS - $attempts,
            'retry_after_seconds' => 0,
        ];
    }

    public static function clear(string ...$logins): void
    {
        foreach ($logins as $login) {
            if (trim($login) === '') {
                continue;
            }

            Cache::forget(self::attemptsKey($login));
            Cache::forget(self::lockKey($login));
        }
    }

    public static function remainingMessage(int $remaining): string
    {
        return self::persianDigits((string) $remaining)
            .' تلاش باقی‌مانده تا قفل '
            .self::persianDigits((string) self::LOCKOUT_MINUTES)
            .' دقیقه‌ای';
    }

    public static function lockedMessage(int $seconds): string
    {
        $minutes = max(1, (int) ceil($seconds / 60));

        return 'حساب به دلیل تلاش‌های ناموفق موقتاً قفل شده است. '
            .self::persianDigits((string) $minutes)
            .' دقیقهٔ دیگر دوباره تلاش کنید.';
    }

    public static function persianDigits(string $value): string
    {
        return strtr($value, [
            '0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴',
            '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹',
        ]);
    }

    private static function attemptsKey(string $login): string
    {
        return 'login-lockout:attempts:'.self::keyFor($login);
    }

    private static function lockKey(string $login): string
    {
        return 'login-lockout:locked:'.self::keyFor($login);
    }
}
