import '../utils/formatters.dart';

/// گزارش روز قبل دستگاه کارتخوان («گزارش از سامانه»).
///
/// واحدها: همهٔ مبلغ‌هایی که از سرور می‌آیند و به سرور می‌روند تومان‌اند
/// (واحد ذخیرهٔ همهٔ مبلغ‌ها). فقط ورودی «مبلغ خیرات (ریال)» به ریال است،
/// چون صفحهٔ دستگاه ریال نشان می‌دهد؛ پیش از فرستادن با [rialToToman]
/// به تومان برمی‌گردد.

DateTime? _date(Object? v) =>
    v is String && v.isNotEmpty ? DateTime.tryParse(v) : null;
int _int(Object? v) => v is num ? v.toInt() : int.tryParse('$v') ?? 0;
int? _intOrNull(Object? v) => v == null ? null : _int(v);
double _double(Object? v) =>
    v is num ? v.toDouble() : double.tryParse('$v') ?? 0;

/// تاریخ به شکل yyyy-mm-dd، همان که سرور می‌خواهد.
String ymd(DateTime d) =>
    '${d.year.toString().padLeft(4, '0')}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';

/// ریالِ صفحهٔ دستگاه به تومانِ ذخیره.
int rialToToman(int rial) => (rial / Currency.rial.multiplier).round();

/// مبلغ کل گزارش (تومان).
double posTotalAmount(int breadCount, double breadPrice) =>
    breadCount * breadPrice;

/// دریافتی نانوا که نانینو فردا واریز می‌کند (تومان): کل منهای خیرات، نه کمتر از صفر.
double posBakerPayout(int breadCount, double breadPrice, int charityToman) {
  final v = posTotalAmount(breadCount, breadPrice) - charityToman;
  return v < 0 ? 0 : v;
}

class PosDeviceReport {
  const PosDeviceReport({
    required this.id,
    required this.reportDate,
    required this.breadCount,
    required this.charityAmount,
    required this.photoUrl,
    this.note,
    this.submittedAt,
  });

  final int id;
  final DateTime reportDate;
  final int breadCount;

  /// تومان.
  final int charityAmount;

  /// null وقتی عکس بعد از ۳ ماه پاک شده است.
  final String? photoUrl;
  final String? note;
  final DateTime? submittedAt;

  factory PosDeviceReport.fromJson(Map<String, dynamic> j) => PosDeviceReport(
        id: _int(j['id']),
        reportDate: _date(j['report_date']) ?? DateTime.now(),
        breadCount: _int(j['bread_count']),
        charityAmount: _int(j['charity_amount']),
        photoUrl: j['photo_url'] as String?,
        note: j['note'] as String?,
        submittedAt: _date(j['submitted_at']),
      );
}

/// وضعیت فروشنده: روز هدف و اینکه گزارشش آمده یا نه. عدد ثبت ما اینجا نیست.
class PosDeviceStatus {
  const PosDeviceStatus({
    required this.targetDate,
    required this.report,
    required this.breadPrice,
    this.recentCharity = const {},
    this.submittedDates = const {},
  });

  final DateTime targetDate;
  final PosDeviceReport? report;

  /// قیمت هر نان (تومان).
  final double breadPrice;

  /// خیرات ثبت‌شدهٔ روزهای اخیر (تومان)، کلید تاریخ yyyy-mm-dd.
  final Map<String, int> recentCharity;

  /// تاریخ‌هایی (yyyy-mm-dd) که گزارش دارند؛ برای جلوگیری از ارسال دوباره در «ارسال چندتایی».
  final Set<String> submittedDates;

  bool get submitted => report != null;

  /// جمع خیرات ۵ روزهٔ منتهی به [date] (تومان)؛ خیرات همین فرم جای عدد قبلیِ آن روز می‌نشیند.
  int charityFiveDays(DateTime date, int currentToman) {
    var sum = currentToman;
    for (var i = 1; i < 5; i++) {
      sum += recentCharity[ymd(date.subtract(Duration(days: i)))] ?? 0;
    }
    return sum;
  }

  factory PosDeviceStatus.fromJson(Map<String, dynamic> j) => PosDeviceStatus(
        targetDate: _date(j['target_date']) ??
            DateTime.now().subtract(const Duration(days: 1)),
        report: j['report'] is Map
            ? PosDeviceReport.fromJson(
                (j['report'] as Map).cast<String, dynamic>())
            : null,
        breadPrice: _double(j['bread_price']),
        submittedDates: {
          for (final d in (j['submitted_dates'] as List? ?? const [])) '$d',
        },
        recentCharity: {
          for (final r in (j['recent_charity'] as List? ?? const []))
            if (r is Map) '${r['report_date']}': _int(r['charity_amount']),
        },
      );
}

/// یک روز در گزارش مدیر.
class PosDeviceDay {
  const PosDeviceDay({
    required this.date,
    required this.status,
    required this.cardBreadCount,
    this.chaneCount = 0,
    this.overChane = false,
    this.id,
    this.breadCount,
    this.diff,
    this.charityAmount,
    this.bakerPayout,
    this.photoUrl,
  });

