import '../utils/formatters.dart';

/// وضعیت خاموشی برق یک منطقه (مثلاً شهر هیدوچ یا شهر سیب).
class PowerOutageArea {
  const PowerOutageArea({
    required this.areaKey,
    required this.areaName,
    required this.billId,
    required this.status,
    required this.outageDate,
    required this.startTime,
    required this.endTime,
    required this.reason,
    required this.source,
    required this.checkedAtRaw,
    required this.isToday,
    this.tomorrow = const [],
    this.syncError,
    this.billInAccount,
  });

  final String areaKey;
  final String areaName;
  final String? billId;
  final String status; // unknown | normal | scheduled
  final String? outageDate;
  final String? startTime; // HH:MM
  final String? endTime; // HH:MM
  final String? reason;
  final String source; // manual | bargheman
  final String? checkedAtRaw;
  final bool isToday;
  final List<PowerOutageWindow> tomorrow;
  /// دلیل دقیق به‌روزنشدن همین منطقه؛ null یعنی آخرین استعلام موفق بوده.
  final String? syncError;
  final bool? billInAccount;

  factory PowerOutageArea.fromJson(Map<String, dynamic> json) {
    return PowerOutageArea(
      areaKey: (json['area_key'] ?? '').toString(),
      areaName: (json['area_name'] ?? '').toString(),
      billId: json['bill_id']?.toString(),
      status: (json['status'] ?? 'unknown').toString(),
      outageDate: json['outage_date']?.toString(),
      startTime: json['start_time']?.toString(),
      endTime: json['end_time']?.toString(),
      reason: json['reason']?.toString(),
      source: (json['source'] ?? 'manual').toString(),
      checkedAtRaw: json['checked_at']?.toString(),
      isToday: json['is_today'] == true,
      syncError: (json['sync_error'] as String?)?.trim().isEmpty == true
          ? null
          : json['sync_error']?.toString(),
      billInAccount: json['bill_in_account'] as bool?,
      tomorrow: ((json['tomorrow'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => PowerOutageWindow.fromJson(e.cast<String, dynamic>()))
          .toList(),
    );
  }

  /// بازهٔ زمانی به ارقام فارسی؛ مانند «۱۴:۰۰ تا ۱۶:۰۰».
  String? get timeRangeLabel {
    if (startTime == null || endTime == null) return null;
    return persianDigits('$startTime تا $endTime');
  }

  /// تبدیل HH:MM به دقیقه از نیمه‌شب.
  static int? _toMinutes(String? hhmm) {
    if (hhmm == null) return null;
    final parts = hhmm.split(':');
    if (parts.length != 2) return null;
    final h = int.tryParse(parts[0]);
    final m = int.tryParse(parts[1]);
    if (h == null || m == null || h < 0 || h > 23 || m < 0 || m > 59) {
      return null;
    }
    return h * 60 + m;
  }

  /// متن شمارش معکوس زنده نسبت به ساعت فعلی تهران.
  String? countdownLabel(int nowMinutesOfDay) {
    if (!isToday) return null;
    final startMin = _toMinutes(startTime);
    final endMin = _toMinutes(endTime);
    if (startMin == null || endMin == null) return null;

    if (nowMinutesOfDay >= endMin) {
      return 'پایان یافته';
    }
    if (nowMinutesOfDay >= startMin) {
      return 'در حال خاموشی';
    }

    final diff = startMin - nowMinutesOfDay;
    final hours = diff ~/ 60;
    final mins = diff % 60;
    if (hours > 0 && mins > 0) {
      return persianDigits('$hours ساعت و $mins دقیقه دیگر');
    }
    if (hours > 0) {
      return persianDigits('$hours ساعت دیگر');
    }
    return persianDigits('$mins دقیقه دیگر');
  }

  /// آیا خاموشی این منطقه همین الان در جریان است؟
  bool isOngoing(int nowMinutesOfDay) {
    if (!isToday) return false;
    final startMin = _toMinutes(startTime);
    final endMin = _toMinutes(endTime);
    if (startMin == null || endMin == null) return false;
    return nowMinutesOfDay >= startMin && nowMinutesOfDay < endMin;
  }

  /// آیا خاموشی امروز این منطقه به پایان رسیده است؟
  bool isFinished(int nowMinutesOfDay) {
    if (!isToday) return false;
    final endMin = _toMinutes(endTime);
    if (endMin == null) return false;
    return nowMinutesOfDay >= endMin;
  }
}

/// نمای کلی وضعیت خاموشی برق همهٔ مناطق نانوایی.
class PowerOutageOverview {
  PowerOutageOverview({
    required this.areas,
    required this.hasOutageToday,
    required this.allNormalToday,
    required this.lastCheckedAtRaw,
    required this.serverNowRaw,
    this.nextCheckAtRaw,
    this.isStale = false,
    this.connected = false,
    this.planningHint,
    DateTime? fetchedAtLocal,
  }) : fetchedAtLocal = fetchedAtLocal ?? DateTime.now();

  final List<PowerOutageArea> areas;
  final bool hasOutageToday;
  final bool allNormalToday;
  final String? lastCheckedAtRaw;
  final String? serverNowRaw;
  final String? nextCheckAtRaw;
  final bool isStale;
  final bool connected;
  final String? planningHint;
  final DateTime fetchedAtLocal;

  factory PowerOutageOverview.fromJson(Map<String, dynamic> json) {
    final rawAreas = (json['areas'] as List?) ?? const [];
    return PowerOutageOverview(
      areas: rawAreas
          .whereType<Map>()
          .map((e) => PowerOutageArea.fromJson(e.cast<String, dynamic>()))
          .toList(),
      hasOutageToday: json['has_outage_today'] == true,
      allNormalToday: json['all_normal_today'] == true,
      lastCheckedAtRaw: json['last_checked_at']?.toString(),
      serverNowRaw: json['server_now']?.toString(),
      nextCheckAtRaw: json['next_check_at']?.toString(),
      isStale: json['is_stale'] == true,
      connected: (json['connection'] as Map?)?['connected'] == true,
      planningHint: json['planning_hint']?.toString(),
    );
  }

  /// ساعت آخرین بررسی به وقت تهران (ارقام فارسی)، مثلاً «۱۳:۰۰».
  String? get lastCheckedTimeLabel {
    final hhmm = _extractIsoTime(lastCheckedAtRaw);
    if (hhmm == null) return null;
    return persianDigits(hhmm);
  }

  /// ساعت چک خودکار بعدی (هر ساعت سرِ ساعت) به وقت تهران.
  String? get nextCheckTimeLabel {
    final hhmm = _extractIsoTime(nextCheckAtRaw);
    if (hhmm == null) return null;
    return persianDigits(hhmm);
  }

  /// دقیقهٔ فعلی روز به وقت تهران با استفاده از زمان سرور + گذر زمان محلی.
  int currentTehranMinutesOfDay([DateTime? nowOverride]) {
    if (nowOverride != null) {
      return nowOverride.hour * 60 + nowOverride.minute;
    }
    final serverHm = _extractIsoTime(serverNowRaw);
    if (serverHm != null) {
      final parts = serverHm.split(':');
      final baseMinutes = int.parse(parts[0]) * 60 + int.parse(parts[1]);
      final elapsedMinutes =
          DateTime.now().difference(fetchedAtLocal).inMinutes;
      final total = (baseMinutes + (elapsedMinutes < 0 ? 0 : elapsedMinutes));
      return total % (24 * 60);
    }
    final now = DateTime.now();
    return now.hour * 60 + now.minute;
  }

  static String? _extractIsoTime(String? iso) {
    if (iso == null || iso.isEmpty) return null;
    final match = RegExp(r'T(\d{2}:\d{2})').firstMatch(iso);
    return match?.group(1);
  }
}

/// نتیجهٔ درخواست تازه‌سازی خودکار از سامانه «برق من».
class PowerOutageRefreshResult {
  const PowerOutageRefreshResult({
    required this.overview,
    required this.refreshed,
    required this.message,
  });

  final PowerOutageOverview overview;
  final bool refreshed;
  final String message;

  factory PowerOutageRefreshResult.fromJson(Map<String, dynamic> body) {
    final data = (body['data'] as Map?)?.cast<String, dynamic>() ?? const {};
    return PowerOutageRefreshResult(
      overview: PowerOutageOverview.fromJson(data),
      refreshed: body['refreshed'] == true,
      message: (body['message'] ?? '').toString(),
    );
  }
}


/// یک بازهٔ خاموشی برنامه‌ریزی‌شدهٔ یک روز.
class PowerOutageWindow {
  const PowerOutageWindow({
    required this.date,
    required this.startTime,
    required this.endTime,
    this.reason,
  });

  final String date;
  final String startTime;
  final String endTime;
  final String? reason;

  factory PowerOutageWindow.fromJson(Map<String, dynamic> json) {
    return PowerOutageWindow(
      date: (json['date'] ?? '').toString(),
      startTime: (json['start_time'] ?? '').toString(),
      endTime: (json['end_time'] ?? '').toString(),
      reason: json['reason']?.toString(),
    );
  }

  String get timeRangeLabel => persianDigits('$startTime تا $endTime');
}
