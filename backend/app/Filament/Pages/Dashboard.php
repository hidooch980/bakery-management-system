<?php

namespace App\Filament\Pages;

use App\Exceptions\AlreadyClaimedException;
use App\Models\BankAccount;
use App\Models\SettlementRequest;
use App\Support\Exclusively;
use App\Support\OwnerHome;
use App\Support\SellerSettlement;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Pages\Dashboard as BaseDashboard;

/**
 * خانهٔ مدیر (طرح ۴) — صفحهٔ اول پنل.
 *
 * فقط سه عدد، مسیر «از آرد تا نان» برای آخرین روز کاری و حداکثر سه کار
 * امروز. ویجت‌های قبلی (پول در یک نگاه، نمودارها، سهمیه و انبار) از این
 * صفحه برداشته شدند تا عددی دو بار نیاید؛ همان ارقام در گزارش‌ها و صفحهٔ
 * هر بخش هست. پنل فقط برای نقش admin باز است، پس این صفحه هم فقط خانهٔ
 * مالک است.
 *
 * درخواست تسویهٔ منتظر فروشنده یک ردیف بالای خانه است، با همان تأیید و رد
 * جدول «درخواست‌های تسویه»: تأیید یک بار پرسیده می‌شود چون پول وارد صندوق
 * می‌شود، و رد بدون علت ثبت نمی‌شود.
 */
class Dashboard extends BaseDashboard
{
    protected static string $view = 'filament.pages.owner-home';

    protected static ?string $title = 'خانه مدیر';

    protected static ?string $navigationLabel = 'خانه';

    // اول فهرست، پیش از «امروز» (-۱۰۰)، چون نشانی /admin همین صفحه است.
    protected static ?int $navigationSort = -200;

    public function getWidgets(): array
    {
        return [];
    }

    /** @return array<string, mixed> */
    public function home(): array
    {
        return OwnerHome::build();
    }

    public function getHeading(): string
    {
        return '';
    }

    private function settlementFrom(array $arguments): ?SettlementRequest
    {
        return SettlementRequest::query()->with('user')->find($arguments['id'] ?? null);
    }

    public function confirmSettlementAction(): Action
    {
        return Action::make('confirmSettlement')
            ->label('تأیید تسویه')
            ->color('success')
            ->requiresConfirmation()
            ->modalHeading(fn (array $arguments) => 'تأیید تسویهٔ '.($this->settlementFrom($arguments)?->user?->name ?? ''))
            ->modalDescription(function (array $arguments) {
                $s = OwnerHome::settlement();
                if (! $s || $s['id'] !== (int) ($arguments['id'] ?? 0)) {
                    return null;
                }

                return 'مبلغ دریافتی '.$s['value'].' '.$s['unit']
                    .' · '.$s['kind_label']
                    .' · بدهی فروشنده بعد از تأیید '.$s['balance_after'].'. '.$s['confirm_text'];
            })
            ->modalSubmitActionLabel('تأیید تسویه')
            ->form(fn (array $arguments) => (float) ($this->settlementFrom($arguments)?->paid_card ?? 0) > 0
                ? [
                    Forms\Components\Select::make('bank_account_id')
                        ->label('واریز کارتخوان به حساب')
                        ->options(BankAccount::pluck('title', 'id'))
                        ->default(BankAccount::cardAccount()?->id)
                        ->required()
                        ->native(false),
                ]
                : [])
            ->action(function (array $arguments, array $data) {
                $request = $this->settlementFrom($arguments);
                if (! $request) {
                    return;
                }
                try {
                    Exclusively::claim(
                        $request,
                        fn (SettlementRequest $s) => $s->is_pending ? null : 'این درخواست قبلاً بررسی شده است.',
                        fn (SettlementRequest $s) => SellerSettlement::confirm(
                            $s,
                            auth()->user(),
                            isset($data['bank_account_id']) ? BankAccount::find($data['bank_account_id']) : null,
                        ),
                    );
                } catch (AlreadyClaimedException $e) {
                    Notification::make()->title($e->getMessage())->warning()->send();

                    return;
                }

                Notification::make()
                    ->title('حساب '.$request->user->name.' تسویه شد')
                    ->body('مبلغ '.$request->amount_formatted.' تأیید شد.')
                    ->success()
                    ->send();
            });
    }

    public function rejectSettlementAction(): Action
    {
        return Action::make('rejectSettlement')
            ->label('رد')
            ->color('danger')
            ->outlined()
            ->modalHeading('رد درخواست تسویه')
            ->modalSubmitActionLabel('رد کن')
            ->form([
                Forms\Components\Textarea::make('reason')
                    ->label('علت رد')
                    ->helperText('برای فروشنده نمایش داده می‌شود.')
                    ->required()
                    ->maxLength(500)
                    ->rows(2),
            ])
            ->action(function (array $arguments, array $data) {
                $request = $this->settlementFrom($arguments);
                if (! $request) {
                    return;
                }
                try {
                    Exclusively::claim(
                        $request,
                        fn (SettlementRequest $s) => $s->is_pending ? null : 'این درخواست قبلاً بررسی شده است.',
                        fn (SettlementRequest $s) => $s->update([
                            'rejected_at' => now(),
                            'rejection_reason' => $data['reason'],
                            'confirmed_by' => auth()->id(),
                        ]),
                    );
                } catch (AlreadyClaimedException $e) {
                    Notification::make()->title($e->getMessage())->warning()->send();

                    return;
                }

                Notification::make()->title('درخواست رد شد')->warning()->send();
            });
    }
}
