<?php

namespace Tests\Feature;

use App\Models\Bakery;
use App\Models\ChaneEntry;
use App\Models\DieselDelivery;
use App\Models\DieselTankReading;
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

    public function test_negative_tank_is_never_shown_and_asks_for_calibration(): void
    {
        DieselDelivery::create([
            'user_id' => $this->admin->id,
            'received_on' => today(),
            'litres' => 10,
            'amount' => 30000,
        ]);
        DoughEntry::create(['user_id' => $this->admin->id, 'bag_count' => 100]);

        $data = $this->actingAs($this->admin)
            ->getJson('/api/v1/reports/flour-diesel')->assertOk()->json('data');

        $this->assertSame(0.0, (float) $data['diesel']['tank_litres']);
        $this->assertTrue($data['diesel']['tank_needs_calibration']);
        $this->assertSame(0, (int) $data['diesel']['tank_days_left']);
        $this->assertStringContainsString(
            'سطح واقعی باک',
            collect($data['alerts'])->pluck('text')->implode(' ')
        );
    }

    public function test_period_filter_day_month_and_custom_for_both(): void
    {
        $flour = InventoryItem::ofKey(InventoryItem::FLOUR);
        $purchase = Purchase::create([
            'supplier_id' => Supplier::create(['name' => 'کارخانه'])->id,
            'user_id' => $this->admin->id,
            'purchased_on' => today(),
            'factory_name' => 'کارخانه',
        ]);
        $purchase->items()->create([
            'inventory_item_id' => $flour->id, 'title' => 'آرد',
            'bags' => 20, 'quantity_kg' => 800, 'amount' => 5000000,
        ]);
        DieselDelivery::create([
            'user_id' => $this->admin->id, 'received_on' => today(),
            'litres' => 200, 'amount' => 600000,
        ]);
        DieselDelivery::create([
            'user_id' => $this->admin->id, 'received_on' => today(),
            'litres' => 100, 'amount' => 360000,
        ]);
        DoughEntry::create(['user_id' => $this->admin->id, 'bag_count' => 10]);

        foreach (['day', 'month'] as $kind) {
            $per = $this->actingAs($this->admin)
                ->getJson('/api/v1/reports/flour-diesel?kind='.$kind)
                ->assertOk()->json('data.period');
            $this->assertSame($kind, $per['kind']);
            $this->assertSame(10.0, (float) $per['flour_bags']);
            $this->assertSame(20.0, (float) $per['flour_in_bags']);
            $this->assertSame(50.0, (float) $per['diesel_litres']);
            $this->assertSame(300.0, (float) $per['diesel_delivered_litres']);
            $this->assertSame(2, (int) $per['diesel_deliveries_count']);
            // میانگین قیمت: (۶۰۰٬۰۰۰+۳۶۰٬۰۰۰)/۳۰۰
            $this->assertSame(3200, (int) $per['diesel_avg_price_per_litre']);
        }

        $custom = $this->actingAs($this->admin)->getJson(
            '/api/v1/reports/flour-diesel?kind=custom&from='
            .today()->subDays(2)->toDateString().'&to='.today()->toDateString()
        )->assertOk()->json('data.period');
        $this->assertSame('custom', $custom['kind']);
        $this->assertSame(10.0, (float) $custom['flour_bags']);
        $this->assertCount(3, $custom['series']);
    }

    public function test_real_litres_per_bag_from_two_tank_readings(): void
    {
        DieselTankReading::create([
            'user_id' => $this->admin->id, 'litres' => 500,
            'measured_at' => now()->subDays(2),
        ]);
        DieselDelivery::create([
            'user_id' => $this->admin->id,
            'received_on' => today()->subDay(),
            'litres' => 100, 'amount' => 300000,
        ]);
        $dough = DoughEntry::create(['user_id' => $this->admin->id, 'bag_count' => 60]);
        $dough->forceFill(['created_at' => now()->subDay()])->save();
        DieselTankReading::create([
            'user_id' => $this->admin->id, 'litres' => 300,
            'measured_at' => now()->subHour(),
        ]);

        $data = $this->actingAs($this->admin)
            ->getJson('/api/v1/reports/flour-diesel')->assertOk()->json('data');

        // سوخته: ۵۰۰ + ۱۰۰ − ۳۰۰ = ۳۰۰ لیتر روی ۶۰ کیسه
        $this->assertSame(5.0, (float) $data['diesel']['real_litres_per_bag']);
        $this->assertFalse($data['diesel']['tank_needs_calibration']);
    }
}
