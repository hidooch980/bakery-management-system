<?php

namespace Tests\Feature;

use App\Models\Bakery;
use App\Models\ChaneEntry;
use App\Models\Customer;
use App\Models\DoughEntry;
use App\Models\Expense;
use App\Models\InventoryItem;
use App\Models\PosDeviceReport;
use App\Models\Sale;
use App\Models\User;
use App\Support\Money;
use Database\Seeders\BakerySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * موج صف ۱۴۰۵/۱۰/۰۶ در بک‌اند: هوشمندسازی، مالی، آفلاین، نانینو و ریزها.
 */
class QueueWaveBackendTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(BakerySeeder::class);
        Bakery::first()->update([
            'currency' => 'toman',
            'bread_price' => 3000,
            'flour_bag_weight_kg' => 40,
            'normal_chane_weight_kg' => 0.43,
        ]);
        Money::forgetCache();

        $this->admin = User::factory()->create();
        $this->admin->assignRole('admin');
        $this->seller = User::factory()->create();
        $this->seller->assignRole('seller');
    }

    /** یک دستهٔ چانه با فروش، در روز مشخص. */
    private function batchWithSale(int $bread, string $type, int $daysAgo = 0, ?User $by = null, ?float $amount = null): Sale
    {
        $dough = DoughEntry::create([
            'user_id' => ($by ?? $this->seller)->id,
            'bag_count' => 10,
            'status' => 'shaped',
        ]);
        $chane = ChaneEntry::create([
            'dough_entry_id' => $dough->id,
            'user_id' => ($by ?? $this->seller)->id,
            'chane_count' => max($bread, 100),
            'normal_weight_kg' => 43,
            'nanino_weight_kg' => 0,
            'spray_flour_kg' => 0,
            'status' => 'sold',
        ]);
        $sale = Sale::create([
            'user_id' => ($by ?? $this->seller)->id,
            'chane_entry_id' => $chane->id,
            'payment_type' => $type,
            'bread_count' => $bread,
            'amount' => $amount ?? $bread * 3000,
        ]);
        if ($daysAgo > 0) {
            $when = now()->subDays($daysAgo);
            $sale->forceFill(['created_at' => $when])->saveQuietly();
            $chane->forceFill(['created_at' => $when])->saveQuietly();
            $dough->forceFill(['created_at' => $when])->saveQuietly();
        }

        return $sale;
    }

    public function test_پیش‌بینی_فردا_از_روزهای_هم‌هفته_می‌آید_و_هوا_ساخته_نمی‌شود(): void
    {
        foreach ([7, 14, 21, 28] as $daysAgo) {
            // فروشِ همان روز هفتهٔ فردا در چهار هفتهٔ گذشته.
            $this->batchWithSale(800, 'cash', $daysAgo - 1);
        }

        $response = $this->actingAs($this->admin)->getJson('/api/v1/smart/overview');

        $response->assertOk()
            ->assertJsonPath('data.forecast_tomorrow.bread_count', 800)
            ->assertJsonPath('data.forecast_tomorrow.weather', null);
        $this->assertNotEmpty($response->json('data.manager_summary'));
        $this->assertIsArray($response->json('data.alerts'));
        $this->assertArrayHasKey('shift_suggestion', $response->json('data'));
    }

    public function test_هشدار_بدهی_عقب‌افتاده_و_کمبود_مواد_می‌آید(): void
    {
        $customer = Customer::create(['name' => 'دبستان نمونه', 'type' => 'school']);
        $sale = $this->batchWithSale(100, 'schools', 40);
        $sale->forceFill(['customer_id' => $customer->id])->saveQuietly();
        InventoryItem::ofKey(InventoryItem::SALT)->update(['low_threshold' => 10]);

        $alerts = collect($this->actingAs($this->admin)
            ->getJson('/api/v1/smart/overview')->assertOk()->json('data.alerts'));

        $this->assertTrue($alerts->contains('type', 'overdue_debt'));
        $this->assertTrue($alerts->contains('type', 'low_material'));
    }

    public function test_سود_و_زیان_و_شبیه‌ساز_قیمت_از_حجم_واقعی_حساب_می‌شود(): void
    {
        $this->batchWithSale(1000, 'cash');
        Expense::create([
            'user_id' => $this->admin->id,
            'category' => 'utilities',
            'title' => 'گاز',
            'amount' => 500000,
            'spent_on' => today(),
        ]);

        $pnl = $this->actingAs($this->admin)
            ->getJson('/api/v1/finance/pnl?period=day')->assertOk()->json('data');
        $this->assertSame(3000000.0, (float) $pnl['revenue']);
        $this->assertSame(500000.0, (float) $pnl['expenses']);
        $this->assertSame(2500000.0, (float) $pnl['net']);
        $this->assertSame(1000, $pnl['bread_count']);
        $this->assertSame(500.0, (float) $pnl['cost_per_bread']);
        $this->assertArrayHasKey('previous_net', $pnl['comparison']);

        $sim = $this->actingAs($this->admin)->postJson('/api/v1/finance/simulate', [
            'bread_price' => 4000,
            'flour_bag_price' => 200000,
        ])->assertOk()->json('data');
        // ۱۰۰۰ نان × ۴۰۰۰ منهای ۱۰ کیسه × ۲۰۰۰۰۰ منهای ۵۰۰۰۰۰ هزینهٔ دیگر.
        $this->assertSame(1500000.0, (float) $sim['projected_monthly_net']);
        $this->assertSame(1000, $sim['basis']['bread_count']);
    }

    public function test_بودجهٔ_ماهانه_و_هشدار_عبور_از_آن(): void
    {
        $this->actingAs($this->admin)->postJson('/api/v1/finance/budget', [
            'amount' => 100000,
        ])->assertCreated();
        Expense::create([
            'user_id' => $this->admin->id,
            'category' => 'rent',
            'title' => 'اجاره',
            'amount' => 150000,
            'spent_on' => today(),
        ]);

        $budget = $this->actingAs($this->admin)
            ->getJson('/api/v1/finance/budget')->assertOk()->json('data');
        $this->assertTrue($budget['overrun']);

        $alerts = collect($this->actingAs($this->admin)
            ->getJson('/api/v1/smart/overview')->json('data.alerts'));
        $this->assertTrue($alerts->contains('type', 'budget_overrun'));
    }

    public function test_عملکرد_فروشنده_با_رتبه_و_مغایرت‌ها(): void
    {
        $this->batchWithSale(500, 'cash');
        $this->batchWithSale(300, 'card');
        $other = User::factory()->create();
        $other->assignRole('seller');
        $this->batchWithSale(100, 'cash', 0, $other);

        $rows = collect($this->actingAs($this->admin)
            ->getJson('/api/v1/sellers/performance')->assertOk()->json('data.sellers'));

        $first = $rows->firstWhere('seller_id', $this->seller->id);
        $this->assertSame(1, $first['rank']);
        $this->assertSame(800, $first['bread_count']);
        $this->assertSame(2, $first['transactions']);
        $this->assertSame(1200000.0, (float) $first['avg_per_customer']);
        $this->assertArrayHasKey('cash_difference', $first);
        $this->assertArrayHasKey('nanino_difference', $first);
    }

    public function test_همگام‌سازی_آفلاین_تکراری_را_دوباره_ثبت_نمی‌کند_و_تعارض_را_می‌گوید(): void
    {
        InventoryItem::ofKey(InventoryItem::FLOUR)
            ->move('in', 1000, 'purchase', $this->seller->id);
        $dough = DoughEntry::create([
            'user_id' => $this->seller->id, 'bag_count' => 10, 'status' => 'pending',
        ]);
        $item = [
            'uuid' => 'offline-chane-1',
            'type' => 'chane',
            'payload' => [
                'dough_entry_id' => $dough->id,
                'chane_count' => 800,
                'spray_flour_kg' => 5,
            ],
            'created_at' => now()->toIso8601String(),
        ];

        $first = $this->actingAs($this->seller)
            ->postJson('/api/v1/offline/sync', ['items' => [$item]])
            ->assertOk()->json('data.results.0');
        $this->assertSame('created', $first['status']);
        $this->assertSame(1, ChaneEntry::count());

        $again = $this->actingAs($this->seller)
            ->postJson('/api/v1/offline/sync', ['items' => [$item]])
            ->assertOk()->json('data.results.0');
        $this->assertSame('duplicate', $again['status']);
        $this->assertSame(1, ChaneEntry::count());

        // همان محتوا با ترتیب کلید متفاوت (مثل خروجی ستون JSON در MySQL 8) همچنان تکراری است، نه تعارض.
        $reordered = $item;
        $reordered['payload'] = array_reverse($item['payload'], true);
        $againReordered = $this->actingAs($this->seller)
            ->postJson('/api/v1/offline/sync', ['items' => [$reordered]])
            ->assertOk()->json('data.results.0');
        $this->assertSame('duplicate', $againReordered['status']);
        $this->assertSame(1, ChaneEntry::count());

        // همان شناسه با محتوای دیگر: تعارض، نه بازنویسی بی‌صدا.
        $changed = $item;
        $changed['payload']['chane_count'] = 900;
        $conflict = $this->actingAs($this->seller)
            ->postJson('/api/v1/offline/sync', ['items' => [$changed]])
            ->assertOk()->json('data.results.0');
        $this->assertSame('conflict', $conflict['status']);
        $this->assertSame(800, (int) ChaneEntry::first()->chane_count);

        // فروش آفلاین روی چانهٔ فروخته‌شده تعارض است.
        $chane = ChaneEntry::first();
        $saleItem = [
            'uuid' => 'offline-sale-1',
            'type' => 'sale',
            'payload' => [
                'chane_entry_id' => $chane->id,
                'payment_type' => 'cash',
                'bread_count' => 800,
            ],
            'created_at' => now()->toIso8601String(),
        ];
        $sold = $this->actingAs($this->seller)
            ->postJson('/api/v1/offline/sync', ['items' => [$saleItem]])
            ->assertOk()->json('data.results.0');
        $this->assertSame('created', $sold['status']);

        $saleItem['uuid'] = 'offline-sale-2';
        $second = $this->actingAs($this->seller)
            ->postJson('/api/v1/offline/sync', ['items' => [$saleItem]])
            ->assertOk()->json('data.results.0');
        $this->assertSame('conflict', $second['status']);
    }

    public function test_مغایرت‌گیری_نانینو_اختلاف_و_دلیل_را_نشان_می‌دهد_و_تأیید_مدیر_می‌خواهد(): void
    {
        Storage::fake('local');
        $yesterday = today()->subDay();
        $card = $this->batchWithSale(700, 'card', 1);
        $this->batchWithSale(100, 'credit', 1);

        $response = $this->actingAs($this->seller)->post('/api/v1/pos-device-reports', [
            'report_date' => $yesterday->toDateString(),
            'bread_count' => 750,
            'device_amount' => 2250000,
            'transaction_count' => 3,
            'photo' => UploadedFile::fake()->image('device.jpg'),
        ]);
        $response->assertCreated();
        $recon = $response->json('data.reconciliation');
        // دستگاه ۲٬۲۵۰٬۰۰۰ دیده، ثبت کارتخوان ما ۲٬۱۰۰٬۰۰۰ است.
        $this->assertSame(150000.0, (float) $recon['difference_amount']);
        $this->assertSame('discrepant', $recon['status']);
        $this->assertTrue($recon['requires_manager_approval']);
        $this->assertSame(300000.0, (float) $recon['reason_breakdown']['credit']['amount']);
        $this->assertSame(150000.0, (float) $recon['reason_breakdown']['unrecorded']['amount']);

        $report = PosDeviceReport::first();
        $this->actingAs($this->admin)
            ->postJson("/api/v1/pos-device-reports/{$report->id}/approve")
            ->assertOk()
            ->assertJsonPath('data.requires_manager_approval', false);
        $this->assertNotNull($report->fresh()->approved_at);
    }

    public function test_فروش_سریع_و_برگشت_آخرین_فروش_با_دلیل(): void
    {
        $dough = DoughEntry::create([
            'user_id' => $this->seller->id, 'bag_count' => 10, 'status' => 'shaped',
        ]);
        ChaneEntry::create([
            'dough_entry_id' => $dough->id,
            'user_id' => $this->seller->id,
            'chane_count' => 800,
            'normal_weight_kg' => 344,
            'nanino_weight_kg' => 0,
            'spray_flour_kg' => 0,
            'status' => 'pending',
        ]);

        $ready = $this->actingAs($this->seller)
            ->getJson('/api/v1/sales/ready-stock')->assertOk()->json('data');
        $this->assertSame(800, $ready['ready_bread']);
        $this->assertSame([1, 2, 4, 10], $ready['quick_counts']);

        $this->actingAs($this->seller)->postJson('/api/v1/sales/quick', [
            'bread_count' => 4,
            'payment_type' => 'cash',
        ])->assertCreated()->assertJsonPath('data.ready_bread', 796);

        $this->actingAs($this->seller)->postJson('/api/v1/sales/undo-last', [
            'reason' => 'اشتباه ثبت شد',
        ])->assertOk();
        $this->assertSame(0, Sale::count());
        $this->assertSame(1, Sale::withVoided()->whereNotNull('voided_at')->count());

        $ready = $this->actingAs($this->seller)
            ->getJson('/api/v1/sales/ready-stock')->json('data');
        $this->assertSame(800, $ready['ready_bread']);
    }

    public function test_جستجوی_مشتری_و_سهمیهٔ_روزانه_و_رسید_بدهی(): void
    {
        $customer = Customer::create([
            'name' => 'دبستان شهید نمونه',
            'type' => 'school',
            'phone' => '09123456789',
            'daily_quota' => 200,
            'credit_limit' => 1000000,
            'credit_due_days' => 10,
        ]);
        $sale = $this->batchWithSale(100, 'schools');
        $sale->forceFill(['customer_id' => $customer->id])->saveQuietly();

        $found = $this->actingAs($this->seller)
            ->getJson('/api/v1/customers/search?q=دبستان')->assertOk()->json('data.customers');
        $this->assertCount(1, $found);
        $this->assertSame(200, $found[0]['daily_quota']);

        $quota = $this->actingAs($this->seller)
            ->getJson('/api/v1/customers/daily-quota')->assertOk()->json('data.customers.0');
        $this->assertSame(100, $quota['taken_today']);
        $this->assertSame(100, $quota['remaining_today']);

        $receipt = $this->actingAs($this->admin)
            ->getJson("/api/v1/customer-debts/{$customer->id}/receipt")
            ->assertOk()->json('data');
        $this->assertSame(300000.0, (float) $receipt['total_debt']);
        $this->assertStringContainsString('دبستان شهید نمونه', $receipt['share_text']);
        $this->assertNull($receipt['lines'][0]['paid_stamp']);
    }

    public function test_تایمر_خمیر_و_انحراف_چانه_و_تنور_و_یادداشت_شاطر(): void
    {
        $dough = DoughEntry::create([
            'user_id' => $this->seller->id, 'bag_count' => 10,
            'status' => 'pending', 'rest_minutes' => 60,
        ]);
        $timer = $this->actingAs($this->seller)
            ->getJson('/api/v1/dough/rest-timer')->assertOk()->json('data');
        $this->assertTrue($timer['pending']);
        $this->assertFalse($timer['is_ready']);
        $this->assertGreaterThan(0, $timer['remaining_seconds']);

        $chane = ChaneEntry::create([
            'dough_entry_id' => $dough->id, 'user_id' => $this->seller->id,
            'chane_count' => 800, 'normal_weight_kg' => 344,
            'nanino_weight_kg' => 0, 'spray_flour_kg' => 0, 'status' => 'pending',
        ]);
        $weight = $this->actingAs($this->seller)
            ->postJson("/api/v1/chane-entries/{$chane->id}/actual-weight", [
                'actual_chane_weight_kg' => 0.50,
            ])->assertOk()->json('data');
        $this->assertTrue($weight['is_deviant']);

        $shater = User::factory()->create();
        $shater->assignRole('shater');
        $batch = $this->actingAs($shater)->postJson('/api/v1/oven-batches', [
            'bread_count' => 200,
        ])->assertCreated()->json('data');
        $this->actingAs($shater)
            ->postJson("/api/v1/oven-batches/{$batch['id']}/exit")
            ->assertOk();
        $oven = $this->actingAs($shater)->getJson('/api/v1/oven-batches')
            ->assertOk()->json('data');
        $this->assertSame(200, $oven['total_bread_today']);
        $this->assertNotNull($oven['batches'][0]['exited_at']);

        $this->actingAs($shater)->postJson('/api/v1/production-notes', [
            'note' => 'آرد امروز آب بیشتری می‌خواهد',
            'context' => 'flour',
        ])->assertCreated();
        $notes = $this->actingAs($shater)->getJson('/api/v1/production-notes')
            ->assertOk()->json('data.notes');
        $this->assertCount(1, $notes);
    }

    public function test_ورود_آرد_با_کارخانه_و_عکس_و_هشدار_مواد(): void
    {
        Storage::fake('local');
        $response = $this->actingAs($this->seller)->post('/api/v1/inventory/flour-entry', [
            'bags' => 20,
            'factory_name' => 'کارخانهٔ آرد نمونه',
            'photo' => UploadedFile::fake()->image('receipt.jpg'),
        ]);
        $response->assertCreated()
            ->assertJsonPath('data.factory_name', 'کارخانهٔ آرد نمونه');
        $this->assertSame(800.0, (float) $response->json('data.balance_kg'));
        $this->assertNotNull($response->json('data.receipt_photo_path'));

        $materials = $this->actingAs($this->seller)
            ->getJson('/api/v1/inventory/materials')->assertOk()->json('data');
        $this->assertCount(3, $materials['items']);
    }

    public function test_هزینه_با_عکس_رسید_و_دسته‌بندی(): void
    {
        Storage::fake('local');
        $response = $this->actingAs($this->admin)->post('/api/v1/expenses', [
            'category' => 'utilities',
            'title' => 'قبض گاز',
            'amount' => 200000,
            'receipt_photo' => UploadedFile::fake()->image('gas.jpg'),
        ]);
        $response->assertCreated();
        $this->assertNotNull($response->json('data.receipt_photo_path'));
        $this->assertSame('utilities', $response->json('data.category'));
    }

    public function test_سفارش_تلفنی_و_پیامک_بسته‌ماندن_امن_و_مرخصی(): void
    {
        $order = $this->actingAs($this->seller)->postJson('/api/v1/phone-orders', [
            'customer_name' => 'مشتری تلفنی',
            'phone' => '09123456789',
            'bread_count' => 20,
            'scheduled_at' => now()->addMinutes(30)->toIso8601String(),
        ])->assertCreated()->json('data');

        $ready = $this->actingAs($this->seller)
            ->postJson("/api/v1/phone-orders/{$order['id']}/ready")
            ->assertOk()->json('data');
        $this->assertSame('ready', $ready['status']);
        // بدون سرویس‌دهندهٔ پیامک، «فرستاده شد» گفته نمی‌شود.
        $this->assertSame('not_sent', $ready['sms_status']);

        $leave = $this->actingAs($this->seller)->postJson('/api/v1/leave-requests', [
            'from_date' => today()->addDay()->toDateString(),
            'to_date' => today()->addDays(2)->toDateString(),
            'reason' => 'کار شخصی',
        ])->assertCreated()->json('data');
        $this->actingAs($this->admin)
            ->patchJson("/api/v1/leave-requests/{$leave['id']}", ['status' => 'approved'])
            ->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_کارت‌به‌کارت_خاموش_پیامک_ثبت_نمی‌کند(): void
    {
        $this->actingAs($this->admin)->putJson('/api/v1/finance/card-to-card', [
            'enabled' => false,
        ])->assertOk()->assertJsonPath('data.enabled', false);

        $this->actingAs($this->admin)->postJson('/api/v1/bank-sms', [
            'messages' => [[
                'sender' => 'bank',
                'body' => 'واریز ۱۰۰۰۰۰ تومان',
                'received_at' => now()->toIso8601String(),
            ]],
        ])->assertForbidden();
    }

    public function test_خروجی_حسابدار_و_جستجوی_سند_و_مقایسه(): void
    {
        Expense::create([
            'user_id' => $this->admin->id, 'category' => 'fuel',
            'title' => 'گازوئیل', 'amount' => 300000, 'spent_on' => today(),
        ]);

        $csv = $this->actingAs($this->admin)->get('/api/v1/finance/export.csv');
        $csv->assertOk();
        $this->assertStringContainsString('گازوئیل', $csv->getContent());

        $found = $this->actingAs($this->admin)
            ->getJson('/api/v1/finance/search?q=گازوئیل&type=expense')
            ->assertOk()->json('data.rows');
        $this->assertCount(1, $found);

        $compare = $this->actingAs($this->admin)
            ->getJson('/api/v1/finance/compare')->assertOk()->json('data');
        $this->assertCount(6, $compare['months']);
        $this->assertArrayHasKey('morning', $compare['shifts_last_30_days']);
    }

    public function test_تست_بازگردانی_پشتیبان_خراب_را_می‌گوید(): void
    {
        $dir = storage_path('app/backups');
        if (! is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        $file = $dir.'/queue-test-'.uniqid().'.sql.gz';
        $gz = gzopen($file, 'wb');
        gzwrite($gz, "CREATE TABLE `users` (id int);\nCREATE TABLE `sales` (id int);\n"
            ."CREATE TABLE `expenses` (id int);\nCREATE TABLE `bakeries` (id int);\n");
        gzclose($gz);
        touch($file, time() + 10);

        try {
            $this->actingAs($this->admin)
                ->postJson('/api/v1/backups/restore-test')
                ->assertOk()->assertJsonPath('data.ok', true);
            $this->artisan('backup:restore-test', ['--file' => $file])
                ->assertExitCode(0);
        } finally {
            @unlink($file);
        }
    }
}
