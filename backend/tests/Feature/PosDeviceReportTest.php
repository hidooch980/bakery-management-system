<?php

namespace Tests\Feature;

use App\Models\Bakery;
use App\Models\ChaneEntry;
use App\Models\DoughEntry;
use App\Models\Holiday;
use App\Models\PosDeviceReport;
use App\Models\Sale;
use App\Models\User;
use App\Support\Money;
use Database\Seeders\BakerySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * گزارش روز قبل دستگاه کارتخوان: فروشنده عکس و تعداد نان را می‌فرستد،
 * مدیر کنار ثبت ما می‌بیند و خانهٔ مدیر فقط وقت لزوم هشدار می‌دهد.
 */
class PosDeviceReportTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(BakerySeeder::class);
        // ۱۰٬۰۰۰ تومان = ۱۰۰٬۰۰۰ ریال، همان قیمت صفحهٔ دستگاه.
        Bakery::first()->update(['bread_price' => 10000, 'currency' => 'rial']);
        Money::forgetCache();
        Storage::fake('local');

        // سه‌شنبه ۱۷ آذر ۱۴۰۵؛ روز هدف دوشنبه ۱۶ آذر.
        $this->travelTo(Carbon::parse('2026-12-08 10:00:00'));

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');
        $this->seller = User::factory()->create(['is_active' => true]);
        $this->seller->assignRole('seller');
    }

    private function cardSale(string $date, int $loaves, string $type = 'card'): void
    {
        $dough = DoughEntry::create(['user_id' => $this->seller->id, 'bag_count' => 1]);
        $chane = ChaneEntry::create([
            'dough_entry_id' => $dough->id, 'user_id' => $this->seller->id, 'chane_count' => $loaves,
            'normal_weight_kg' => 0, 'nanino_weight_kg' => 0, 'spray_flour_kg' => 0, 'status' => 'sold',
        ]);
        $sale = Sale::create([
            'chane_entry_id' => $chane->id, 'user_id' => $this->seller->id, 'bread_count' => $loaves,
            'payment_type' => $type, 'amount' => $loaves * 10000, 'amount_difference' => 0,
        ]);
        $sale->forceFill(['created_at' => Carbon::parse($date.' 12:00:00')])->saveQuietly();
        $chane->forceFill(['created_at' => Carbon::parse($date.' 09:00:00')])->saveQuietly();
    }

    private function submit(User $as, array $fields, bool $photo = true)
    {
        $payload = $fields + ['report_date' => '2026-12-07', 'bread_count' => 793];
        if ($photo) {
            $payload['photo'] = UploadedFile::fake()->image('device.jpg', 600, 1000);
        }

        return $this->actingAs($as)->post('/api/v1/pos-device-reports', $payload, ['Accept' => 'application/json']);
    }

    public function test_وضعیت_روز_هدف_را_می‌دهد_و_از_تعطیلی_رد_می‌شود(): void
    {
        Holiday::create(['date' => '2026-12-07', 'title' => 'تعطیل', 'type' => 'shop']);

        $this->actingAs($this->seller)->getJson('/api/v1/pos-device-reports/status')
            ->assertOk()
            ->assertJsonPath('data.target_date', '2026-12-06')
            ->assertJsonPath('data.submitted', false)
            ->assertJsonPath('data.report', null);
    }

    public function test_وضعیت_فروشنده_نان_کارتخوان_ثبت_ما_را_نشان_نمی‌دهد(): void
    {
        $this->cardSale('2026-12-07', 790);
        $this->submit($this->seller, ['charity_amount' => 261000])->assertCreated();

        $res = $this->actingAs($this->seller)->getJson('/api/v1/pos-device-reports/status')
            ->assertOk()
            ->assertJsonPath('data.submitted', true)
            ->assertJsonPath('data.report.bread_count', 793)
            ->assertJsonPath('data.report.charity_amount', 261000);

        $this->assertStringNotContainsString('card_bread', $res->getContent());
        // «ارسال چندتایی» فقط تاریخ‌های ثبت‌شده را می‌گیرد.
        $res->assertJsonPath('data.submitted_dates', ['2026-12-07']);
        $this->assertStringNotContainsString('790', $res->getContent());
    }

    public function test_ثبت_بدون_عکس_پذیرفته_نمی‌شود_و_روز_آینده_هم_نه(): void
    {
        $this->submit($this->seller, [], false)->assertStatus(422)->assertJsonValidationErrors('photo');
        $this->submit($this->seller, ['report_date' => '2026-12-08'])->assertStatus(422)->assertJsonValidationErrors('report_date');
        $this->submit($this->seller, ['bread_count' => 60000])->assertStatus(422)->assertJsonValidationErrors('bread_count');
    }

    public function test_ویرایش_همان_روز_را_به‌روز_می‌کند_و_عکس_قبلی_پاک_می‌شود(): void
    {
        $this->submit($this->seller, [])->assertCreated();
        $first = PosDeviceReport::first();
        Storage::disk('local')->assertExists($first->photo_path);
        $this->assertStringStartsWith('pos-device-reports/'.$first->bakery_id.'/2026-12-07-', $first->photo_path);

        // ویرایش بدون عکس تازه: عکس قبلی می‌ماند.
        $this->submit($this->seller, ['bread_count' => 800], false)->assertOk();
        $this->assertSame(800, PosDeviceReport::first()->bread_count);
        Storage::disk('local')->assertExists($first->photo_path);

        // عکس تازه: قبلی پاک می‌شود.
        $this->submit($this->admin, ['bread_count' => 801])->assertOk();
        $this->assertSame(1, PosDeviceReport::count());
        $now = PosDeviceReport::first();
        $this->assertSame(801, $now->bread_count);
        $this->assertNotSame($first->photo_path, $now->photo_path);
        Storage::disk('local')->assertMissing($first->photo_path);
        Storage::disk('local')->assertExists($now->photo_path);
    }

    public function test_عکس_فقط_برای_همان_نانوایی_باز_می‌شود(): void
    {
        $this->submit($this->seller, [])->assertCreated();
        $report = PosDeviceReport::first();

        $this->actingAs($this->admin)->get('/api/v1/pos-device-reports/'.$report->id.'/photo')
            ->assertOk()->assertHeader('Content-Type', 'image/jpeg');

        $other = Bakery::create(['name' => 'خبازی دیگر', 'currency' => 'toman']);
        $stranger = User::factory()->create(['is_active' => true, 'bakery_id' => $other->id]);
        $stranger->assignRole('admin');

        $this->actingAs($stranger)->getJson('/api/v1/pos-device-reports/'.$report->id.'/photo')->assertForbidden();
        $this->actingAs($stranger)->getJson('/api/v1/pos-device-reports')->assertOk()->assertJsonCount(0, 'data.days');
    }

    public function test_بدون_ورود_عکس_باز_نمی‌شود_و_فروشنده_گزارش_مدیر_را_نمی‌بیند(): void
    {
        $this->submit($this->seller, [])->assertCreated();
        $id = PosDeviceReport::first()->id;
        auth()->forgetGuards();

        $this->getJson('/api/v1/pos-device-reports/'.$id.'/photo')->assertUnauthorized();
        $this->actingAs($this->seller)->getJson('/api/v1/pos-device-reports')->assertForbidden();
    }

    public function test_گزارش_مدیر_اختلاف_دریافتی_نانوا_و_خیرات_پنج_روزه_را_حساب_می‌کند(): void
    {
        // ۷ آذر: می‌خواند؛ ۶ آذر: اختلاف؛ ۵ آذر: ارسال نشده؛ ۱ آذر: بیرون از پنجرهٔ ۵ روزه.
        $this->cardSale('2026-12-07', 793);
        $this->cardSale('2026-12-07', 50, 'cash');
        $this->cardSale('2026-12-06', 860);
        $this->cardSale('2026-12-05', 500);
        $this->cardSale('2026-12-01', 100);

        $this->submit($this->seller, ['report_date' => '2026-12-07', 'bread_count' => 793, 'charity_amount' => 261000])->assertCreated();
        $this->submit($this->seller, ['report_date' => '2026-12-06', 'bread_count' => 863, 'charity_amount' => 100000])->assertCreated();
        $this->submit($this->seller, ['report_date' => '2026-12-01', 'bread_count' => 100, 'charity_amount' => 50000])->assertCreated();

        $res = $this->actingAs($this->admin)->getJson('/api/v1/pos-device-reports?from=2026-11-30&to=2026-12-07')->assertOk();
        $days = collect($res->json('data.days'))->keyBy('report_date');

        $this->assertSame('matched', $days['2026-12-07']['status']);
        $this->assertSame(793, $days['2026-12-07']['card_bread_count']);
        $this->assertEquals(7930000, $days['2026-12-07']['total_amount']);
        $this->assertEquals(7930000 - 261000, $days['2026-12-07']['baker_payout']);
        $this->assertSame('mismatch', $days['2026-12-06']['status']);
        $this->assertSame(3, $days['2026-12-06']['diff']);
        // هر فروش آزمون یک چانهٔ هم‌اندازه دارد: ۸۶۰ چانه، دستگاه ۸۶۳ — بیشتر از کل چانه.
        $this->assertSame(860, $days['2026-12-06']['chane_count']);
        $this->assertTrue($days['2026-12-06']['over_chane']);
        $this->assertSame(793 + 50, $days['2026-12-07']['chane_count']);
        $this->assertFalse($days['2026-12-07']['over_chane']);
        $this->assertSame(500, $days['2026-12-05']['chane_count']);
        $this->assertSame('missing', $days['2026-12-05']['status']);
        $this->assertNotNull($days['2026-12-07']['photo_url']);
        $this->assertFalse($days->has('2026-12-04'));

        $res->assertJsonPath('data.summary.total_device_bread', 793 + 863 + 100)
            ->assertJsonPath('data.summary.total_charity_amount', 411000)
            ->assertJsonPath('data.summary.last_5_days_charity_amount', 361000)
            ->assertJsonPath('data.summary.missing_or_mismatch_days', 2)
            ->assertJsonPath('data.summary.over_chane_days', 1);
        $this->assertEquals((7930000 - 261000) + (8630000 - 100000) + (1000000 - 50000), $res->json('data.summary.total_baker_payout'));
    }

    public function test_عکس_قدیمی‌تر_از_سه_ماه_پاک_می‌شود_و_عددها_می‌مانند(): void
    {
        $this->submit($this->seller, ['report_date' => '2026-09-01', 'bread_count' => 700, 'charity_amount' => 5000])->assertCreated();
        $this->submit($this->seller, ['report_date' => '2026-12-07'])->assertCreated();
        $old = PosDeviceReport::query()->whereDate('report_date', '2026-09-01')->first();
        $fresh = PosDeviceReport::query()->whereDate('report_date', '2026-12-07')->first();
        $oldPath = $old->photo_path;

        $this->assertSame(0, Artisan::call('pos-device-reports:prune-photos'));

        Storage::disk('local')->assertMissing($oldPath);
        Storage::disk('local')->assertExists($fresh->photo_path);
        $old->refresh();
        $this->assertNull($old->photo_path);
        $this->assertSame(700, $old->bread_count);
        $this->assertSame(5000, $old->charity_amount);

        $this->actingAs($this->admin)->getJson('/api/v1/pos-device-reports/'.$old->id.'/photo')->assertNotFound();
        $res = $this->actingAs($this->admin)->getJson('/api/v1/pos-device-reports?from=2026-09-01&to=2026-09-01')->assertOk();
        $this->assertNull($res->json('data.days.0.photo_url'));
        $this->assertSame(700, $res->json('data.days.0.bread_count'));

        // ویرایش گزارشی که عکسش دیگر نیست، بدون عکس تازه پذیرفته می‌شود.
        $this->submit($this->seller, ['report_date' => '2026-09-01', 'bread_count' => 701], false)
            ->assertOk()->assertJsonPath('data.photo_url', null);
    }

    public function test_دریافتی_نانوا_منفی_نمی‌شود(): void
    {
        $this->submit($this->seller, ['bread_count' => 1, 'charity_amount' => 999999])->assertCreated();
        $res = $this->actingAs($this->admin)->getJson('/api/v1/pos-device-reports?from=2026-12-07&to=2026-12-07')->assertOk();
        $this->assertEquals(0, $res->json('data.days.0.baker_payout'));
    }

    public function test_خانهٔ_مدیر_فقط_وقت_ارسال_نشدن_یا_اختلاف_هشدار_می‌دهد(): void
    {
        // روز بی‌فروش: هشداری نیست.
        $this->actingAs($this->admin)->getJson('/api/v1/owner-home')->assertOk()->assertJsonPath('data.pos_device_alert', null);

        $this->cardSale('2026-12-07', 793);
        $this->actingAs($this->admin)->getJson('/api/v1/owner-home')->assertOk()
            ->assertJsonPath('data.pos_device_alert.status', 'missing')
            ->assertJsonPath('data.pos_device_alert.report_date', '2026-12-07')
            ->assertJsonPath('data.pos_device_alert.recorded_card_bread_count', 793);

        $this->submit($this->seller, ['bread_count' => 790])->assertCreated();
        $this->actingAs($this->admin)->getJson('/api/v1/owner-home')->assertOk()
            ->assertJsonPath('data.pos_device_alert.status', 'mismatch')
            ->assertJsonPath('data.pos_device_alert.device_bread_count', 790)
            ->assertJsonPath('data.pos_device_alert.diff', -3);

        $this->submit($this->seller, ['bread_count' => 793], false)->assertOk();
        $this->actingAs($this->admin)->getJson('/api/v1/owner-home')->assertOk()->assertJsonPath('data.pos_device_alert', null);
    }

    public function test_خواندن_خودکار_عکس_شش_آذر_با_تأیید_ریاضی(): void
    {
        config([
            'services.pos_ocr.url' => 'https://ocr.example.test',
            'services.pos_ocr.secret' => 'test-secret',
        ]);

        Http::fake([
            'https://ocr.example.test' => Http::response([
                'ok' => true,
                'ms' => 1650,
                'data' => [
                    'report_date_jalali' => '1405/09/06',
                    'bread_count' => 793,
                    'total_paid_rial' => 79300000,
                    'charity_rial' => 2610000,
                ],
            ], 200),
        ]);

        $res = $this->actingAs($this->seller)->post('/api/v1/pos-device-reports/parse-photo', [
            'photo' => UploadedFile::fake()->image('azar06.jpg', 600, 1000),
        ], ['Accept' => 'application/json']);

        $res->assertOk()
            ->assertJsonPath('data.report_date', '2026-11-27')
            ->assertJsonPath('data.bread_count', 793)
            ->assertJsonPath('data.charity_rial', 2610000)
            ->assertJsonPath('data.charity_toman', 261000)
            ->assertJsonPath('data.total_paid_rial', 79300000)
            ->assertJsonPath('data.baker_payout_rial', 76690000)
            ->assertJsonPath('data.math_verified', true)
            ->assertJsonPath('data.warning', null);

        Http::assertSent(fn ($req) => $req->hasHeader('X-Pos-Ocr-Secret', 'test-secret')
            && $req->url() === 'https://ocr.example.test'
            && is_string($req['image_base64']));
    }

    public function test_خواندن_خودکار_عکس_هجده_آذر_با_خیرات_صفر(): void
    {
        $this->travelTo(Carbon::parse('2026-12-10 10:00:00'));
        config([
            'services.pos_ocr.url' => 'https://ocr.example.test',
            'services.pos_ocr.secret' => 'test-secret',
        ]);

        Http::fake([
            'https://ocr.example.test' => Http::response([
                'ok' => true,
                'ms' => 2100,
                'data' => [
                    'report_date_jalali' => '1405/09/18',
                    'bread_count' => 863,
                    'total_paid_rial' => 86300000,
                    'charity_rial' => 0,
                ],
            ], 200),
        ]);

        $this->actingAs($this->seller)->post('/api/v1/pos-device-reports/parse-photo', [
            'photo' => UploadedFile::fake()->image('azar18.jpg', 600, 1000),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.report_date', '2026-12-09')
            ->assertJsonPath('data.bread_count', 863)
            ->assertJsonPath('data.charity_rial', 0)
            ->assertJsonPath('data.charity_toman', 0)
            ->assertJsonPath('data.total_paid_rial', 86300000)
            ->assertJsonPath('data.baker_payout_rial', 86300000)
            ->assertJsonPath('data.math_verified', true)
            ->assertJsonPath('data.warning', null);
    }

    public function test_اختلاف_ریاضی_در_خواندن_عکس_هشدار_می‌دهد(): void
    {
        config([
            'services.pos_ocr.url' => 'https://ocr.example.test',
            'services.pos_ocr.secret' => 'test-secret',
        ]);

        Http::fake([
            'https://ocr.example.test' => Http::response([
                'ok' => true,
                'data' => [
                    'report_date_jalali' => '1405/09/06',
                    'bread_count' => 793,
                    'total_paid_rial' => 79000000,
                    'charity_rial' => 0,
                ],
            ], 200),
        ]);

        $res = $this->actingAs($this->seller)->post('/api/v1/pos-device-reports/parse-photo', [
            'photo' => UploadedFile::fake()->image('mismatch.jpg', 600, 1000),
        ], ['Accept' => 'application/json']);

        $res->assertOk()
            ->assertJsonPath('data.report_date', '2026-11-27')
            ->assertJsonPath('data.bread_count', 793)
            ->assertJsonPath('data.math_verified', false);
        $this->assertNotEmpty($res->json('data.warning'));
    }

    public function test_خطای_سرویس_یا_تنظیم_نبودن_خواندن_عکس_بدون_خطای_سرور_برمی‌گردد(): void
    {
        config([
            'services.pos_ocr.url' => '',
            'services.pos_ocr.secret' => '',
        ]);

        $this->actingAs($this->seller)->post('/api/v1/pos-device-reports/parse-photo', [
            'photo' => UploadedFile::fake()->image('unconfigured.jpg', 600, 1000),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.math_verified', false)
            ->assertJsonPath('data.bread_count', null);

        config([
            'services.pos_ocr.url' => 'https://ocr.example.test',
            'services.pos_ocr.secret' => 'test-secret',
        ]);
        Http::fake([
            'https://ocr.example.test' => Http::response(['ok' => false], 502),
        ]);

        $this->actingAs($this->seller)->post('/api/v1/pos-device-reports/parse-photo', [
            'photo' => UploadedFile::fake()->image('failed.jpg', 600, 1000),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.math_verified', false)
            ->assertJsonPath('data.bread_count', null);
    }

    public function test_مدیر_هم_می‌تواند_عکس_را_بخواند_و_گزارش_دستگاه_ثبت_کند(): void
    {
        config([
            'services.pos_ocr.url' => 'https://ocr.example.test',
            'services.pos_ocr.secret' => 'test-secret',
        ]);
        Http::fake([
            'https://ocr.example.test' => Http::response([
                'ok' => true,
                'data' => [
                    'report_date_jalali' => '1405/09/16',
                    'bread_count' => 810,
                    'total_paid_rial' => 81000000,
                    'charity_rial' => 1500000,
                ],
            ], 200),
        ]);

        $this->actingAs($this->admin)->getJson('/api/v1/pos-device-reports/status')
            ->assertOk()
            ->assertJsonPath('data.target_date', '2026-12-07');

        $this->actingAs($this->admin)->post('/api/v1/pos-device-reports/parse-photo', [
            'photo' => UploadedFile::fake()->image('admin.jpg', 600, 1000),
        ], ['Accept' => 'application/json'])
            ->assertOk()
            ->assertJsonPath('data.report_date', '2026-12-07')
            ->assertJsonPath('data.bread_count', 810)
            ->assertJsonPath('data.math_verified', true);

        $this->submit($this->admin, [
            'report_date' => '2026-12-07',
            'bread_count' => 810,
            'charity_amount' => 150000,
        ])->assertCreated()
            ->assertJsonPath('data.bread_count', 810)
            ->assertJsonPath('data.charity_amount', 150000);
    }
}
