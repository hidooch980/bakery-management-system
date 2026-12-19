import 'pos_device_report.dart';
import '../utils/formatters.dart';

/// خانهٔ مدیر (طرح ۴) همان‌طور که سرور می‌سازد؛ پنل هم همین را می‌کشد.
class OwnerHome {
  const OwnerHome({
    required this.title,
    required this.todayLabel,
    required this.date,
    required this.figures,
    required this.path,
    required this.tasks,
    required this.emptyTasks,
    required this.currency,
    this.settlement,
    this.staffRequests = const OwnerStaffRequests(),
    this.posDeviceAlert,
    this.attendance,
    this.queue,
  });

  final String title;
  final String todayLabel;
  final String date;
  final List<OwnerFigure> figures;
  final OwnerPath path;
  final List<OwnerTask> tasks;
  final String emptyTasks;
  final Currency currency;

  /// درخواست تسویهٔ منتظر فروشنده (برای سازگاری نسخه‌های پیشین).
  final OwnerSettlement? settlement;

  /// همهٔ درخواست‌های در انتظار کارکنان (مساعده، تسویه، دستمزد، جریمه).
  final OwnerStaffRequests staffRequests;

  /// هشدار گزارش دستگاه کارتخوان؛ null وقتی آمده و با ثبت ما می‌خواند.
  final PosDeviceAlert? posDeviceAlert;

  /// حضور امروز در برابر کارکنان فعال؛ وقتی سرور نفرستد، null.
  final OwnerAttendance? attendance;

  /// صف کاریِ در انتظار؛ در صفحه فقط وقتی پر است نشان داده می‌شود.
  final OwnerQueue? queue;

  factory OwnerHome.fromJson(Map<String, dynamic> json) => OwnerHome(
        title: json['title'] as String? ?? 'خانه مدیر',
        todayLabel: json['today_label'] as String? ?? 'امروز',
        date: json['date'] as String? ?? '',
        figures: [
          for (final f in (json['figures'] as List? ?? const []))
            OwnerFigure.fromJson(f as Map<String, dynamic>)
        ],
        path: OwnerPath.fromJson(
            (json['path'] as Map?)?.cast<String, dynamic>() ?? const {}),
        tasks: [
          for (final t in (json['tasks'] as List? ?? const []))
            OwnerTask.fromJson(t as Map<String, dynamic>)
        ].take(3).toList(),
        emptyTasks: json['empty_tasks'] as String? ?? 'امروز کاری لازم نیست',
        currency: Currency.fromApi(json['currency'] as String?),
        settlement: json['settlement'] is Map
            ? OwnerSettlement.fromJson(
                (json['settlement'] as Map).cast<String, dynamic>())
            : null,
        staffRequests: json['staff_requests'] is Map
            ? OwnerStaffRequests.fromJson(
                (json['staff_requests'] as Map).cast<String, dynamic>())
            : const OwnerStaffRequests(),
        posDeviceAlert: json['pos_device_alert'] is Map
            ? PosDeviceAlert.fromJson(
                (json['pos_device_alert'] as Map).cast<String, dynamic>())
            : null,
        attendance: json['attendance'] is Map
            ? OwnerAttendance.fromJson(
                (json['attendance'] as Map).cast<String, dynamic>())
            : null,
        queue: json['queue'] is Map
            ? OwnerQueue.fromJson(
                (json['queue'] as Map).cast<String, dynamic>())
            : null,
      );
}

class OwnerAttendance {
  const OwnerAttendance({required this.present, required this.active});

  final int present;
  final int active;

  factory OwnerAttendance.fromJson(Map<String, dynamic> json) =>
      OwnerAttendance(
        present: (json['present'] as num?)?.toInt() ?? 0,
        active: (json['active'] as num?)?.toInt() ?? 0,
      );
}

class OwnerQueue {
  const OwnerQueue({required this.pendingDough, required this.pendingChane});

  final int pendingDough;
  final int pendingChane;

  bool get isEmpty => pendingDough <= 0 && pendingChane <= 0;

  factory OwnerQueue.fromJson(Map<String, dynamic> json) => OwnerQueue(
        pendingDough: (json['pending_dough'] as num?)?.toInt() ?? 0,
        pendingChane: (json['pending_chane'] as num?)?.toInt() ?? 0,
      );
}

