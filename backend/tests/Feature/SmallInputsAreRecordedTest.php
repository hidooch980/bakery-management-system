<?php

namespace Tests\Feature;

use App\Models\Bakery;
use App\Models\ChaneEntry;
use App\Models\DoughEntry;
use App\Models\InventoryItem;
use App\Models\StockCount;
use App\Models\User;
use App\Support\Money;
use Database\Seeders\BakerySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ورودی‌های کوچک: چانه‌گیر هنگام ثبت چانه انتخاب می‌شود و اختلاف شمارش
 * آرد به کیسه دیده می‌شود، با یادآوری ضایعات اگر هرگز ثبت نشده باشد.
 */
class SmallInputsAreRecordedTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $seller;

    private User $shaper;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(BakerySeeder::class);
        Bakery::first()->update(['bread_price' => 5000, 'currency' => 'rial', 'flour_bag_weight_kg' => 40]);
        Money::forgetCache();

        foreach ([InventoryItem::FLOUR, InventoryItem::SALT, InventoryItem::YEAST_DRY] as $key) {
            InventoryItem::ofKey($key)->move('in', 5000, 'purchase');
        }

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
        $this->seller = User::factory()->create(['is_active' => true, 'name' => 'فروشنده']);
        $this->seller->assignRole('seller');
        $this->shaper = User::factory()->create(['is_active' => true, 'name' => 'رضا چانه‌گیر']);
        $this->shaper->assignRole('chane_gir');
    }

    public function test_فهرست_چانه‌گیرها_فقط_چانه‌گیر_فعال_همین_نانوایی(): void
    {
        $off = User::factory()->create(['is_active' => false, 'name' => 'غیرفعال']);
        $off->assignRole('chane_gir');

        $data = $this->actingAs($this->seller, 'sanctum')->getJson('/api/v1/chane-entries/shapers')->assertOk()->json('data');

        $this->assertSame(['رضا چانه‌گیر'], array_column($data['shapers'], 'name'));
        $this->assertNull($data['default_id']);
    }

    public function test_چانه_به_اسم_چانه‌گیر_انتخاب‌شده_ثبت_و_در_بازده_جدا_دیده_می‌شود(): void
    {
        $dough = DoughEntry::create(['user_id' => $this->seller->id, 'bag_count' => 1]);

        $this->actingAs($this->seller, 'sanctum')->postJson('/api/v1/chane-entries', [
            'dough_entry_id' => $dough->id,
            'chane_count' => 80,
            'spray_flour_kg' => 0,
            'chane_gir_id' => $this->shaper->id,
        ])->assertSuccessful();

        $entry = ChaneEntry::firstOrFail();
        $this->assertSame($this->shaper->id, (int) $entry->chane_gir_id);
        $this->assertSame($this->seller->id, (int) $entry->user_id);

        $data = $this->actingAs($this->seller, 'sanctum')->getJson('/api/v1/chane-entries/shapers')->json('data');
        $this->assertSame($this->shaper->id, $data['default_id']);
    }

    public function test_چانه‌گیر_غیرمجاز_پذیرفته_نمی‌شود(): void
    {
        $dough = DoughEntry::create(['user_id' => $this->seller->id, 'bag_count' => 1]);

        $this->actingAs($this->seller, 'sanctum')->postJson('/api/v1/chane-entries', [
            'dough_entry_id' => $dough->id,
            'chane_count' => 80,
            'spray_flour_kg' => 0,
            'chane_gir_id' => $this->admin->id,
        ])->assertStatus(422);
    }

    public function test_شمارش_آرد_اختلاف_را_به_کیسه_و_یادآور_ضایعات_را_نشان_می‌دهد(): void
    {
        $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/stock-counts', [
            'item' => InventoryItem::FLOUR,
            'counted' => 125,
        ])->assertSuccessful();
        $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/stock-counts', [
            'item' => InventoryItem::FLOUR,
            'counted' => 120,
        ])->assertSuccessful();

        $data = $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/stock-counts?item=flour')->assertOk()->json('data');

        $this->assertNotNull($data['last']);
        $this->assertStringContainsString('کیسه', $data['last']['difference']);
        $this->assertStringContainsString('کمتر', $data['last']['difference']);
        $this->assertNotNull($data['history_note']);
        $this->assertTrue($data['waste']['never_recorded']);
        $this->assertSame(2, StockCount::count());
    }
}
