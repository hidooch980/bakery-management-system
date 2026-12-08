<?php

namespace App\Filament\Pages\Auth;

use App\Support\LoginName;
use Filament\Forms\Components\Component;
use Filament\Forms\Components\TextInput;
use Filament\Pages\Auth\Login as BaseLogin;

/**
 * ورود پنل با ایمیل یا شمارهٔ همراه.
 *
 * صفحهٔ پیش‌فرض Filament فقط ایمیل می‌پذیرفت و شماره را پیش از هر
 * بررسی به‌عنوان «ایمیل نامعتبر» رد می‌کرد، در حالی که در اپ همه با
 * شماره وارد می‌شوند. سقف پنج تلاش در دقیقهٔ Filament دست نخورده است.
 */
class Login extends BaseLogin
{
    protected function getEmailFormComponent(): Component
    {
        return TextInput::make('email')
            ->label('ایمیل یا شمارهٔ همراه')
            ->required()
            ->maxLength(255)
            ->autocomplete('username')
            ->autofocus()
            ->extraInputAttributes(['tabindex' => 1, 'dir' => 'ltr']);
    }

    protected function getCredentialsFromFormData(array $data): array
    {
        return [
            ...LoginName::credentials((string) $data['email']),
            'password' => $data['password'],
        ];
    }
}
