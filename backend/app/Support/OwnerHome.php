<?php

namespace App\Support;

use App\Filament\Pages\DieselMonthlyReport;
use App\Filament\Pages\Reports\YieldReportPage;
use App\Filament\Resources\FlourAllocationResource;
use App\Filament\Resources\InventoryItemResource;
use App\Models\Attendance;
use App\Models\ChaneEntry;
use App\Models\DieselAllocation;
use App\Models\DoughEntry;
use App\Models\FlourAllocationPeriod;
use App\Models\Holiday;
use App\Models\InventoryItem;
use App\Models\LeaveRequest;
use App\Models\SalaryPaymentRequest;
use App\Models\Sale;
use App\Models\SettlementRequest;
use App\Models\StaffAdvance;
use App\Models\StaffAdvanceRequest;
use App\Models\StaffPenaltyRequest;
use App\Models\User;
use App\Support\Reports\Fa;
use App\Support\Reports\Figures;
use Illuminate\Support\Carbon;

/**
 * خانهٔ مدیر (طرح ۴): سه عدد، مسیر «از آرد تا نان» برای روز قبل، و حداکثر
 * سه کار امروز.
 *
 * هیچ تعریف تازه‌ای از سود، پول یا بدهی اینجا ساخته نمی‌شود: سود همان
 * Ledger::profit در ماه سهمیه است که «سود خالص ماه» پنل نشان می‌داد،
 * «پول نقد و بانک» همان سطر «موجودی حساب‌های بانکی» ترازنامه (صندوق نقد هم
 * یک حساب است) و «بدهی‌ها» جمع بدهی‌های همان ترازنامه. چانه و کسری هم از
 * Figures می‌آیند، همان جایی که گزارش «بازده و ضایعات» از آن می‌خواند.
 *
 * اپ و پنل هر دو همین آرایه را می‌خوانند تا دو جواب متفاوت ندهند.
 */
final class OwnerHome
{
    /**
     * حد کسری نان در یک روز. مالک هنوز عددی نگفته؛ این همان عدد طرح است و
     * موقت است. در کد هم حد دیگری برای کسریِ «نان» نبود (قاعدهٔ فروشنده
     * کسری را به پول می‌سنجد، نه به نان).
     */
    public const SHORTAGE_LIMIT_LOAVES = 100;

    /**
     * آرد کم: کمتر از این تعداد کیسه. موقت، از روی طرح. اگر مالک برای آرد
     * در انبار حد هشدار گذاشته باشد، همان حد (به کیلو) جای این را می‌گیرد.
     */
    public const FLOUR_LOW_BAGS = 40;

    /** فروش وقتی «بهتر شد» یا «کم شد» که دست‌کم این‌قدر درصد جابه‌جا شود. */
    public const SALES_CHANGE_PERCENT = 2.0;

    /** بازده وقتی «بالا رفت» یا «پایین آمد» که دست‌کم این‌قدر چانه در کیسه جابه‌جا شود. */
    public const YIELD_CHANGE_PER_BAG = 1.0;

    /** روند بازده از چند ماه شمسی اخیر (با ماه جاری). */
    public const TREND_MONTHS = 5;

    /** نوع‌هایی که پول شدند: همان دستهٔ «کارتخوان» و «نقد و نسیه و مدارس» گزارش بازده. */
    public const SOLD_TYPES = ['card', 'cash', 'credit', 'schools', 'other'];

    public const MAX_TASKS = 3;

    /** برای پیدا کردن آخرین روز کاری، حداکثر چند روز عقب برویم. */
    public const WORKING_DAY_LOOKBACK = 7;

