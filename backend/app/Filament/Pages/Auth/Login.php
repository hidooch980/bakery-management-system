<?php

namespace App\Filament\Pages\Auth;

use App\Support\LoginLockout;
use App\Support\LoginName;
use Filament\Forms\Components\Component;
use Filament\Forms\Components\TextInput;
use Filament\Http\Responses\Auth\Contracts\LoginResponse;
use Filament\Pages\Auth\Login as BaseLogin;
use Illuminate\Validation\ValidationException;

/**
 * ورود پنل با ایمیل یا شمارهٔ همراه همراه با قفل هوشمند هر حساب (۵ تلاش → ۱۰ دقیقه).
 */
class Login extends BaseLogin
{
    public function authenticate(): ?LoginResponse
    {
        $data = $this->form->getState();
        $login = (string) ($data['email'] ?? '');

        $retryAfter = LoginLockout::retryAfterSeconds($login);

        if ($retryAfter > 0) {
            throw ValidationException::withMessages([
                'data.email' => LoginLockout::lockedMessage($retryAfter),
            ]);
        }

        try {
            $response = parent::authenticate();
        } catch (ValidationException $e) {
            $state = LoginLockout::recordFailure($login);

            if ($state['locked']) {
                throw ValidationException::withMessages([
                    'data.email' => LoginLockout::lockedMessage($state['retry_after_seconds']),
                ]);
            }

            throw ValidationException::withMessages([
                'data.email' => 'اطلاعات ورود نادرست است. '.LoginLockout::remainingMessage($state['remaining']),
            ]);
        }

        LoginLockout::clear($login);

        return $response;
    }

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