/// یک درخواست تسویه: نام فروشنده، مبلغ و راه تحویل. تأیید و رد همان
/// مسیرهای قبلی‌اند؛ اینجا فقط کارت و مرحلهٔ تأیید است.
class OwnerSettlement {
  const OwnerSettlement({
    required this.id,
    required this.seller,
    required this.kindLabel,
    required this.value,
    required this.unit,
    required this.timeLabel,
    this.paidCash,
    this.paidCard,
    required this.balanceAfter,
    this.note,
    this.others = 0,
    required this.confirmText,
  });

  final int id;
  final String seller;
  final String kindLabel;

  /// مبلغ با رقم فارسی، به واحد نانوایی ([unit]).
  final String value;
  final String unit;
  final String timeLabel;
  final String? paidCash;
  final String? paidCard;
  final String balanceAfter;
  final String? note;
  final int others;
  final String confirmText;

  factory OwnerSettlement.fromJson(Map<String, dynamic> json) =>
      OwnerSettlement(
        id: (json['id'] as num).toInt(),
        seller: json['seller'] as String? ?? '',
        kindLabel: json['kind_label'] as String? ?? '',
        value: json['value'] as String? ?? '',
        unit: json['unit'] as String? ?? '',
        timeLabel: json['time_label'] as String? ?? '',
        paidCash: json['paid_cash'] as String?,
        paidCard: json['paid_card'] as String?,
        balanceAfter: json['balance_after'] as String? ?? '',
        note: json['note'] as String?,
        others: (json['others'] as num?)?.toInt() ?? 0,
        confirmText: json['confirm_text'] as String? ?? '',
      );
}

class OwnerFigure {
  const OwnerFigure(
      {required this.key,
      required this.label,
      required this.amount,
      this.tone});

  final String key;
  final String label;

  /// تومانِ ذخیره‌شده؛ نمایش با MoneyFormat و واحد نانوایی است.
  final num amount;
  final String? tone;

  factory OwnerFigure.fromJson(Map<String, dynamic> json) => OwnerFigure(
        key: json['key'] as String? ?? '',
        label: json['label'] as String? ?? '',
        amount: json['amount'] as num? ?? 0,
        tone: json['tone'] as String?,
      );
}

/// یک تکه از جمله؛ tone رنگش را می‌گوید (good، warn، bad یا هیچ).
class SentencePart {
  const SentencePart(this.text, this.tone);
  final String text;
  final String? tone;
}

class PathStep {
  const PathStep(
      {required this.key,
      required this.label,
      required this.value,
      this.unit,
      this.note,
      this.tone});

  final String key;
  final String label;
  final String value;
  final String? unit;
  final String? note;
  final String? tone;

  factory PathStep.fromJson(Map<String, dynamic> json) => PathStep(
        key: json['key'] as String? ?? '',
        label: json['label'] as String? ?? '',
        value: json['value'] as String? ?? '',
        unit: json['unit'] as String?,
        note: json['note'] as String?,
        tone: json['tone'] as String?,
      );
}

class OwnerPath {
  const OwnerPath(
      {required this.hasData,
      this.date,
      required this.sentence,
      required this.steps,
      this.trend,
      this.trendLines = const []});

  final bool hasData;

  /// روزی که مسیر نشان می‌دهد؛ بعد از تعطیلی، آخرین روز کاری.
  final String? date;
  final List<SentencePart> sentence;
  final List<PathStep> steps;
  final String? trend;

  /// «بازده ماهانه: …» و «کسری روزانه: …»، هر کدام یک خط.
  final List<String> trendLines;

  factory OwnerPath.fromJson(Map<String, dynamic> json) {
    final sentence = (json['sentence'] as Map?)?.cast<String, dynamic>();
    return OwnerPath(
      hasData: json['has_data'] as bool? ?? false,
      date: json['date'] as String?,
      sentence: [
        for (final p in (sentence?['parts'] as List? ?? const []))
          SentencePart(
              (p as Map)['text'] as String? ?? '', p['tone'] as String?)
      ],
      steps: [
        for (final s in (json['steps'] as List? ?? const []))
          PathStep.fromJson(s as Map<String, dynamic>)
      ],
      trend: (json['trend'] as Map?)?['text'] as String?,
      trendLines: [
        for (final l
            in ((json['trend'] as Map?)?['lines'] as List? ?? const []))
          if (l is String) l
      ],
    );
  }
}

/// جایی که دکمهٔ یک کار در اپ باز می‌کند: یک گزارش موجود یا یک تب.
class TaskTarget {
  const TaskTarget(
      {required this.type, required this.key, required this.title});
  final String type;
  final String key;
  final String title;
}