    /** @return array<string, mixed> */
    public static function build(?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy();
        $today = $now->copy()->startOfDay();
        $yesterday = $today->copy()->subDay();

        // روز قبل؛ اگر روز قبل تعطیل ثبت شده، آخرین روز کاری پیش از آن.
        $day = self::shownDay($yesterday);
        // مقایسه با آخرین روز کاری پیش از آن، نه لزوماً روز تقویمی قبل:
        // بعد از یک روز تعطیل (بی‌خمیر، بی‌چانه، بی‌فروش) به روز کاری قبلی می‌رود.
        $before = self::lastWorkingDayBefore($day['from']);
        $shortLimit = self::SHORTAGE_LIMIT_LOAVES;

        return [
            'title' => 'خانه مدیر',
            'today_label' => 'امروز',
            'date' => Fa::digits(Jalali::longDate($now)),
            // درخواست تسویهٔ منتظر، بالای خانه؛ مبلغ فقط همین‌جا می‌آید.
            'settlement' => self::settlement($now),
            // همهٔ درخواست‌های در انتظار کارکنان (مساعده، تسویه، دستمزد، جریمه) به ترتیب قدیمی‌ترین.
            'staff_requests' => self::staffRequests($now),
            // گزارش دستگاه کارتخوان آخرین روز کاری: null وقتی آمده و با ثبت ما می‌خواند.
            'pos_device_alert' => PosDeviceReports::ownerAlert($now),
            'figures' => self::figures($now),
            'path' => [
                'date' => Fa::digits(Jalali::longDate($day['from'])),
                'has_data' => $day['has_data'],
                'sentence' => self::sentence($day, $before, $shortLimit),
                'steps' => $day['has_data'] ? self::steps($day, $before, $shortLimit) : [],
                'trend' => self::trend($now),
            ],
            // حضور امروز و صف کاری؛ در کارت «از آرد تا نان» جمع‌وجور نشان داده می‌شوند.
            'attendance' => self::attendance($today),
            'queue' => self::queue(),
            'tasks' => array_slice(array_values(array_filter([
                // فقط وقتی فروشنده باری بی‌قیمت ثبت کرده باشد.
                SellerDelivery::ownerTask($now),
                self::shortageTask($day, $shortLimit),
                self::naninoTask($today),
                self::flourTask(),
                // برآورد منفی باک؛ بعد از کارهای فوری‌تر.
                self::dieselTankTask($now),
            ])), 0, self::MAX_TASKS),
            'empty_tasks' => 'امروز کاری لازم نیست',
            'thresholds' => [
                'shortage_loaves' => $shortLimit,
                'flour_bags' => self::flourLimitBags(),
                // هیچ‌کدام را مالک تعیین نکرده است.
                'provisional' => self::flourThresholdIsOwners() ? ['shortage_loaves'] : ['shortage_loaves', 'flour_bags'],
            ],
            'currency' => Money::currency(),
            'currency_label' => Money::label(),
        ];
    }

    /** حضور امروز در برابر کارکنان فعال. */
    private static function attendance(Carbon $today): array
    {
        return [
            'present' => Attendance::where('date', $today->toDateString())->count(),
            'active' => User::ofCurrentBakery()->where('is_active', true)->count(),
        ];
    }

    /** صف کاریِ در انتظار؛ در اپ فقط وقتی پر است نشان داده می‌شود. */
    private static function queue(): array
    {
        return [
            'pending_dough' => DoughEntry::pending()->count(),
            'pending_chane' => ChaneEntry::pending()->count(),
        ];
    }

    /** سه عدد بالای صفحه. */
    private static function figures(Carbon $now): array
    {
        [$from, $to] = Jalali::quotaPeriodFor($now);
        $sheet = BalanceSheet::build();
        $assets = collect($sheet['assets'])->keyBy('key');

        $profit = Ledger::profit($from, $to);
        $cash = (float) ($assets['bank']['amount'] ?? 0);
        $debts = (float) $sheet['liability_total'];

        return [
            self::money('profit', 'سود این ماه', $profit, $profit >= 0 ? 'good' : 'bad'),
            self::money('cash_bank', 'پول نقد و بانک', $cash, null),
            self::money('debts', 'بدهی‌ها', $debts, null),
        ];
    }

    private static function money(string $key, string $label, float $toman, ?string $tone): array
    {
        return [
            'key' => $key,
            'label' => $label,
            'amount' => round($toman, 2),
            'value' => Fa::number(Money::convert($toman)),
            'unit' => Money::label(),
            'tone' => $tone,
        ];
    }

    /** آنچه یک روز از آرد تا نان رسید. */
    private static function day(Carbon $date): array
    {
        $from = $date->copy()->startOfDay();
        $to = $date->copy()->endOfDay();
        $prod = Figures::production($from, $to);
        $sales = Figures::salesByType($from, $to);
        $sold = 0;
        foreach (self::SOLD_TYPES as $type) {
            $sold += $sales[$type]['loaves'] ?? 0;
        }

        return [
            'from' => $from,
            'to' => $to,
            'date' => $from,
            'bags' => (float) $prod['bags'],
            'chane' => (int) $prod['chane'],
            'per_bag' => $prod['per_bag'],
            'sold' => (int) $sold,
            'shortage' => Figures::shortfallLoaves($sales),
            'has_data' => $prod['bags'] > 0 || $prod['chane'] > 0 || Figures::totalLoaves($sales) > 0,
        ];
    }

    /** روز قبل، مگر اینکه روز قبل تعطیل ثبت شده باشد؛ آن‌وقت آخرین روز کاری. */
    private static function shownDay(Carbon $yesterday): array
    {
        $day = self::day($yesterday);
        if ($day['has_data'] || ! self::isHoliday($yesterday)) {
            return $day;
        }
        $earlier = self::lastWorkingDayBefore($yesterday->copy()->startOfDay());

        return $earlier['has_data'] ? $earlier : $day;
    }

