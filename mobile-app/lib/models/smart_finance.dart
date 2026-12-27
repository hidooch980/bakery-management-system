// مدل‌های قرارداد موج هوشمند/مالی (۵٫۵۶):
// GET /smart/overview، GET /finance/pnl، POST /finance/simulate،
// GET /sellers/performance.
//
// خواندن دفاعی است: سرور ممکن است عدد را رشته بفرستد و فیلد اختیاری را
// نفرستد؛ نبودن فیلد نباید صفحه را بیندازد، فقط همان رقم خالی می‌ماند.

double? _numOrNull(Object? v) {
  if (v == null) return null;
  if (v is num) return v.toDouble();
  return double.tryParse('$v'.replaceAll(',', ''));
}

double _num(Object? v) => _numOrNull(v) ?? 0;
int _int(Object? v) => _num(v).round();
String _str(Object? v) => v == null ? '' : '$v';

Map<String, dynamic> _map(Object? v) =>
    v is Map ? v.cast<String, dynamic>() : const {};

class SmartForecast {
  const SmartForecast({
    this.breadCount,
    this.doughKg,
    this.confidence,
    this.basis,
  });

  final int? breadCount;
  final double? doughKg;

  /// ۰ تا ۱ یا ۰ تا ۱۰۰؛ هر دو شکل پذیرفته می‌شود.
  final double? confidence;
  final String? basis;

  double? get confidencePercent {
    final c = confidence;
    if (c == null) return null;
    return c <= 1 ? c * 100 : c;
  }

  factory SmartForecast.fromJson(Map<String, dynamic> j) => SmartForecast(
        breadCount: j['bread_count'] == null ? null : _int(j['bread_count']),
        doughKg: _numOrNull(j['dough_kg']),
        confidence: _numOrNull(j['confidence']),
        basis: j['basis'] as String?,
      );
}

class SmartAlert {
  const SmartAlert(
      {required this.type, required this.level, required this.message});

  final String type;

  /// info | warning | danger (هر مقدار دیگری خنثی خوانده می‌شود)
  final String level;
  final String message;

  bool get isDanger =>
      level == 'danger' || level == 'critical' || level == 'high';
  bool get isWarning =>
      level == 'warning' || level == 'warn' || level == 'medium';

  factory SmartAlert.fromJson(Map<String, dynamic> j) => SmartAlert(
        type: _str(j['type']),
        level: _str(j['level']).toLowerCase(),
        message: _str(j['message']),
      );
}

class SmartOverview {
  const SmartOverview({
    this.forecastTomorrow,
    this.alerts = const [],
    this.shiftSuggestion,
    this.managerSummary,
  });

  final SmartForecast? forecastTomorrow;
  final List<SmartAlert> alerts;
  final String? shiftSuggestion;
  final String? managerSummary;

  bool get isEmpty =>
      forecastTomorrow == null &&
      alerts.isEmpty &&
      (shiftSuggestion == null || shiftSuggestion!.isEmpty) &&
      (managerSummary == null || managerSummary!.isEmpty);

  factory SmartOverview.fromJson(Map<String, dynamic> j) => SmartOverview(
        forecastTomorrow: j['forecast_tomorrow'] is Map
            ? SmartForecast.fromJson(_map(j['forecast_tomorrow']))
            : null,
        alerts: [
          for (final a in (j['alerts'] as List? ?? const []))
            if (a is Map) SmartAlert.fromJson(a.cast<String, dynamic>()),
        ].where((a) => a.message.isNotEmpty).toList(),
        shiftSuggestion: j['shift_suggestion'] is Map
            ? _str(_map(j['shift_suggestion'])['message'])
            : j['shift_suggestion'] as String?,
        managerSummary: j['manager_summary'] is Map
            ? _str(_map(j['manager_summary'])['message'])
            : j['manager_summary'] as String?,
      );
}

/// سود و زیان یک دوره؛ همهٔ مبلغ‌ها تومان (واحد ذخیره).
class FinancePnl {
  const FinancePnl({
    required this.period,
    this.revenue = 0,
    this.expenses = 0,
    this.net = 0,
    this.breadCount = 0,
    this.costPerBread,
    this.flourBagsUsed,
    this.profitPerFlourBag,
    this.comparison,
    this.customerDebt,
    this.budgetUsedPercent,
  });

