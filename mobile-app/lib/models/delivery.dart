/// «ثبت تحویل بار»: فروشنده دمِ در فقط مقدار را می‌نویسد و مدیر بعداً قیمت را.
///
/// هشدارها همین‌جا و بی‌صفحه حساب می‌شوند تا آزمون بدون گوشی اجرا شود؛
/// هیچ‌کدام جلوی ثبت را نمی‌گیرد.
library;

import '../utils/formatters.dart';

double _d(Object? v) => v is num ? v.toDouble() : double.tryParse('$v') ?? 0;
double? _dn(Object? v) => v == null ? null : _d(v);

/// عدد برای نمایش: بی‌صفر اضافه، با رقم فارسی، جداکنندهٔ هزارگان.
String faNumber(double value, {int decimals = 1}) {
  final rounded = double.parse(value.toStringAsFixed(decimals));
  final whole = rounded == rounded.roundToDouble();
  final text = whole ? rounded.toStringAsFixed(0) : rounded.toStringAsFixed(decimals);
  final parts = text.split('.');
  final buf = StringBuffer();
  final digits = parts[0].replaceAll('-', '');
  for (var i = 0; i < digits.length; i++) {
    if (i > 0 && (digits.length - i) % 3 == 0) buf.write('،');
    buf.write(digits[i]);
  }
  final sign = parts[0].startsWith('-') ? '-' : '';
  return persianDigits(
      parts.length > 1 ? '$sign$buf٫${parts[1]}' : '$sign$buf');
}

/// یک تحویل قبلی: «دیروز، ۱۰ کیسه».
class DeliveryMark {
  const DeliveryMark({required this.quantity, required this.dayLabel});

  factory DeliveryMark.fromJson(Map<String, dynamic> json) => DeliveryMark(
        quantity: _d(json['quantity']),
        dayLabel: json['date_display'] as String? ?? '',
      );

  final double quantity;
  final String dayLabel;
}

class DieselQuotaLine {
  const DieselQuotaLine(
      {required this.monthLabel,
      required this.deliveredLitres,
      required this.totalLitres});

  factory DieselQuotaLine.fromJson(Map<String, dynamic> json) =>
      DieselQuotaLine(
        monthLabel: json['month_label'] as String? ?? '',
        deliveredLitres: _d(json['delivered_litres']),
        totalLitres: _d(json['total_litres']),
      );

  final String monthLabel;
  final double deliveredLitres;
  final double totalLitres;
}

/// یک ردیف فرم: آرد، نمک، خمیرمایه (کیسه) یا گازوئیل (لیتر).
class DeliveryGood {
  const DeliveryGood({
    required this.key,
    required this.name,
    required this.unit,
    this.bagWeightKg = 0,
    this.stockBags,
    this.perDayBags,
    this.daysCover,
    this.last,
    this.usual,
    this.recent = const [],
    this.quota,
    this.docketMissing = 0,
    this.docketSample = 0,
  });

  factory DeliveryGood.fromJson(Map<String, dynamic> json) => DeliveryGood(
        key: json['key'] as String? ?? '',
        name: json['name'] as String? ?? '',
        unit: json['unit'] as String? ?? 'کیسه',
        bagWeightKg: _d(json['bag_weight_kg']),
        stockBags: _dn(json['stock_bags']),
        perDayBags: _dn(json['per_day_bags']),
        daysCover: _dn(json['days_cover']),
        last: json['last'] is Map<String, dynamic>
            ? DeliveryMark.fromJson(json['last'] as Map<String, dynamic>)
            : null,
        usual: _dn(json['usual']),
        recent: ((json['recent'] as List?) ?? const [])
            .cast<Map<String, dynamic>>()
            .map(DeliveryMark.fromJson)
            .toList(),
        quota: json['quota'] is Map<String, dynamic>
            ? DieselQuotaLine.fromJson(json['quota'] as Map<String, dynamic>)
            : null,
        docketMissing: (json['docket_missing'] as num?)?.toInt() ?? 0,
        docketSample: (json['docket_sample'] as num?)?.toInt() ?? 0,
      );