    /**
     * آخرین روز کاری پیش از یک روز: نزدیک‌ترین روزی که خمیر، چانه یا فروشی
     * دارد، تا یک هفته عقب. روز تعطیل چیزی ثبت نمی‌کند، پس رد می‌شود.
     */
    private static function lastWorkingDayBefore(Carbon $start, int $maxDays = self::WORKING_DAY_LOOKBACK): array
    {
        $cursor = $start->copy()->startOfDay()->subDay();
        $first = null;
        for ($i = 0; $i < $maxDays; $i++) {
            $day = self::day($cursor);
            $first ??= $day;
            if ($day['has_data']) {
                return $day;
            }
            $cursor->subDay();
        }

        return $first;
    }

    private static function isHoliday(Carbon $date): bool
    {
        try {
            return Holiday::query()->whereDate('date', $date->toDateString())->exists();
        } catch (\Throwable) {
            return false;
        }
    }

    /** «روز قبل»، یا تاریخ روز اگر روز نشان‌داده‌شده دیروز نیست. */
    private static function dayWord(array $day): string
    {
        return $day['date']->isSameDay(now()->subDay()) ? 'روز قبل' : (string) Fa::digits(Jalali::format($day['date'], 'j F'));
    }

    /**
     * یک جمله دربارهٔ روز قبل، از مقایسهٔ واقعی با روز پیش از آن.
     * چیزی که رخ نداده گفته نمی‌شود؛ هر تکه رنگ خودش را دارد.
     *
     * @return array{text: string, parts: array<int, array{text: string, tone: ?string}>}
     */
    public static function sentence(array $day, array $before, int $shortLimit): array
    {
        if (! $day['has_data']) {
            return self::plain('برای روز قبل خمیر، چانه یا فروشی ثبت نشده است.');
        }

        $good = [];
        $bad = [];

        $comparable = $before['has_data'];
        if ($comparable && $before['sold'] > 0) {
            $change = ($day['sold'] - $before['sold']) / $before['sold'] * 100;
            if ($change >= self::SALES_CHANGE_PERCENT) {
                $good[] = ['فروش بهتر شد', 'good'];
            } elseif ($change <= -self::SALES_CHANGE_PERCENT) {
                $bad[] = ['فروش کم شد', 'warn'];
            }
        }

        if ($comparable && $day['per_bag'] !== null && $before['per_bag'] !== null) {
            $delta = $day['per_bag'] - $before['per_bag'];
            if ($delta >= self::YIELD_CHANGE_PER_BAG) {
                $good[] = ['بازده بالا رفت', 'good'];
            } elseif ($delta <= -self::YIELD_CHANGE_PER_BAG) {
                $bad[] = ['بازده پایین آمد', 'warn'];
            }
        }

        if ($day['shortage'] > $shortLimit) {
            $bad[] = ['کسری از حد گذشت', 'bad'];
        }

        // بعد از تعطیلی، مقایسه با آخرین روز کاری است و همین در جمله گفته می‌شود.
        $word = isset($day['date']) ? self::dayWord($day) : 'روز قبل';
        $gap = $comparable && isset($day['date'], $before['date'])
            && ! $before['date']->isSameDay($day['date']->copy()->subDay());
        $against = $gap ? 'آخرین روز کاری، '.Fa::digits(Jalali::format($before['date'], 'j F')) : null;

        if ($good === [] && $bad === []) {
            return self::plain($comparable
                ? ($against
                    ? $word.' فروش و بازده نسبت به '.$against.' تغییر چشمگیری نداشت.'
                    : $word.' فروش و بازده نسبت به روز پیش از آن تغییر چشمگیری نداشت.')
                : 'برای روز پیش از آن داده‌ای نیست، پس '.$word.' با چیزی مقایسه نشد.');
        }

        $parts = [['text' => $word.' ', 'tone' => null]];
        $join = function (array $items) use (&$parts) {
            foreach ($items as $i => [$text, $tone]) {
                if ($i > 0) {
                    $parts[] = ['text' => $i === count($items) - 1 ? ' و ' : '، ', 'tone' => null];
                }
                $parts[] = ['text' => $text, 'tone' => $tone];
            }
        };
        $join($good);
        if ($good !== [] && $bad !== []) {
            $parts[] = ['text' => '، ولی ', 'tone' => null];
        }
        $join($bad);
        if ($against) {
            $parts[] = ['text' => '، نسبت به '.$against, 'tone' => null];
        }
        $parts[] = ['text' => '.', 'tone' => null];

        return ['text' => implode('', array_column($parts, 'text')), 'parts' => $parts];
    }

    private static function plain(string $text): array
    {
        return ['text' => $text, 'parts' => [['text' => $text, 'tone' => null]]];
    }

