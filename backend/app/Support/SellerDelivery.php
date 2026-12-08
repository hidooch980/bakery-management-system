<?php

namespace App\Support;

use App\Models\DieselAllocation;
use App\Models\DieselDelivery;
use App\Models\InventoryItem;
use App\Models\Purchase;
use App\Models\PurchaseItem;
use App\Models\Supplier;
use App\Models\User;
use App\Support\Reports\Fa;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * «ثبت تحویل بار»: فروشنده دمِ در فقط مقدار را می‌نویسد، مدیر بعداً قیمت را.
 *
 * جریان انبار تازه‌ای ساخته نمی‌شود. آرد و نمک و خمیرمایه همان سطر فاکتور
 * خرید می‌شوند و گازوئیل همان «تحویل گازوئیل»؛ فقط تحویل‌گیرنده و «منتظر
 * قیمت» کنارشان نوشته می‌شود. موجودی همان لحظه بالا می‌رود، چون بار پیاده
 * شده است.
 *
 * هشدارها (مقدار غیرعادی، تکرار، حوالهٔ خالی) فقط داده‌اند و جلوی ثبت را
 * نمی‌گیرند؛ اپ از روی همین عددها می‌پرسد «درست است؟».
 */
final class SellerDelivery
{
    /** کالاهایی که با کیسه تحویل می‌شوند، با نامی که دمِ در گفته می‌شود. */
    public const GOODS = [
        InventoryItem::FLOUR => 'آرد',
        InventoryItem::SALT => 'نمک',
        InventoryItem::YEAST_DRY => 'خمیرمایه',
    ];

    public const DIESEL = 'diesel';

    /** «معمول» میانهٔ چند تحویل آخر است. */
    public const USUAL_SAMPLE = 10;

    /** مصرف روزانه از چند روز اخیر. */
    public const BURN_DAYS = 14;

    /** تحویل امروز و دیروز «تکرارِ احتمالی» شمرده می‌شود. */
    public const RECENT_DAYS = 1;

    // ------------------------------------------------------------ options

    /** آنچه فرم ثبت کنار هر ردیف نشان می‌دهد. */
    public static function options(User $user, ?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy();

        $goods = [];
        foreach (self::GOODS as $key => $name) {
            $goods[] = self::goodOptions($key, $name, $now);
        }

        return [
            'date' => $now->toDateString(),
            'date_display' => Fa::digits(Jalali::longDate($now)),
            'receiver' => ['id' => $user->id, 'name' => self::shortName($user->name)],
            'goods' => $goods,
            'diesel' => self::dieselOptions($now),
        ];
    }

    private static function goodOptions(string $key, string $name, Carbon $now): array
    {
        $item = InventoryItem::ofKey($key);
        $bag = $item->bagWeightKg();
        $history = self::lineHistory($item, $bag);
        $balanceKg = (float) $item->balance;
        $perDayKg = self::perDayKg($item, $now);

        return [
            'key' => $key,
            'name' => $name,
            'unit' => 'کیسه',
            'bag_weight_kg' => $bag,
            'stock_bags' => $bag > 0 ? round($balanceKg / $bag, 1) : null,
            'per_day_bags' => ($bag > 0 && $perDayKg !== null) ? round($perDayKg / $bag, 2) : null,
            'days_cover' => ($perDayKg !== null && $perDayKg > 0) ? round(max(0, $balanceKg) / $perDayKg, 1) : null,
            ...self::summary($history, $now),
        ];
    }

    private static function dieselOptions(Carbon $now): array
    {
        $history = DieselDelivery::query()
            ->orderByDesc('received_on')->orderByDesc('id')
            ->limit(self::USUAL_SAMPLE)
            ->get()
            ->map(fn (DieselDelivery $d) => [
                'quantity' => (float) $d->litres,
                'date' => $d->received_on,
                'docket' => $d->docket_number,
            ]);

        $quota = DieselAllocation::current();

        return [
            'key' => self::DIESEL,
            'name' => 'گازوئیل',
            'unit' => 'لیتر',
            // برآورد باک عمداً اینجا نیست: از مهر منفی است و عدد واقعی نیست.
            'quota' => $quota ? [
                'month_label' => $quota->month_label,
                'delivered_litres' => round((float) $quota->delivered_litres),
                'total_litres' => round((float) $quota->available_litres),
            ] : null,
            'docket_missing' => $history->whereNull('docket')->count(),
            'docket_sample' => $history->count(),
            ...self::summary($history, $now),
        ];
    }