class OwnerTask {
  const OwnerTask(
      {required this.key,
      required this.title,
      this.detail,
      required this.action,
      required this.tone,
      required this.target});

  final String key;
  final String title;
  final String? detail;
  final String action;
  final String tone;
  final TaskTarget target;

  factory OwnerTask.fromJson(Map<String, dynamic> json) {
    final app = (json['app'] as Map?)?.cast<String, dynamic>() ?? const {};
    return OwnerTask(
      key: json['key'] as String? ?? '',
      title: json['title'] as String? ?? '',
      detail: json['detail'] as String?,
      action: json['action'] as String? ?? '',
      tone: json['tone'] as String? ?? 'warn',
      target: TaskTarget(
          type: app['type'] as String? ?? 'tab',
          key: app['key'] as String? ?? '',
          title: app['title'] as String? ?? ''),
    );
  }
}


/// مجموعهٔ درخواست‌های در انتظار کارکنان در صفحهٔ خانه مدیر.
class OwnerStaffRequests {
  const OwnerStaffRequests({
    this.total = 0,
    this.items = const [],
  });

  final int total;
  final List<OwnerStaffRequest> items;

  bool get isEmpty => items.isEmpty;
  bool get isNotEmpty => items.isNotEmpty;

  factory OwnerStaffRequests.fromJson(Map<String, dynamic> json) {
    final raw = (json['items'] as List?) ?? const [];
    final items = [
      for (final item in raw)
        if (item is Map)
          OwnerStaffRequest.fromJson(item.cast<String, dynamic>())
    ];
    return OwnerStaffRequests(
      total: (json['total'] as num?)?.toInt() ?? items.length,
      items: items,
    );
  }
}

/// یک ردیف در کارت «درخواست‌های کارکنان» صفحهٔ خانه.
class OwnerStaffRequest {
  const OwnerStaffRequest({
    required this.type,
    required this.typeLabel,
    required this.id,
    required this.title,
    required this.amountLabel,
    required this.subtitle,
    required this.primaryActionLabel,
    this.userId,
    this.amount,
    this.note,
    this.timeLabel = '',
    this.meta = const {},
  });

  /// یکی از advance، settlement، salary_payment یا penalty.
  final String type;
  final String typeLabel;
  final int id;
  final int? userId;
  final String title;
  final num? amount;

  /// مبلغ با رقم فارسی و جداکنندهٔ هزارگان فارسی «٬» (یا برچسب ماه برای دستمزد).
  final String amountLabel;
  final String subtitle;
  final String? note;
  final String timeLabel;
  final String primaryActionLabel;
  final Map<String, dynamic> meta;

  /// تبدیل به ساختار [OwnerSettlement] برای باز کردن شیت تأیید/رد تسویه.
  OwnerSettlement toSettlement() => OwnerSettlement(
        id: id,
        seller: title,
        kindLabel: meta['kind_label'] as String? ?? 'تحویل نقدی',
        value: _persianGrouping(meta['value'] as String? ?? ''),
        unit: meta['unit'] as String? ?? 'ریال',
        timeLabel: timeLabel,
        paidCash: meta['paid_cash'] as String?,
        paidCard: meta['paid_card'] as String?,
        balanceAfter: _persianGrouping(meta['balance_after'] as String? ?? ''),
        note: note,
        confirmText: meta['confirm_text'] as String? ?? '',
      );

  static String _persianGrouping(String value) =>
      persianDigits(value).replaceAll(',', '٬').replaceAll('،', '٬');

  factory OwnerStaffRequest.fromJson(Map<String, dynamic> json) =>
      OwnerStaffRequest(
        type: json['type'] as String? ?? '',
        typeLabel: json['type_label'] as String? ?? '',
        id: (json['id'] as num).toInt(),
        userId: (json['user_id'] as num?)?.toInt(),
        title: json['title'] as String? ?? '',
        amount: json['amount'] as num?,
        amountLabel: _persianGrouping(json['amount_label'] as String? ?? ''),
        subtitle: _persianGrouping(json['subtitle'] as String? ?? ''),
        note: json['note'] as String?,
        timeLabel: persianDigits(json['time_label'] as String? ?? ''),
        primaryActionLabel: json['primary_action_label'] as String? ?? 'تأیید',
        meta: (json['meta'] as Map?)?.cast<String, dynamic>() ?? const {},
      );
}
