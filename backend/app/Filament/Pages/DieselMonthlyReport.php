<?php

namespace App\Filament\Pages;

use App\Http\Controllers\Api\DieselTankController;
use App\Models\DieselTankReading;
use App\Models\FlourAllocation;
use App\Support\DieselLedger;
use App\Support\Jalali;
use Filament\Actions\Action;
use Filament\Forms;
use Filament\Notifications\Notification;
use Filament\Pages\Page;
use Illuminate\Validation\ValidationException;

class DieselMonthlyReport extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-fire';

    protected static ?string $navigationGroup = 'انبار و سهمیه';

    protected static ?string $navigationLabel = 'گردش ماهانه و انتقال گازوئیل';

    protected static ?string $title = 'گردش ماهانهٔ گازوئیل و انتقال مانده';

    protected static string $view = 'filament.pages.diesel-monthly-report';

    public ?string $month = null;

    public static function canAccess(): bool
    {
        return auth()->user()?->is_active && auth()->user()?->hasRole('admin');
    }

    public function mount(): void
    {
        $this->month = Jalali::format(FlourAllocation::monthStartFor(today()), 'Y/m');
    }

    /**
     * «ثبت سطح واقعی باک»: برآورد منفی یعنی عدد سیستم با باک نمی‌خواند؛ سطح
     * واقعی، مبنای برآورد از این لحظه به بعد می‌شود.
     */
    protected function getHeaderActions(): array
    {
        return [
            Action::make('tankReading')
                ->label('ثبت سطح واقعی باک')
                ->icon('heroicon-o-beaker')
                ->modalHeading('باک گازوئیل')
                ->modalDescription(function () {
                    $state = DieselTankController::state();

                    return 'برآورد فعلی سیستم: '.$state['estimate_display']
                        .($state['negative_since'] ? ' — از '.$state['negative_since'].' منفی است' : '')
                        .'. '.$state['note'];
                })
                ->form([
                    Forms\Components\TextInput::make('litres')
                        ->label('سطح واقعی باک (لیتر)')
                        ->numeric()->minValue(0)->maxValue(100000)->required(),
                    Forms\Components\TextInput::make('note')->label('توضیح')->maxLength(500),
                ])
                ->action(function (array $data) {
                    $now = now();
                    DieselTankReading::create([
                        'user_id' => auth()->id(),
                        'litres' => round((float) $data['litres'], 2),
                        'estimated_litres' => DieselLedger::tankAt($now),
                        'measured_at' => $now,
                        'note' => $data['note'] ?? null,
                    ]);
                    Notification::make()->title('سطح واقعی باک ثبت شد')->success()->send();
                }),
        ];
    }

    public function report(): ?array
    {
        $this->resetErrorBag();
        try {
            return DieselLedger::month($this->month);
        } catch (ValidationException $e) {
            $this->setErrorBag($e->errors());

            return null;
        }
    }
}