    /**
     * سطرهای خرید یک کالا، تازه‌ترین اول.
     *
     * @return Collection<int, array{quantity: float, date: Carbon}>
     */
    private static function lineHistory(InventoryItem $item, float $bag): Collection
    {
        return PurchaseItem::query()
            ->select('purchase_items.*', 'purchases.purchased_on')
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->whereIn('purchase_items.purchase_id', Purchase::query()->select('id'))
            ->where('purchase_items.inventory_item_id', $item->getKey())
            ->orderByDesc('purchases.purchased_on')->orderByDesc('purchase_items.id')
            ->limit(self::USUAL_SAMPLE)
            ->get()
            ->map(fn (PurchaseItem $l) => [
                'quantity' => self::bagsOf($l, $bag),
                'date' => Carbon::parse($l->purchased_on),
            ]);
    }

    private static function bagsOf(PurchaseItem $line, float $bag): float
    {
        if ($line->bags !== null) {
            return (float) $line->bags;
        }

        return $bag > 0 ? round((float) $line->quantity_kg / $bag, 2) : (float) $line->quantity_kg;
    }

    /** دفعهٔ قبل، معمول، و تحویل‌های امروز و دیروز. */
    private static function summary(Collection $history, Carbon $now): array
    {
        $last = $history->first();
        $since = $now->copy()->startOfDay()->subDays(self::RECENT_DAYS);

        return [
            'last' => $last ? [
                'quantity' => $last['quantity'],
                'date' => $last['date']->toDateString(),
                'date_display' => self::dayLabel($last['date'], $now),
            ] : null,
            'usual' => self::median($history->pluck('quantity')->all()),
            'recent' => $history
                ->filter(fn ($row) => $row['date']->greaterThanOrEqualTo($since))
                ->map(fn ($row) => [
                    'quantity' => $row['quantity'],
                    'date' => $row['date']->toDateString(),
                    'date_display' => self::dayLabel($row['date'], $now),
                ])->values()->all(),
        ];
    }

    /** مصرف روزانه به کیلو، یا خالی وقتی روزهای کاری کافی ثبت نشده. */
    private static function perDayKg(InventoryItem $item, Carbon $now): ?float
    {
        $to = $now->copy()->endOfDay();
        $from = $now->copy()->subDays(self::BURN_DAYS - 1)->startOfDay();
        $daily = Ledger::dailyNetOut($item, ['production'], $from, $to);
        $active = count(array_filter($daily, fn (float $kg) => $kg > 0));

        if ($active < Outlook::MIN_DAYS) {
            return null;
        }

        return Ledger::sumDays($daily, $from, $to) / self::BURN_DAYS;
    }

    public static function median(array $values): ?float
    {
        $values = array_values(array_filter($values, fn ($v) => $v > 0));
        if ($values === []) {
            return null;
        }
        sort($values);
        $n = count($values);
        $mid = intdiv($n, 2);

        return $n % 2 ? (float) $values[$mid] : round(($values[$mid - 1] + $values[$mid]) / 2, 2);
    }

    // ------------------------------------------------------------- record