  /// day | week | month
  final String period;
  final double revenue;
  final double expenses;
  final double net;
  final int breadCount;
  final double? costPerBread;
  final double? flourBagsUsed;
  final double? profitPerFlourBag;

  /// متن آمادهٔ سرور یا نقشه‌ای از تغییرها؛ هر دو به متن خوانا برمی‌گردد.
  final String? comparison;
  final double? customerDebt;
  final double? budgetUsedPercent;

  String get periodLabel => switch (period) {
        'day' => 'امروز',
        'week' => 'این هفته',
        _ => 'این ماه',
      };

  factory FinancePnl.fromJson(Map<String, dynamic> j,
      {String period = 'month'}) {
    String? comparison;
    final raw = j['comparison'];
    if (raw is String && raw.isNotEmpty) {
      comparison = raw;
    } else if (raw is Map) {
      final m = raw.cast<String, dynamic>();
      final parts = <String>[
        if (m['message'] != null) '${m['message']}',
        if (m['net_change_percent'] != null || m['change_percent'] != null)
          'تغییر سود خالص نسبت به دورهٔ قبل: ${_num(m['net_change_percent'] ?? m['change_percent']).toStringAsFixed(0)}٪',
        if (m['revenue_change_percent'] != null)
          'تغییر فروش: ${_num(m['revenue_change_percent']).toStringAsFixed(0)}٪',
      ];
      comparison = parts.isEmpty ? null : parts.join(' — ');
    }

    return FinancePnl(
      period: _str(j['period']).isEmpty ? period : _str(j['period']),
      revenue: _num(j['revenue']),
      expenses: _num(j['expenses']),
      net: _num(j['net']),
      breadCount: _int(j['bread_count']),
      costPerBread: _numOrNull(j['cost_per_bread']),
      flourBagsUsed: _numOrNull(j['flour_bags_used']),
      profitPerFlourBag: _numOrNull(j['profit_per_flour_bag']),
      comparison: comparison,
      customerDebt: _numOrNull(j['customer_debt'] ?? j['debt']),
      budgetUsedPercent:
          _numOrNull(j['budget_used_percent'] ?? j['budget_percent']),
    );
  }
}

/// نتیجهٔ شبیه‌ساز تغییر قیمت نان/آرد؛ فیلدها همان شکل P&L را دارند و
/// هر رقم اضافهٔ سرور در [extra] می‌ماند تا گم نشود.
class FinanceSimulation {
  const FinanceSimulation({required this.pnl, this.extra = const {}});

  final FinancePnl pnl;
  final Map<String, dynamic> extra;

  factory FinanceSimulation.fromJson(Map<String, dynamic> j) {
    final inner = j['result'] is Map ? _map(j['result']) : j;
    final mapped = <String, dynamic>{
      ...inner,
      if (inner['net'] == null && inner['projected_monthly_net'] != null)
        'net': inner['projected_monthly_net'],
      if (inner['revenue'] == null &&
          inner['projected_monthly_revenue'] != null)
        'revenue': inner['projected_monthly_revenue'],
      if (inner['bread_count'] == null && inner['basis'] is Map)
        'bread_count': _map(inner['basis'])['bread_count'],
      if (inner['flour_bags_used'] == null && inner['basis'] is Map)
        'flour_bags_used': _map(inner['basis'])['flour_bags_used'],
    };
    return FinanceSimulation(
      pnl: FinancePnl.fromJson(mapped),
      extra: inner,
    );
  }
}

/// عملکرد یک فروشنده در بازه؛ رتبه از ترتیب سرور یا فروش حساب می‌شود.
class SellerPerformanceEntry {
  const SellerPerformanceEntry({
    required this.sellerId,
    required this.name,
    this.salesAmount = 0,
    this.breadCount = 0,
    this.saleCount = 0,
    this.cardAmount = 0,
    this.cashAmount = 0,
    this.creditAmount = 0,
    this.drawerDifference,
    this.posDifference,
    this.rank,
  });

  final int sellerId;
  final String name;
  final double salesAmount;
  final int breadCount;
  final int saleCount;
  final double cardAmount;
  final double cashAmount;
  final double creditAmount;
  final double? drawerDifference;
  final double? posDifference;
  final int? rank;

