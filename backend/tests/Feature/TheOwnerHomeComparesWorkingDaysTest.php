<?php

namespace Tests\Feature;

use App\Models\Bakery;
use App\Models\ChaneEntry;
use App\Models\DieselAllocation;
use App\Models\DoughEntry;
use App\Models\FlourAllocation as Quota;
use App\Models\Holiday;
use App\Models\Sale;
use App\Models\SettlementRequest;
use App\Models\User;
use App\Support\Money;
use Database\Seeders\BakerySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * بهینه‌سازی خانهٔ مدیر و کارت تأیید تسویه: بعد از تعطیلی با آخرین روز
 * کاری مقایسه می‌شود، روند ماهانه بازده و کسری روزانه است، برآورد منفی
 * باک سطح واقعی حساب نمی‌شود، و درخواست تسویهٔ منتظر بالای خانه می‌آید.
 */
class TheOwnerHomeComparesWorkingDaysTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(BakerySeeder::class);
        Bakery::first()->update(['bread_price' => 5000, 'currency' => 'rial', 'flour_bag_weight_kg' => 40]);
        Money::forgetCache();

        // ۱۷ آذر ۱۴۰۵
        $this->travelTo(Carbon::parse('2026-12-08 10:00:00'));

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
        $this->seller = User::factory()->create(['is_active' => true, 'name' => 'حسن فروشنده']);
        $this->seller->assignRole('seller');
    }

    private function day(int $daysAgo, float $bags, int $chane, int $sold, int $short = 0): void
    {
        $at = now()->subDays($daysAgo)->setTime(9, 0);
        $dough = DoughEntry::create(['user_id' => $this->seller->id, 'bag_count' => $bags]);
        $dough->forceFill(['created_at' => $at])->saveQuietly();
        $entry = ChaneEntry::create([
            'dough_entry_id' => $dough->id, 'user_id' => $this->seller->id, 'chane_count' => $chane,
            'normal_weight_kg' => 0, 'nanino_weight_kg' => 0, 'spray_flour_kg' => 0, 'status' => 'sold',
        ]);
        $entry->forceFill(['created_at' => $at])->saveQuietly();
        foreach ([['cash', $sold, $sold * 5000], ['shortfall', $short, 0]] as [$type, $count, $amount]) {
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

    private function home(): array
    {
        return $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/owner-home')->assertOk()->json('data');
    }

    public function test_بعد_از_تعطیلی_با_آخرین_روز_کاری_مقایسه_می‌شود(): void
    {
        // ۱۴ آذر کار، ۱۵ آذر تعطیل و بی‌داده، ۱۶ آذر کار.
        $this->day(3, 8, 640, 600, 40);
        $this->day(1, 10, 800, 780, 20);

        $home = $this->home();
        $text = collect($home['path']['sentence']['parts'])->pluck('text')->implode('');

        $this->assertTrue($home['path']['has_data']);
        $this->assertStringContainsString('نسبت به آخرین روز کاری، ۱۴ آذر', $text);
        $this->assertStringContainsString('۱۶ آذر', $home['path']['date']);
    }

    public function test_روز_قبل_تعطیل_ثبت_شده_آخرین_روز_کاری_را_نشان_می‌دهد(): void
    {
        // ۱۵ آذر کار، ۱۶ آذر تعطیل ثبت شده.
        $this->day(2, 9, 700, 690, 10);
        $this->day(4, 9, 700, 650, 50);
        Holiday::create(['date' => now()->subDay()->toDateString(), 'title' => 'تعطیل', 'type' => 'shop']);

        $home = $this->home();

        $this->assertTrue($home['path']['has_data']);
        $this->assertStringContainsString('۱۵ آذر', $home['path']['date']);
    }

    public function test_روند_ماهانه_بازده_و_کسری_روزانه_است(): void
    {
        $this->day(1, 10, 800, 760, 40);
        $this->day(40, 10, 820, 800, 20);

        $trend = $this->home()['path']['trend'];

        $this->assertNotNull($trend);
        $lines = implode(' | ', $trend['lines']);
        $this->assertStringContainsString('بازده ماهانه', $lines);
        $this->assertStringContainsString('کسری روزانه', $lines);
    }

    public function test_برآورد_منفی_باک_سطح_واقعی_نیست_و_کار_ثبت_سطح_می‌آید(): void
    {
        DieselAllocation::create([
            'month_start' => Quota::monthStartFor(now()),
            'total_litres' => 1000, 'litres_per_bag' => 5, 'carryover_litres' => 0,
        ]);
        // خمیر بی‌آنکه گازوئیلی تحویل شده باشد: برآورد منفی می‌شود.
        $this->day(1, 20, 1600, 1600);

        $home = $this->home();
        $task = collect($home['tasks'])->firstWhere('key', 'diesel_tank');
        $this->assertNotNull($task);
        $this->assertSame('tank', $task['app']['type']);
        $this->assertStringNotContainsString('−', $task['detail']);

        $state = $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/diesel/tank')->assertOk()->json('data');
        $this->assertTrue($state['is_negative']);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/diesel/tank-readings', ['litres' => 300, 'note' => 'اندازه با خط‌کش'])
            ->assertCreated();

        $state = $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/diesel/tank')->assertOk()->json('data');
        $this->assertFalse($state['is_negative']);
        $this->assertEqualsWithDelta(300, $state['estimate_litres'], 0.01);
        $this->assertNull(collect($this->home()['tasks'])->firstWhere('key', 'diesel_tank'));
    }

    public function test_درخواست_تسویهٔ_منتظر_یک_کارت_بالای_خانه_است(): void
    {
        $this->day(1, 10, 800, 780, 20);
        $request = SettlementRequest::create([
            'user_id' => $this->seller->id, 'amount' => 200_000, 'paid_cash' => 200_000, 'paid_card' => 0,
        ]);

        $card = $this->home()['settlement'];

        $this->assertSame($request->id, $card['id']);
        $this->assertSame('حسن فروشنده', $card['seller']);
        $this->assertSame('ریال', $card['unit']);
        $this->assertSame('تحویل نقدی', $card['kind_label']);
        $this->assertEquals(Money::convert(200_000), $card['amount']);

        // رد بی‌دلیل پذیرفته نمی‌شود.
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/settlement-requests/{$request->id}/reject", [])
            ->assertStatus(422);
        $this->assertNotNull($this->home()['settlement']);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/settlement-requests/{$request->id}/reject", ['reason' => 'مبلغ با صندوق نمی‌خواند'])
            ->assertOk();
        $this->assertNull($this->home()['settlement']);
    }

    public function test_بدون_درخواست_منتظر_کارتی_نیست(): void
    {
        $this->assertNull($this->home()['settlement']);
    }

    public function test_داشبورد_پنل_کارت_تسویه_را_با_دو_دکمه_نشان_می‌دهد(): void
    {
        SettlementRequest::create([
            'user_id' => $this->seller->id, 'amount' => 150_000, 'paid_cash' => 150_000, 'paid_card' => 0,
        ]);

        $this->actingAs($this->admin)->get('/admin')
            ->assertOk()
            ->assertSee('حسن فروشنده')
            ->assertSee('تأیید تسویه')
            ->assertSee('رد');
    }
}
