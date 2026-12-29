<?php

namespace Tests\Feature;

use App\Models\Bakery;
use App\Models\BarghemanConnection;
use App\Models\PowerOutageSchedule;
use App\Models\User;
use App\Support\BarghemanClient;
use Carbon\Carbon;
use Database\Seeders\BakerySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * آزمون‌های وضعیت و ساعت خاموشی برق مناطق در صفحهٔ اصلی مدیر.
 */
class PowerOutageTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $seller;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(BakerySeeder::class);
        $this->travelTo(Carbon::parse('2026-12-27 12:30:00', 'Asia/Tehran'));

        $this->admin = User::factory()->create(['is_active' => true]);
        $this->admin->assignRole('admin');

        $this->seller = User::factory()->create(['is_active' => true]);
        $this->seller->assignRole('seller');
    }

    public function test_حالت_پیش‌فرض_هیدوچ_و_سیب_را_بررسی‌نشده_برمی‌گرداند(): void
    {
        $response = $this->actingAs($this->admin)
            ->getJson('/api/v1/power-outages');

        $response->assertOk()
            ->assertJsonPath('data.has_outage_today', false)
            ->assertJsonPath('data.all_normal_today', false)
            ->assertJsonPath('data.last_checked_at', null)
            ->assertJsonCount(2, 'data.areas')
            ->assertJsonPath('data.areas.0.area_key', 'hidooch')
            ->assertJsonPath('data.areas.0.area_name', 'شهر هیدوچ')
            ->assertJsonPath('data.areas.0.bill_id', '7077112309126')
            ->assertJsonPath('data.areas.0.status', 'unknown')
            ->assertJsonPath('data.areas.0.is_today', false)
            ->assertJsonPath('data.areas.1.area_key', 'sib')
            ->assertJsonPath('data.areas.1.area_name', 'شهر سیب')
            ->assertJsonPath('data.areas.1.bill_id', '7030068209120')
            ->assertJsonPath('data.areas.1.status', 'unknown')
            ->assertJsonPath('data.areas.1.is_today', false);
    }

    public function test_ثبت_خاموشی_برای_هیدوچ_و_عادی_برای_سیب_هشدار_امروز_را_فعال_می‌کند(): void
    {
        $this->actingAs($this->admin)
            ->putJson('/api/v1/power-outages/hidooch', [
                'status' => 'scheduled',
                'start_time' => '14:00',
                'end_time' => '16:00',
                'reason' => 'مدیریت بار شبکه',
            ])
            ->assertOk();

        $response = $this->actingAs($this->admin)
            ->putJson('/api/v1/power-outages/sib', [
                'status' => 'normal',
            ]);

        $response->assertOk()
            ->assertJsonPath('data.has_outage_today', true)
            ->assertJsonPath('data.all_normal_today', false)
            ->assertJsonPath('data.areas.0.area_key', 'hidooch')
            ->assertJsonPath('data.areas.0.status', 'scheduled')
            ->assertJsonPath('data.areas.0.start_time', '14:00')
            ->assertJsonPath('data.areas.0.end_time', '16:00')
            ->assertJsonPath('data.areas.0.reason', 'مدیریت بار شبکه')
            ->assertJsonPath('data.areas.0.is_today', true)
            ->assertJsonPath('data.areas.1.area_key', 'sib')
            ->assertJsonPath('data.areas.1.status', 'normal')
            ->assertJsonPath('data.areas.1.is_today', false);

        $this->assertNotNull($response->json('data.last_checked_at'));
    }

    public function test_ثبت_هر_دو_منطقه_به_عنوان_عادی_حالت_همه_عادی_را_فعال_می‌کند(): void
    {
        $this->actingAs($this->admin)
            ->putJson('/api/v1/power-outages/hidooch', ['status' => 'normal'])
            ->assertOk();

        $response = $this->actingAs($this->admin)
            ->putJson('/api/v1/power-outages/sib', ['status' => 'normal']);

        $response->assertOk()
            ->assertJsonPath('data.has_outage_today', false)
            ->assertJsonPath('data.all_normal_today', true);
    }

    public function test_اعتبارسنجی_بازه_زمانی_نامعتبر_و_وضعیت_غلط_را_رد_می‌کند(): void
    {
        // ساعت پایان کوچک‌تر یا مساوی ساعت شروع.
        $this->actingAs($this->admin)
            ->putJson('/api/v1/power-outages/hidooch', [
                'status' => 'scheduled',
                'start_time' => '16:00',
                'end_time' => '14:00',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['end_time']);

        // ساعت پایان مساوی ساعت شروع.
        $this->actingAs($this->admin)
            ->putJson('/api/v1/power-outages/hidooch', [
                'status' => 'scheduled',
                'start_time' => '14:00',
                'end_time' => '14:00',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['end_time']);

        // وضعیت نامعتبر.
        $this->actingAs($this->admin)
            ->putJson('/api/v1/power-outages/hidooch', [
                'status' => 'blackout_invalid',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['status']);

        // نبودن ساعت شروع و پایان در حالت برنامه‌ریزی‌شده.
        $this->actingAs($this->admin)
            ->putJson('/api/v1/power-outages/hidooch', [
                'status' => 'scheduled',
            ])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['start_time', 'end_time']);
    }

    public function test_خاموشی_ثبت‌شده_برای_دیروز_امروز_را_فعال_نمی‌کند(): void
    {
        $yesterday = Carbon::now('Asia/Tehran')->subDay()->toDateString();

        $this->actingAs($this->admin)
            ->putJson('/api/v1/power-outages/hidooch', [
                'status' => 'scheduled',
                'outage_date' => $yesterday,
                'start_time' => '10:00',
                'end_time' => '12:00',
            ])
            ->assertOk();

        $response = $this->actingAs($this->admin)
            ->getJson('/api/v1/power-outages');

        $response->assertOk()
            ->assertJsonPath('data.has_outage_today', false)
            ->assertJsonPath('data.all_normal_today', false)
            ->assertJsonPath('data.areas.0.is_today', false)
            ->assertJsonPath('data.areas.0.status', 'unknown');
    }

    public function test_جداسازی_نانوایی_اجازه_خواندن_یا_تغییر_داده_نانوایی_دیگر_را_نمی‌دهد(): void
    {
        // ثبت خاموشی در نانوایی اول.
        $this->actingAs($this->admin)
            ->putJson('/api/v1/power-outages/hidooch', [
                'status' => 'scheduled',
                'start_time' => '15:00',
                'end_time' => '17:00',
            ])
            ->assertOk();

        // ساخت نانوایی دوم و مدیر آن.
        $bakeryB = Bakery::create([
            'name' => 'نانوایی دوم',
            'slug' => 'bakery-b-outage',
            'is_active' => true,
        ]);

        $adminB = User::factory()->create([
            'bakery_id' => $bakeryB->id,
            'is_active' => true,
        ]);
        $adminB->assignRole('admin');

        // مدیر نانوایی دوم نباید خاموشی نانوایی اول را ببیند.
        $responseB = $this->actingAs($adminB)->getJson('/api/v1/power-outages');
        $responseB->assertOk()
            ->assertJsonPath('data.has_outage_today', false)
            ->assertJsonPath('data.areas.0.status', 'unknown');

        // تغییر در نانوایی دوم نباید رکورد نانوایی اول را عوض کند.
        $this->actingAs($adminB)
            ->putJson('/api/v1/power-outages/hidooch', ['status' => 'normal'])
            ->assertOk();

        $this->assertSame(
            'scheduled',
            PowerOutageSchedule::withoutGlobalScope('bakery')
                ->where('bakery_id', $this->admin->bakery_id)
                ->where('area_key', 'hidooch')
                ->value('status')
        );
    }

    public function test_همه_نقش‌ها_ساعت_خاموشی_را_می‌خوانند_ولی_تغییر_فقط_مدیر_است(): void
    {
        foreach (['seller', 'shater', 'dough_maker', 'chane_gir'] as $role) {
            $user = User::factory()->create(['is_active' => true]);
            $user->assignRole($role);

            // خواندن روی خانهٔ همهٔ نقش‌ها آزاد است؛ شناسهٔ قبض و
            // شمارهٔ اتصال برق من به غیرمدیر فرستاده نمی‌شود.
            $this->actingAs($user)
                ->getJson('/api/v1/power-outages')
                ->assertOk()
                ->assertJsonPath('data.can_manage', false)
                ->assertJsonPath('data.areas.0.bill_id', null)
                ->assertJsonPath('data.areas.1.bill_id', null)
                ->assertJsonPath('data.connection.mobile', null)
                ->assertJsonCount(2, 'data.areas');

            // تغییر وضعیت، تازه‌سازی و اتصال/قطع فقط کار مدیر است.
            $this->actingAs($user)
                ->putJson('/api/v1/power-outages/hidooch', ['status' => 'normal'])
                ->assertForbidden();
            $this->actingAs($user)
                ->postJson('/api/v1/power-outages/refresh')
                ->assertForbidden();
            $this->actingAs($user)
                ->postJson('/api/v1/power-outages/sib/refresh')
                ->assertForbidden();
            $this->actingAs($user)
                ->postJson('/api/v1/power-outages/connect/send-otp', ['mobile' => '09123456789'])
                ->assertForbidden();
            $this->actingAs($user)
                ->postJson('/api/v1/power-outages/disconnect')
                ->assertForbidden();
        }

        $this->actingAs($this->admin)
            ->getJson('/api/v1/power-outages')
            ->assertOk()
            ->assertJsonPath('data.can_manage', true)
            ->assertJsonPath('data.areas.0.bill_id', '7077112309126');
    }

    public function test_تازه‌سازی_بدون_توکن_پیام_روشن_فارسی_برمی‌گرداند(): void
    {
        config()->set('services.bargheman.token', null);

        $response = $this->actingAs($this->admin)
            ->postJson('/api/v1/power-outages/refresh');

        $response->assertOk()
            ->assertJsonPath('refreshed', false)
            ->assertJsonStructure(['data' => ['areas'], 'refreshed', 'message']);

        $this->assertStringContainsString('برق من', (string) $response->json('message'));
    }

    public function test_تازه‌سازی_با_توکن_پاسخ_برق_من_را_پارس_می‌کند(): void
    {
        config()->set('services.bargheman.token', 'test-token-123');
        config()->set('services.bargheman.base_url', 'https://uiapi2.saapa.ir');

        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/api/ebills/GetBills')) {
                return Http::response(['data' => [
                    ['bill_id' => '7077112309126'], ['bill_id' => '7030068209120'],
                ]], 200);
            }
            $billId = $request['bill_id'] ?? null;
            if ($billId === '7077112309126') {
                return Http::response([
                    'status' => 200,
                    'data' => [
                        [
                            'outage_date' => '1405/10/06',
                            'outage_start_time' => '14:00',
                            'outage_stop_time' => '16:00',
                            'reason_outage' => 'برنامه مدیریت مصرف',
                        ],
                    ],
                ], 200);
            }

            return Http::response([
                'status' => 200,
                'data' => [],
            ], 200);
        });

        $response = $this->actingAs($this->admin)
            ->postJson('/api/v1/power-outages/refresh');

        $response->assertOk()
            ->assertJsonPath('refreshed', true)
            ->assertJsonPath('data.has_outage_today', true)
            ->assertJsonPath('data.all_normal_today', false)
            ->assertJsonPath('data.areas.0.area_key', 'hidooch')
            ->assertJsonPath('data.areas.0.status', 'scheduled')
            ->assertJsonPath('data.areas.0.start_time', '14:00')
            ->assertJsonPath('data.areas.0.end_time', '16:00')
            ->assertJsonPath('data.areas.0.source', 'bargheman')
            ->assertJsonPath('data.areas.1.area_key', 'sib')
            ->assertJsonPath('data.areas.1.status', 'normal')
            ->assertJsonPath('data.areas.1.source', 'bargheman');
    }

    public function test_اتصال_حساب_برق_من_با_کد_پیامکی_امروز_و_فردا_را_می‌آورد(): void
    {
        config()->set('services.bargheman.token', null);
        config()->set('services.bargheman.base_url', 'https://uiapi2.saapa.ir');

        Http::fake(function ($request) {
            $url = $request->url();
            if (str_ends_with($url, '/api/otp/sendCode')) {
                return Http::response(['status' => 200], 200);
            }
            if (str_ends_with($url, '/api/otp/verifyCode')) {
                return Http::response(['data' => ['token' => 'manager-token']], 200);
            }
            if (str_ends_with($url, '/api/ebills/GetBills')) {
                return Http::response(['data' => [
                    ['bill_id' => '7077112309126'], ['bill_id' => '7030068209120'],
                ]], 200);
            }
            // استعلام خاموشی: تاریخ‌ها باید شمسی باشند.
            $this->assertSame('1405/10/06', $request['from_date']);
            $this->assertSame('1405/10/07', $request['to_date']);
            if (($request['bill_id'] ?? null) === '7077112309126') {
                return Http::response(['data' => [
                    ['outage_date' => '1405/10/06', 'outage_start_time' => '14:00', 'outage_stop_time' => '16:00', 'reason_outage' => 'مدیریت بار'],
                    ['outage_date' => '1405/10/07', 'outage_start_time' => '10:00', 'outage_stop_time' => '12:00', 'reason_outage' => 'مدیریت بار'],
                ]], 200);
            }

            return Http::response(['data' => []], 200);
        });

        $this->actingAs($this->admin)
            ->postJson('/api/v1/power-outages/connect/send-otp', ['mobile' => '09123456789'])
            ->assertOk();

        $response = $this->actingAs($this->admin)
            ->postJson('/api/v1/power-outages/connect/verify-otp', [
                'mobile' => '09123456789',
                'code' => '12345',
            ]);

        $response->assertOk()
            ->assertJsonPath('refreshed', true)
            ->assertJsonPath('data.connection.connected', true)
            ->assertJsonPath('data.areas.0.status', 'scheduled')
            ->assertJsonPath('data.areas.0.start_time', '14:00')
            ->assertJsonPath('data.areas.0.tomorrow.0.start_time', '10:00')
            ->assertJsonPath('data.areas.0.tomorrow.0.end_time', '12:00')
            ->assertJsonPath('data.alert.area_name', 'شهر هیدوچ')
            ->assertJsonPath('data.alert.start_time', '14:00')
            // چک خودکار ساعتی: چک بعدی سرِ ساعت بعد و داده تازه است.
            ->assertJsonPath('data.last_checked_at', '2026-12-27T12:30:00+03:30')
            ->assertJsonPath('data.next_check_at', '2026-12-27T13:00:00+03:30')
            ->assertJsonPath('data.is_stale', false);

        $this->assertStringContainsString('خمیر بعدی', (string) $response->json('data.planning_hint'));

        // توکن رمزنگاری‌شده ذخیره شده و در خروجی دیده نمی‌شود.
        $connection = BarghemanConnection::withoutGlobalScope('bakery')->first();
        $this->assertSame('manager-token', $connection->token);
        $this->assertStringNotContainsString('manager-token', $response->getContent());
    }

    public function test_اتصال_با_توکن_حرف_بزرگ_و_ارقام_فارسی_کار_می‌کند(): void
    {
        config()->set('services.bargheman.token', null);
        config()->set('services.bargheman.base_url', 'https://uiapi2.saapa.ir');

        Http::fake(function ($request) {
            $url = $request->url();
            if (str_ends_with($url, '/api/otp/sendCode')) {
                // شماره با ارقام فارسی و قالب +98 فرستاده شده؛ سامانه باید 09 بگیرد.
                $this->assertSame('09123456789', $request['mobile']);

                return Http::response(['status' => 200], 200);
            }
            if (str_ends_with($url, '/api/otp/verifyCode')) {
                $this->assertSame('09123456789', $request['mobile']);
                $this->assertSame('12345', $request['code']);

                // پاسخ واقعی ساپا: کلید Token با حرف بزرگ.
                return Http::response(['data' => ['Token' => 'capital-token']], 200);
            }

            return Http::response(['data' => []], 200);
        });

        $this->actingAs($this->admin)
            ->postJson('/api/v1/power-outages/connect/send-otp', ['mobile' => '+۹۸۹۱۲۳۴۵۶۷۸۹'])
            ->assertOk();

        $this->actingAs($this->admin)
            ->postJson('/api/v1/power-outages/connect/verify-otp', [
                'mobile' => '۰۹۱۲۳۴۵۶۷۸۹',
                'code' => '۱۲۳۴۵',
            ])
            ->assertOk()
            ->assertJsonPath('data.connection.connected', true);

        $connection = BarghemanConnection::withoutGlobalScope('bakery')->first();
        $this->assertSame('capital-token', $connection->token);
        $this->assertSame('09123456789', $connection->mobile);
    }

    public function test_کد_اشتباه_و_نبودن_توکن_پیام_جدا_دارند(): void
    {
        config()->set('services.bargheman.token', null);
        config()->set('services.bargheman.base_url', 'https://uiapi2.saapa.ir');

        // اول کد اشتباه (۴۰۰)، بعد پاسخ موفق بدون توکن.
        Http::fakeSequence()
            ->push(['message' => 'invalid'], 400)
            ->push(['data' => []], 200);
        $wrong = $this->actingAs($this->admin)
            ->postJson('/api/v1/power-outages/connect/verify-otp', [
                'mobile' => '09123456789', 'code' => '99999',
            ]);
        $wrong->assertStatus(422);
        $this->assertStringContainsString('اشتباه یا منقضی', (string) $wrong->json('errors.code.0'));

        $noToken = $this->actingAs($this->admin)
            ->postJson('/api/v1/power-outages/connect/verify-otp', [
                'mobile' => '09123456789', 'code' => '12345',
            ]);
        $noToken->assertStatus(422);
        $this->assertStringContainsString('توکن ورود برنگرداند', (string) $noToken->json('errors.code.0'));
    }

    public function test_توکن_منقضی_اتصال_را_قطع_و_پیام_روشن_می‌دهد(): void
    {
        config()->set('services.bargheman.token', null);
        BarghemanConnection::withoutGlobalScope('bakery')->create([
            'bakery_id' => $this->admin->bakery_id,
            'mobile' => '09123456789',
            'token' => 'expired-token',
            'connected_at' => now(),
        ]);
        Http::fake(fn () => Http::response(['message' => 'unauthorized'], 401));

        $response = $this->actingAs($this->admin)
            ->postJson('/api/v1/power-outages/refresh');

        $response->assertOk()
            ->assertJsonPath('refreshed', false)
            ->assertJsonPath('needs_connection', true)
            ->assertJsonPath('data.connection.connected', false);
        $this->assertStringContainsString('منقضی', (string) $response->json('message'));
    }

    public function test_شکست_استعلام_وضعیت_قبلی_را_پاک_نمی‌کند(): void
    {
        config()->set('services.bargheman.token', 'test-token');
        $this->actingAs($this->admin)
            ->putJson('/api/v1/power-outages/hidooch', [
                'status' => 'scheduled', 'start_time' => '14:00', 'end_time' => '16:00',
            ])->assertOk();

        Http::fake(fn () => Http::response([], 500));

        $response = $this->actingAs($this->admin)
            ->postJson('/api/v1/power-outages/refresh');

        $response->assertOk()
            ->assertJsonPath('refreshed', false)
            ->assertJsonPath('data.areas.0.status', 'scheduled')
            ->assertJsonPath('data.areas.0.start_time', '14:00');
    }

    public function test_سیب_در_حساب_نیست_ولی_استعلام_مستقیم_هر_دو_منطقه_را_به‌روز_می‌کند(): void
    {
        config()->set('services.bargheman.token', 'test-token');
        config()->set('services.bargheman.base_url', 'https://uiapi2.saapa.ir');
        Http::fake(function ($request) {
            $url = $request->url();
            if (str_ends_with($url, '/api/ebills/GetBills')) {
                // فقط قبض هیدوچ در حساب مدیر است.
                return Http::response(['data' => [['bill_id' => '7077112309126']]], 200);
            }
            if (str_ends_with($url, '/api/ebills/AddBill')) {
                return Http::response(['message' => 'not allowed'], 400);
            }
            $this->assertContains($request['bill_id'], ['7077112309126', '7030068209120']);

            return Http::response(['data' => [
                ['outage_date' => '1405/10/06', 'outage_start_time' => '14:00', 'outage_stop_time' => '16:00'],
            ]], 200);
        });

        $response = $this->actingAs($this->admin)->postJson('/api/v1/power-outages/refresh');
        $response->assertOk()
            ->assertJsonPath('refreshed', true)
            ->assertJsonPath('data.areas.0.status', 'scheduled')
            ->assertJsonPath('data.areas.0.sync_error', null)
            ->assertJsonPath('data.areas.0.bill_in_account', true)
            ->assertJsonPath('data.areas.1.area_key', 'sib')
            ->assertJsonPath('data.areas.1.status', 'scheduled')
            ->assertJsonPath('data.areas.1.sync_error', null)
            ->assertJsonPath('data.areas.1.bill_in_account', false);
    }

    public function test_قبض_سیب_خودکار_به_حساب_اضافه_و_به‌روز_می‌شود(): void
    {
        config()->set('services.bargheman.token', 'test-token');
        $added = false;
        Http::fake(function ($request) use (&$added) {
            $url = $request->url();
            if (str_ends_with($url, '/api/ebills/GetBills')) {
                $bills = [['bill_id' => '7077112309126']];
                if ($added) {
                    $bills[] = ['BillId' => '7030068209120'];
                }

                return Http::response(['data' => $bills], 200);
            }
            if (str_ends_with($url, '/api/ebills/AddBill')) {
                $this->assertContains($request['bill_id'], ['7030068209120']);
                $added = true;

                return Http::response(['status' => 200], 200);
            }
            if (($request['bill_id'] ?? null) === '7030068209120') {
                return Http::response(['data' => [
                    ['outage_date' => '1405/10/06', 'outage_start_time' => '09:00', 'outage_stop_time' => '11:00'],
                ]], 200);
            }

            return Http::response(['data' => []], 200);
        });

        $this->actingAs($this->admin)->postJson('/api/v1/power-outages/refresh')
            ->assertOk()
            ->assertJsonPath('data.areas.1.status', 'scheduled')
            ->assertJsonPath('data.areas.1.start_time', '09:00')
            ->assertJsonPath('data.areas.1.sync_error', null)
            ->assertJsonPath('data.areas.1.bill_in_account', true);
    }

    public function test_خطای_سامانه_برای_سیب_دلیل_دقیق_دارد_و_تلاش_دوباره_فقط_سیب_است(): void
    {
        config()->set('services.bargheman.token', 'test-token');
        $sibCalls = 0;
        Http::fake(function ($request) use (&$sibCalls) {
            $url = $request->url();
            if (str_ends_with($url, '/api/ebills/GetBills')) {
                return Http::response(['data' => [
                    ['bill_id' => '7077112309126'], ['bill_id' => '7030068209120'],
                ]], 200);
            }
            if (($request['bill_id'] ?? null) === '7030068209120') {
                $sibCalls++;
                // تلاش خودکار دوم هم شکست می‌خورد تا خطا روی کارت بنشیند.
                if ($sibCalls <= 2) {
                    return Http::response(['message' => 'اشتراک یافت نشد'], 400);
                }

                return Http::response(['data' => []], 200);
            }

            return Http::response(['data' => []], 200);
        });

        $first = $this->actingAs($this->admin)->postJson('/api/v1/power-outages/refresh');
        $first->assertOk()->assertJsonPath('data.areas.0.status', 'normal');
        $this->assertStringContainsString('اشتراک یافت نشد', (string) $first->json('data.areas.1.sync_error'));

        $retry = $this->actingAs($this->admin)->postJson('/api/v1/power-outages/sib/refresh');
        $retry->assertOk()
            ->assertJsonPath('refreshed', true)
            ->assertJsonPath('data.areas.1.status', 'normal')
            ->assertJsonPath('data.areas.1.sync_error', null);
    }

    public function test_پاسخ_خالی_سیب_بیرون_از_حساب_بدون_خاموشی_حساب_نمی‌شود(): void
    {
        config()->set('services.bargheman.token', 'test-token');
        Http::fake(function ($request) {
            $url = $request->url();
            if (str_ends_with($url, '/api/ebills/GetBills')) {
                return Http::response(['data' => [['bill_id' => '7077112309126']]], 200);
            }
            if (str_ends_with($url, '/api/ebills/AddBill')) {
                return Http::response(['message' => 'not allowed'], 400);
            }
            if (($request['bill_id'] ?? null) === '7077112309126') {
                return Http::response(['data' => [
                    ['outage_date' => '1405/10/06', 'outage_start_time' => '19:00', 'outage_stop_time' => '21:00'],
                    ['outage_date' => '1405/10/07', 'outage_start_time' => '11:00', 'outage_stop_time' => '13:00'],
                ]], 200);
            }

            // سیب: پاسخ خالی، ولی قبض در حساب نیست؛ «بدون خاموشی» ثابت نمی‌شود.
            return Http::response(['data' => []], 200);
        });

        $response = $this->actingAs($this->admin)->postJson('/api/v1/power-outages/refresh');
        $response->assertOk()
            ->assertJsonPath('data.areas.0.status', 'scheduled')
            ->assertJsonPath('data.areas.0.tomorrow.0.start_time', '11:00')
            ->assertJsonPath('data.areas.1.area_key', 'sib')
            ->assertJsonPath('data.areas.1.status', 'unknown')
            ->assertJsonPath('data.areas.1.bill_in_account', false)
            ->assertJsonPath('data.all_normal_today', false);
        $this->assertStringContainsString('تأیید نشده', (string) $response->json('data.areas.1.sync_error'));
        $this->assertStringContainsString('اضافه کنید', (string) $response->json('data.areas.1.sync_error'));
    }

    public function test_خاموشی_فقط_فردای_سیب_در_حساب_نشان_داده_می‌شود(): void
    {
        config()->set('services.bargheman.token', 'test-token');
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/api/ebills/GetBills')) {
                return Http::response(['data' => [
                    ['bill_id' => '7077112309126'], ['bill_id' => '7030068209120'],
                ]], 200);
            }
            if (($request['bill_id'] ?? null) === '7030068209120') {
                return Http::response(['data' => [
                    ['outage_date' => '1405/10/07', 'outage_start_time' => '09:00', 'outage_stop_time' => '11:00'],
                ]], 200);
            }

            return Http::response(['data' => []], 200);
        });

        $this->actingAs($this->admin)->postJson('/api/v1/power-outages/refresh')
            ->assertOk()
            ->assertJsonPath('data.areas.1.status', 'normal')
            ->assertJsonPath('data.areas.1.sync_error', null)
            ->assertJsonPath('data.areas.1.tomorrow.0.start_time', '09:00')
            ->assertJsonPath('data.areas.1.tomorrow.0.end_time', '11:00');
    }

    public function test_پاسخ_خطادار_با_داده_خالی_بدون_خاموشی_نمی‌شود(): void
    {
        config()->set('services.bargheman.token', 'test-token');
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/api/ebills/GetBills')) {
                return Http::response(['data' => [
                    ['bill_id' => '7077112309126'], ['bill_id' => '7030068209120'],
                ]], 200);
            }
            if (($request['bill_id'] ?? null) === '7030068209120') {
                return Http::response(['success' => false, 'message' => 'اشتراک یافت نشد', 'data' => []], 200);
            }

            return Http::response(['data' => []], 200);
        });

        $response = $this->actingAs($this->admin)->postJson('/api/v1/power-outages/refresh');
        $response->assertOk()->assertJsonPath('data.areas.0.status', 'normal');
        $this->assertNotSame('normal', $response->json('data.areas.1.status'));
        $this->assertStringContainsString('اشتراک یافت نشد', (string) $response->json('data.areas.1.sync_error'));
    }

    public function test_شناسه_قبض_با_هر_کلید_و_قالبی_در_فهرست_حساب_شناخته_می‌شود(): void
    {
        $shapes = [
            // کلید ناشناخته و مقدار عددی
            ['data' => [['id' => 7030068209120]]],
            // ارقام فارسی زیر کلید code
            ['data' => [['code' => '۷۰۳۰۰۶۸۲۰۹۱۲۰']]],
            // صفر اول اضافه
            ['data' => [['ebillId' => '07030068209120']]],
            // چسبیده در رشته و تقسیم‌شده با جداکننده
            ['data' => [['title' => 'قبض 7030-0682-09120 سیب']]],
            // تو در تو با کلید billCode
            ['result' => ['bills' => [['billCode' => '7030068209120']]]],
        ];
        foreach ($shapes as $shape) {
            $this->assertContains('7030068209120', BarghemanClient::extractBillIds($shape));
        }
        // عدد بلندتر از شناسه یا شمارهٔ موبایل، قبض حساب نمی‌شود.
        $this->assertSame([], BarghemanClient::extractBillIds(['data' => [['mobile' => '09123456789', 'amount' => 123456789012345]]]));
    }

    public function test_قبض_سیب_با_کلید_ناشناخته_در_حساب_است_و_فردا_می‌آید(): void
    {
        config()->set('services.bargheman.token', 'test-token');
        Http::fake(function ($request) {
            if (str_ends_with($request->url(), '/api/ebills/GetBills')) {
                // سامانه شناسه‌ها را با کلید id و ارقام فارسی برمی‌گرداند.
                return Http::response(['data' => [
                    ['id' => '۷۰۷۷۱۱۲۳۰۹۱۲۶'], ['id' => '۷۰۳۰۰۶۸۲۰۹۱۲۰'],
                ]], 200);
            }
            if (($request['bill_id'] ?? null) === '7030068209120') {
                return Http::response(['data' => [
                    ['outage_date' => '1405/10/07', 'outage_start_time' => '09:00', 'outage_stop_time' => '11:00'],
                ]], 200);
            }

            return Http::response(['data' => []], 200);
        });

        $this->actingAs($this->admin)->postJson('/api/v1/power-outages/refresh')
            ->assertOk()
            ->assertJsonPath('data.areas.1.bill_in_account', true)
            ->assertJsonPath('data.areas.1.status', 'normal')
            ->assertJsonPath('data.areas.1.sync_error', null)
            ->assertJsonPath('data.areas.1.tomorrow.0.start_time', '09:00');
    }
}