    /** مسیر از راست به چپ: آرد ← چانه ← نان فروخته ← کسری. */
    private static function steps(array $day, array $before, int $shortLimit): array
    {
        // چانه وقتی زرد است که بازده نسبت به روز پیش از آن پایین آمده باشد.
        $yieldFell = $day['per_bag'] !== null && ($before['per_bag'] ?? null) !== null
            && -self::YIELD_CHANGE_PER_BAG >= $day['per_bag'] - $before['per_bag'];

        $sprayBags = Ledger::flourSplit($day['from'], $day['to'])['spray_bags'] ?? 0.0;
        $sprayNote = $sprayBags > 0 ? 'پاششی '.Fa::number($sprayBags, 1) : null;

        return [
            ['key' => 'flour', 'label' => 'آرد خمیرگیری', 'value' => Fa::number($day['bags'], 1),
                'unit' => 'کیسه', 'note' => $sprayNote, 'tone' => null],
            ['key' => 'chane', 'label' => 'چانه', 'value' => Fa::number($day['chane']), 'unit' => null,
                'note' => $day['per_bag'] === null ? null : Fa::number($day['per_bag'], 1).' در کیسه',
                'tone' => $yieldFell ? 'warn' : null],
            ['key' => 'sold', 'label' => 'نان فروخته', 'value' => Fa::number($day['sold']), 'unit' => null,
                'note' => null, 'tone' => null],
            ['key' => 'shortage', 'label' => 'نان کسری', 'value' => Fa::number($day['shortage']), 'unit' => null,
                'note' => null, 'tone' => 'bad', 'over_limit' => $day['shortage'] > $shortLimit],
        ];
    }

    /**
     * روند ماهانه: میانگین چانه در کیسه، و کسری روزانه (نان کسری ماه تقسیم
     * بر روزهای کاری همان ماه)، از قدیمی‌ترین ماهِ دارای داده تا تازه‌ترین.
     */
    private static function trend(Carbon $now): ?array
    {
        $ranges = [];
        $cursor = $now->copy();
        for ($i = 0; $i < self::TREND_MONTHS; $i++) {
            [$from, $to] = Jalali::monthRangeFor($cursor);
            array_unshift($ranges, [$from, min($to, $now->copy()->endOfDay())]);
            $cursor = $from->copy()->subDay();
        }

        $months = [];
        foreach ($ranges as [$from, $to]) {
            $prod = Figures::production($from, $to);
            $days = (int) Sale::query()->whereBetween('created_at', [$from, $to])
                ->selectRaw('count(distinct date(created_at)) as c')->value('c');
            $short = $days > 0 ? Figures::shortfallLoaves(Figures::salesByType($from, $to)) / $days : null;
            if ($prod['per_bag'] !== null || $short !== null) {
                $months[] = [
                    'month' => (string) Jalali::format($from, 'F'),
                    'per_bag' => $prod['per_bag'],
                    'shortage_per_day' => $short === null ? null : round($short, 1),
                ];
            }
        }

        $yield = array_values(array_filter($months, fn ($m) => $m['per_bag'] !== null));
        $short = array_values(array_filter($months, fn ($m) => $m['shortage_per_day'] !== null));
        if ($yield === [] && $short === []) {
            return null;
        }

        $text = null;
        if ($yield !== []) {
            $first = $yield[0];
            $last = $yield[count($yield) - 1];
            $text = count($yield) === 1
                ? 'بازده ماهانه: '.Fa::number($last['per_bag'], 1).' '.$last['month']
                : 'بازده ماهانه: '.Fa::number($first['per_bag'], 1).' '.$first['month']
                    .' ← '.Fa::number($last['per_bag'], 1).' '.$last['month'];
        }

        $shortText = null;
        if ($short !== []) {
            $first = $short[0];
            $last = $short[count($short) - 1];
            $shortText = count($short) === 1
                ? 'کسری روزانه: حدود '.Fa::number($last['shortage_per_day'], 0).' نان '.$last['month']
                : 'کسری روزانه: حدود '.Fa::number($first['shortage_per_day'], 0).' نان '.$first['month']
                    .' ← '.Fa::number($last['shortage_per_day'], 0).' نان '.$last['month'];
        }

        return [
            'text' => $text ?? $shortText,
            'shortage_text' => $text === null ? null : $shortText,
            'lines' => array_values(array_filter([$text, $shortText])),
            'months' => $months,
        ];
    }

