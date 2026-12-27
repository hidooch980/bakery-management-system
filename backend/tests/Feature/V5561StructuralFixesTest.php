<?php

namespace Tests\Feature;

use App\Jobs\RefreshReportCache;
use App\Models\Bakery;
use App\Models\ChaneEntry;
use App\Models\Customer;
use App\Models\DoughEntry;
use App\Models\LeaveRequest;
use App\Models\PosDeviceReport;
use App\Models\Sale;
use App\Models\User;
use App\Support\CurrentBakery;
use App\Support\Money;
use Database\Seeders\BakerySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * تست‌های رگرسیون رفع ۶ ایراد ساختاری نسخهٔ ۵.۵۶.۱.
 */
class V5561StructuralFixesTest extends TestCase
{
    use RefreshDatabase;

    private Bakery $bakery;

    private User $admin;

    private User $seller;

    private User $sellerTwo;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(BakerySeeder::class);
        $this->bakery = Bakery::first();
        $this->bakery->update([
            'currency' => 'toman',
            'bread_price' => 3000,
            'flour_bag_weight_kg' => 40,
            'normal_chane_weight_kg' => 0.43,
        ]);
        Money::forgetCache();

        $this->admin = User::factory()->create(['bakery_id' => $this->bakery->id]);
        $this->admin->assignRole('admin');
        $this->seller = User::factory()->create(['bakery_id' => $this->bakery->id, 'name' => 'فروشنده یک']);
        $this->seller->assignRole('seller');
        $this->sellerTwo = User::factory()->create(['bakery_id' => $this->bakery->id, 'name' => 'فروشنده دو']);
        $this->sellerTwo->assignRole('seller');
    }

    private function createBatchWithSale(int $bread, string $type, int $daysAgo = 0, ?User $by = null): Sale
    {
        $actor = $by ?? $this->seller;
        $dough = DoughEntry::create([
            'user_id' => $actor->id,
            'bag_count' => 10,
            'status' => 'shaped',
        ]);
        $chane = ChaneEntry::create([
            'dough_entry_id' => $dough->id,
            'user_id' => $actor->id,
            'chane_count' => max($bread, 100),
            'normal_weight_kg' => 43,
            'nanino_weight_kg' => 0,
            'spray_flour_kg' => 0,
            'status' => 'sold',
        ]);
        $sale = Sale::create([
            'user_id' => $actor->id,
            'chane_entry_id' => $chane->id,
            'payment_type' => $type,
            'bread_count' => $bread,
            'amount' => $bread * 3000,
        ]);
        if ($daysAgo > 0) {
            $when = now()->subDays($daysAgo);
            $sale->forceFill(['created_at' => $when])->saveQuietly();
            $chane->forceFill(['created_at' => $when])->saveQuietly();
            $dough->forceFill(['created_at' => $when])->saveQuietly();
        }

        return $sale;
    }

    public function test_مغایرت‌گیری_نانینو_توسط_مدیر_بدون_فروشنده_با_کل_فروش_کارتی_نانوایی_مقایسه_می‌شود(): void
    {
        Storage::fake('local');
        $yesterday = today()->subDay()->toDateString();

        // دو فروشنده دیروز فروش کارتی ثبت کرده‌اند؛ مدیر هیچ فروشی نداشته.
        $this->createBatchWithSale(200, 'card', 1, $this->seller);
        $this->createBatchWithSale(100, 'card', 1, $this->sellerTwo);

        // مدیر بدون انتخاب seller_id گزارش دستگاه دیروز را ثبت می‌کند.
        $response = $this->actingAs($this->admin)->post('/api/v1/pos-device-reports', [
            'report_date' => $yesterday,
            'bread_count' => 300,
            'device_amount' => 900000,
            'transaction_count' => 2,
            'photo' => UploadedFile::fake()->image('pos.jpg'),
        ], ['Accept' => 'application/json']);

        $response->assertCreated();
        $report = PosDeviceReport::first();
        $this->assertNull($report->seller_id);

        $recon = $response->json('data.reconciliation');
        $this->assertNull($recon['seller_id']);
        $this->assertSame(900000.0, (float) $recon['recorded_card_amount']);
        $this->assertSame(0.0, (float) $recon['difference_amount']);
        $this->assertSame('matched', $recon['status']);

        // گزارش index جمع کل و جمع تفکیک‌شدهٔ فروشنده را درست برمی‌گرداند.
        $this->actingAs($this->admin)
            ->getJson("/api/v1/pos-device-reports?from={$yesterday}&to={$yesterday}")
            ->assertOk()
            ->assertJsonPath('data.recorded_card_summary.amount', 900000)
            ->assertJsonPath('data.recorded_card_summary.bread_count', 300)
            ->assertJsonPath('data.recorded_card_summary.transactions', 2);

        $this->actingAs($this->admin)
            ->getJson("/api/v1/pos-device-reports?from={$yesterday}&to={$yesterday}&seller_id={$this->seller->id}")
            ->assertOk()
            ->assertJsonPath('data.recorded_card_summary.amount', 600000)
            ->assertJsonPath('data.recorded_card_summary.bread_count', 200)
            ->assertJsonPath('data.recorded_card_summary.transactions', 1);
    }

    public function test_مغایرت‌گیری_نانینو_فروشندهٔ_نانوایی_دیگر_را_رد_می‌کند(): void
    {
        Storage::fake('local');
        $otherBakery = Bakery::create(['name' => 'نانوایی دوم', 'currency' => 'toman', 'bread_price' => 3000]);
        $otherSeller = User::factory()->create(['bakery_id' => $otherBakery->id]);

        $this->actingAs($this->admin)->post('/api/v1/pos-device-reports', [
            'report_date' => today()->subDay()->toDateString(),
            'bread_count' => 100,
            'seller_id' => $otherSeller->id,
            'photo' => UploadedFile::fake()->image('pos.jpg'),
        ], ['Accept' => 'application/json'])->assertUnprocessable()
            ->assertJsonValidationErrors('seller_id');
    }

    public function test_درخواست_مرخصی_در_خانهٔ_مدیر_می‌آید_و_تأیید_و_رد_می‌شود(): void
    {
        $leave = LeaveRequest::create([
            'user_id' => $this->seller->id,
            'from_date' => today()->addDay()->toDateString(),
            'to_date' => today()->addDays(2)->toDateString(),
            'reason' => 'کار شخصی',
            'status' => 'pending',
        ]);

        $home = $this->actingAs($this->admin)->getJson('/api/v1/owner-home')->assertOk();
        $items = collect($home->json('data.staff_requests.items'));
        $found = $items->firstWhere('type', 'leave');

        $this->assertNotNull($found);
        $this->assertSame($leave->id, $found['id']);
        $this->assertSame('مرخصی', $found['type_label']);
        $this->assertSame($this->seller->name, $found['title']);
        $this->assertStringContainsString('تا', $found['amount_label']);

        // مدیر درخواست را رد می‌کند (با note) و از خانهٔ مدیر حذف می‌شود.
        $this->actingAs($this->admin)
            ->patchJson("/api/v1/leave-requests/{$leave->id}", [
                'status' => 'rejected',
                'note' => 'شیفت فردا شلوغ است',
            ])->assertOk();

        $this->assertSame('rejected', $leave->fresh()->status);

        $after = collect($this->actingAs($this->admin)
            ->getJson('/api/v1/owner-home')->assertOk()->json('data.staff_requests.items'));
        $this->assertNull($after->firstWhere('type', 'leave'));
    }

    public function test_برگشت_آخرین_فروش_هرگز_فروش_دیروز_را_باطل_نمی‌کند(): void
    {
        $yesterdaySale = $this->createBatchWithSale(10, 'cash', 1, $this->seller);

        // بدون sale_id: فروش دیروز نباید برگردد.
        $this->actingAs($this->seller)->postJson('/api/v1/sales/undo-last', [
            'reason' => 'تست برگشت دیروز',
        ])->assertNotFound();

        // با sale_id دیروز: باز هم نباید برگردد.
        $this->actingAs($this->seller)->postJson('/api/v1/sales/undo-last', [
            'reason' => 'تست برگشت با شناسه دیروز',
            'sale_id' => $yesterdaySale->id,
        ])->assertNotFound();

        $this->assertNull($yesterdaySale->fresh()->voided_at);
    }

    public function test_فروش_سریع_از_دستهٔ_تمام‌شده_رد_می‌شود_و_نان_آماده_دقیق_می‌ماند(): void
    {
        $dough = DoughEntry::create([
            'user_id' => $this->seller->id,
            'bag_count' => 10,
            'status' => 'shaped',
        ]);
        // دستهٔ اول تمام شده (۱۰۰ از ۱۰۰ فروخته شده).
        $fullBatch = ChaneEntry::create([
            'dough_entry_id' => $dough->id,
            'user_id' => $this->seller->id,
            'chane_count' => 100,
            'normal_weight_kg' => 43,
            'nanino_weight_kg' => 0,
            'spray_flour_kg' => 0,
            'status' => 'sold',
        ]);
        Sale::create([
            'user_id' => $this->seller->id,
            'chane_entry_id' => $fullBatch->id,
            'payment_type' => 'cash',
            'bread_count' => 100,
            'amount' => 300000,
        ]);

        // دستهٔ دوم ۵۰ نان آماده دارد.
        $openBatch = ChaneEntry::create([
            'dough_entry_id' => $dough->id,
            'user_id' => $this->seller->id,
            'chane_count' => 50,
            'normal_weight_kg' => 21.5,
            'nanino_weight_kg' => 0,
            'spray_flour_kg' => 0,
            'status' => 'pending',
        ]);

        $res = $this->actingAs($this->seller)->postJson('/api/v1/sales/quick', [
            'bread_count' => 4,
            'payment_type' => 'cash',
        ])->assertCreated();

        $res->assertJsonPath('data.sale.chane_entry_id', $openBatch->id)
            ->assertJsonPath('data.ready_bread', 46);

        // بعد از اولین فروش جزئی، ready-stock باید ۴۶ باشد نه صفر.
        $this->actingAs($this->seller)->getJson('/api/v1/sales/ready-stock')
            ->assertOk()
            ->assertJsonPath('data.ready_bread', 46);
    }

    public function test_فروش_سریع_مشتری_نانوایی_دیگر_را_رد_می‌کند(): void
    {
        $otherBakery = Bakery::create(['name' => 'نانوایی دوم', 'currency' => 'toman', 'bread_price' => 3000]);
        $otherCustomer = CurrentBakery::for($otherBakery->id, fn () => Customer::create([
            'name' => 'مشتری نانوایی دوم',
            'type' => 'school',
        ]));

        $dough = DoughEntry::create(['user_id' => $this->seller->id, 'bag_count' => 5, 'status' => 'shaped']);
        ChaneEntry::create([
            'dough_entry_id' => $dough->id,
            'user_id' => $this->seller->id,
            'chane_count' => 50,
            'normal_weight_kg' => 21.5,
            'nanino_weight_kg' => 0,
            'spray_flour_kg' => 0,
            'status' => 'pending',
        ]);

        $this->actingAs($this->seller)->postJson('/api/v1/sales/quick', [
            'bread_count' => 2,
            'payment_type' => 'credit',
            'customer_id' => $otherCustomer->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('customer_id');
    }

    public function test_کار_صف_تازه‌سازی_کش_گزارش_در_کانتکست_نانوایی_هدف_اجرا_می‌شود(): void
    {
        $this->createBatchWithSale(100, 'cash', 0, $this->seller);

        $bakeryB = Bakery::create(['name' => 'نانوایی دوم', 'currency' => 'toman', 'bread_price' => 3000]);
        $sellerB = User::factory()->create(['bakery_id' => $bakeryB->id]);
        CurrentBakery::for($bakeryB->id, function () use ($sellerB) {
            $dough = DoughEntry::create(['user_id' => $sellerB->id, 'bag_count' => 5, 'status' => 'shaped']);
            $chane = ChaneEntry::create([
                'dough_entry_id' => $dough->id,
                'user_id' => $sellerB->id,
                'chane_count' => 20,
                'normal_weight_kg' => 8.6,
                'nanino_weight_kg' => 0,
                'spray_flour_kg' => 0,
                'status' => 'sold',
            ]);
            Sale::create([
                'user_id' => $sellerB->id,
                'chane_entry_id' => $chane->id,
                'payment_type' => 'cash',
                'bread_count' => 20,
                'amount' => 60000,
            ]);
        });

        // حتی وقتی کانتکست فعلی نانوایی اول است، کش نانوایی دوم باید فقط فروش نانوایی دوم (۶۰٬۰۰۰) را داشته باشد.
        CurrentBakery::for($this->bakery->id, function () use ($bakeryB) {
            (new RefreshReportCache($bakeryB->id))->handle();
            $this->assertSame($this->bakery->id, CurrentBakery::id());
        });

        $cachedB = Cache::get('finance-pnl:'.$bakeryB->id.':day:'.today()->toDateString());
        $this->assertIsArray($cachedB);
        $this->assertSame(60000.0, (float) $cachedB['revenue']);
    }
}