  final DateTime date;

  /// matched | mismatch | missing
  final String status;
  final int? id;
  final int? breadCount;
  final int cardBreadCount;

  /// کل چانهٔ ثبت‌شدهٔ همان روز.
  final int chaneCount;

  /// نان دستگاه بیشتر از کل چانهٔ روز است.
  final bool overChane;
  final int? diff;

  /// تومان.
  final int? charityAmount;

  /// تومان.
  final double? bakerPayout;
  final String? photoUrl;

  factory PosDeviceDay.fromJson(Map<String, dynamic> j) => PosDeviceDay(
        date: _date(j['report_date']) ?? DateTime.now(),
        status: '${j['status'] ?? 'missing'}',
        id: _intOrNull(j['id']),
        breadCount: _intOrNull(j['bread_count']),
        cardBreadCount: _int(j['card_bread_count']),
        chaneCount: _int(j['chane_count']),
        overChane: j['over_chane'] == true,
        diff: _intOrNull(j['diff']),
        charityAmount: _intOrNull(j['charity_amount']),
        bakerPayout:
            j['baker_payout'] == null ? null : _double(j['baker_payout']),
        photoUrl: j['photo_url'] as String?,
      );
}

/// گزارش مدیر: روزها و سه جمع بالای بخش.
class PosDeviceOverview {
  const PosDeviceOverview({
    required this.days,
    required this.currency,
    required this.totalDeviceBread,
    required this.totalBakerPayout,
    required this.lastFiveDaysCharity,
    required this.badDays,
  });

  final List<PosDeviceDay> days;
  final Currency currency;
  final int totalDeviceBread;

  /// تومان.
  final double totalBakerPayout;

  /// تومان.
  final int lastFiveDaysCharity;
  final int badDays;

  factory PosDeviceOverview.fromJson(Map<String, dynamic> j) {
    final s = (j['summary'] as Map?)?.cast<String, dynamic>() ?? const {};
    return PosDeviceOverview(
      days: [
        for (final d in (j['days'] as List? ?? const []))
          if (d is Map) PosDeviceDay.fromJson(d.cast<String, dynamic>()),
      ],
      currency: Currency.fromApi(j['currency'] as String?),
      totalDeviceBread: _int(s['total_device_bread']),
      totalBakerPayout: _double(s['total_baker_payout']),
      lastFiveDaysCharity: _int(s['last_5_days_charity_amount']),
      badDays: _int(s['missing_or_mismatch_days']),
    );
  }
}

/// هشدار یک‌خطی خانهٔ مدیر؛ وقتی همه‌چیز درست است سرور null می‌فرستد.
class PosDeviceAlert {
  const PosDeviceAlert({
    required this.status,
    required this.reportDate,
    required this.recordedCardBreadCount,
    this.deviceBreadCount,
    this.diff,
  });

  /// missing | mismatch
  final String status;
  final DateTime reportDate;
  final int recordedCardBreadCount;
  final int? deviceBreadCount;
  final int? diff;

  bool get isMismatch => status == 'mismatch';

  String get text {
    final day = JalaliFormat.date(reportDate);
    if (isMismatch) {
      final d = diff ?? 0;
      return persianDigits(
          'گزارش دستگاه $day با ثبت ما ${d.abs()} نان ${d > 0 ? 'بیشتر' : 'کمتر'} است');
    }
    return persianDigits('گزارش دستگاه $day هنوز ارسال نشده');
  }

  factory PosDeviceAlert.fromJson(Map<String, dynamic> j) => PosDeviceAlert(
        status: '${j['status'] ?? 'missing'}',
        reportDate: _date(j['report_date']) ?? DateTime.now(),
        recordedCardBreadCount: _int(j['recorded_card_bread_count']),
        deviceBreadCount: _intOrNull(j['device_bread_count']),
        diff: _intOrNull(j['diff']),
      );
}

/// نتیجهٔ خواندن خودکار عکس صفحهٔ دستگاه از سرور.
class PosPhotoParseResult {
  const PosPhotoParseResult({
    this.reportDate,
    this.breadCount,
    this.charityRial,
    this.charityToman,
    this.totalPaidRial,
    this.bakerPayoutRial,
    this.mathVerified = false,
    this.warning,
  });

  final DateTime? reportDate;
  final int? breadCount;
  final int? charityRial;
  final int? charityToman;
  final int? totalPaidRial;
  final int? bakerPayoutRial;
  final bool mathVerified;
  final String? warning;

  factory PosPhotoParseResult.fromJson(Map<String, dynamic> j) =>
      PosPhotoParseResult(
        reportDate: _date(j['report_date']),
        breadCount: _intOrNull(j['bread_count']),
        charityRial: _intOrNull(j['charity_rial']),
        charityToman: _intOrNull(j['charity_toman']),
        totalPaidRial: _intOrNull(j['total_paid_rial']),
        bakerPayoutRial: _intOrNull(j['baker_payout_rial']),
        mathVerified: j['math_verified'] == true,
        warning: j['warning'] as String?,
      );
}