    /** کسری روز قبل از حد گذشته باشد. عدد کسری تکرار نمی‌شود؛ آن در مسیر است. */
    private static function shortageTask(array $day, int $limit): ?array
    {
        if ($day['shortage'] <= $limit) {
            return null;
        }

        // نوبت (صبح/عصر) در فروش ثبت نمی‌شود؛ نزدیک‌ترین داده نام فروشنده است.
        $top = Sale::query()
            ->whereBetween('created_at', [$day['from'], $day['to']])
            ->selectRaw("user_id, sum(case when payment_type = 'shortfall' then bread_count else 0 end) + sum(coalesce(shortfall_count,0)) s")
            ->groupBy('user_id')
            ->orderByDesc('s')
            ->toBase()
            ->get()
            ->filter(fn ($r) => (int) $r->s > 0);
        $name = $top->count() > 1 ? User::query()->whereKey($top->first()->user_id)->value('name') : null;

        return [
            'key' => 'shortage',
            'tone' => 'bad',
            'title' => 'علت کسری را بررسی کنید',
            // شمار کسری اینجا تکرار نمی‌شود؛ در مسیر آمده است.
            'detail' => $name ? 'بیشترین کسری در فروشِ '.$name : null,
            'action' => 'بررسی',
            'app' => ['type' => 'report', 'key' => 'yield', 'title' => 'بازده و ضایعات'],
            'panel_url' => self::url(fn () => YieldReportPage::getUrl()),
        ];
    }

    /** آخرین دورهٔ ده‌روزهٔ تمام‌شده که رقم نانینو (کارتخوان) ندارد. */
    private static function naninoTask(Carbon $today): ?array
    {
        $period = FlourAllocationPeriod::query()
            ->whereNull('system_bread_count')
            ->whereDate('ends_on', '<', $today->toDateString())
            ->orderByDesc('ends_on')
            ->first();

        if (! $period) {
            return null;
        }

        $days = (int) $period->ends_on->copy()->startOfDay()->diffInDays($today);
        $sameMonth = Jalali::format($period->starts_on, 'm') === Jalali::format($period->ends_on, 'm');
        $range = $sameMonth
            ? Jalali::format($period->starts_on, 'j').' تا '.Jalali::format($period->ends_on, 'j F')
            : Jalali::format($period->starts_on, 'j F').' تا '.Jalali::format($period->ends_on, 'j F');

        return [
            'key' => 'nanino',
            'tone' => 'warn',
            'title' => 'رقم نانینو '.Fa::digits($range).' را ثبت کنید',
            'detail' => $days <= 0 ? 'دوره دیروز تمام شد' : Fa::digits((string) $days).' روز از پایان دوره گذشته',
            'action' => 'ثبت',
            // در اپ صفحهٔ ثبت رقم کارتخوان نیست؛ نزدیک‌ترین، گزارش «کارتخوان و سامانه» است.
            'app' => ['type' => 'report', 'key' => 'card-system', 'title' => 'کارتخوان و سامانه'],
            'panel_url' => self::url(fn () => FlourAllocationResource::getUrl('index', [
                'tableAction' => 'readerFigures',
                'tableActionRecord' => $period->flour_allocation_id,
            ])),
        ];
    }

    /**
     * برآورد باک منفی است: سطح واقعی باک را ثبت کنید. عدد منفی اینجا نشان
     * داده نمی‌شود، چون سطح واقعی نیست.
     */
    private static function dieselTankTask(Carbon $now): ?array
    {
        try {
            if (! DieselAllocation::query()->exists()) {
                return null;
            }
            $neg = DieselLedger::negativeSince($now);
        } catch (\Throwable) {
            return null;
        }
        if ($neg['since'] === null) {
            return null;
        }

        return [
            'key' => 'diesel_tank',
            'tone' => 'warn',
            'title' => 'سطح واقعی باک گازوئیل را ثبت کنید',
            'detail' => 'برآورد باک از '.Jalali::format($neg['since'], 'F').' منفی است',
            'action' => 'ثبت',
            'app' => ['type' => 'tank', 'key' => 'warehouse', 'title' => 'باک گازوئیل'],
            'panel_url' => self::url(fn () => DieselMonthlyReport::getUrl()),
        ];
    }