    /**
     * می‌نویسد آنچه رسید. کالاها به‌تفکیک تأمین‌کنندهٔ معمولشان فاکتورِ
     * بی‌مبلغ می‌شوند و گازوئیل یک تحویل.
     *
     * @param  array<string, float>  $bags  کلید کالا ← تعداد کیسه
     * @return array{purchases: list<Purchase>, diesel: ?DieselDelivery}
     */
    public static function record(User $user, array $bags, float $litres, ?string $docket, Carbon $on): array
    {
        return DB::transaction(function () use ($user, $bags, $litres, $docket, $on) {
            $bySupplier = [];
            foreach (self::GOODS as $key => $name) {
                $count = (float) ($bags[$key] ?? 0);
                if ($count <= 0) {
                    continue;
                }
                $item = InventoryItem::ofKey($key);
                $supplierId = self::usualSupplierId($item) ?? Supplier::firstOrCreate(['name' => $name])->id;
                $bySupplier[$supplierId][] = [$item, $count];
            }

            $purchases = [];
            foreach ($bySupplier as $supplierId => $lines) {
                $purchase = Purchase::create([
                    'supplier_id' => $supplierId,
                    'user_id' => $user->id,
                    'received_by' => $user->id,
                    'price_pending' => true,
                    'purchased_on' => $on->toDateString(),
                    'paid_amount' => 0,
                    'bank_account_id' => null,
                    'note' => 'ثبت تحویل بار — قیمت را مدیر می‌زند',
                ]);

                foreach ($lines as [$item, $count]) {
                    $purchase->items()->create([
                        'inventory_item_id' => $item->id,
                        'bags' => $count,
                        'quantity_kg' => 0,
                        'unit_price' => 0,
                        'amount' => 0,
                    ]);
                }

                // موجودی همین‌جا بالا می‌رود؛ مبلغ صفر است و «منتظر قیمت» می‌ماند.
                $purchase->refreshTotals();
                $purchases[] = $purchase;
            }

            $diesel = null;
            if ($litres > 0) {
                $diesel = DieselDelivery::create([
                    'user_id' => $user->id,
                    'received_by' => $user->id,
                    'price_pending' => true,
                    'litres' => $litres,
                    'amount' => null,
                    'received_on' => $on->toDateString(),
                    'docket_number' => $docket !== null && trim($docket) !== '' ? trim($docket) : null,
                ]);
            }

            return ['purchases' => $purchases, 'diesel' => $diesel];
        });
    }

    /** تأمین‌کنندهٔ آخرین خرید این کالا. */
    public static function usualSupplierId(InventoryItem $item): ?int
    {
        $id = Purchase::query()
            ->whereHas('items', fn ($q) => $q->where('inventory_item_id', $item->getKey()))
            ->orderByDesc('purchased_on')->orderByDesc('id')
            ->value('supplier_id');

        return $id === null ? null : (int) $id;
    }

    // ------------------------------------------------------------ history

    /** تحویل‌های اخیر چهار کالا، تازه‌ترین اول. مبلغ فقط برای مدیر. */
    public static function history(User $user, ?string $only = null, int $limit = 40, ?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy();
        $showMoney = $user->can('manage-purchases');
        $rows = collect();

        if ($only === null || $only !== self::DIESEL) {
            $itemIds = collect(self::GOODS)->keys()
                ->filter(fn ($k) => $only === null || $only === $k)
                ->mapWithKeys(fn ($k) => [InventoryItem::ofKey($k)->id => $k]);

            $lines = PurchaseItem::query()
                ->with(['purchase.receiver:id,name', 'purchase.user.roles', 'item'])
                ->whereIn('inventory_item_id', $itemIds->keys())
                ->whereIn('purchase_id', Purchase::query()->select('id'))
                ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
                ->orderByDesc('purchases.purchased_on')->orderByDesc('purchase_items.id')
                ->select('purchase_items.*')
                ->limit($limit)
                ->get();

            foreach ($lines as $line) {
                $key = $itemIds[$line->inventory_item_id];
                $purchase = $line->purchase;
                $bag = $line->item?->bagWeightKg() ?? 0;
                $rows->push(self::row(
                    type: 'purchase',
                    id: $line->id,
                    key: $key,
                    name: self::GOODS[$key],
                    quantity: self::bagsOf($line, $bag),
                    unit: 'کیسه',
                    date: $purchase->purchased_on,
                    created: $purchase->created_at,
                    receiver: $purchase->receiver?->name,
                    recorder: $purchase->user,
                    pending: (bool) $purchase->price_pending,
                    amount: ($showMoney && ! $purchase->price_pending) ? Fa::money((float) $line->amount) : null,
                    docketMissing: false,
                    now: $now,
                    purchaseId: $purchase->id,
                ));
            }
        }

        if ($only === null || $only === self::DIESEL) {
            $diesel = DieselDelivery::query()
                ->with(['receiver:id,name', 'user.roles'])
                ->orderByDesc('received_on')->orderByDesc('id')
                ->limit($limit)
                ->get();

            foreach ($diesel as $d) {
                $rows->push(self::row(
                    type: 'diesel',
                    id: $d->id,
                    key: self::DIESEL,
                    name: 'گازوئیل',
                    quantity: (float) $d->litres,
                    unit: 'لیتر',
                    date: $d->received_on,
                    created: $d->created_at,
                    receiver: $d->receiver?->name,
                    recorder: $d->user,
                    pending: (bool) $d->price_pending,
                    // مبلغ گازوئیل‌های ثبت‌شده قابل اتکا نیست (همه ۳۰۰)، پس نشان داده نمی‌شود.
                    amount: null,
                    docketMissing: blank($d->docket_number),
                    now: $now,
                ));
            }
        }

        $rows = $rows
            ->sortByDesc(fn ($r) => $r['date'].' '.$r['created_sort'])
            ->take($limit)
            ->values()
            ->map(function ($r) {
                unset($r['created_sort']);

                return $r;
            });

        return [
            'rows' => $rows->all(),
            'pending_count' => self::pendingCount(),
            'shows_money' => $showMoney,
        ];
    }

