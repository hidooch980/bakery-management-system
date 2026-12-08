<?php

namespace App\Support;

use App\Models\PasswordResetCode;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

/**
 * بازیابی رمز با پیامک؛ یک مسیر برای اپ و پنل.
 *
 * پیش از این فقط در کنترلر API بود و صفحهٔ ورود پنل هیچ راه بازیابی
 * نداشت. حالا هر دو همین را صدا می‌زنند، پس سقف ساعتی هر شماره، باطل
 * شدن کدهای قبلی، شمارش حدس‌های غلط و خروج همهٔ دستگاه‌ها در هر دو
 * یکی است. کد همیشه پیامکی است، نه بله.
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

        // Counted on the phone number rather than the caller's address:
        // every message costs the shop money and rings somebody's phone,
        // and changing address is easier than changing which number you
        // are pestering.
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

        // Any code still outstanding is spent. Two live codes for one phone
        // doubles the guessing surface for no benefit — somebody who asked
        // twice is reading the newest message.
        PasswordResetCode::where('phone', $phone)->usable()
            ->update(['used_at' => now()]);

        $code = PasswordResetCode::freshCode();

        PasswordResetCode::create([
            'phone' => $phone,
            'user_id' => $user->id,
            'code_hash' => Hash::make($code),
            'expires_at' => now()->addMinutes((int) config('sms.code.minutes', 5)),
            'requested_ip' => $ip,
        ]);

        Sms::send($phone, 'کد بازیابی رمز خبازی ملازهی: '.$code
            .' — تا '.(int) config('sms.code.minutes', 5).' دقیقه معتبر است.', $code);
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

        // Every device signed out. If somebody else knew the old password,
        // this is the moment they stop being able to use it — and the person
        // resetting is about to sign in anyway.
        $user->tokens()->delete();

        $reset->update(['used_at' => now()]);

        return true;
    }
}
