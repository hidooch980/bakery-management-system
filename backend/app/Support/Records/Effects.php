<?php

namespace App\Support\Records;

use App\Models\BankAccount;
use App\Models\Customer;
use App\Models\Expense;
use App\Models\FlourSale;
use App\Models\Income;
use App\Models\InventoryItem;
use App\Models\Sale;
use App\Support\AppCalendar;
use App\Support\Jalali;
use App\Support\Money;
use Illuminate\Support\Carbon;

/**
 * اثرِ یک ویرایش روی عددهایی که مدیر به آن‌ها نگاه می‌کند.
 *
 * یک عکس پیش از تغییر و یکی پس از آن (هر دو داخل همان تراکنش) گرفته
 * می‌شود و فقط آنچه جابه‌جا شده به زبان ساده گفته می‌شود. چون عکس‌ها از
 * خودِ دفتر خوانده می‌شوند، این پیش‌نمایش حدس نیست: همان چیزی است که
 * ذخیره کردن انجام می‌دهد.
 */
final class Effects
{
    /** @param array<int, Carbon> $months */
    public static function snapshot(array $months = []): array
    {
        BankAccount::forgetLedgerTotals();
        InventoryItem::forgetBalances();

        $banks = BankAccount::query()->get()
            ->mapWithKeys(fn (BankAccount $a) => [$a->id => ['title' => $a->title, 'value' => round((float) $a->balance, 2)]])
            ->all();

        $stock = InventoryItem::query()->get()
            ->mapWithKeys(fn (InventoryItem $i) => [$i->id => [
                'name' => $i->name,
                'kg' => round((float) $i->balance, 3),
                'bag' => $i->bagWeightKg(),
                'unit' => $i->unit,
            ]])
            ->all();

        $debts = [];
        foreach (Sale::query()->whereIn('payment_type', Sale::DEBT_TYPES)->whereNull('settled_on')
            ->whereNotNull('customer_id')->selectRaw('customer_id, sum(amount) total')->groupBy('customer_id')->get() as $r) {
            $debts[$r->customer_id] = ($debts[$r->customer_id] ?? 0) + (float) $r->total;
        }
        foreach (FlourSale::query()->outstanding()->whereNotNull('customer_id')
            ->selectRaw('customer_id, sum(amount) total')->groupBy('customer_id')->get() as $r) {
            $debts[$r->customer_id] = ($debts[$r->customer_id] ?? 0) + (float) $r->total;
        }

        $totals = [];
        foreach ($months as $month) {
            [$from, $to] = Jalali::monthRangeFor($month);
            $label = AppCalendar::monthLabel($from);
            $totals[$label] = [
                'هزینه‌ها' => round((float) Expense::query()->whereBetween('spent_on', [$from, $to])->sum('amount'), 2),
                'درآمدهای دیگر' => round((float) Income::query()->whereBetween('received_on', [$from, $to])->sum('amount'), 2),
                'فروش نان' => round((float) Sale::query()->whereBetween('created_at', [$from, $to])->sum('amount'), 2),
                'فروش آرد' => round((float) FlourSale::query()->whereBetween('sold_on', [$from->toDateString(), $to->toDateString()])->sum('amount'), 2),
            ];
        }

        return compact('banks', 'stock', 'debts', 'totals');
    }

    /** @return array<int, string> */
    public static function between(array $before, array $after): array
    {
        $lines = [];

        foreach ($after['banks'] as $id => $now) {
            $was = $before['banks'][$id]['value'] ?? 0.0;
            $delta = $now['value'] - $was;
            if (abs($delta) < 0.01) {
                continue;
            }
            $lines[] = $delta > 0
                ? sprintf('%s به موجودی «%s» اضافه می‌شود (از %s به %s)', Money::format($delta), $now['title'], Money::format($was), Money::format($now['value']))
                : sprintf('%s از موجودی «%s» کم می‌شود (از %s به %s)', Money::format(-$delta), $now['title'], Money::format($was), Money::format($now['value']));
        }

        foreach ($after['stock'] as $id => $now) {
            $was = $before['stock'][$id]['kg'] ?? 0.0;
            if (abs($now['kg'] - $was) < 0.001) {
                continue;
            }
            $lines[] = sprintf('موجودی %s: از %s به %s', $now['name'], self::qty($was, $now), self::qty($now['kg'], $now));
        }

        $ids = array_unique(array_merge(array_keys($before['debts']), array_keys($after['debts'])));
        $names = $ids ? Customer::query()->whereIn('id', $ids)->pluck('name', 'id') : collect();
        foreach ($ids as $id) {
            $was = $before['debts'][$id] ?? 0.0;
            $now = $after['debts'][$id] ?? 0.0;
            if (abs($now - $was) < 0.01) {
                continue;
            }
            $lines[] = sprintf('طلب از «%s»: از %s به %s', $names[$id] ?? 'مشتری', Money::format($was), Money::format($now));
        }

        foreach ($after['totals'] as $month => $figures) {
            foreach ($figures as $name => $now) {
                $was = $before['totals'][$month][$name] ?? 0.0;
                if (abs($now - $was) < 0.01) {
                    continue;
                }
                $lines[] = sprintf('%s %s: از %s به %s', $name, $month, Money::format($was), Money::format($now));
            }
        }

        return $lines;
    }

    private static function qty(float $kg, array $item): string
    {
        if ($item['bag'] > 0) {
            return rtrim(rtrim(number_format($kg / $item['bag'], 2, '.', ''), '0'), '.').' کیسه';
        }

        return rtrim(rtrim(number_format($kg, 2, '.', ''), '0'), '.').' '.($item['unit'] === 'kg' || $item['unit'] === null ? 'کیلو' : $item['unit']);
    }
}
