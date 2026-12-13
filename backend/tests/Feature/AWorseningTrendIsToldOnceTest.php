<?php

namespace Tests\Feature;

use App\Models\Bakery;
use App\Models\BaleSetting;
use App\Models\ChaneEntry;
use App\Models\DoughEntry;
use App\Models\Sale;
use App\Models\User;
use App\Support\ManagerAlert;
use App\Support\Money;
use Database\Seeders\BakerySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * اگر بازده یا کسری سه هفتهٔ کامل پشت سر هم بدتر شود، شنبه صبح یک خبر در بله
 * می‌آید؛ برای هفتهٔ کم‌کار، روند ثابت یا بهتر، و ادامهٔ روندی که پیش‌تر
 * گفته شده، نمی‌آید. هیچ پیام واقعی‌ای نمی‌رود: ManagerAlert ساختگی است.
 */
class AWorseningTrendIsToldOnceTest extends TestCase
{
    use RefreshDatabase;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(BakerySeeder::class);
        Bakery::first()->update(['name' => 'خبازی ملازهی', 'bread_price' => 5000, 'currency' => 'toman']);
        Money::forgetCache();
        ManagerAlert::fake();

        // شنبه ۲۱ آذر ۱۴۰۵؛ آخرین هفتهٔ کامل، شنبه ۱۴ تا جمعه ۲۰ آذر (۵ تا ۱۱ دسامبر).
        $this->travelTo(Carbon::parse('2026-12-12 09:30:00'));

