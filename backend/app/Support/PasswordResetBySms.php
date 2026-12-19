<?php

namespace App\Support;

use App\Models\PasswordResetCode;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * بازیابی رمز یکپارچه برای اپ و پنل:
 * اول از طریق پیام‌رسان بله (رایگان) اگر کاربر به ربات متصل باشد،
 * وگرنه از طریق پیامک به‌عنوان مسیر پشتیبان.
 */
final class PasswordResetBySms
{
    /**
     * کد را برای صاحب شماره می‌فرستد، اگر کسی باشد. جواب برای شمارهٔ
     * ثبت‌شده و ثبت‌نشده یکی است، پس برگشتی ندارد.
     */
    public static function request(string $rawPhone, ?string $ip): void
    {
        $phone = Sms::normalise($rawPhone);

        if ($phone === null) {
            return;
        }

        $recent = PasswordResetCode::where('phone', $phone)
            ->where('created_at', '>=', now()->subHour())
            ->count();

        if ($recent >= (int) config('sms.code.per_hour', 3)) {
            return;
        }

        $user = User::where('phone', $phone)->where('is_active', true)->first();

        if ($user === null) {
            return;
        }

        PasswordResetCode::where('phone', $phone)->usable()
            ->update(['used_at' => now()]);

        $code = PasswordResetCode::freshCode();
        $minutes = (int) config('sms.code.minutes', 5);

        PasswordResetCode::create([
            'phone' => $phone,
            'user_id' => $user->id,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes($minutes),
            'requested_ip' => $ip,
        ]);

        // اولویت با بله (رایگان) است؛ فقط اگر بله متصل نباشد یا ارسال نشود، پیامک می‌رود.
        if (BaleAuth::sendPasswordResetCode($user, $code, $minutes)) {
            return;
        }

        Sms::send($phone, 'کد بازیابی رمز خبازی ملازهی: '.$code
            .' — تا '.$minutes.' دقیقه معتبر است.', $code);
    }

    /**
     * رمز تازه را می‌گذارد اگر کد درست و تازه باشد. هر حدس غلط از سهم
     * همان کد کم می‌شود.
     */
    public static function reset(string $rawPhone, string $code, string $password): bool
    {
        $phone = Sms::normalise($rawPhone);

        if ($phone === null) {
            return false;
        }

        $reset = PasswordResetCode::where('phone', $phone)
            ->usable()
            ->latest('id')
            ->first();

        if ($reset === null) {
            return false;
        }

        if (! $reset->matches(Sms::latinDigits(trim($code)))) {
            $reset->increment('attempts');

            return false;
        }

        $user = $reset->user;

        if ($user === null || ! $user->is_active) {
            return false;
        }

        $user->update(['password' => $password]);

        // خروج همهٔ دستگاه‌ها و باز کردن قفل احتمالی حساب پس از تغییر رمز.
        $user->tokens()->delete();
        LoginLockout::clear($phone, (string) $user->email);

        $reset->update(['used_at' => now()]);

        return true;
    }
}
