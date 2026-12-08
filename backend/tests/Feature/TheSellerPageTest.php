<?php

namespace Tests\Feature;

use App\Models\Bakery;
use App\Models\ChaneEntry;
use App\Models\DoughEntry;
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
 * گزارش فروشنده (طرح ۲): مانده، کسری باز، نقد نزد فروشنده، جمع‌بندی،
 * روزهای اخیر و یک کار — همان بخش‌های طرح و نه بیشتر.
 */
class TheSellerPageTest extends TestCase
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
        $this->travelTo(Carbon::parse('2026-12-08 10:00:00'));

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
        $this->seller = User::factory()->create(['is_active' => true, 'name' => 'صالح']);
        $this->seller->assignRole('seller');
    }

    private function day(int $daysAgo, int $card, int $short): void
    {
        $at = now()->subDays($daysAgo)->setTime(9, 0);
        $dough = DoughEntry::create(['user_id' => $this->seller->id, 'bag_count' => 5]);
        $entry = ChaneEntry::create([
            'dough_entry_id' => $dough->id, 'user_id' => $this->seller->id, 'chane_count' => $card + $short,
            'normal_weight_kg' => 0, 'nanino_weight_kg' => 0, 'spray_flour_kg' => 0, 'status' => 'sold',
        ]);
        foreach ([['card', $card, $card * 5000], ['shortfall', $short, 0]] as [$type, $count, $amount]) {
            $sale = Sale::create([
                'chane_entry_id' => $entry->id, 'user_id' => $this->seller->id, 'bread_count' => $count,
                'payment_type' => $type, 'amount' => $amount, 'amount_difference' => 0,
            ]);
            $sale->forceFill(['created_at' => $at] + ($type === 'shortfall'
                ? ['shortfall_count' => $count, 'shortfall_amount' => Money::toToman($count * 5000)]
                : ['shortfall_count' => null, 'shortfall_amount' => null]))->saveQuietly();
        }
    }

    public function test_صفحهٔ_فروشنده_همان_بخش‌های_طرح_را_دارد(): void
    {
        $this->day(1, 748, 70);
        $this->day(2, 700, 40);
        SettlementRequest::create(['user_id' => $this->seller->id, 'amount' => 100_000, 'paid_cash' => 100_000, 'paid_card' => 0]);

        $data = $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/seller-page')->assertOk()->json('data');
        $page = $data['page'];

        $this->assertSame([['id' => $this->seller->id, 'name' => 'صالح']], $data['sellers']);
        $this->assertSame('صالح', $page['seller']['name']);
        $this->assertSame('ریال', $page['currency_label']);
        $this->assertSame('bad', $page['balance']['tone']);
        $this->assertSame('۱۱۰', $page['open_shortage_loaves']);
        $this->assertSame(['shortage', 'settled'], array_column($page['tiles'], 'key'));
        $this->assertSame('درخواست تسویه را بررسی کنید', $page['task']['title']);
        $this->assertSame('۱۶ آذر', $page['recent'][0]['day']);
        $this->assertSame('۷۴۸', $page['recent'][0]['card']);
        $this->assertSame('۷۰', $page['recent'][0]['short']);
    }

    public function test_فروشندهٔ_نانوایی_دیگر_پیدا_نمی‌شود(): void
    {
        $stranger = User::factory()->create(['is_active' => true, 'bakery_id' => null]);

        $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/seller-page?seller='.$stranger->id)->assertNotFound();
    }

    public function test_فقط_مدیر_صفحهٔ_فروشنده_را_می‌بیند(): void
    {
        $this->actingAs($this->seller, 'sanctum')->getJson('/api/v1/seller-page')->assertForbidden();
    }

    public function test_صفحهٔ_پنل_فروشنده_باز_می‌شود(): void
    {
        $this->day(1, 748, 70);

        $this->actingAs($this->admin)->get('/admin/seller')
            ->assertOk()
            ->assertSee('ماندهٔ حساب')
            ->assertSee('روزهای اخیر')
            ->assertSee('دفتر حساب');
    }
}