  final String key;
  final String name;
  final String unit;
  final double bagWeightKg;
  final double? stockBags;
  final double? perDayBags;
  final double? daysCover;
  final DeliveryMark? last;
  final double? usual;
  final List<DeliveryMark> recent;
  final DieselQuotaLine? quota;
  final int docketMissing;
  final int docketSample;

  bool get isDiesel => key == 'diesel';

  String get subtitle => isDiesel
      ? 'لیتر'
      : bagWeightKg > 0
          ? 'کیسه ${faNumber(bagWeightKg, decimals: 0)} کیلویی'
          : 'کیسه';

  /// زیر ردیف: موجودی و چند روز، یا سهمیهٔ گازوئیل. برآورد باک عمداً نیست.
  String? get standing {
    if (isDiesel) {
      final q = quota;
      if (q == null) return null;
      return '${q.monthLabel}: ${faNumber(q.deliveredLitres, decimals: 0)} از ${faNumber(q.totalLitres, decimals: 0)} لیتر سهمیه';
    }
    final stock = stockBags;
    if (stock == null) return null;
    final days = daysCover;
    return days == null
        ? 'موجودی: ${faNumber(stock)} کیسه'
        : 'موجودی: ${faNumber(stock)} کیسه · کافی برای ${faNumber(days, decimals: 0)} روز';
  }
}

class DeliveryOptions {
  const DeliveryOptions(
      {required this.dateDisplay,
      required this.receiverName,
      required this.goods});

  factory DeliveryOptions.fromJson(Map<String, dynamic> json) {
    final goods = ((json['goods'] as List?) ?? const [])
        .cast<Map<String, dynamic>>()
        .map(DeliveryGood.fromJson)
        .toList();
    final diesel = json['diesel'] as Map<String, dynamic>?;
    // ترتیب طرح: آرد، گازوئیل، نمک، خمیرمایه.
    final ordered = <DeliveryGood>[
      ...goods.where((g) => g.key == 'flour'),
      if (diesel != null) DeliveryGood.fromJson(diesel),
      ...goods.where((g) => g.key != 'flour'),
    ];
    return DeliveryOptions(
      dateDisplay: json['date_display'] as String? ?? '',
      receiverName:
          (json['receiver'] as Map<String, dynamic>?)?['name'] as String? ?? '',
      goods: ordered,
    );
  }

  final String dateDisplay;
  final String receiverName;
  final List<DeliveryGood> goods;
}

enum CheckTone { ok, warn, note }

/// یک نکته زیر ردیف. فقط «warn» تأیید می‌خواهد و آن هم جلوی ثبت را نمی‌گیرد.
class DeliveryCheck {
  const DeliveryCheck(this.kind, this.tone, this.text);
  final String kind;
  final CheckTone tone;
  final String text;
}