    private static function row(
        string $type, int $id, string $key, string $name, float $quantity, string $unit,
        $date, $created, ?string $receiver, ?User $recorder, bool $pending, ?string $amount,
        bool $docketMissing, Carbon $now, ?int $purchaseId = null,
    ): array {
        $date = Carbon::parse($date);
        $created = $created ? Carbon::parse($created) : null;

        if ($pending) {
            [$status, $statusLabel] = ['pending', 'بدون قیمت'];
        } elseif ($type === 'diesel') {
            [$status, $statusLabel] = $docketMissing ? ['no_docket', 'بدون حواله'] : ['done', 'حواله ✓'];
        } else {
            [$status, $statusLabel] = ['priced', 'قیمت ✓'];
        }

        return [
            'type' => $type,
            'id' => $id,
            'purchase_id' => $purchaseId,
            'item_key' => $key,
            'name' => $name,
            'quantity' => $quantity,
            'quantity_display' => Fa::number($quantity, fmod($quantity, 1.0) == 0.0 ? 0 : 1),
            'unit' => $unit,
            'date' => $date->toDateString(),
            'day_label' => self::dayLabel($date, $now),
            'time' => $created && $receiver ? Fa::digits($created->format('H:i')) : null,
            'receiver' => $receiver ? self::shortName($receiver) : null,
            'who' => $receiver
                ? 'تحویل‌گیرنده: '.self::shortName($receiver)
                : 'ثبت: '.($recorder ? self::roleLabel($recorder) : 'نامشخص'),
            'price_pending' => $pending,
            'docket_missing' => $docketMissing,
            'status' => $status,
            'status_label' => $statusLabel,
            'amount_formatted' => $amount,
            'created_sort' => $created?->format('Y-m-d H:i:s') ?? '',
        ];
    }

    // ------------------------------------------------------------ pending

    public static function pendingCount(): int
    {
        return Purchase::query()->where('price_pending', true)->count()
            + DieselDelivery::query()->where('price_pending', true)->count();
    }

