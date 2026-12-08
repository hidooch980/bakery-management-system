<?php

namespace App\Filament\Pages\Auth;

use App\Rules\NotAGuessablePassword;
use App\Support\PasswordResetBySms;
use DanHarrin\LivewireRateLimiting\Exceptions\TooManyRequestsException;
use DanHarrin\LivewireRateLimiting\WithRateLimiting;
use Filament\Actions\Action;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Form;
use Filament\Notifications\Notification;
use Filament\Pages\Concerns\InteractsWithFormActions;
use Filament\Pages\SimplePage;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Validation\ValidationException;

/**
 * «رمزم را فراموش کرده‌ام» در صفحهٔ ورود پنل، با پیامک.
 *
 * همان مسیر اپ (PasswordResetBySms): شماره، کد شش‌رقمی، رمز تازه.
 * پاسخ برای شمارهٔ ثبت‌شده و ثبت‌نشده یکی است. درخواست کد دو بار در
 * دقیقه و ثبت رمز پنج بار در دقیقه از هر نشانی؛ سقف ساعتی هر شماره و
 * پنج حدس برای هر کد در خود سرویس است.
 */
class RequestPasswordResetBySms extends SimplePage
{
    use InteractsWithFormActions;
    use WithRateLimiting;

    protected static string $view = 'filament.pages.auth.request-password-reset-by-sms';

    public ?array $data = [];

    /** بعد از درخواست کد، فرم کد و رمز تازه نشان داده می‌شود. */
    public bool $codeRequested = false;

    public function mount(): void
    {
        if (Filament::auth()->check()) {
            redirect()->intended(Filament::getUrl());
        }

        $this->form->fill();
    }

    public function form(Form $form): Form
    {
        return $form
            ->schema([
                TextInput::make('phone')
                    ->label('شمارهٔ همراه')
                    ->placeholder('۰۹۱۲۳۴۵۶۷۸۹')
                    ->required()
                    ->maxLength(20)
                    ->disabled(fn (): bool => $this->codeRequested)
                    ->dehydrated()
                    // نه ->tel(): قاعدهٔ آن ارقام فارسی را رد می‌کند.
                    ->extraInputAttributes(['dir' => 'ltr', 'inputmode' => 'tel', 'autocomplete' => 'tel']),
                TextInput::make('code')
                    ->label('کد پیامک‌شده')
                    ->required()
                    ->maxLength(10)
                    ->autocomplete('one-time-code')
                    ->visible(fn (): bool => $this->codeRequested)
                    ->extraInputAttributes(['dir' => 'ltr', 'inputmode' => 'numeric']),
                TextInput::make('password')
                    ->label('رمز تازه')
                    ->password()
                    ->revealable()
                    ->required()
                    ->minLength(8)
                    ->rule(new NotAGuessablePassword)
                    ->same('passwordConfirmation')
                    ->autocomplete('new-password')
                    ->visible(fn (): bool => $this->codeRequested),
                TextInput::make('passwordConfirmation')
                    ->label('تکرار رمز تازه')
                    ->password()
                    ->revealable()
                    ->required()
                    ->dehydrated(false)
                    ->visible(fn (): bool => $this->codeRequested),
            ])
            ->statePath('data');
    }

    public function request(): void
    {
        if ($this->codeRequested) {
            $this->reset_();

            return;
        }

        try {
            $this->rateLimit(2);
        } catch (TooManyRequestsException $exception) {
            $this->tooMany($exception);

            return;
        }

        $data = $this->form->getState();

        PasswordResetBySms::request((string) $data['phone'], request()->ip());

        $this->codeRequested = true;

        Notification::make()
            ->title('اگر این شماره در سامانه باشد، کد تأیید برایش پیامک شد.')
            ->body('کد تا '.self::fa((int) config('sms.code.minutes', 5)).' دقیقه معتبر است.')
            ->success()
            ->send();
    }

    private function reset_(): void
    {
        try {
            $this->rateLimit(5, method: 'reset');
        } catch (TooManyRequestsException $exception) {
            $this->tooMany($exception);

            return;
        }

        $data = $this->form->getState();

        if (! PasswordResetBySms::reset((string) $data['phone'], (string) $data['code'], (string) $data['password'])) {
            throw ValidationException::withMessages([
                'data.code' => 'کد وارد شده نادرست یا منقضی است.',
            ]);
        }

        Notification::make()
            ->title('رمز عبور تغییر کرد. حالا وارد شوید.')
            ->success()
            ->send();

        $this->redirect(Filament::getLoginUrl());
    }

    /** شمارهٔ دیگر یا درخواست دوباره. */
    public function startOver(): void
    {
        $this->codeRequested = false;
        $this->form->fill();
    }

    private function tooMany(TooManyRequestsException $exception): void
    {
        Notification::make()
            ->title('تعداد درخواست‌ها زیاد شد.')
            ->body('لطفاً '.self::fa($exception->secondsUntilAvailable).' ثانیهٔ دیگر دوباره امتحان کنید.')
            ->danger()
            ->send();
    }

    private static function fa(int $n): string
    {
        return strtr((string) $n, ['0' => '۰', '1' => '۱', '2' => '۲', '3' => '۳', '4' => '۴', '5' => '۵', '6' => '۶', '7' => '۷', '8' => '۸', '9' => '۹']);
    }

    public function loginAction(): Action
    {
        return Action::make('login')
            ->link()
            ->label('بازگشت به صفحهٔ ورود')
            ->url(filament()->getLoginUrl());
    }

    public function startOverAction(): Action
    {
        return Action::make('startOver')
            ->link()
            ->label('شمارهٔ دیگر یا ارسال دوبارهٔ کد')
            ->action(fn () => $this->startOver());
    }

    public function getTitle(): string|Htmlable
    {
        return 'بازیابی رمز با پیامک';
    }

    public function getHeading(): string|Htmlable
    {
        return 'بازیابی رمز با پیامک';
    }

    protected function getFormActions(): array
    {
        return [
            Action::make('request')
                ->label(fn (): string => $this->codeRequested ? 'ثبت رمز تازه' : 'ارسال کد')
                ->submit('request'),
        ];
    }

    protected function hasFullWidthFormActions(): bool
    {
        return true;
    }
}