/// نکته‌های یک ردیف برای مقداری که نوشته شده.
List<DeliveryCheck> deliveryChecks(DeliveryGood good, double quantity,
    {String docket = ''}) {
  if (quantity <= 0) return const [];
  final checks = <DeliveryCheck>[];
  final unit = good.unit;

  // بعد از این تحویل.
  String? after;
  if (good.isDiesel) {
    final q = good.quota;
    if (q != null) {
      after =
          'بعد از این: ${faNumber(q.deliveredLitres + quantity, decimals: 0)} از ${faNumber(q.totalLitres, decimals: 0)} لیتر سهمیه.';
    }
  } else if (good.stockBags != null) {
    final bags = good.stockBags! + quantity;
    final perDay = good.perDayBags;
    after = perDay != null && perDay > 0
        ? 'بعد از این: ${faNumber(bags)} کیسه ≈ ${faNumber(bags / perDay, decimals: 0)} روز'
        : 'بعد از این: ${faNumber(bags)} کیسه';
  }

  final usual = good.usual;
  if (usual != null && usual > 0) {
    final ratio = quantity / usual;
    final usualText = 'معمولاً ${faNumber(usual, decimals: 0)} $unit';
    if (ratio >= 2) {
      checks.add(DeliveryCheck(
          'unusual',
          CheckTone.warn,
          'حدود ${faNumber(ratio)} برابر معمول ($usualText). درست است؟'
          '${after == null ? '' : ' $after'}'));
    } else if (ratio <= 0.4) {
      checks.add(DeliveryCheck(
          'unusual',
          CheckTone.warn,
          'کمتر از معمول ($usualText). درست است؟'
          '${after == null ? '' : ' $after'}'));
    } else {
      checks.add(DeliveryCheck('usual', CheckTone.ok,
          'مثل تحویل‌های معمول ($usualText).${after == null ? '' : ' $after'}'));
    }
  } else if (after != null) {
    checks.add(DeliveryCheck('after', CheckTone.ok, after));
  }

  if (good.recent.isNotEmpty) {
    final r = good.recent.first;
    checks.add(DeliveryCheck(
        'duplicate',
        CheckTone.warn,
        '${r.dayLabel} هم ${faNumber(r.quantity)} $unit ${good.name} ثبت شده. دوباره رسیده؟'));
  }

  if (good.isDiesel && docket.trim().isEmpty) {
    checks.add(const DeliveryCheck('docket', CheckTone.note,
        'شمارهٔ حواله خالی است؛ بعداً هم می‌شود نوشت.'));
  }

  return checks;
}

/// یک ردیف «تحویل‌های بار».
class DeliveryRow {
  const DeliveryRow({
    required this.type,
    required this.id,
    required this.itemKey,
    required this.name,
    required this.quantityDisplay,
    required this.unit,
    required this.date,
    required this.dayLabel,
    required this.who,
    required this.status,
    required this.statusLabel,
    this.time,
    this.amountFormatted,
  });

  factory DeliveryRow.fromJson(Map<String, dynamic> json) => DeliveryRow(
        type: json['type'] as String? ?? '',
        id: (json['id'] as num?)?.toInt() ?? 0,
        itemKey: json['item_key'] as String? ?? '',
        name: json['name'] as String? ?? '',
        quantityDisplay: json['quantity_display'] as String? ?? '',
        unit: json['unit'] as String? ?? '',
        date: json['date'] as String? ?? '',
        dayLabel: json['day_label'] as String? ?? '',
        who: json['who'] as String? ?? '',
        status: json['status'] as String? ?? '',
        statusLabel: json['status_label'] as String? ?? '',
        time: json['time'] as String?,
        amountFormatted: json['amount_formatted'] as String?,
      );

  final String type;
  final int id;
  final String itemKey;
  final String name;
  final String quantityDisplay;
  final String unit;
  final String date;
  final String dayLabel;
  final String who;
  final String status;
  final String statusLabel;
  final String? time;
  final String? amountFormatted;

  bool get pricePending => status == 'pending';
}

class DeliveryHistory {
  const DeliveryHistory(
      {required this.rows, required this.pendingCount, required this.showsMoney});

  factory DeliveryHistory.fromJson(Map<String, dynamic> json) => DeliveryHistory(
        rows: ((json['rows'] as List?) ?? const [])
            .cast<Map<String, dynamic>>()
            .map(DeliveryRow.fromJson)
            .toList(),
        pendingCount: (json['pending_count'] as num?)?.toInt() ?? 0,
        showsMoney: json['shows_money'] as bool? ?? false,
      );

  final List<DeliveryRow> rows;
  final int pendingCount;
  final bool showsMoney;
}

// ---------------------------------------------------------------- تکمیل

class PendingLine {
  const PendingLine({
    required this.id,
    required this.itemKey,
    required this.name,
    required this.bags,
    required this.quantityKg,
    this.usualSupplierId,
    this.usualCount,
    this.usualOf,
    this.lastPricePerBag,
    this.lastPriceDay,
  });

