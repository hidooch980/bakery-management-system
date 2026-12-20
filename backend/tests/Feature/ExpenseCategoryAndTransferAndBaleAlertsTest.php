<?php

namespace Tests\Feature;

use App\Models\Bakery;
use App\Models\BaleSetting;
use App\Models\BankAccount;
use App\Models\ChaneEntry;
use App\Models\DoughEntry;
use App\Models\Expense;
use App\Models\InventoryItem;
use App\Models\Sale;
use App\Models\User;
use App\Support\Jalali;
use App\Support\ManagerAlert;
use App\Support\Money;
use Database\Seeders\BakerySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * تست‌های نسخهٔ ۵.۵۵.۱۰:
 * ۱) اصلاح سریع دستهٔ هزینه (از جمله تبدیل «سایر» به «برداشت مالک» و محافظت از کارمزد متصل)
 * ۲) انتقال بین حساب‌های بانکی و صندوق نقد (با و بدون کارمزد بانکی)
 * ۳) خلاصه و هشدارهای خودکار رایگان در بله (شبانه، کمبود آرد، یادآور بیمهٔ سرجمع)
 */
class ExpenseCategoryAndTransferAndBaleAlertsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $seller;

    private BankAccount $bank;

    private BankAccount $secondBank;

    private BankAccount $cashBox;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(BakerySeeder::class);
        Bakery::first()->update(['currency' => 'rial']);
        Money::forgetCache();
        Cache::flush();
        ManagerAlert::unfake();

        // ۱۴۰۵/۰۹/۲۹ (۲۶-۲۸ نیست، تعطیل ۱۵ و ۲۵ نیست)
        $this->travelTo(Carbon::parse('2026-12-20 10:00:00', 'Asia/Tehran'));

        $this->admin = User::factory()->create(['is_active' => true, 'name' => 'مدیر نانوایی']);
        $this->admin->assignRole('admin');

        $this->seller = User::factory()->create(['is_active' => true, 'name' => 'علی فروشنده']);
        $this->seller->assignRole('seller');

        $this->bank = BankAccount::create([
            'title' => 'حساب سفید',
            'opening_balance' => 10_000_000, // ۱۰ میلیون تومان = ۱۰۰ میلیون ریال
            'is_default' => true,
            'is_active' => true,
        ]);

        $this->secondBank = BankAccount::create([
            'title' => 'حساب دوم سپه',
            'opening_balance' => 2_000_000,
            'is_default' => false,
            'is_active' => true,
        ]);

        $this->cashBox = BankAccount::create([
            'title' => 'صندوق نقد',
            'opening_balance' => 1_000_000,
            'is_default' => false,
            'is_cash_box' => true,
            'is_active' => true,
        ]);
    }

    private function createSale(int $breadCount, float $amount, string $paymentType): Sale
    {
        $dough = DoughEntry::create([
            'user_id' => $this->seller->id,
            'bag_count' => 1,
        ]);
        $chane = ChaneEntry::create([
            'dough_entry_id' => $dough->id,
            'user_id' => $this->seller->id,
            'chane_count' => $breadCount,
            'normal_weight_kg' => 0,
            'nanino_weight_kg' => 0,
            'spray_flour_kg' => 0,
            'status' => 'sold',
        ]);

        return Sale::create([
            'chane_entry_id' => $chane->id,
            'user_id' => $this->seller->id,
            'bread_count' => $breadCount,
            'amount' => $amount,
            'payment_type' => $paymentType,
        ]);
    }

    private function configureBaleFake(): void
    {
        BaleSetting::current()->update([
            'bot_token' => 'test-bale-token-123',
            'chat_id' => '987654321',
        ]);

        Http::fake([
            'https://tapi.bale.ai/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]], 200),
            '*' => Http::response(['error' => 'unexpected external call'], 500),
        ]);
    }

    // =========================================================================
    // ۱. اصلاح سریع دستهٔ هزینه
    // =========================================================================

    public function test_reassigning_other_expense_to_owner_drawing_updates_profit_and_loss(): void
    {
        // فروش ۵ میلیون تومان (۵۰ میلیون ریال)
        $this->createSale(1000, 5_000_000, 'card');

        // هزینهٔ ۲ میلیون تومان زیر دستهٔ «سایر»
        $expense = Expense::create([
            'user_id' => $this->admin->id,
            'category' => 'other',
            'title' => 'برداشت شخصی اشتباهی در سایر',
            'amount' => 2_000_000,
            'spent_on' => now()->toDateString(),
            'bank_account_id' => $this->bank->id,
        ]);

        $today = now()->toDateString();

        // قبل از تغییر دسته: هزینهٔ عملیاتی ۲ میلیون تومان، سود ۳ میلیون تومان
        $before = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/reports/financial?from={$today}&to={$today}")
            ->assertOk()
            ->json('data');

        $this->assertEquals(2_000_000.0, (float) $before['expenses']['recorded']);
        $this->assertEquals(3_000_000.0, (float) $before['profit']['amount']);

        // تغییر دسته از «سایر» به «برداشت مالک»
        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/v1/expenses/{$expense->id}", [
                'category' => Expense::OWNER_DRAWING,
            ])
            ->assertOk()
            ->assertJsonPath('data.category', Expense::OWNER_DRAWING)
            ->assertJsonPath('data.category_label', 'برداشت مالک')
            ->assertJsonPath('data.is_linked_bank_fee', false);

        // بعد از تغییر دسته: هزینهٔ عملیاتی ۰ و سود کامل ۵ میلیون تومان
        $after = $this->actingAs($this->admin, 'sanctum')
            ->getJson("/api/v1/reports/financial?from={$today}&to={$today}")
            ->assertOk()
            ->json('data');

        $this->assertEquals(0.0, (float) $after['expenses']['recorded']);
        $this->assertEquals(5_000_000.0, (float) $after['profit']['amount']);
    }

    public function test_system_linked_bank_fee_category_cannot_be_reassigned(): void
    {
        $parent = Expense::create([
            'user_id' => $this->admin->id,
            'category' => 'fuel',
            'title' => 'سوخت',
            'amount' => 500_000,
            'spent_on' => now()->toDateString(),
            'bank_account_id' => $this->bank->id,
        ]);

        $linkedFee = Expense::create([
            'user_id' => $this->admin->id,
            'category' => Expense::BANK_FEE,
            'title' => 'کارمزد بانکی — سوخت',
            'amount' => 600,
            'spent_on' => now()->toDateString(),
            'bank_account_id' => $this->bank->id,
            'bank_fee_source_type' => $parent->getMorphClass(),
            'bank_fee_source_id' => $parent->id,
        ]);

        // فهرست هزینه‌ها فلگ is_linked_bank_fee را برمی‌گرداند
        $this->actingAs($this->admin, 'sanctum')
            ->getJson('/api/v1/expenses?category=bank_fee')
            ->assertOk()
            ->assertJsonPath('data.data.0.is_linked_bank_fee', true);

        // تلاش برای تغییر دستهٔ کارمزد متصل رد می‌شود
        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/v1/expenses/{$linkedFee->id}", [
                'category' => 'other',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['category']);

        $this->assertSame(Expense::BANK_FEE, $linkedFee->fresh()->category);
    }

    // =========================================================================
    // ۲. انتقال بین حساب‌ها (با و بدون کارمزد بانکی، حساب فعال/غیرفعال و صندوق)
    // =========================================================================

    public function test_bank_transfer_between_active_accounts_with_and_without_fee_and_guards(): void
    {
        // انتقال ۵ میلیون ریال (= ۵۰۰٬۰۰۰ تومان) از بانک ۱ به بانک ۲ با کارمزد ۶٬۰۰۰ ریال (= ۶۰۰ تومان)
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/bank-accounts/transfer', [
                'from_account_id' => $this->bank->id,
                'to_account_id' => $this->secondBank->id,
                'amount' => 5_000_000,
                'bank_fee' => 6_000,
                'note' => 'شارژ حساب دوم',
            ])
            ->assertOk();

        $this->assertEquals(9_499_400.0, (float) $this->bank->fresh()->balance);
        $this->assertEquals(2_500_000.0, (float) $this->secondBank->fresh()->balance);

        // انتقال از صندوق نقد به بانک بدون کارمزد مجاز است
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/bank-accounts/transfer', [
                'from_account_id' => $this->cashBox->id,
                'to_account_id' => $this->bank->id,
                'amount' => 1_000_000, // ۱۰۰٬۰۰۰ تومان
            ])
            ->assertOk();

        $this->assertEquals(900_000.0, (float) $this->cashBox->fresh()->balance);

        // انتقال از صندوق نقد با کارمزد بانکی رد می‌شود
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/bank-accounts/transfer', [
                'from_account_id' => $this->cashBox->id,
                'to_account_id' => $this->bank->id,
                'amount' => 1_000_000,
                'bank_fee' => 5_000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['bank_fee']);

        // انتقال به همان حساب رد می‌شود
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/bank-accounts/transfer', [
                'from_account_id' => $this->bank->id,
                'to_account_id' => $this->bank->id,
                'amount' => 1_000_000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['to_account_id']);

        // انتقال از/به حساب غیرفعال رد می‌شود
        $inactive = BankAccount::create([
            'title' => 'حساب بسته',
            'opening_balance' => 0,
            'is_active' => false,
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/bank-accounts/transfer', [
                'from_account_id' => $this->bank->id,
                'to_account_id' => $inactive->id,
                'amount' => 1_000_000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['from_account_id']);
    }

    // =========================================================================
    // ۳. خلاصه و هشدارهای خودکار رایگان در بله
    // =========================================================================

    public function test_nightly_bale_summary_sends_sales_and_seller_balance_and_deduplicates(): void
    {
        $this->configureBaleFake();

        $this->createSale(400, 2_000_000, 'cash');
        $this->createSale(600, 3_000_000, 'card');

        $this->artisan('bale:nightly-summary', ['--ref' => '2026-12-20'])
            ->assertSuccessful();

        Http::assertSentCount(1);
        Http::assertSent(function ($request) {
            $text = (string) ($request['text'] ?? '');

            return str_contains($request->url(), 'https://tapi.bale.ai/bottest-bale-token-123/sendMessage')
                && str_contains($text, 'خلاصهٔ شبانهٔ')
                && str_contains($text, 'نقدی:')
                && str_contains($text, 'کارتخوان:')
                && str_contains($text, 'علی فروشنده');
        });

        // اجرای دوباره در همان روز نباید پیام تکراری بفرستد
        $this->artisan('bale:nightly-summary', ['--ref' => '2026-12-20'])
            ->assertSuccessful();

        Http::assertSentCount(1);
    }

    public function test_nightly_bale_summary_skips_closed_jalali_days_15_and_25_unless_sales_exist(): void
    {
        $this->configureBaleFake();

        // ۱۴۰۵/۰۹/۱۵ و ۱۴۰۵/۰۹/۲۵ هر دو روز تعطیل هستند
        $day15 = Jalali::parse('1405/09/15')->toDateString();
        $day25 = Jalali::parse('1405/09/25')->toDateString();

        $this->artisan('bale:nightly-summary', ['--ref' => $day15])->assertSuccessful();
        $this->artisan('bale:nightly-summary', ['--ref' => $day25])->assertSuccessful();

        Http::assertNothingSent();

        // اگر در روز تعطیل فروش واقعی ثبت شده باشد، خلاصه ارسال می‌شود
        $this->travelTo(Carbon::parse($day15.' 14:00:00', 'Asia/Tehran'));
        $this->createSale(100, 500_000, 'cash');

        $this->artisan('bale:nightly-summary', ['--ref' => $day15])->assertSuccessful();
        Http::assertSentCount(1);
    }

    public function test_low_flour_bale_alert_respects_threshold_cooldown_and_recovery(): void
    {
        $this->configureBaleFake();

        $flour = InventoryItem::ofKey(InventoryItem::FLOUR);
        $bagKg = $flour->bagWeightKg(); // 40 kg
        $flour->update(['low_threshold' => 10 * $bagKg]); // آستانه ۱۰ کیسه

        // موجودی ۵ کیسه (کمتر از ۱۰ کیسه)
        $flour->move('in', 5 * $bagKg, 'manual', $this->admin->id);

        $this->artisan('bale:low-flour-alert')->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn ($req) => str_contains((string) ($req['text'] ?? ''), 'هشدار کمبود آرد'));

        // اجرای دوم بلافاصله نباید اسپم کند
        $this->artisan('bale:low-flour-alert')->assertSuccessful();
        Http::assertSentCount(1);

        // پر شدن دوبارهٔ انبار تا ۲۰ کیسه: قفل خنک‌سازی پاک می‌شود و پیامی نمی‌فرستد
        $flour->move('in', 15 * $bagKg, 'manual', $this->admin->id);
        $this->artisan('bale:low-flour-alert')->assertSuccessful();
        Http::assertSentCount(1);

        // افت دوباره زیر ۱۰ کیسه: هشدار تازه ارسال می‌شود
        $flour->move('out', 16 * $bagKg, 'manual', $this->admin->id);
        $this->artisan('bale:low-flour-alert')->assertSuccessful();
        Http::assertSentCount(2);
    }

    public function test_monthly_insurance_bale_reminder_sends_once_in_days_26_to_28_and_skips_when_paid(): void
    {
        $this->configureBaleFake();

        // روز ۲۰ آذر: خارج از بازهٔ ۲۶ تا ۲۸ → ارسال نمی‌شود
        $day20 = Jalali::parse('1405/09/20')->toDateString();
        $this->artisan('bale:insurance-reminder', ['--ref' => $day20])->assertSuccessful();
        Http::assertNothingSent();

        // روز ۲۶ آذر: هنوز بیمه پرداخت نشده → یک بار ارسال می‌شود و نام «مهر ۱۴۰۵» (تأخیر دوماهه) را می‌گوید
        $day26 = Jalali::parse('1405/09/26')->toDateString();
        $this->artisan('bale:insurance-reminder', ['--ref' => $day26])->assertSuccessful();
        Http::assertSentCount(1);
        Http::assertSent(fn ($req) => str_contains((string) ($req['text'] ?? ''), 'یادآوری بیمهٔ سرجمع')
            && str_contains((string) ($req['text'] ?? ''), 'مهر'));

        // روز ۲۷ آذر: در همین ماه قبلاً یادآوری شده → ارسال تکراری ندارد
        $day27 = Jalali::parse('1405/09/27')->toDateString();
        $this->artisan('bale:insurance-reminder', ['--ref' => $day27])->assertSuccessful();
        Http::assertSentCount(1);

        // در ماه بعد (۲۶ دی ۱۴۰۵) اگر بیمه در همین ماه ثبت شده باشد، یادآوری ارسال نمی‌شود
        $day26Dey = Jalali::parse('1405/10/26')->toDateString();
        Expense::create([
            'user_id' => $this->admin->id,
            'category' => 'insurance',
            'title' => 'بیمهٔ سرجمع آبان',
            'amount' => 40_000_000,
            'spent_on' => Jalali::parse('1405/10/10')->toDateString(),
            'covered_month' => Jalali::parse('1405/08/01')->toDateString(),
            'bank_account_id' => $this->bank->id,
        ]);

        $this->artisan('bale:insurance-reminder', ['--ref' => $day26Dey])->assertSuccessful();
        Http::assertSentCount(1);
    }
}
