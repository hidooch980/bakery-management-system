<?php

namespace App\Support;

use App\Models\BaleLoginCode;
use App\Models\PasswordResetCode;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * ورود بدون رمز با کد ۶ رقمی در پیام‌رسان بله.
 *
 * پاسخ برای شمارهٔ ثبت‌نشده و شمارهٔ متصل‌نشده به بله یکسان است تا
 * نتوان از این مسیر فهرست شماره‌های کارکنان را حدس زد.
 */
final class BaleOtpLogin
{
    public const UNIFORM_SENT_MESSAGE =
        'اگر شمارهٔ شما به ربات بلهٔ خبازی متصل باشد، کد ۶ رقمی برایتان ارسال شد. در غیر این صورت از «ورود با رمز عبور» استفاده کنید.';

    /**
     * @return array{ok: bool, status: int, message: string, data?: array<string, mixed>}
     */
    public static function request(string $rawPhone, ?string $ip): array
    {
        $phone = Sms::normalise($rawPhone);

        if ($phone === null) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'شمارهٔ موبایل معتبر نیست.',
            ];
        }

        $retryAfter = LoginLockout::retryAfterSeconds($phone);

        if ($retryAfter > 0) {
            return [
                'ok' => false,
                'status' => 429,
                'message' => LoginLockout::lockedMessage($retryAfter),
                'data' => [
                    'retry_after_seconds' => $retryAfter,
                    'remaining_attempts' => 0,
                ],
            ];
        }

        if (! BaleAuth::isBotConfigured()) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'ارسال کد از طریق بله در حال حاضر فعال نیست. لطفاً با رمز عبور وارد شوید.',
            ];
        }

        $recent = BaleLoginCode::where('phone', $phone)
            ->where('created_at', '>=', now()->subHour())
            ->count();

        if ($recent >= BaleLoginCode::MAX_PER_HOUR) {
            return [
                'ok' => false,
                'status' => 429,
                'message' => 'تعداد درخواست‌های کد زیاد است. لطفاً کمی بعد دوباره تلاش کنید.',
            ];
        }

        $user = User::where('phone', $phone)->where('is_active', true)->first();

        if ($user === null || blank($user->bale_chat_id)) {
            return [
                'ok' => true,
                'status' => 200,
                'message' => self::UNIFORM_SENT_MESSAGE,
                'data' => [
                    'expires_in_seconds' => BaleLoginCode::EXPIRES_MINUTES * 60,
                    'resend_after_seconds' => 60,
                ],
            ];
        }

        BaleLoginCode::where('phone', $phone)->usable()->update(['used_at' => now()]);

        $code = PasswordResetCode::freshCode();

        $row = BaleLoginCode::create([
            'phone' => $phone,
            'user_id' => $user->id,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes(BaleLoginCode::EXPIRES_MINUTES),
            'requested_ip' => $ip,
        ]);

        $sent = BaleAuth::sendLoginOtp($user, $code, BaleLoginCode::EXPIRES_MINUTES);

        if (! $sent['ok']) {
            $row->update(['used_at' => now()]);

            return [
                'ok' => false,
                'status' => 503,
                'message' => 'ارسال پیام در بله با خطا مواجه شد. لطفاً لحظاتی بعد دوباره تلاش کنید یا با رمز عبور وارد شوید.',
            ];
        }

        return [
            'ok' => true,
            'status' => 200,
            'message' => self::UNIFORM_SENT_MESSAGE,
            'data' => [
                'expires_in_seconds' => BaleLoginCode::EXPIRES_MINUTES * 60,
                'resend_after_seconds' => 60,
            ],
        ];
    }

    /**
     * @return array{ok: bool, status: int, message: string, user?: User, extra?: array<string, mixed>}
     */
    public static function verify(string $rawPhone, string $rawCode): array
    {
        $phone = Sms::normalise($rawPhone);

        if ($phone === null) {
            return [
                'ok' => false,
                'status' => 422,
                'message' => 'شمارهٔ موبایل معتبر نیست.',
            ];
        }

        $retryAfter = LoginLockout::retryAfterSeconds($phone);

        if ($retryAfter > 0) {
            return [
                'ok' => false,
                'status' => 429,
                'message' => LoginLockout::lockedMessage($retryAfter),
                'extra' => [
                    'retry_after_seconds' => $retryAfter,
                    'remaining_attempts' => 0,
                ],
            ];
        }

        $code = Sms::latinDigits(trim($rawCode));

        $row = BaleLoginCode::where('phone', $phone)
            ->usable()
            ->latest('id')
            ->first();

        if ($row === null || ! $row->matches($code)) {
            $row?->increment('attempts');
            $state = LoginLockout::recordFailure($phone);

            if ($state['locked']) {
                return [
                    'ok' => false,
                    'status' => 429,
                    'message' => LoginLockout::lockedMessage($state['retry_after_seconds']),
                    'extra' => [
                        'retry_after_seconds' => $state['retry_after_seconds'],
                        'remaining_attempts' => 0,
                    ],
                ];
            }

            return [
                'ok' => false,
                'status' => 422,
                'message' => 'کد وارد شده نادرست یا منقضی است.',
                'extra' => [
                    'remaining_attempts' => $state['remaining'],
                    'lockout_minutes' => LoginLockout::LOCKOUT_MINUTES,
                    'remaining_attempts_message' => LoginLockout::remainingMessage($state['remaining']),
                ],
            ];
        }

        $user = $row->user;

        if ($user === null || ! $user->is_active) {
            $row->update(['used_at' => now()]);

            return [
                'ok' => false,
                'status' => 403,
                'message' => 'حساب کاربری شما غیرفعال است.',
            ];
        }

        $row->update(['used_at' => now()]);
        LoginLockout::clear($phone, (string) $user->email);

        return [
            'ok' => true,
            'status' => 200,
            'message' => 'ورود موفقیت‌آمیز بود.',
            'user' => $user,
        ];
    }
}
