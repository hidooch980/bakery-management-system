<?php

namespace Tests\Feature;

use App\Models\BankAccount;
use App\Models\DieselDelivery;
use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\User;
use App\Support\Money;
use App\Support\OwnerHome;
use Database\Seeders\BakerySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * «ثبت تحویل بار برای فروشنده»: فروشنده دمِ در فقط مقدار را می‌نویسد،
 * موجودی همان لحظه بالا می‌رود، و مدیر بعداً قیمت را کامل می‌کند.
 * همه‌چیز در همان فاکتور خرید و تحویل گازوئیل نوشته می‌شود.
 */
class TheSellerWritesDownTheLoadTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(BakerySeeder::class);

        $this->admin = User::factory()->create(['is_active' => true, 'name' => 'مدیر نمونه']);
        $this->admin->assignRole('admin');

        $this->seller = User::factory()->create(['is_active' => true, 'name' => 'فروشندهٔ نمونه (فروشنده)']);
        $this->seller->assignRole('seller');

        BankAccount::create([
            'title' => 'حساب اصلی',
            'opening_balance' => 100_000_000,
            'is_default' => true,
            'is_active' => true,
        ]);
    }

    private function sellerRecords(array $payload)
    {
        return $this->actingAs($this->seller, 'sanctum')->postJson('/api/v1/deliveries', $payload);
    }

    /** یک خرید قیمت‌دارِ قبلی از مدیر، برای «دفعهٔ قبل» و «آخرین نرخ». */
    private function anEarlierInvoice(int $bags = 150): void
    {
        $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/purchases', [
            'supplier_name' => 'کارخانهٔ نمونه',
            'purchased_on' => now()->subDays(10)->toDateString(),
            'items' => [['item' => 'flour', 'bags' => $bags, 'unit_price' => 11_500]],
        ])->assertCreated();
    }

    public function test_فروشنده_بی_قیمت_ثبت_می_کند_و_موجودی_همان_لحظه_بالا_می_رود(): void
    {
        $this->sellerRecords(['flour' => 3, 'salt' => 2, 'diesel' => 300])
            ->assertCreated()
            // آرد و نمک از دو تأمین‌کنندهٔ جدا دو خرید می‌شوند، به‌علاوهٔ گازوئیل.
            ->assertJsonPath('data.pending_count', 3);

        $this->assertEqualsWithDelta(120, InventoryItem::ofKey('flour')->balance, 0.01);
        $this->assertEqualsWithDelta(50, InventoryItem::ofKey('salt')->balance, 0.01);

        foreach (Purchase::all() as $purchase) {
            $this->assertTrue($purchase->price_pending);
            $this->assertSame($this->seller->id, $purchase->received_by);
            $this->assertEqualsWithDelta(0, (float) $purchase->amount, 0.001);
        }

        $diesel = DieselDelivery::sole();
        $this->assertTrue($diesel->price_pending);
        $this->assertNull($diesel->amount);
        $this->assertSame($this->seller->id, $diesel->received_by);
    }

    public function test_فرم_خالی_ثبت_نمی_شود(): void
    {
        $this->sellerRecords(['flour' => 0])->assertStatus(422);
        $this->assertSame(0, Purchase::count());
    }

    public function test_فرم_دفعه_قبل_معمول_و_تکرار_دیروز_را_می_دهد(): void
    {
        $this->anEarlierInvoice(150);
        $this->sellerRecords(['flour' => 5])->assertCreated();

        $flour = collect($this->actingAs($this->seller, 'sanctum')
            ->getJson('/api/v1/deliveries/options')
            ->assertOk()
            ->assertJsonPath('data.receiver.name', 'فروشندهٔ نمونه')
            ->json('data.goods'))->firstWhere('key', 'flour');

        $this->assertEquals(5, $flour['last']['quantity']);
        $this->assertSame('امروز', $flour['last']['date_display']);
        $this->assertEquals(77.5, $flour['usual']);
        $this->assertCount(1, $flour['recent']);
        $this->assertEqualsWithDelta(155, $flour['stock_bags'], 0.01);
    }

    public function test_فروشنده_سابقه_را_بی_مبلغ_می_بیند_و_مدیر_با_مبلغ(): void
    {
        $this->anEarlierInvoice(10);
        $this->sellerRecords(['flour' => 2, 'diesel' => 100])->assertCreated();

        $rows = $this->actingAs($this->seller, 'sanctum')->getJson('/api/v1/deliveries')
            ->assertOk()->json('data.rows');
        $this->assertCount(3, $rows);
        $this->assertTrue(collect($rows)->every(fn ($r) => $r['amount_formatted'] === null));
        $this->assertSame('بدون قیمت', $rows[0]['status_label']);
        $this->assertStringContainsString('تحویل‌گیرنده: فروشندهٔ نمونه', $rows[0]['who']);

        $old = collect($this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/deliveries')
            ->json('data.rows'))->firstWhere('quantity', 10);
        $this->assertNotNull($old['amount_formatted']);
        $this->assertSame('ثبت: مدیر', $old['who']);

        $diesel = $this->actingAs($this->seller, 'sanctum')->getJson('/api/v1/deliveries?item=diesel')
            ->json('data.rows');
        $this->assertCount(1, $diesel);
        $this->assertNull($diesel[0]['amount_formatted']);
    }

    public function test_مدیر_قیمت_را_کامل_می_کند_و_ردیف_خانه_می_رود(): void
    {
        $this->anEarlierInvoice(10);
        $this->sellerRecords(['flour' => 3, 'diesel' => 300])->assertCreated();

        $task = collect(OwnerHome::build()['tasks'])->firstWhere('key', 'deliveries');
        $this->assertNotNull($task);
        $this->assertStringContainsString('تحویل بار منتظر قیمت است', $task['title']);
        $this->assertSame('deliveries', $task['app']['type']);

        $pending = $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/deliveries/pending')
            ->assertOk()->json('data');
        $this->assertSame(2, $pending['count']);
        $line = $pending['purchases'][0]['lines'][0];
        $this->assertEquals(3, $line['bags']);
        $this->assertEqualsWithDelta(11_500 * 40, $line['last_price_per_bag'], 1);
        $this->assertSame('کارخانهٔ نمونه', $pending['purchases'][0]['supplier_name']);

        $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/deliveries/complete', [
            'purchases' => [[
                'id' => $pending['purchases'][0]['id'],
                'lines' => [['id' => $line['id'], 'price_per_bag' => 480_000]],
            ]],
            'diesel' => [['id' => $pending['diesel'][0]['id'], 'docket_number' => '۱۲۳']],
        ])->assertOk()->assertJsonPath('data.pending_count', 0);

        $purchase = Purchase::find($pending['purchases'][0]['id']);
        $this->assertFalse($purchase->price_pending);
        $this->assertEqualsWithDelta(Money::toToman(480_000) * 3, (float) $purchase->amount, 1);
        $this->assertFalse(DieselDelivery::sole()->price_pending);
        $this->assertEqualsWithDelta(120 + 400, InventoryItem::ofKey('flour')->balance, 0.01);

        $this->assertNull(collect(OwnerHome::build()['tasks'])->firstWhere('key', 'deliveries'));
    }

    public function test_فروشنده_به_تکمیل_قیمت_دسترسی_ندارد(): void
    {
        $this->actingAs($this->seller, 'sanctum')->getJson('/api/v1/deliveries/pending')->assertForbidden();
        $this->actingAs($this->seller, 'sanctum')->postJson('/api/v1/deliveries/complete', [])->assertForbidden();
    }

    public function test_بدون_تحویل_بی_قیمت_خانه_ردیف_تازه_ندارد(): void
    {
        $this->anEarlierInvoice(10);
        $this->assertNull(collect(OwnerHome::build()['tasks'])->firstWhere('key', 'deliveries'));
    }

    public function test_مدیر_در_فاکتور_خودش_تحویل_گیرنده_را_می_نویسد(): void
    {
        $receivers = $this->actingAs($this->admin, 'sanctum')->getJson('/api/v1/purchases/options')
            ->assertOk()->json('data.receivers');
        $this->assertContains('فروشندهٔ نمونه', collect($receivers)->pluck('name')->all());

        $this->actingAs($this->admin, 'sanctum')->postJson('/api/v1/purchases', [
            'supplier_name' => 'کارخانهٔ نمونه',
            'received_by' => $this->seller->id,
            'items' => [['item' => 'salt', 'bags' => 4, 'unit_price' => 1000]],
        ])->assertCreated()->assertJsonPath('data.received_by', $this->seller->id)
            ->assertJsonPath('data.price_pending', false);
    }
}
