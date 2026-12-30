<?php

namespace Tests\Feature;

use App\Models\Bakery;
use App\Models\ChaneEntry;
use App\Models\DieselDelivery;
use App\Models\DoughEntry;
use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\Sale;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Money;
use Database\Seeders\BakerySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** گزارش کامل آرد و گازوئیل: عدد واقعی، نبود منبع خالی، فقط مدیر. */
class FlourDieselReportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(BakerySeeder::class);
        Bakery::first()->update([
            'currency' => 'toman',
            'flour_bag_weight_kg' => 40,
            'diesel_litres_per_bag' => 5,
            'bread_price' => 1000,
        ]);
        Money::forgetCache();
        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
    }

    public function test_report_is_manager_only_and_honest_when_empty(): void
    {
        $seller = User::factory()->create(['is_active' => true]);
        $seller->assignRole('seller');
        $this->actingAs($seller)->getJson('/api/v1/reports/flour-diesel')
            ->assertForbidden();

        $data = $this->actingAs($this->admin)
            ->getJson('/api/v1/reports/flour-diesel')->assertOk()
            ->json('data');
        $this->assertNull($data['flour']['last_in']);
        $this->assertNull($data['diesel']['last_in']);
        $this->assertNull($data['flour']['bread_per_bag']);
        $this->assertNull($data['cost_per_bread']);
        $this->assertCount(7, $data['series_7_days']);
    }

    public function test_report_calculates_from_real_records(): void
    {
        $flour = InventoryItem::ofKey(InventoryItem::FLOUR);
        $purchase = Purchase::create([
            'supplier_id' => Supplier::create(['name' => 'کارخانه آرد والس وحدت'])->id,
            'user_id' => $this->admin->id,
            'purchased_on' => today(),
            'factory_name' => 'کارخانه آرد والس وحدت',
        ]);
        $purchase->items()->create([
            'inventory_item_id' => $flour->id,
            'title' => 'آرد',
            'bags' => 50,
            'quantity_kg' => 2000,
            'amount' => 12500000,
        ]);
        DieselDelivery::create([
            'user_id' => $this->admin->id,
            'received_on' => today(),
            'litres' => 500,
            'amount' => 1500000,
        ]);
        $dough = DoughEntry::create(['user_id' => $this->admin->id, 'bag_count' => 8]);
        $chane = ChaneEntry::create([
            'dough_entry_id' => $dough->id,
            'user_id' => $this->admin->id,
            'chane_count' => 6800,
            'normal_weight_kg' => 0.1,
            'nanino_weight_kg' => 0.1,
            'spray_flour_kg' => 0,
        ]);
        Sale::create([
            'chane_entry_id' => $chane->id,
            'user_id' => $this->admin->id,
            'payment_type' => 'cash',
            'bread_count' => 6800,
            'amount' => 6800000,
        ]);

        $data = $this->actingAs($this->admin)
            ->getJson('/api/v1/reports/flour-diesel')->assertOk()
            ->json('data');

        $this->assertSame(50.0, (float) $data['flour']['stock_bags']);
        $this->assertSame(8.0, (float) $data['flour']['today_bags']);
        $this->assertSame(850.0, (float) $data['flour']['bread_per_bag']);
        $this->assertSame('کارخانه آرد والس وحدت', $data['flour']['last_in']['factory']);
        $this->assertSame(40.0, (float) $data['diesel']['today_litres']);
        $this->assertSame(3000, (int) $data['diesel']['last_in']['price_per_litre']);
        // هزینه هر نان: آرد ۲۵۰٬۰۰۰/۸۵۰ + گازوئیل ۵×۳٬۰۰۰/۸۵۰
        $this->assertSame(294 + 18, (int) $data['cost_per_bread']);
    }
}
