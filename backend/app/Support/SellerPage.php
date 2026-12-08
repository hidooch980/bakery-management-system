<?php

namespace App\Support;

use App\Models\Sale;
use App\Models\SellerSettlementRecord;
use App\Models\SettlementRequest;
use App\Models\User;
use App\Support\Reports\Fa;
use Illuminate\Support\Carbon;

/**
 * گزارش فروشنده (طرح ۲): یک صفحه برای یک فروشنده.
 *
 * ماندهٔ حساب با کسری باز و پول نقد نزد او، یک جمع‌بندی، کسری و تسویهٔ
 * از اول ماه، روند کسری روزانه، یک کار (درخواست تسویهٔ منتظر)، روزهای
 * اخیر و پیوند به «دفتر حساب» و «ریز روزانه». نسیهٔ مدارس جدا گفته می‌شود.
 * همهٔ مبلغ‌ها همان تعریف «حساب فروشنده» است، نه تعریف تازه.
 */
final class SellerPage
{
    public const RECENT_DAYS = 4;

    /** چند روز کاریِ اول و آخر ماه برای روند کسری روزانه. */
    public const TREND_DAYS = 5;

    /** «تقریباً همه»: دست‌کم این سهم از مانده کسری نان باشد. */
    public const MOSTLY_SHARE = 0.9;

    /** «بیشتر شده»: میانگین روزهای اخیر دست‌کم این‌قدر بیشتر از اوایل ماه. */
    public const RISING_RATIO = 1.2;

    public static function sellers()
    {
        return User::query()->ofCurrentBakery()->role('seller')->orderBy('name')->get(['id', 'name', 'is_active']);
    }

    /** @return array<string, mixed> */
    public static function build(User $seller, ?Carbon $now = null): array
    {
        $now = ($now ?? now())->copy();
        [$monthFrom] = Jalali::monthRangeFor($now);
        $monthFrom = $monthFrom->copy()->startOfDay();
        $to = $now->copy()->endOfDay();

        $running = SellerSettlement::runningBalanceFor($seller);
        $parts = $running['components'];
        $balance = (float) $running['balance'];

        $byDay = self::days($seller, $monthFrom, $to);
        $shortAmount = round((float) Sale::query()->where('user_id', $seller->id)
            ->whereBetween('created_at', [$monthFrom, $to])->sum('shortfall_amount'), 2);
        $settled = self::settled($seller, $monthFrom, $to);
        $range = Fa::digits(Jalali::format($monthFrom, 'j').' تا '.Jalali::format($now, 'j F'));

        $trend = self::trend($byDay, Jalali::format($now, 'F'));
        $pending = SettlementRequest::query()->pending()->where('user_id', $seller->id)
            ->oldest('created_at')->first();

        return [
            'seller' => ['id' => $seller->id, 'name' => $seller->name],
            'date' => Fa::digits((string) Jalali::format($now, 'j F Y')),
            'currency_label' => Money::label(),
            'balance' => [
                'value' => Fa::number(Money::convert($balance)),
                'amount' => Money::convert($balance),
                'tone' => $balance > 0 ? 'bad' : null,
            ],
            'open_shortage_loaves' => Fa::number((int) $parts['shortfall_loaves']),
            'cash_held' => Fa::number(Money::convert((float) $parts['cash'])),
            'summary' => self::summary($balance, (float) $parts['shortfall'], $shortAmount, $settled, $trend, $monthFrom),
            'tiles' => [
                ['key' => 'shortage', 'value' => Fa::number(Money::convert($shortAmount)), 'label' => 'کسری '.$range, 'tone' => 'bad'],
                ['key' => 'settled', 'value' => Fa::number(Money::convert($settled)), 'label' => 'تسویهٔ '.$range, 'tone' => null],
            ],
            'trend' => $trend['text'],
            'task' => $pending ? [
                'id' => $pending->id,
                'title' => 'درخواست تسویه را بررسی کنید',
                'detail' => Fa::number(Money::convert((float) $pending->amount)).' '.Money::label().'، هنوز تأیید نشده',
                'action' => 'بررسی',
            ] : null,
            'recent' => self::recent($seller, $byDay, $now),
            'school_credit' => (float) $parts['credit'] > 0
                ? 'نسیهٔ مدارس '.Fa::number(Money::convert((float) $parts['credit'])).' '.Money::label().' جدا از این مانده است.'
                : null,
        ];
    }

