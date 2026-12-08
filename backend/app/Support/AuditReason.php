<?php

namespace App\Support;

/**
 * دلیلِ تغییری که الان در حال انجام است.
 *
 * ردِ تغییر (RecordsAudit) آن را کنار قبل و بعد می‌نویسد. دلیل یا صریحاً
 * برای یک کار تنظیم می‌شود (مثلاً در ویرایش از اپ) یا از فیلد
 * `edit_reason` درخواست خوانده می‌شود.
 */
final class AuditReason
{
    private static ?string $reason = null;

    public static function set(?string $reason): void
    {
        $reason = $reason === null ? null : trim($reason);
        self::$reason = $reason === '' ? null : mb_substr($reason, 0, 500);
    }

    public static function forget(): void
    {
        self::$reason = null;
    }

    public static function current(): ?string
    {
        if (self::$reason !== null) {
            return self::$reason;
        }

        $request = app()->bound('request') ? request() : null;
        $fromRequest = $request?->input('edit_reason');

        if (! is_string($fromRequest) || trim($fromRequest) === '') {
            return null;
        }

        return mb_substr(trim($fromRequest), 0, 500);
    }

    /** کاری را با یک دلیل مشخص انجام می‌دهد و بعد دلیل قبلی را برمی‌گرداند. */
    public static function during(?string $reason, callable $work): mixed
    {
        $previous = self::$reason;
        self::set($reason);

        try {
            return $work();
        } finally {
            self::$reason = $previous;
        }
    }
}
