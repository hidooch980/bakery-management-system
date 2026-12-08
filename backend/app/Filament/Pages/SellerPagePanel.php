<?php

namespace App\Filament\Pages;

use App\Filament\Pages\Reports\SellerReportPage;
use App\Support\SellerPage;
use Filament\Pages\Page;
use Livewire\Attributes\Url;

/**
 * «فروشنده» (طرح ۲): مانده، جمع‌بندی، کسری و تسویهٔ این ماه، روزهای اخیر
 * و یک کار. گزارش دوره‌ای «فروشندگان» و «دفتر حساب» سر جایشان هستند.
 */
class SellerPagePanel extends Page
{
    protected static ?string $navigationIcon = 'heroicon-o-user-circle';

    protected static ?string $navigationLabel = 'فروشنده';

    protected static ?string $title = 'فروشنده';

    protected static ?string $slug = 'seller';

    protected static ?int $navigationSort = -150;

    protected static string $view = 'filament.pages.seller-page';

    #[Url(as: 'seller')]
    public ?string $sellerId = null;

    public static function canAccess(): bool
    {
        return (bool) (auth()->user()?->is_active && auth()->user()?->hasRole('admin'));
    }

    public function getHeading(): string
    {
        return '';
    }

    public function sellers()
    {
        return SellerPage::sellers();
    }

    public function page(): ?array
    {
        $sellers = $this->sellers();
        $seller = $this->sellerId ? $sellers->firstWhere('id', (int) $this->sellerId)
            : ($sellers->firstWhere('is_active', true) ?? $sellers->first());

        return $seller ? SellerPage::build($seller) : null;
    }

    public function ledgerUrl(int $sellerId): string
    {
        return SellerLedgerPage::getUrl(['seller' => $sellerId]);
    }

    public function dailyUrl(int $sellerId): ?string
    {
        try {
            return SellerDailyDebtReport::getUrl(['seller' => $sellerId]);
        } catch (\Throwable) {
            return SellerReportPage::getUrl();
        }
    }

    public function settlementsUrl(): ?string
    {
        return Dashboard::getUrl();
    }
}
