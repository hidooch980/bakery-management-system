<?php

namespace Tests\Feature;

use App\Models\Bakery;
use App\Models\BakeryShare;
use App\Models\BankAccount;
use App\Models\Expense;
use App\Models\Loan;
use App\Models\Purchase;
use App\Models\SalaryPayment;
use App\Models\StaffAdvance;
use App\Models\StaffAdvanceRequest;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Ledger;
use App\Support\Money;
use Database\Seeders\BakerySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * ثبت جداگانهٔ «کارمزد بانکی» در تمام پرداخت‌های خروجی:
 * اصل مبلغ به پای نیرو/تأمین‌کننده/هزینه می‌نشیند و کارمزد جداگانه از همان
 * حساب بانکی به‌عنوان هزینهٔ نانوایی کسر می‌شود.
 */
class BankFeeRecordingTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $worker;

    private BankAccount $bank;

    private BankAccount $secondBank;

    protected function setUp(): void
    {
        parent::setUp();

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(BakerySeeder::class);
        Bakery::first()->update(['currency' => 'rial']);
        Money::forgetCache();

        $this->travelTo(Carbon::parse('2026-12-20 10:00:00'));

        $this->admin = User::factory()->create(['is_active' => true, 'name' => 'مدیر نانوایی']);
        $this->admin->assignRole('admin');

        $this->worker = User::factory()->create(['is_active' => true, 'name' => 'رضا شاطر', 'monthly_salary' => 15000000]);
        $this->worker->assignRole('shater');

        $this->bank = BankAccount::create([
            'title' => 'حساب اصلی سپه',
            'opening_balance' => 10000000, // ۱۰ میلیون تومان = ۱۰۰ میلیون ریال
            'is_default' => true,
            'is_active' => true,
        ]);

        $this->secondBank = BankAccount::create([
            'title' => 'حساب دوم ملت',
            'opening_balance' => 2000000,
            'is_default' => false,
            'is_active' => true,
        ]);
    }

    public function test_کارمزد_بانکی_تأیید_مساعده_جدا_ثبت_می‌شود_و_به_پای_نیرو_نمی‌رود(): void
    {
        // ۵۰۰٬۰۰۰ تومان (۵٬۰۰۰٬۰۰۰ ریال) مساعده + ۱۰٬۰۰۰ تومان (۱۰۰٬۰۰۰ ریال) کارمزد بانکی
        $req = StaffAdvanceRequest::create([
            'user_id' => $this->worker->id,
            'amount' => 500000,
            'reason' => 'هزینه درمان',
            'status' => StaffAdvanceRequest::PENDING,
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/v1/advance-requests/{$req->id}/approve", [
                'bank_account_id' => $this->bank->id,
                'bank_fee' => 100000, // ۱۰۰٬۰۰۰ ریال = ۱۰٬۰۰۰ تومان
            ])
            ->assertOk();

        // به پای نیرو فقط اصل مبلغ (۵۰۰٬۰۰۰ تومان) نوشته می‌شود
        $this->assertEquals(500000.0, StaffAdvance::outstandingFor($this->worker->id));

        // هزینهٔ کارمزد بانکی جداگانه ثبت شده است
        $fee = Expense::where('category', Expense::BANK_FEE)->first();
        $this->assertNotNull($fee);
        $this->assertEquals(10000.0, (float) $fee->amount);
        $this->assertSame($this->bank->id, $fee->bank_account_id);

        // موجودی بانک دقیقاً ۵۱۰٬۰۰۰ تومان کم شده است
        $this->assertEquals(10000000.0 - 510000.0, (float) $this->bank->fresh()->balance);

        // در گزارش هزینه‌های دفتر کل هم حساب شده است
        $this->assertEquals(10000.0, Ledger::recordedExpenses(now()->startOfDay(), now()->endOfDay()));
    }

    public function test_کارمزد_صفر_یا_خالی_هیچ_هزینه_اضافه‌ای_نمی‌سازد(): void
    {
        $req = StaffAdvanceRequest::create([
            'user_id' => $this->worker->id,
            'amount' => 300000,
            'status' => StaffAdvanceRequest::PENDING,
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/v1/advance-requests/{$req->id}/approve", [
                'bank_account_id' => $this->bank->id,
                'bank_fee' => 0,
            ])
            ->assertOk();

        $this->assertSame(0, Expense::where('category', Expense::BANK_FEE)->count());
        $this->assertEquals(10000000.0 - 300000.0, (float) $this->bank->fresh()->balance);
    }

    public function test_کارمزد_بانکی_در_پرداخت_مستقیم_مساعده_و_حقوق_جداگانه_ثبت_می‌شود(): void
    {
        // پرداخت مستقیم مساعده: ۲٬۰۰۰٬۰۰۰ ریال (۲۰۰٬۰۰۰ تومان) + ۵۰٬۰۰۰ ریال (۵٬۰۰۰ تومان) کارمزد
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/staff-advances', [
                'user_id' => $this->worker->id,
                'amount' => 2000000,
                'bank_account_id' => $this->bank->id,
                'bank_fee' => 50000,
            ])
            ->assertCreated();

        $this->assertEquals(200000.0, StaffAdvance::outstandingFor($this->worker->id));

        // پرداخت حقوق ماه قبل (آبان ۱۴۰۵): ۱۰٬۰۰۰٬۰۰۰ ریال (۱٬۰۰۰٬۰۰۰ تومان) + ۱۰۰٬۰۰۰ ریال (۱۰٬۰۰۰ تومان) کارمزد
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/salaries', [
                'user_id' => $this->worker->id,
                'period_start' => '1405/08/01',
                'base_amount' => 10000000,
                'paid_on' => '1405/09/29',
                'bank_account_id' => $this->bank->id,
                'recover_advances' => false,
                'recover_bread' => false,
                'bank_fee' => 100000,
            ])
            ->assertCreated();

        // دو کارمزد بانکی مجزا ثبت شده (۵٬۰۰۰ + ۱۰٬۰۰۰ = ۱۵٬۰۰۰ تومان)
        $this->assertSame(2, Expense::where('category', Expense::BANK_FEE)->count());
        $this->assertEquals(15000.0, (float) Expense::where('category', Expense::BANK_FEE)->sum('amount'));

        // مانده بانک: ۱۰٬۰۰۰٬۰۰۰ - ۲۰۰٬۰۰۰ - ۵٬۰۰۰ - ۱٬۰۰۰٬۰۰۰ - ۱۰٬۰۰۰
        $this->assertEquals(10000000.0 - 1215000.0, (float) $this->bank->fresh()->balance);
    }

    public function test_کارمزد_بانکی_در_تسویه_فیش_حقوق_و_هزینه_و_بیمه_و_تکرار_هم‌مبلغ_در_یک_روز(): void
    {
        // ۱. فیش حقوقی پرداخت‌نشده و علامت‌گذاری پرداخت با کارمزد
        $slip = SalaryPayment::create([
            'user_id' => $this->worker->id,
            'period_start' => '2026-10-23',
            'period_label' => 'آبان ۱۴۰۵',
            'base_amount' => 1000000,
            'bonus' => 0,
            'deduction' => 0,
            'paid_on' => null,
            'bank_account_id' => $this->bank->id,
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->patchJson("/api/v1/salaries/{$slip->id}/mark-paid", [
                'bank_account_id' => $this->bank->id,
                'bank_fee' => 50000, // ۵٬۰۰۰ تومان
            ])
            ->assertOk();

        // ۲. ثبت هزینه بیمه با همان کارمزد ۵۰٬۰۰۰ ریال در همان روز (نباید خطای تکراری ۴۰۹ بدهد)
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/expenses', [
                'category' => 'insurance',
                'title' => 'بیمه مهر ۱۴۰۵',
                'amount' => 4000000, // ۴۰۰٬۰۰۰ تومان
                'bank_account_id' => $this->bank->id,
                'bank_fee' => 50000, // ۵٬۰۰۰ تومان
            ])
            ->assertCreated();

        $this->assertSame(2, Expense::where('category', Expense::BANK_FEE)->count());
        $this->assertEquals(10000000.0 - (1000000 + 5000 + 400000 + 5000), (float) $this->bank->fresh()->balance);
    }

    public function test_کارمزد_بانکی_در_خرید_و_پرداخت_تأمین‌کننده_و_قسط_وام_و_شریک_و_انتقال(): void
    {
        $supplier = Supplier::create(['name' => 'کارخانه آرد جنوب']);

        // ۱. خرید با پرداخت جزئی + کارمزد
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/purchases', [
                'supplier_id' => $supplier->id,
                'paid_amount' => 2000000, // ۲۰۰٬۰۰۰ تومان
                'bank_account_id' => $this->bank->id,
                'bank_fee' => 20000, // ۲٬۰۰۰ تومان
                'items' => [
                    ['title' => 'آرد دولتی', 'bags' => 10, 'amount' => 5000000], // ۵۰۰٬۰۰۰ تومان
                ],
            ])
            ->assertCreated();

        // ۲. پرداخت بدهی تأمین‌کننده + کارمزد
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/supplier-payments', [
                'supplier_id' => $supplier->id,
                'amount' => 1000000, // ۱۰۰٬۰۰۰ تومان
                'bank_account_id' => $this->bank->id,
                'bank_fee' => 30000, // ۳٬۰۰۰ تومان
            ])
            ->assertCreated();

        // بدهی باقی‌مانده تأمین‌کننده باید دقیقاً ۲۰۰٬۰۰۰ تومان باشد (۵۰۰ - ۲۰۰ - ۱۰۰)، بدون احتساب کارمزدها
        $purchase = Purchase::first();
        $this->assertEquals(500000.0, (float) $purchase->amount);

        // ۳. پرداخت قسط وام + کارمزد
        $loan = Loan::create([
            'title' => 'وام تجهیز تنور',
            'lender' => 'بانک سپه',
            'principal' => 1000000,
            'installment_amount' => 100000,
            'taken_on' => now()->subMonth()->toDateString(),
            'due_day' => 20,
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/loans/{$loan->id}/payments", [
                'amount' => 1000000, // ۱۰۰٬۰۰۰ تومان
                'paid_on' => '1405/09/29',
                'bank_account_id' => $this->bank->id,
                'bank_fee' => 10000, // ۱٬۰۰۰ تومان
            ])
            ->assertCreated();

        $this->assertEquals(900000.0, (float) $loan->fresh()->remaining);

        // ۴. تسویه سهم شریک + کارمزد
        $share = BakeryShare::create([
            'name' => 'شریک اول',
            'dang' => 3,
        ]);

        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/shares/{$share->id}/settle", [
                'amount' => 500000, // ۵۰٬۰۰۰ تومان
                'bank_account_id' => $this->bank->id,
                'bank_fee' => 10000, // ۱٬۰۰۰ تومان
            ])
            ->assertCreated();

        // ۵. انتقال بین حساب‌ها + کارمزد
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/bank-accounts/transfer', [
                'from_account_id' => $this->bank->id,
                'to_account_id' => $this->secondBank->id,
                'amount' => 1000000, // ۱۰۰٬۰۰۰ تومان
                'bank_fee' => 10000, // ۱٬۰۰۰ تومان
            ])
            ->assertOk();

        // جمع کارمزدهای ۵ عملیات: ۲ + ۳ + ۱ + ۱ + ۱ = ۸٬۰۰۰ تومان
        $this->assertSame(5, Expense::where('category', Expense::BANK_FEE)->count());
        $this->assertEquals(8000.0, (float) Expense::where('category', Expense::BANK_FEE)->sum('amount'));

        // مانده حساب مقصد دقیقاً ۱۰۰٬۰۰۰ تومان زیاد شده (بدون کم شدن کارمزد)
        $this->assertEquals(2100000.0, (float) $this->secondBank->fresh()->balance);

        // مانده حساب مبدأ: ۱۰٬۰۰۰٬۰۰۰ - (۲۰۰ + ۱۰۰ + ۱۰۰ + ۵۰ + ۱۰۰ + ۸) هزار تومان
        $this->assertEquals(10000000.0 - 558000.0, (float) $this->bank->fresh()->balance);
    }

    public function test_کارمزد_منفی_رد_می‌شود(): void
    {
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/expenses', [
                'category' => 'fuel',
                'title' => 'گازوئیل',
                'amount' => 1000000,
                'bank_account_id' => $this->bank->id,
                'bank_fee' => -5000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['bank_fee']);
    }

    public function test_کارمزد_بانکی_روی_پرداخت_نقدی_یا_صندوق_رد_می‌شود(): void
    {
        $cashBox = BankAccount::create([
            'title' => 'صندوق نقد',
            'opening_balance' => 1000000,
            'is_cash_box' => true,
            'is_active' => true,
        ]);

        // ۱. هزینه با paid_in_cash
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/expenses', [
                'category' => 'fuel',
                'title' => 'گازوئیل نقدی',
                'amount' => 500000,
                'paid_in_cash' => true,
                'bank_fee' => 10000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['bank_fee']);

        // ۲. هزینه با حساب صندوق نقد
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/expenses', [
                'category' => 'fuel',
                'title' => 'گازوئیل از صندوق',
                'amount' => 500000,
                'bank_account_id' => $cashBox->id,
                'bank_fee' => 10000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['bank_fee']);

        // ۳. پرداخت تأمین‌کننده به‌صورت نقدی
        $supplier = Supplier::create(['name' => 'آسیاب نقدی']);
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/supplier-payments', [
                'supplier_id' => $supplier->id,
                'amount' => 500000,
                'paid_in_cash' => true,
                'bank_fee' => 10000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['bank_fee']);

        // ۴. انتقال از صندوق نقد
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/bank-accounts/transfer', [
                'from_account_id' => $cashBox->id,
                'to_account_id' => $this->bank->id,
                'amount' => 500000,
                'bank_fee' => 10000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['bank_fee']);

        $this->assertSame(0, Expense::where('category', Expense::BANK_FEE)->count());
    }

    public function test_کارمزد_بانکی_روی_خرید_نسیه_و_فیش_پرداخت‌نشده_و_شریک_بدون_حساب_رد_می‌شود(): void
    {
        // ۱. خرید نسیه (paid_amount = 0)
        $supplier = Supplier::create(['name' => 'آسیاب نسیه']);
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/purchases', [
                'supplier_id' => $supplier->id,
                'paid_amount' => 0,
                'bank_account_id' => $this->bank->id,
                'bank_fee' => 15000,
                'items' => [
                    ['title' => 'آرد', 'amount' => 2000000],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['bank_fee']);

        // ۲. فیش حقوقی پرداخت‌نشده (paid_on = null)
        $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/salaries', [
                'user_id' => $this->worker->id,
                'period_start' => '1405/08/01',
                'base_amount' => 15000000,
                'bank_account_id' => $this->bank->id,
                'bank_fee' => 15000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['bank_fee']);

        // ۳. تسویه شریک بدون انتخاب حساب بانکی
        $share = BakeryShare::create(['name' => 'شریک تست', 'dang' => 3]);
        $this->actingAs($this->admin, 'sanctum')
            ->postJson("/api/v1/shares/{$share->id}/settle", [
                'from' => '2026-12-01',
                'to' => '2026-12-15',
                'amount' => 500000,
                'bank_fee' => 15000,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['bank_fee']);

        $this->assertSame(0, Expense::where('category', Expense::BANK_FEE)->count());
    }

    public function test_حذف_پرداخت_اصلی_کارمزد_بانکی_متصل_را_خودکار_پاک_می‌کند(): void
    {
        // ثبت هزینه با کارمزد بانکی
        $res = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/expenses', [
                'category' => 'utilities',
                'title' => 'قبض برق',
                'amount' => 2000000, // ۲۰۰٬۰۰۰ تومان
                'bank_account_id' => $this->bank->id,
                'bank_fee' => 10000, // ۱٬۰۰۰ تومان
            ])
            ->assertCreated();

        $expenseId = $res->json('data.id');
        $this->assertSame(1, Expense::where('category', Expense::BANK_FEE)->count());
        $this->assertEquals(10000000.0 - 201000.0, (float) $this->bank->fresh()->balance);

        // حذف هزینهٔ اصلی باید ردیف کارمزد متصل را هم حذف کند و موجودی برگردد
        $this->actingAs($this->admin, 'sanctum')
            ->deleteJson("/api/v1/expenses/{$expenseId}")
            ->assertOk();

        $this->assertSame(0, Expense::where('category', Expense::BANK_FEE)->count());
        $this->assertEquals(10000000.0, (float) $this->bank->fresh()->balance);

        // ثبت مساعده با کارمزد و حذف آن
        $advRes = $this->actingAs($this->admin, 'sanctum')
            ->postJson('/api/v1/staff-advances', [
                'user_id' => $this->worker->id,
                'amount' => 1000000, // ۱۰۰٬۰۰۰ تومان
                'bank_account_id' => $this->bank->id,
                'bank_fee' => 20000, // ۲٬۰۰۰ تومان
            ])
            ->assertCreated();

        $advanceId = $advRes->json('data.id');
        $this->assertSame(1, Expense::where('category', Expense::BANK_FEE)->count());
        $this->assertEquals(10000000.0 - 102000.0, (float) $this->bank->fresh()->balance);

        $this->actingAs($this->admin, 'sanctum')
            ->deleteJson("/api/v1/staff-advances/{$advanceId}")
            ->assertOk();

        $this->assertSame(0, Expense::where('category', Expense::BANK_FEE)->count());
        $this->assertEquals(10000000.0, (float) $this->bank->fresh()->balance);
    }
}