    /**
     * قدیمی‌ترین درخواست تسویهٔ منتظر: نام فروشنده، مبلغ و راه تحویل؛ با
     * مانده‌ای که مرحلهٔ تأیید نشان می‌دهد. تأیید و رد همان مسیرهای قبلی‌اند.
     */
    public static function settlement(?Carbon $now = null): ?array
    {
        $now = ($now ?? now())->copy();
        $pending = SettlementRequest::query()->pending()->with('user:id,name')
            ->oldest('created_at')->oldest('id')->get();
        $request = $pending->first();
        if (! $request || ! $request->user) {
            return null;
        }

        $cash = (float) $request->paid_cash;
        $card = (float) $request->paid_card;
        $amount = (float) $request->amount;
        if ($cash <= 0 && $card <= 0) {
            $cash = $amount;
        }
        $kind = match (true) {
            $cash > 0 && $card > 0 => 'نقد و کارتخوان',
            $card > 0 => 'کارتخوان',
            default => 'تحویل نقدی',
        };
        $balance = (float) SellerSettlement::runningBalanceFor($request->user)['balance'];
        $after = max(0.0, $balance - $amount);
        $at = $request->created_at;
        $when = $at === null ? '' : ($at->isSameDay($now) ? 'امروز' : ($at->isSameDay($now->copy()->subDay()) ? 'دیروز' : Jalali::format($at, 'j F')))
            .' '.$at->format('H:i');

        return [
            'id' => $request->id,
            'seller' => $request->user->name,
            'kind_label' => $kind,
            'amount' => Money::convert($amount),
            'value' => Fa::number(Money::convert($amount)),
            'unit' => Money::label(),
            'time_label' => Fa::digits(trim($when)),
            'paid_cash' => $cash > 0 ? Fa::number(Money::convert($cash)).' '.Money::label() : null,
            'paid_card' => $card > 0 ? Fa::number(Money::convert($card)).' '.Money::label() : null,
            'needs_account' => $card > 0,
            'balance_after' => Fa::number(Money::convert($after)).' '.Money::label(),
            'note' => $request->note,
            'others' => max(0, $pending->count() - 1),
            'confirm_text' => 'با تأیید، مبلغ به '.match (true) {
                $cash > 0 && $card > 0 => 'صندوق و حساب کارتخوان',
                $card > 0 => 'حساب کارتخوان',
                default => 'صندوق',
            }.' اضافه می‌شود و از حساب فروشنده کم می‌شود. بدهی باقی‌مانده سر جایش می‌ماند.',
        ];
    }

    private static function flourThresholdIsOwners(): bool
    {
        return InventoryItem::ofKey(InventoryItem::FLOUR)->low_threshold !== null;
    }

    private static function flourLimitBags(): float
    {
        $flour = InventoryItem::ofKey(InventoryItem::FLOUR);
        $bag = DoughFormula::fromBakery()->bagWeightKg;
        if ($flour->low_threshold !== null && $bag > 0) {
            return round((float) $flour->low_threshold / $bag, 2);
        }

        return (float) self::FLOUR_LOW_BAGS;
    }

    /** آرد باقی‌مانده فقط همین‌جا عدد دارد. */
    private static function flourTask(): ?array
    {
        $bag = DoughFormula::fromBakery()->bagWeightKg;
        if ($bag <= 0) {
            return null;
        }
        $kg = (float) InventoryItem::ofKey(InventoryItem::FLOUR)->balance;
        $bags = $kg / $bag;
        if ($bags >= self::flourLimitBags()) {
            return null;
        }

        $burn = Outlook::flourBurnPerDay();
        $detail = Fa::number(max(0, $bags), 0).' کیسه مانده';
        if ($burn !== null && $burn['perDay'] > 0 && $kg > 0) {
            $detail .= '؛ برای حدود '.Fa::number(round($kg / $burn['perDay'], 1), 1).' روز کافی است';
        }

        return [
            'key' => 'flour',
            'tone' => 'warn',
            'title' => 'آرد سفارش دهید',
            'detail' => $detail,
            'action' => 'سفارش',
            'app' => ['type' => 'tab', 'key' => 'warehouse', 'title' => 'انبار'],
            'panel_url' => self::url(fn () => InventoryItemResource::getUrl('index')),
        ];
    }

    /** نشانی پنل؛ بیرون از پنل (مثلاً در API) اگر ساخته نشد، خالی. */
    private static function url(callable $make): ?string
    {
        try {
            return $make();
        } catch (\Throwable) {
            return null;
        }
    }

