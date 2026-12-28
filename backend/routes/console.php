<?php

use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

/*
 * A nightly backup, at an hour the shop is shut.
 *
 * withoutOverlapping so a slow run is never started twice, and the output
 * is kept so a failed night can be read the morning after.
 */
Schedule::command('backup:database --keep=180')
    ->dailyAt('03:30')
    ->withoutOverlapping()
    ->appendOutputTo(storage_path('logs/backup.log'));

/*
 * Closing the sessions nobody is using.
 *
 * A token here lasted forever until 2026-08-17, and two of the five on
 * this shop's server had been issued in July, used once, and never touched
 * again. Both would still have opened the whole system on the day somebody
 * found the phone they were on.
 *
 * At four, after the backup, so a night that runs long does not have the
 * two treading on each other.
 */
Schedule::command('tokens:prune-idle')
    ->dailyAt('04:00')
    ->withoutOverlapping();

/* And the ones that have simply reached their six months. */
Schedule::command('sanctum:prune-expired --hours=24')
    ->dailyAt('04:10');

// A key is only needed for as long as a phone might still replay the
// write it names; after that it is a copy of a response nobody reads.
Schedule::command('idempotency:prune')
    ->dailyAt('04:20');

// عکس گزارش دستگاه کارتخوان بعد از ۳ ماه پاک می‌شود؛ عددها می‌مانند.
Schedule::command('pos-device-reports:prune-photos')
    ->dailyAt('04:30')
    ->withoutOverlapping();

/*
 * Automatic alerts. Each one checks its own switch in «تنظیمات پیام‌ها»
 * and does nothing while it is off — which is how they all start.
 */
// Saturday morning: each partner's flour account, in bags, by SMS.
Schedule::command('partners:weekly-sms')
    ->weeklyOn(6, '09:00')
    ->timezone('Asia/Tehran')
    ->withoutOverlapping();

// پیام فوری ورود و خروج آرد به همکار؛ دو دقیقه پس از آخرین ثبت. کلیدش خاموش است.
Schedule::command('partners:flour-notices')
    ->everyMinute()
    ->withoutOverlapping();

// یادآوری بدهی به خود فروشنده؛ کلیدش خاموش است و تا روشن نشود کاری نمی‌کند.
Schedule::command('sellers:debt-reminders')
    ->dailyAt('10:15')
    ->timezone('Asia/Tehran')
    ->withoutOverlapping();

// A seller owing more than the threshold: the manager hears on Bale.
Schedule::command('sellers:debt-alert')
    ->dailyAt('10:00')
    ->timezone('Asia/Tehran')
    ->withoutOverlapping();

// School and customer credit that has sat too long, or over its limit.
Schedule::command('customers:credit-reminder')
    ->dailyAt('10:05')
    ->timezone('Asia/Tehran')
    ->withoutOverlapping();

// Yesterday's records against the shop's seller rules: each hit is a
// pending warning the manager approves or rejects. Rules start off.
Schedule::command('sellers:rule-warnings')
    ->dailyAt('10:10')
    ->timezone('Asia/Tehran')
    ->withoutOverlapping();

// Yesterday's card sales against the card reader's deposit, which the
// bank pays in and texts the following morning.
Schedule::command('bank:card-reader-check')
    ->dailyAt('11:00')
    ->timezone('Asia/Tehran')
    ->withoutOverlapping();

/*
 * گزارش‌های بله از داخل برنامه (شبانه ۲۳:۰۰، هفتگی جمعه ۲۲:۰۰، ماهانه شبِ
 * آخر ماه). با --scheduled هر نانوایی فقط وقتی پیام می‌گیرد که کلید
 * «ارسال خودکار گزارش‌ها» در تنظیمات بله روشن باشد؛ این کلید خاموش است تا
 * مالک کران قدیمی سرور را کنار بگذارد و گزارش دو بار نرسد.
 */
Schedule::command('reports:bale nightly --scheduled')
    ->dailyAt('23:00')
    ->timezone('Asia/Tehran')
    ->withoutOverlapping();

Schedule::command('reports:bale weekly --scheduled')
    ->weeklyOn(5, '22:00')
    ->timezone('Asia/Tehran')
    ->withoutOverlapping();

Schedule::command('reports:bale monthly --scheduled')
    ->dailyAt('23:30')
    ->timezone('Asia/Tehran')
    ->withoutOverlapping();

/*
 * بازده یا کسری سه هفتهٔ کامل پشت سر هم بدتر شده؟ شنبه صبح، برای هفته‌های
 * تا جمعهٔ پیش، یک خبر در بله. با همان کلید «ارسال خودکار گزارش‌ها»
 * (خاموش) کار می‌کند و هیچ‌چیز تازه‌ای را روشن نمی‌کند.
 */
Schedule::command('reports:trend-alert --scheduled')
    ->weeklyOn(6, '09:30')
    ->timezone('Asia/Tehran')
    ->withoutOverlapping();

/*
 * خلاصه و هشدارهای خودکار رایگان در بله (بدون پیامک):
 * - خلاصهٔ شبانهٔ فروش و ماندهٔ فروشندگان (۲۱:۳۰؛ تعطیلی ۱۵ و ۲۵ رد می‌شود)
 * - هشدار کمبود آرد انبار (۰۸:۳۰ و ۱۸:۳۰؛ با خنک‌سازی ۲۴ ساعته)
 * - یادآور پایان ماه برای بیمهٔ سرجمع (روزهای ۲۶ تا ۲۸ ساعت ۱۰:۰۰؛ یک‌بار در ماه)
 */
Schedule::command('bale:nightly-summary')
    ->dailyAt('21:30')
    ->timezone('Asia/Tehran')
    ->withoutOverlapping();

Schedule::command('bale:low-flour-alert')
    ->twiceDailyAt(8, 18, 30)
    ->timezone('Asia/Tehran')
    ->withoutOverlapping();

Schedule::command('bale:insurance-reminder')
    ->dailyAt('10:00')
    ->timezone('Asia/Tehran')
    ->withoutOverlapping();

// ساعت خاموشی برق هر ساعت خودکار از «برق من» گرفته می‌شود تا کارت
// خانهٔ مدیر و هشدار قبل از قطعی همیشه تازه باشد؛ نانواییِ وصل‌نشده
// بی‌صدا رد می‌شود و وضعیت دستی‌اش دست نمی‌خورد.
Schedule::command('power-outages:refresh')
    ->hourly()
    ->timezone('Asia/Tehran')
    ->withoutOverlapping();
