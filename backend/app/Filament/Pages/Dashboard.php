<?php

namespace App\Filament\Pages;

use App\Support\OwnerHome;
use Filament\Pages\Dashboard as BaseDashboard;

/**
 * خانهٔ مدیر (طرح ۴) — صفحهٔ اول پنل.
 *
 * فقط سه عدد، مسیر «از آرد تا نان» برای روز قبل و حداکثر سه کار امروز.
 * ویجت‌های قبلی (پول در یک نگاه، نمودارها، سهمیه و انبار) از این صفحه
 * برداشته شدند تا عددی دو بار نیاید؛ همان ارقام در گزارش‌ها و صفحهٔ
 * هر بخش هست. پنل فقط برای نقش admin باز است، پس این صفحه هم فقط خانهٔ
 * مالک است.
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
}