    /** آنچه برگهٔ «تکمیل تحویل» لازم دارد. */
    public static function pending(?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy();

        $purchases = Purchase::query()
            ->with(['items.item', 'receiver:id,name', 'supplier:id,name'])
            ->where('price_pending', true)
            ->orderBy('purchased_on')->orderBy('id')
            ->get();

        $quota = DieselAllocation::current();

        $diesel = DieselDelivery::query()
            ->with('receiver:id,name')
            ->where('price_pending', true)
            ->orderBy('received_on')->orderBy('id')
            ->get();

        return [
            'purchases' => $purchases->map(fn (Purchase $p) => [
                'id' => $p->id,
                'date' => $p->purchased_on?->toDateString(),
                'day_label' => self::dayLabel($p->purchased_on, $now),
                'receiver' => $p->receiver ? self::shortName($p->receiver->name) : null,
                'supplier_id' => $p->supplier_id,
                'supplier_name' => $p->supplier?->name,
                'lines' => $p->items->filter(fn ($l) => $l->item)->map(function (PurchaseItem $l) use ($now) {
                    $bag = $l->item->bagWeightKg();
                    $last = self::lastPrice($l->item, $l->purchase_id);
                    $key = $l->item->key;

                    return [
                        'id' => $l->id,
                        'item_key' => $key,
                        'name' => self::GOODS[$key] ?? $l->item->name,
                        'bags' => self::bagsOf($l, $bag),
                        'quantity_kg' => (float) $l->quantity_kg,
                        'bag_weight_kg' => $bag,
                        'usual_supplier_count' => self::supplierShare($l->item),
                        'last_price_per_bag' => $last['per_bag'] ?? null,
                        'last_price_day' => isset($last['date']) ? self::dayLabel($last['date'], $now) : null,
                    ];
                })->values()->all(),
            ])->values()->all(),
            'diesel' => $diesel->map(fn (DieselDelivery $d) => [
                'id' => $d->id,
                'date' => $d->received_on?->toDateString(),
                'day_label' => self::dayLabel($d->received_on, $now),
                'receiver' => $d->receiver ? self::shortName($d->receiver->name) : null,
                'litres' => (float) $d->litres,
                'docket_number' => $d->docket_number,
            ])->values()->all(),
            'quota' => $quota ? [
                'month_label' => $quota->month_label,
                'delivered_litres' => round((float) $quota->delivered_litres),
                'total_litres' => round((float) $quota->available_litres),
            ] : null,
            'suppliers' => Supplier::active()->orderBy('name')->get(['id', 'name'])
                ->map(fn ($s) => ['id' => $s->id, 'name' => $s->name])->values()->all(),
            'currency_label' => Money::label(),
            'count' => $purchases->count() + $diesel->count(),
        ];
    }

    /** آخرین نرخ کیسه‌ای این کالا (به واحد نمایش) از یک خرید قیمت‌دار. */
    private static function lastPrice(InventoryItem $item, ?int $except): ?array
    {
        $line = PurchaseItem::query()
            ->select('purchase_items.*', 'purchases.purchased_on')
            ->join('purchases', 'purchases.id', '=', 'purchase_items.purchase_id')
            ->whereIn('purchase_items.purchase_id', Purchase::query()->select('id')->where('price_pending', false))
            ->where('purchase_items.inventory_item_id', $item->getKey())
            ->where('purchase_items.unit_price', '>', 0)
            ->when($except, fn ($q) => $q->where('purchase_items.purchase_id', '!=', $except))
            ->orderByDesc('purchases.purchased_on')->orderByDesc('purchase_items.id')
            ->first();

        $bag = $item->bagWeightKg();
        if (! $line || $bag <= 0) {
            return null;
        }

        return [
            'per_bag' => round(Money::convert((float) $line->unit_price * $bag)),
            'date' => Carbon::parse($line->purchased_on),
        ];
    }

    /** «۹ از ۱۰ خرید اخیر» برای تأمین‌کنندهٔ پیشنهادی. */
    private static function supplierShare(InventoryItem $item): ?array
    {
        $ids = Purchase::query()
            ->where('price_pending', false)
            ->whereHas('items', fn ($q) => $q->where('inventory_item_id', $item->getKey()))
            ->orderByDesc('purchased_on')->orderByDesc('id')
            ->limit(self::USUAL_SAMPLE)
            ->pluck('supplier_id');

        if ($ids->isEmpty()) {
            return null;
        }

        $top = $ids->countBy()->sortDesc();

        return ['supplier_id' => (int) $top->keys()->first(), 'count' => (int) $top->first(), 'of' => $ids->count()];
    }

