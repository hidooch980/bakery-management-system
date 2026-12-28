<?php

namespace App\Console\Commands;

use App\Models\Bakery;
use App\Support\PowerOutageSync;
use Illuminate\Console\Command;

/**
 * استعلام ساعتی ساعت خاموشی همهٔ نانوایی‌های وصل‌شده به «برق من».
 */
class RefreshPowerOutages extends Command
{
    protected $signature = 'power-outages:refresh';

    protected $description = 'گرفتن ساعت خاموشی امروز و فردا از سامانهٔ «برق من» برای نانوایی‌های وصل‌شده';

    public function handle(PowerOutageSync $sync): int
    {
        foreach (Bakery::query()->pluck('id') as $bakeryId) {
            $result = $sync->refreshBakery((int) $bakeryId);
            $this->line("نانوایی {$bakeryId}: {$result['message']}");
        }

        return self::SUCCESS;
    }
}