    /**
     * روزهای کاری فروشنده در بازه، قدیمی به جدید: کارتخوان و کسری به نان.
     *
     * @return array<string, array{date: Carbon, card: int, short: int}>
     */
    private static function days(User $seller, Carbon $from, Carbon $to): array
    {
        $rows = Sale::query()->where('user_id', $seller->id)->whereBetween('created_at', [$from, $to])
            ->selectRaw("date(created_at) d,
                sum(case when payment_type = 'card' then bread_count else 0 end) card,
                sum(coalesce(shortfall_count, 0)) short")
            ->groupByRaw('date(created_at)')->orderBy('d')->toBase()->get();

        $out = [];
        foreach ($rows as $r) {
            $out[(string) $r->d] = ['date' => Carbon::parse($r->d), 'card' => (int) $r->card, 'short' => (int) $r->short];
        }

        return $out;
    }

    /** تسویهٔ تأییدشده در بازه: درخواست‌های تأییدشده و تسویه‌های مستقیم. */
    private static function settled(User $seller, Carbon $from, Carbon $to): float
    {
        $requests = (float) SettlementRequest::query()->where('user_id', $seller->id)
            ->whereNotNull('confirmed_at')->whereBetween('confirmed_at', [$from, $to])->sum('amount');
        $direct = (float) SellerSettlementRecord::query()->where('user_id', $seller->id)
            ->whereNull('settlement_request_id')->whereNull('reversed_at')
            ->whereNotIn('kind', SellerLedger::NOT_MONEY)
            ->whereBetween('created_at', [$from, $to])->sum('amount');

        return round($requests + $direct, 2);
    }

    /** «کسری روزانه: ۳۵ نان اوایل آذر ← ۶۹ نان روزهای اخیر» */
    private static function trend(array $byDay, string $month): array
    {
        $days = array_values($byDay);
        if (count($days) < self::TREND_DAYS + 1) {
            return ['text' => null, 'rising' => false];
        }
        $n = min(self::TREND_DAYS, intdiv(count($days), 2));
        $early = array_sum(array_column(array_slice($days, 0, $n), 'short')) / $n;
        $late = array_sum(array_column(array_slice($days, -$n), 'short')) / $n;

        return [
            'text' => 'کسری روزانه: '.Fa::number(round($early)).' نان اوایل '.$month
                .' ← '.Fa::number(round($late)).' نان روزهای اخیر',
            'rising' => $early > 0 ? $late >= $early * self::RISING_RATIO : $late > 0,
        ];
    }

    /** جمع‌بندی، فقط از آنچه واقعاً رخ داده؛ هر تکه رنگ خودش را دارد. */
    private static function summary(float $balance, float $openShort, float $shortAmount, float $settled, array $trend, Carbon $monthFrom): ?array
    {
        $parts = [];
        $add = function (string $text, ?string $tone = null) use (&$parts) {
            $parts[] = ['text' => $text, 'tone' => $tone];
        };

        if ($balance > 0 && $openShort >= $balance * self::MOSTLY_SHARE) {
            $add('مانده تقریباً همه ');
            $add('کسری نان', 'bad');
            $add(' است.');
        }

        $claims = [];
        if ($shortAmount > $settled) {
            $claims[] = [['کسری ', null], ['بیشتر از تسویه', 'bad'], [' بوده', null]];
        }
        if ($trend['rising']) {
            $claims[] = [['روزهای اخیر کسری بیشتر شده', 'warn']];
        }
        if ($claims !== []) {
            $add(($parts === [] ? '' : ' ').'از '.Fa::digits(Jalali::format($monthFrom, 'j F')).'، ');
            foreach ($claims as $i => $claim) {
                if ($i > 0) {
                    $add(' و ');
                }
                foreach ($claim as [$text, $tone]) {
                    $add($text, $tone);
                }
            }
            $add('.');
        }

        if ($parts === []) {
            return null;
        }

        return ['text' => implode('', array_column($parts, 'text')), 'parts' => $parts];
    }

    /** روزهای اخیر: کارتخوان، کسری و تسویهٔ همان روز (یا «در انتظار»). */
    private static function recent(User $seller, array $byDay, Carbon $now): array
    {
        // روزهای کاری اخیر، حتی اگر در ماه قبل باشند.
        $from = $now->copy()->subDays(14)->startOfDay();
        $days = array_slice(array_reverse(self::days($seller, $from, $now->copy()->endOfDay()), true), 0, self::RECENT_DAYS, true);

        $rows = [];
        foreach ($days as $key => $d) {
            [$a, $b] = [$d['date']->copy()->startOfDay(), $d['date']->copy()->endOfDay()];
            $pending = SettlementRequest::query()->pending()->where('user_id', $seller->id)
                ->whereBetween('created_at', [$a, $b])->exists();
            $settled = self::settled($seller, $a, $b);
            $rows[] = [
                'date' => $key,
                'day' => Fa::digits((string) Jalali::format($d['date'], 'j F')),
                'card' => Fa::number($d['card']),
                'short' => Fa::number($d['short']),
                'short_tone' => $d['short'] > 0 ? 'bad' : null,
                'settled' => $pending ? 'در انتظار' : ($settled > 0 ? Fa::number(Money::convert($settled)) : '—'),
            ];
        }

        return $rows;
    }
}