    /**
     * همهٔ درخواست‌های در انتظار کارکنان در چهار دسته (مساعده، تسویه فروشنده،
     * درخواست دستمزد و درخواست جریمه)، مرتب‌شده از قدیمی‌ترین به جدیدترین.
     *
     * @return array{total: int, items: array<int, array<string, mixed>>}
     */
    private static function staffRequests(Carbon $now): array
    {
        $items = [];

        // ۱. درخواست‌های مساعده در انتظار
        $advances = StaffAdvanceRequest::query()
            ->where('status', StaffAdvanceRequest::PENDING)
            ->with('user:id,name,monthly_salary')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        foreach ($advances as $r) {
            if (! $r->user) {
                continue;
            }
            $amount = (float) $r->amount;
            $standing = StaffAdvance::outstandingFor($r->user_id);
            $salary = $r->user->monthly_salary === null ? null : (float) $r->user->monthly_salary;
            $totalAfter = $standing + $amount;
            $time = self::relativeTime($r->created_at, $now);
            $subParts = array_values(array_filter([
                filled($r->reason) ? '«'.trim((string) $r->reason).'»' : null,
                $time !== '' ? $time : null,
            ]));

            $items[] = [
                'type' => 'advance',
                'type_label' => 'مساعده',
                'id' => $r->id,
                'user_id' => $r->user_id,
                'title' => $r->user->name,
                'amount' => Money::convert($amount),
                'amount_toman' => $amount,
                'amount_label' => Fa::money($amount),
                'subtitle' => implode(' · ', $subParts),
                'note' => $r->reason,
                'time_label' => $time,
                'created_at' => $r->created_at?->toIso8601String(),
                'sort_ts' => $r->created_at?->getTimestamp() ?? 0,
                'primary_action_label' => 'تأیید',
                'meta' => [
                    'outstanding_formatted' => Fa::money($standing),
                    'monthly_salary_formatted' => $salary === null ? null : Fa::money($salary),
                    'total_after_formatted' => Fa::money($totalAfter),
                    'exceeds_salary' => $salary !== null && $totalAfter > $salary,
                ],
            ];
        }

        // ۲. درخواست‌های تسویهٔ فروشنده در انتظار
        $settlements = SettlementRequest::query()
            ->pending()
            ->with('user:id,name')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        foreach ($settlements as $r) {
            if (! $r->user) {
                continue;
            }
            $cash = (float) $r->paid_cash;
            $card = (float) $r->paid_card;
            $amount = (float) $r->amount;
            if ($cash <= 0 && $card <= 0) {
                $cash = $amount;
            }
            $kind = match (true) {
                $cash > 0 && $card > 0 => 'نقد و کارتخوان',
                $card > 0 => 'کارتخوان',
                default => 'تحویل نقدی',
            };
            $balance = (float) SellerSettlement::runningBalanceFor($r->user)['balance'];
            $after = max(0.0, $balance - $amount);
            $afterLabel = Fa::money($after);
            $time = self::relativeTime($r->created_at, $now);
            $subParts = array_values(array_filter([
                $kind,
                'مانده بعد: '.$afterLabel,
                $time !== '' ? $time : null,
            ]));

            $items[] = [
                'type' => 'settlement',
                'type_label' => 'تسویه',
                'id' => $r->id,
                'user_id' => $r->user_id,
                'title' => $r->user->name,
                'amount' => Money::convert($amount),
                'amount_toman' => $amount,
                'amount_label' => Fa::money($amount),
                'subtitle' => implode(' · ', $subParts),
                'note' => $r->note,
                'time_label' => $time,
                'created_at' => $r->created_at?->toIso8601String(),
                'sort_ts' => $r->created_at?->getTimestamp() ?? 0,
                'primary_action_label' => 'تأیید',
                'meta' => [
                    'kind_label' => $kind,
                    'value' => Fa::number(Money::convert($amount)),
                    'unit' => Money::label(),
                    'paid_cash' => $cash > 0 ? Fa::money($cash) : null,
                    'paid_card' => $card > 0 ? Fa::money($card) : null,
                    'needs_account' => $card > 0,
                    'balance_after' => $afterLabel,
                    'confirm_text' => 'با تأیید، مبلغ به '.match (true) {
                        $cash > 0 && $card > 0 => 'صندوق و حساب کارتخوان',
                        $card > 0 => 'حساب کارتخوان',
                        default => 'صندوق',
                    }.' اضافه می‌شود و از حساب فروشنده کم می‌شود. بدهی باقی‌مانده سر جایش می‌ماند.',
                ],
            ];
        }

        // ۳. درخواست‌های پرداخت دستمزد در انتظار
        $salaries = SalaryPaymentRequest::query()
            ->where('status', SalaryPaymentRequest::PENDING)
            ->with('user:id,name')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        foreach ($salaries as $r) {
            if (! $r->user) {
                continue;
            }
            $time = self::relativeTime($r->created_at, $now);
            $periodLabel = Fa::digits($r->period_label ?? Jalali::monthLabel($r->period_start));
            $subParts = array_values(array_filter([
                filled($r->note) ? trim((string) $r->note) : 'درخواست پرداخت حقوق دوره',
                $time !== '' ? $time : null,
            ]));

            $items[] = [
                'type' => 'salary_payment',
                'type_label' => 'دستمزد',
                'id' => $r->id,
                'user_id' => $r->user_id,
                'title' => $r->user->name,
                'amount' => null,
                'amount_toman' => null,
                'amount_label' => $periodLabel,
                'subtitle' => implode(' · ', $subParts),
                'note' => $r->note,
                'time_label' => $time,
                'created_at' => $r->created_at?->toIso8601String(),
                'sort_ts' => $r->created_at?->getTimestamp() ?? 0,
                'primary_action_label' => 'پرداخت حقوق',
                'meta' => [
                    'period_label' => $periodLabel,
                    'period_start' => $r->period_start?->toDateString(),
                ],
            ];
        }

        // ۴. درخواست‌های جریمه و اخطار در انتظار
        $penalties = StaffPenaltyRequest::query()
            ->where('status', StaffPenaltyRequest::PENDING)
            ->with(['user:id,name', 'requestedBy:id,name', 'rule:id,name'])
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        foreach ($penalties as $r) {
            if (! $r->user) {
                continue;
            }
            $requester = $r->requester_name;
            $title = filled($requester) ? "{$requester} ← {$r->user->name}" : $r->user->name;
            $amount = $r->amount !== null ? (float) $r->amount : null;
            $isFine = $r->type === StaffPenaltyRequest::FINE;
            $amountLabel = ($amount !== null && $amount > 0)
                ? Fa::money($amount)
                : ($isFine ? '' : 'اخطار');
            $reasonLabel = StaffPenaltyRequest::REASONS[$r->reason] ?? $r->reason;
            $time = self::relativeTime($r->created_at, $now);
            $subParts = array_values(array_filter([
                filled($r->note) ? trim((string) $r->note) : $reasonLabel,
                $time !== '' ? $time : null,
            ]));

            $items[] = [
                'type' => 'penalty',
                'type_label' => $isFine ? 'جریمه' : 'اخطار',
                'id' => $r->id,
                'user_id' => $r->user_id,
                'title' => $title,
                'amount' => $amount !== null ? Money::convert($amount) : null,
                'amount_toman' => $amount,
                'amount_label' => $amountLabel,
                'subtitle' => implode(' · ', $subParts),
                'note' => $r->note,
                'time_label' => $time,
                'created_at' => $r->created_at?->toIso8601String(),
                'sort_ts' => $r->created_at?->getTimestamp() ?? 0,
                'primary_action_label' => 'تأیید',
                'meta' => [
                    'penalty_type' => $r->type,
                    'reason_label' => $reasonLabel,
                    'requester_name' => $requester,
                    'target_name' => $r->user->name,
                ],
            ];
        }

        // ۵. درخواست‌های مرخصی در انتظار
        $leaves = LeaveRequest::query()
            ->where('status', 'pending')
            ->with('user:id,name')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();

        foreach ($leaves as $r) {
            if (! $r->user) {
                continue;
            }
            $fromDisplay = AppCalendar::date($r->from_date);
            $toDisplay = AppCalendar::date($r->to_date);
            $dateRange = $fromDisplay === $toDisplay
                ? $fromDisplay
                : "{$fromDisplay} تا {$toDisplay}";
            $time = self::relativeTime($r->created_at, $now);
            $subParts = array_values(array_filter([
                filled($r->reason) ? '«'.trim((string) $r->reason).'»' : null,
                $time !== '' ? $time : null,
            ]));

            $items[] = [
                'type' => 'leave',
                'type_label' => 'مرخصی',
                'id' => $r->id,
                'user_id' => $r->user_id,
                'title' => $r->user->name,
                'amount' => null,
                'amount_toman' => null,
                'amount_label' => $dateRange,
                'subtitle' => implode(' · ', $subParts),
                'note' => $r->reason,
                'time_label' => $time,
                'created_at' => $r->created_at?->toIso8601String(),
                'sort_ts' => $r->created_at?->getTimestamp() ?? 0,
                'primary_action_label' => 'تأیید',
                'meta' => [
                    'from_date' => $r->from_date->toDateString(),
                    'to_date' => $r->to_date->toDateString(),
                    'from_display' => $fromDisplay,
                    'to_display' => $toDisplay,
                ],
            ];
        }

        usort($items, static fn (array $a, array $b): int => ($a['sort_ts'] <=> $b['sort_ts']) ?: ($a['id'] <=> $b['id']));

        // کلید داخلی مرتب‌سازی از خروجی JSON حذف می‌شود.
        $items = array_map(static function (array $item): array {
            unset($item['sort_ts']);

            return $item;
        }, $items);

        return [
            'total' => count($items),
            'items' => $items,
        ];
    }

    /** زمان خوانای فارسی نسبت به امروز (امروز ۰۹:۱۵، دیروز ۱۸:۲۰ یا ۲۰ آذر ۱۰:۰۰). */
    private static function relativeTime(?Carbon $at, Carbon $now): string
    {
        if ($at === null) {
            return '';
        }

        $day = $at->isSameDay($now)
            ? 'امروز'
            : ($at->isSameDay($now->copy()->subDay()) ? 'دیروز' : Jalali::format($at, 'j F'));

        return Fa::digits(trim($day.' '.$at->format('H:i')));
    }
}
