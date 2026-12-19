<?php

namespace App\Support;

use App\Models\BaleSetting;
use App\Models\User;
use Illuminate\Support\Facades\URL;

/**
 * ارسال پیام‌های امنیتی ورود از طریق ربات بله (رایگان):
 * کد ورود یک‌بارمصرف، کد بازیابی رمز و هشدار ورود از دستگاه جدید.
 */
final class BaleAuth
{
    /** توکن ربات بله برای نانوایی همین کاربر (بدون وابستگی به نشست فعال). */
    public static function botTokenForUser(User $user): ?string
    {
        $setting = null;

        if ($user->bakery_id !== null) {
            $setting = BaleSetting::acrossBakeries()
                ->where('bakery_id', $user->bakery_id)
                ->first();
        }

        if ($setting === null || blank($setting->bot_token)) {
            $setting = BaleSetting::acrossBakeries()
                ->whereNotNull('bot_token')
                ->first();
        }

        return filled($setting?->bot_token) ? (string) $setting->bot_token : null;
    }

    /** آیا اصلاً ربات بله روی سامانه تنظیم شده است؟ */
    public static function isBotConfigured(): bool
    {
        return BaleSetting::acrossBakeries()
            ->whereNotNull('bot_token')
            ->get()
            ->contains(fn (BaleSetting $s) => filled($s->bot_token));
    }

    /** @return array{ok: bool, error: ?string} */
    public static function sendLoginOtp(User $user, string $code, int $minutes): array
    {
        $token = self::botTokenForUser($user);

        if ($token === null || blank($user->bale_chat_id)) {
            return ['ok' => false, 'error' => 'not_configured'];
        }

        $text = "کد ورود به خبازی ملازهی: {$code}\n"
            .'تا '.LoginLockout::persianDigits((string) $minutes)." دقیقه معتبر است.\n"
            .'اگر شما درخواست ورود نداده‌اید، این پیام را نادیده بگیرید.';

        return BaleNotifier::sendMessage($token, (string) $user->bale_chat_id, $text);
    }

    /** ارسال کد بازیابی رمز از طریق بله (رایگان). در صورت موفقیت true برمی‌گرداند. */
    public static function sendPasswordResetCode(User $user, string $code, int $minutes): bool
    {
        $token = self::botTokenForUser($user);

        if ($token === null || blank($user->bale_chat_id)) {
            return false;
        }

        $text = "کد بازیابی رمز عبور خبازی ملازهی: {$code}\n"
            .'تا '.LoginLockout::persianDigits((string) $minutes)." دقیقه معتبر است.\n"
            .'این کد را در اختیار دیگران قرار ندهید.';

        $result = BaleNotifier::sendMessage($token, (string) $user->bale_chat_id, $text);

        return $result['ok'] === true;
    }

    /**
     * هشدار ورود از دستگاه جدید در بله همراه با دکمهٔ امضاشدهٔ «من نبودم».
     * خطای شبکه یا بله هرگز نباید جلوی ورود کاربر را بگیرد.
     */
    public static function sendNewDeviceAlert(User $user, int $tokenId, string $deviceName): void
    {
        if (blank($user->bale_chat_id)) {
            return;
        }

        $botToken = self::botTokenForUser($user);

        if ($botToken === null) {
            return;
        }

        try {
            $revokeUrl = URL::temporarySignedRoute(
                'auth.revoke-device',
                now()->addHours(24),
                ['user' => $user->id, 'token' => $tokenId],
            );

            $when = Jalali::dateTime(now()) ?? now()->timezone('Asia/Tehran')->format('Y/m/d H:i');

            $text = "🔐 ورود از دستگاه جدید به خبازی ملازهی\n"
                ."دستگاه: {$deviceName}\n"
                ."زمان (تهران): {$when}\n\n"
                ."اگر خودتان نبودید، با دکمهٔ زیر همین الان این دستگاه را خارج کنید:\n"
                .$revokeUrl;

            $replyMarkup = [
                'inline_keyboard' => [
                    [
                        [
                            'text' => 'من نبودم (خروج این دستگاه)',
                            'url' => $revokeUrl,
                        ],
                    ],
                ],
            ];

            BaleNotifier::sendMessage($botToken, (string) $user->bale_chat_id, $text, $replyMarkup);
        } catch (\Throwable) {
            // اختلال بله نباید ورود کاربر را متوقف کند.
        }
    }
}