  factory PendingLine.fromJson(Map<String, dynamic> json) {
    final usual = json['usual_supplier_count'] as Map<String, dynamic>?;
    return PendingLine(
      id: (json['id'] as num).toInt(),
      itemKey: json['item_key'] as String? ?? '',
      name: json['name'] as String? ?? '',
      bags: _d(json['bags']),
      quantityKg: _d(json['quantity_kg']),
      usualSupplierId: (usual?['supplier_id'] as num?)?.toInt(),
      usualCount: (usual?['count'] as num?)?.toInt(),
      usualOf: (usual?['of'] as num?)?.toInt(),
      lastPricePerBag: _dn(json['last_price_per_bag']),
      lastPriceDay: json['last_price_day'] as String?,
    );
  }

  final int id;
  final String itemKey;
  final String name;
  final double bags;
  final double quantityKg;
  final int? usualSupplierId;
  final int? usualCount;
  final int? usualOf;
  final double? lastPricePerBag;
  final String? lastPriceDay;
}

class PendingPurchase {
  const PendingPurchase({
    required this.id,
    required this.dayLabel,
    required this.lines,
    this.receiver,
    this.supplierId,
  });

  factory PendingPurchase.fromJson(Map<String, dynamic> json) => PendingPurchase(
        id: (json['id'] as num).toInt(),
        dayLabel: json['day_label'] as String? ?? '',
        receiver: json['receiver'] as String?,
        supplierId: (json['supplier_id'] as num?)?.toInt(),
        lines: ((json['lines'] as List?) ?? const [])
            .cast<Map<String, dynamic>>()
            .map(PendingLine.fromJson)
            .toList(),
      );

  final int id;
  final String dayLabel;
  final String? receiver;
  final int? supplierId;
  final List<PendingLine> lines;
}

class PendingDiesel {
  const PendingDiesel(
      {required this.id,
      required this.dayLabel,
      required this.litres,
      this.receiver,
      this.docketNumber});

  factory PendingDiesel.fromJson(Map<String, dynamic> json) => PendingDiesel(
        id: (json['id'] as num).toInt(),
        dayLabel: json['day_label'] as String? ?? '',
        litres: _d(json['litres']),
        receiver: json['receiver'] as String?,
        docketNumber: json['docket_number'] as String?,
      );

  final int id;
  final String dayLabel;
  final double litres;
  final String? receiver;
  final String? docketNumber;
}

class PendingDeliveries {
  const PendingDeliveries({
    required this.purchases,
    required this.diesel,
    required this.suppliers,
    required this.currencyLabel,
    this.quota,
  });

  factory PendingDeliveries.fromJson(Map<String, dynamic> json) =>
      PendingDeliveries(
        purchases: ((json['purchases'] as List?) ?? const [])
            .cast<Map<String, dynamic>>()
            .map(PendingPurchase.fromJson)
            .toList(),
        diesel: ((json['diesel'] as List?) ?? const [])
            .cast<Map<String, dynamic>>()
            .map(PendingDiesel.fromJson)
            .toList(),
        suppliers: [
          for (final s in ((json['suppliers'] as List?) ?? const [])
              .cast<Map<String, dynamic>>())
            (id: (s['id'] as num).toInt(), name: s['name'] as String? ?? ''),
        ],
        currencyLabel: json['currency_label'] as String? ?? '',
        quota: json['quota'] is Map<String, dynamic>
            ? DieselQuotaLine.fromJson(json['quota'] as Map<String, dynamic>)
            : null,
      );

  final List<PendingPurchase> purchases;
  final List<PendingDiesel> diesel;
  final List<({int id, String name})> suppliers;
  final String currencyLabel;
  final DieselQuotaLine? quota;

  bool get isEmpty => purchases.isEmpty && diesel.isEmpty;
  String? get receiver => purchases.firstOrNull?.receiver ?? diesel.firstOrNull?.receiver;
}