    /**
     * قیمت‌ها را می‌نویسد. نرخ به ریالِ هر کیسه می‌آید و همان نرخ کیلوییِ
     * سطر خرید می‌شود؛ مبلغ و «منتظر قیمت» را خودِ فاکتور حساب می‌کند.
     */
    public static function complete(array $purchases, array $diesel): void
    {
        DB::transaction(function () use ($purchases, $diesel) {
            foreach ($purchases as $entry) {
                $purchase = Purchase::query()->with('items.item')->findOrFail($entry['id']);

                if (! empty($entry['supplier_id']) && (int) $entry['supplier_id'] !== $purchase->supplier_id) {
                    $purchase->update(['supplier_id' => (int) $entry['supplier_id']]);
                }

                foreach ($entry['lines'] ?? [] as $given) {
                    $line = $purchase->items->firstWhere('id', (int) $given['id']);
                    $price = (float) ($given['price_per_bag'] ?? 0);
                    if (! $line || ! $line->item || $price <= 0) {
                        continue;
                    }
                    $bag = $line->item->bagWeightKg();
                    if ($bag <= 0) {
                        continue;
                    }
                    $line->unit_price = round(Money::toToman($price) / $bag, 2);
                    $line->amount = 0;
                    $line->save();
                }

                $purchase->refresh()->refreshTotals();
            }

            foreach ($diesel as $entry) {
                $delivery = DieselDelivery::query()->findOrFail($entry['id']);
                $fields = ['price_pending' => false];
                if (array_key_exists('amount', $entry) && $entry['amount'] !== null && $entry['amount'] !== '') {
                    $fields['amount'] = Money::toToman($entry['amount']);
                }
                if (array_key_exists('docket_number', $entry)) {
                    $fields['docket_number'] = filled($entry['docket_number']) ? trim((string) $entry['docket_number']) : null;
                }
                $delivery->update($fields);
            }
        });
    }

    // ------------------------------------------------------------ owner home

    /** ردیف «کارهای امروز» خانهٔ مدیر؛ خالی وقتی چیزی منتظر قیمت نیست. */
    public static function ownerTask(?Carbon $now = null): ?array
    {
        $now = ($now ?? now())->copy();
        $count = self::pendingCount();
        if ($count === 0) {
            return null;
        }

        $purchases = Purchase::query()->with(['items.item', 'receiver:id,name'])
            ->where('price_pending', true)->get();
        $diesel = DieselDelivery::query()->with('receiver:id,name')
            ->where('price_pending', true)->get();

        $names = [];
        foreach ($purchases as $p) {
            foreach ($p->items as $l) {
                if ($l->item) {
                    $names[] = self::GOODS[$l->item->key] ?? $l->item->name;
                }
            }
        }
        if ($diesel->isNotEmpty()) {
            $names[] = 'گازوئیل';
        }
        $names = array_values(array_unique($names));
        $what = count($names) > 1
            ? implode('، ', array_slice($names, 0, -1)).' و '.end($names)
            : ($names[0] ?? '');

        $latest = collect([...$purchases->all(), ...$diesel->all()])
            ->sortByDesc(fn ($r) => $r->created_at)->first();
        $who = $latest?->receiver?->name;
        $when = $latest?->created_at
            ? self::dayLabel($latest->created_at, $now).' '.Fa::digits($latest->created_at->format('H:i'))
            : null;

        return [
            'key' => 'deliveries',
            'tone' => 'warn',
            'title' => Fa::digits((string) $count).' تحویل بار منتظر قیمت است',
            'detail' => implode(' · ', array_filter([
                $what,
                $who ? 'ثبت '.self::shortName($who) : null,
                $when,
            ])),
            'action' => 'بررسی',
            // اپ قدیمی نوع «deliveries» را نمی‌شناسد و به تب انبار می‌رود.
            'app' => ['type' => 'deliveries', 'key' => 'warehouse', 'title' => 'تکمیل تحویل'],
            'panel_url' => null,
        ];
    }

    // ------------------------------------------------------------ words

    /** «امروز»، «دیروز» یا «۷ آذر». */
    public static function dayLabel($date, Carbon $now): string
    {
        if ($date === null) {
            return '';
        }
        $date = Carbon::parse($date)->startOfDay();
        $today = $now->copy()->startOfDay();

        if ($date->equalTo($today)) {
            return 'امروز';
        }
        if ($date->equalTo($today->copy()->subDay())) {
            return 'دیروز';
        }

        return Fa::digits(Jalali::format($date, 'j F'));
    }

    /** «محمد حنیف محمودی فر (فروشنده)» ← «محمد حنیف محمودی فر». */
    public static function shortName(string $name): string
    {
        return trim(preg_replace('/\s*\([^)]*\)\s*$/u', '', $name) ?? $name);
    }

    /** ثبت‌کنندهٔ تحویل قدیمی: مدیر یا نام کوتاه. */
    private static function roleLabel(User $user): string
    {
        return $user->hasRole('admin') ? 'مدیر' : self::shortName($user->name);
    }
}