        $this->seller = User::factory()->create(['is_active' => true]);
        $this->seller->assignRole('seller');
    }

    /**
     * یک هفتهٔ کامل. $weeksAgo = ۰ یعنی تازه‌ترین هفتهٔ کامل (شنبه ۵ تا جمعه ۱۱ دسامبر).
     * هر روز ۸ کیسه خمیر، چانه به اندازهٔ بازده، و کسریِ ثبت‌شده.
     */
    private function week(int $weeksAgo, float $perBag, int $shortPerDay, int $days = 5): void
    {
        $saturday = Carbon::parse('2026-12-05')->subWeeks($weeksAgo);
        for ($d = 0; $d < $days; $d++) {
            $at = $saturday->copy()->addDays($d)->setTime(9, 0);
            $dough = DoughEntry::create(['user_id' => $this->seller->id, 'bag_count' => 8]);
            $dough->forceFill(['created_at' => $at])->saveQuietly();
            $entry = ChaneEntry::create([
                'dough_entry_id' => $dough->id, 'user_id' => $this->seller->id, 'chane_count' => (int) round(8 * $perBag),
                'normal_weight_kg' => 0, 'nanino_weight_kg' => 0, 'spray_flour_kg' => 0, 'status' => 'sold',
            ]);
            $entry->forceFill(['created_at' => $at])->saveQuietly();
            foreach ([['cash', 500, 2500000], ['shortfall', $shortPerDay, 0]] as [$type, $count, $amount]) {
                if ($count <= 0) {
                    continue;
                }
                $sale = Sale::create([
                    'chane_entry_id' => $entry->id, 'user_id' => $this->seller->id, 'bread_count' => $count,
                    'payment_type' => $type, 'amount' => $amount, 'amount_difference' => 0,
                ]);
                $sale->forceFill(['created_at' => $at])->saveQuietly();
            }
        }
    }

    /** سه هفته، از قدیمی به تازه. */
    private function threeWeeks(array $perBag, array $short): void
    {
        foreach ([2, 1, 0] as $i => $weeksAgo) {
            $this->week($weeksAgo, $perBag[$i], $short[$i]);
        }
    }

    private function alert(string ...$options): void
    {
        $this->artisan('reports:trend-alert', array_fill_keys($options, true))->assertSuccessful();
    }

    public function test_بازده_سه_هفته_بدتر_شود_یک_بار_خبر_می‌دهد_و_در_همان_هفته_تکرار_نمی‌شود(): void
    {
        $this->threeWeeks([82.5, 80.5, 78], [10, 10, 10]);

        $this->alert();
        $this->alert();
        $this->alert('--scheduled');

        $this->assertCount(1, ManagerAlert::sent());
        $text = ManagerAlert::sent()[0];
        $this->assertStringContainsString('خبازی ملازهی', $text);
        $this->assertStringContainsString('بازده: ۸۲٫۵ ← ۸۰٫۵ ← ۷۸ چانه در کیسه', $text);
        $this->assertStringNotContainsString('کسری روزانه', $text);
        $this->assertDoesNotMatchRegularExpression('/[0-9]/', $text);
    }

    public function test_کسری_روزانه_سه_هفته_بالا_برود_خبر_می‌دهد(): void
    {
        $this->threeWeeks([80, 80, 80], [20, 30, 40]);

        $this->alert();

        $this->assertCount(1, ManagerAlert::sent());
        $text = ManagerAlert::sent()[0];
        $this->assertStringContainsString('کسری روزانه: ۲۰ ← ۳۰ ← ۴۰ نان در روز', $text);
        $this->assertStringNotContainsString('بازده:', $text);
        $this->assertStringContainsString('بازده و ضایعات', $text);
    }

    public function test_هر_دو_بدتر_شود_یک_پیام_با_هر_دو_خط_می‌آید(): void
    {
        $this->threeWeeks([82.5, 80.5, 78], [20, 30, 40]);

        $this->alert();

        $this->assertCount(1, ManagerAlert::sent());
        $this->assertStringContainsString('بازده:', ManagerAlert::sent()[0]);
        $this->assertStringContainsString('کسری روزانه:', ManagerAlert::sent()[0]);
        $this->assertSame(1, substr_count(ManagerAlert::sent()[0], '👉'));
    }

    public function test_روند_ثابت_یا_بهتر_یا_کم_خبر_نمی‌دهد(): void
    {
        // ثابت
        $this->threeWeeks([80, 80, 80], [20, 20, 20]);
        $this->alert();
        $this->assertSame([], ManagerAlert::sent());
    }

    public function test_روند_بهتر_خبر_نمی‌دهد(): void
    {
        $this->threeWeeks([78, 80.5, 82.5], [40, 30, 20]);
        $this->alert();
        $this->assertSame([], ManagerAlert::sent());
    }

    public function test_افت_کوچک_یا_کسری_کم_خبر_نمی‌دهد(): void
    {
        // بازده کل ۱٫۵ افت دارد (کمتر از ۲)؛ کسری بالا می‌رود ولی هفتهٔ تازه کمتر از ۲۵ است.
        $this->threeWeeks([80, 79.2, 78.5], [10, 15, 20]);
        $this->alert();
        $this->assertSame([], ManagerAlert::sent());
    }

    public function test_یک_قدم_بدتر_و_یک_قدم_بهتر_خبر_نمی‌دهد(): void
    {
        $this->threeWeeks([80, 76, 78], [20, 50, 30]);
        $this->alert();
        $this->assertSame([], ManagerAlert::sent());
    }

    public function test_هفتهٔ_کم‌کار_یا_تعطیل_حساب_نمی‌شود(): void
    {
        $this->week(2, 82.5, 20);
        $this->week(1, 80.5, 30, 2); // فقط دو روز کار: میانگینش دروغ می‌گوید
        $this->week(0, 78, 40);

        $this->alert();

        $this->assertSame([], ManagerAlert::sent());
    }

    public function test_هفتهٔ_بی‌داده_حساب_نمی‌شود(): void
    {
        $this->week(2, 82.5, 20);
        $this->week(0, 78, 40);

        $this->alert();

        $this->assertSame([], ManagerAlert::sent());
    }

    public function test_هفتهٔ_جاری_ناقص_حساب_نمی‌شود(): void
    {
        // سه هفته بد، ولی اگر امروز شنبهٔ ۵ دسامبر بود، هفتهٔ ۵ تا ۱۱ دسامبر هنوز شروع شده و حساب نمی‌شود.
        $this->threeWeeks([82.5, 80.5, 78], [20, 30, 40]);
        $this->travelTo(Carbon::parse('2026-12-05 09:30:00'));
        $this->alert();
        $this->assertSame([], ManagerAlert::sent());
    }

    public function test_روندی_که_هفتهٔ_پیش_هم_بد_بود_دوباره_خبر_نمی‌دهد(): void
    {
        // چهار هفته افت پیوسته: شروع روند هفتهٔ پیش بوده، نه این هفته.
        foreach ([3, 2, 1, 0] as $i => $weeksAgo) {
            $this->week($weeksAgo, [84.5, 82.5, 80.5, 78][$i], [10, 20, 30, 40][$i]);
        }

        $this->alert();

        $this->assertSame([], ManagerAlert::sent());
    }

    public function test_کلید_ارسال_خودکار_خاموش_باشد_با_scheduled_چیزی_نمی‌رود(): void
    {
        $this->threeWeeks([82.5, 80.5, 78], [20, 30, 40]);

        $this->assertFalse(BaleSetting::current()->scheduled_reports_enabled);
        $this->artisan('reports:trend-alert', ['--scheduled' => true])
            ->expectsOutputToContain('switch off')->assertSuccessful();
        $this->assertSame([], ManagerAlert::sent());

        BaleSetting::current()->update(['scheduled_reports_enabled' => true]);
        $this->alert('--scheduled');
        $this->assertCount(1, ManagerAlert::sent());
    }

    public function test_print_و_dry_run_پیام_را_نشان_می‌دهند_و_نمی‌فرستند(): void
    {
        $this->threeWeeks([82.5, 80.5, 78], [20, 30, 40]);

        foreach (['--print', '--dry-run'] as $flag) {
            $this->artisan('reports:trend-alert', [$flag => true, '--scheduled' => true])
                ->expectsOutputToContain('بازده: ۸۲٫۵ ← ۸۰٫۵ ← ۷۸ چانه در کیسه')
                ->assertSuccessful();
        }
        $this->assertSame([], ManagerAlert::sent());

        // پیش‌نمایش جا را برای ارسال واقعی نمی‌گیرد.
        $this->alert();
        $this->assertCount(1, ManagerAlert::sent());
    }

    public function test_فرمان_شنبه_صبح_با_scheduled_زمان‌بندی_شده_است(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(fn ($e) => str_contains((string) $e->command, 'reports:trend-alert'));

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertStringContainsString('--scheduled', $event->command);
        $this->assertSame('30 9 * * 6', $event->expression);
        $this->assertSame('Asia/Tehran', (string) $event->timezone);
    }
}
