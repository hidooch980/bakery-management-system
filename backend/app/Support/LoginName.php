<?php

namespace App\Support;

use App\Models\User;

/**
 * آنچه کسی در خانهٔ «ایمیل یا شماره» صفحهٔ ورود می‌نویسد.
 *
 * شماره‌ها همه به شکل ۰۹xxxxxxxxx ذخیره شده‌اند، ولی آدم آن را با صفحه‌کلید
 * فارسی، با فاصله، با ۹۸+ یا بدون صفر اول می‌نویسد. بازیابی رمز همین را
 * از قبل یکسان می‌کرد و ورود نمی‌کرد؛ یعنی کسی که رمزش را درست زده بود
 * «اطلاعات ورود نادرست است» می‌شنید. اینجا همان یکسان‌سازی بازیابی رمز
 * (Sms::normalise) به کار می‌رود تا هر دو در یک شماره به یک نفر برسند.
 */
final class LoginName
{
    /** ستونی که باید جست‌وجو شود و مقدار یکسان‌شده‌اش. */
    public static function credentials(string $login): array
    {
        $login = trim(Sms::latinDigits($login));

        if (! str_contains($login, '@')) {
            $phone = Sms::normalise($login);

            if ($phone !== null) {
                return ['phone' => $phone];
            }
        }

        return ['email' => $login];
    }

    public static function findUser(string $login): ?User
    {
        $credentials = self::credentials($login);
        $value = reset($credentials);

        // شمارهٔ یکسان‌شده؛ و برای نشانی، همان ایمیل یا شماره‌ای که
        // پیش از این تغییر هم پذیرفته می‌شد.
        return isset($credentials['phone'])
            ? User::where('phone', $value)->first()
            : User::where('email', $value)->orWhere('phone', $value)->first();
    }
}
