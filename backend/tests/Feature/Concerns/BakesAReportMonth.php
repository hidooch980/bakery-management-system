<?php

namespace Tests\Feature\Concerns;

use App\Models\Attendance;
use App\Models\Bakery;
use App\Models\BankAccount;
use App\Models\ChaneEntry;
use App\Models\ConsignmentFlour;
use App\Models\Customer;
use App\Models\DoughEntry;
use App\Models\Expense;
use App\Models\FlourAllocation;
use App\Models\InventoryItem;
use App\Models\Loan;
use App\Models\Purchase;
use App\Models\SalaryPayment;
use App\Models\Sale;
use App\Models\StaffAdvance;
use App\Models\StockCount;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Money;
use Database\Seeders\BakerySeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Support\Carbon;

/**
 * یک ماهِ کوچکِ نانوایی برای آزمون گزارش‌ها: ده روز پخت و فروش، حضور،
 * هزینه، حقوق، مساعده، سهمیه، همکار، وام و بدهی تأمین‌کننده.
 *
 * امروز ثابت است (۱۴۰۵/۰۸/۲۹) تا دوره‌ها همیشه یکی باشند.
 */
trait BakesAReportMonth
{
    protected User $owner;

    protected User $seller;

    protected User $chaneGir;

    protected User $doughMaker;

    protected BankAccount $bank;

    protected Customer $partner;

    protected function bakeAMonth(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-11-20 21:00:00'));

        $this->seed(RolesAndPermissionsSeeder::class);
        $this->seed(BakerySeeder::class);
        Bakery::first()->update(['currency' => 'rial', 'bread_price' => 10_000]);
        Money::forgetCache();

        $this->owner = $this->person('مالک نانوایی', 'admin', 53_000_000);
        $this->seller = $this->person('فروشندهٔ آزمون', 'seller', 12_000_000);
        $this->chaneGir = $this->person('چانه‌گیر آزمون', 'chane_gir', 10_000_000);
        $this->doughMaker = $this->person('خمیرگیر آزمون', 'dough_maker', 10_000_000);

        $this->bank = BankAccount::create(['title' => 'حساب سفید', 'account_number' => '0123456789012', 'opening_balance' => 50_000_000, 'is_default' => true, 'is_active' => true]);
        BankAccount::create(['title' => 'صندوق نقد', 'opening_balance' => 6_000_000, 'is_cash_box' => true, 'is_active' => true]);

        InventoryItem::ofKey(InventoryItem::FLOUR)->move('in', 8_000, 'purchase');

        for ($i = 1; $i <= 10; $i++) {
            $day = today()->subDays($i)->setTime(9, 0);
            $dough = DoughEntry::create(['user_id' => $this->doughMaker->id, 'bag_count' => 12]);
            $dough->forceFill(['created_at' => $day])->save();
            $chane = ChaneEntry::create([
                'dough_entry_id' => $dough->id, 'user_id' => $this->seller->id, 'chane_count' => 900,
                'normal_weight_kg' => 765, 'nanino_weight_kg' => 0, 'spray_flour_kg' => 3, 'status' => 'sold',
            ]);
            $chane->forceFill(['created_at' => $day])->save();
            foreach (['card' => [800, 8_000_000], 'shortfall' => [20, 0], 'home' => [10, 0], 'charity' => [5, 0]] as $type => [$loaves, $amount]) {
                $sale = Sale::create(['chane_entry_id' => $chane->id, 'user_id' => $this->seller->id, 'payment_type' => $type, 'bread_count' => $loaves, 'amount' => $amount]);
                $sale->forceFill(['created_at' => $day, 'updated_at' => $day])->save();
            }
            foreach ([$this->seller, $this->chaneGir] as $u) {
                Attendance::create(['user_id' => $u->id, 'date' => $day->toDateString(), 'checked_in_at' => $day->copy()->setTime(7, 20)]);
            }
            Expense::create(['title' => 'گازوئیل', 'category' => 'fuel', 'amount' => 500_000, 'spent_on' => $day->toDateString()]);
        }

        Attendance::create(['user_id' => $this->seller->id, 'date' => today()->toDateString(), 'checked_in_at' => now()->setTime(7, 20)]);
        Expense::create(['title' => 'خودم', 'category' => 'other', 'amount' => 2_000_000, 'spent_on' => today()->subDays(3)->toDateString()]);
        Expense::create(['title' => 'بیمه', 'category' => 'insurance', 'amount' => 3_000_000, 'spent_on' => today()->subDays(4)->toDateString()]);

        SalaryPayment::create([
            'user_id' => $this->chaneGir->id, 'period_start' => '2026-09-23', 'period_label' => 'مهر',
            'base_amount' => 10_000_000, 'deduction' => 0, 'net_amount' => 9_000_000, 'advance_deduction' => 1_000_000,
            'paid_on' => '2026-10-24',
        ]);
        StaffAdvance::create(['user_id' => $this->chaneGir->id, 'amount' => 2_000_000, 'paid_on' => today()->subDays(5)->toDateString()]);

        $allocation = FlourAllocation::create(['month_start' => FlourAllocation::monthStartFor(now()), 'month_label' => 'آبان ۱۴۰۵', 'total_bags' => 343]);
        $allocation->syncPeriods();

        $this->partner = Customer::create(['name' => 'همکار آزمون', 'type' => Customer::PARTNER_TYPE, 'phone' => '09151234567', 'is_active' => true]);
        ConsignmentFlour::create(['customer_id' => $this->partner->id, 'direction' => 'lent', 'bags' => 10, 'amount_kg' => 400, 'occurred_on' => today()->subDays(6)->toDateString()]);

        Loan::create(['title' => 'وام آزمون', 'lender' => 'بانک', 'principal' => 40_000_000, 'instalment_amount' => 4_000_000, 'instalment_count' => 10, 'first_due_on' => today()->addDays(9)->toDateString()]);

        $supplier = Supplier::create(['name' => 'تأمین‌کنندهٔ خمیر', 'is_active' => true]);
        $purchase = Purchase::create(['supplier_id' => $supplier->id, 'purchased_on' => today()->subDays(2)->toDateString(), 'paid_amount' => 1_000_000]);
        $purchase->forceFill(['amount' => 5_000_000])->save();

        StockCount::create(['inventory_item_id' => InventoryItem::ofKey(InventoryItem::FLOUR)->id, 'user_id' => $this->owner->id,
            'counted_quantity' => 1_000, 'expected_quantity' => 400, 'counted_at' => today()->subDays(2)->setTime(12, 0)]);
    }

    protected function person(string $name, string $role, int $salary): User
    {
        $user = User::factory()->create(['name' => $name, 'is_active' => true, 'monthly_salary' => $salary]);
        $user->assignRole($role);

        return $user;
    }
}