  double? get averagePerCustomer =>
      saleCount > 0 ? salesAmount / saleCount : null;

  factory SellerPerformanceEntry.fromJson(Map<String, dynamic> j) =>
      SellerPerformanceEntry(
        sellerId: _int(j['seller_id'] ?? j['id'] ?? j['user_id']),
        name: _str(j['name'] ?? j['seller_name'] ?? j['seller']),
        salesAmount: _num(j['sales_amount'] ??
            j['sales_total'] ??
            j['total_amount'] ??
            j['revenue'] ??
            j['sales']),
        breadCount: _int(j['bread_count'] ?? j['loaves']),
        saleCount:
            _int(j['sale_count'] ?? j['sales_count'] ?? j['transactions']),
        cardAmount: _num(j['card_amount'] ?? j['card_sales']),
        cashAmount: _num(j['cash_amount'] ?? j['cash_sales']),
        creditAmount: _num(j['credit_amount'] ?? j['credit_sales']),
        drawerDifference:
            _numOrNull(j['drawer_difference'] ?? j['cash_difference']),
        posDifference: _numOrNull(j['pos_difference'] ??
            j['nanino_difference'] ??
            j['device_difference']),
        rank: j['rank'] == null ? null : _int(j['rank']),
      );

  /// فهرست را رتبه‌بندی می‌کند: اول رتبهٔ سرور، وگرنه فروش بیشتر بالاتر.
  static List<SellerPerformanceEntry> ranked(
      List<SellerPerformanceEntry> entries) {
    final sorted = [...entries]..sort((a, b) {
        if (a.rank != null && b.rank != null) return a.rank!.compareTo(b.rank!);
        return b.salesAmount.compareTo(a.salesAmount);
      });
    return [
      for (var i = 0; i < sorted.length; i++)
        SellerPerformanceEntry(
          sellerId: sorted[i].sellerId,
          name: sorted[i].name,
          salesAmount: sorted[i].salesAmount,
          breadCount: sorted[i].breadCount,
          saleCount: sorted[i].saleCount,
          cardAmount: sorted[i].cardAmount,
          cashAmount: sorted[i].cashAmount,
          creditAmount: sorted[i].creditAmount,
          drawerDifference: sorted[i].drawerDifference,
          posDifference: sorted[i].posDifference,
          rank: sorted[i].rank ?? i + 1,
        ),
    ];
  }
}

/// مغایرت کارتخوان نانینو: دستگاه منهای فروش کارتی ثبت‌شده.
class NaninoReconciliation {
  const NaninoReconciliation({
    required this.deviceAmount,
    required this.deviceCount,
    required this.recordedCardAmount,
    required this.recordedCardCount,
  });

  final double deviceAmount;
  final int deviceCount;
  final double recordedCardAmount;
  final int recordedCardCount;

  double get amountDifference => deviceAmount - recordedCardAmount;
  int get countDifference => deviceCount - recordedCardCount;
  bool get matched => amountDifference == 0 && countDifference == 0;

  /// علت احتمالی به زبان ساده؛ مدیر می‌تواند دلیل خودش را بنویسد.
  String get probableCause {
    if (matched) return 'بدون مغایرت';
    if (amountDifference > 0 && countDifference > 0) {
      return '$countDifference فروش ثبت‌نشده';
    }
    if (amountDifference > 0) return 'مبلغ دستگاه بیشتر از ثبت ماست';
    if (amountDifference < 0 && countDifference < 0) {
      return 'فروش ثبت‌شده بیشتر از دستگاه است؛ شاید برگشت یا نسیه';
    }
    if (amountDifference < 0) return 'مبلغ ثبت ما بیشتر از دستگاه است';
    return 'تعداد تراکنش‌ها نمی‌خواند';
  }
}

/// انحراف وزن چانه از استاندارد؛ null یعنی استانداردی ثبت نشده.
double? chaneWeightDeviationPercent({
  required double averageWeightKg,
  required double? standardWeightKg,
}) {
  if (standardWeightKg == null || standardWeightKg <= 0) return null;
  return (averageWeightKg - standardWeightKg) / standardWeightKg * 100;
}
