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

// --------------------------------------------------- بودجه، جستجو، مقایسه

class MonthlyBudgetRow {
  const MonthlyBudgetRow({
    required this.category,
    required this.categoryLabel,
    required this.budget,
    required this.spent,
    required this.remaining,
    required this.overrun,
    this.usedPercent,
  });

  final String? category;
  final String categoryLabel;
  final double budget;
  final double spent;
  final double remaining;
  final bool overrun;
  final double? usedPercent;

  factory MonthlyBudgetRow.fromJson(Map<String, dynamic> j) => MonthlyBudgetRow(
        category: j['category'] as String?,
        categoryLabel: _str(j['category_label']).isEmpty
            ? 'کل ماه'
            : _str(j['category_label']),
        budget: _num(j['budget']),
        spent: _num(j['spent']),
        remaining: _num(j['remaining']),
        overrun: j['overrun'] == true,
        usedPercent: _numOrNull(j['used_percent']),
      );
}

class MonthlyBudgetStatus {
  const MonthlyBudgetStatus({
    required this.monthStart,
    required this.monthLabel,
    required this.budgets,
    required this.overrun,
  });

  final String monthStart;
  final String monthLabel;
  final List<MonthlyBudgetRow> budgets;
  final bool overrun;

  MonthlyBudgetRow? get overall => budgets
      .cast<MonthlyBudgetRow?>()
      .firstWhere((b) => b?.category == null, orElse: () => null);

  factory MonthlyBudgetStatus.fromJson(Map<String, dynamic> j) {
    final raw = (j['budgets'] as List?) ?? const [];
    return MonthlyBudgetStatus(
      monthStart: _str(j['month_start']),
      monthLabel: _str(j['month_label']),
      budgets: [
        for (final row in raw)
          if (row is Map) MonthlyBudgetRow.fromJson(_map(row)),
      ],
      overrun: j['overrun'] == true,
    );
  }
}

class FinanceSearchRow {
  const FinanceSearchRow({
    required this.type,
    required this.id,
    required this.title,
    required this.category,
    required this.amount,
    required this.amountFormatted,
    required this.date,
    required this.dateDisplay,
    this.paidStamp,
  });

  final String type; // expense | income | sale
  final int id;
  final String title;
  final String category;
  final double amount;
  final String amountFormatted;
  final String date;
  final String dateDisplay;
  final String? paidStamp;

  String get typeLabel => switch (type) {
        'expense' => 'هزینه',
        'income' => 'درآمد',
        'sale' => 'فروش',
        _ => type,
      };

  factory FinanceSearchRow.fromJson(Map<String, dynamic> j) => FinanceSearchRow(
        type: _str(j['type']),
        id: _int(j['id']),
        title: _str(j['title']),
        category: _str(j['category']),
        amount: _num(j['amount']),
        amountFormatted: _str(j['amount_formatted']),
        date: _str(j['date']),
        dateDisplay: _str(j['date_display']),
        paidStamp: j['paid_stamp'] as String?,
      );
}

class FinanceCompareMonth {
  const FinanceCompareMonth({
    required this.monthLabel,
    required this.from,
    required this.to,
    required this.revenue,
    required this.expenses,
    required this.net,
  });

  final String monthLabel;
  final String from;
  final String to;
  final double revenue;
  final double expenses;
  final double net;

  factory FinanceCompareMonth.fromJson(Map<String, dynamic> j) =>
      FinanceCompareMonth(
        monthLabel: _str(j['month_label']),
        from: _str(j['from']),
        to: _str(j['to']),
        revenue: _num(j['revenue']),
        expenses: _num(j['expenses']),
        net: _num(j['net']),
      );
}

class FinanceShiftSummary {
  const FinanceShiftSummary({
    required this.breadCount,
    required this.amount,
    required this.transactions,
  });

  final int breadCount;
  final double amount;
  final int transactions;

  factory FinanceShiftSummary.fromJson(Map<String, dynamic> j) =>
      FinanceShiftSummary(
        breadCount: _int(j['bread_count']),
        amount: _num(j['amount']),
        transactions: _int(j['transactions']),
      );
}

class FinanceCompareData {
  const FinanceCompareData({
    required this.months,
    required this.morning,
    required this.evening,
    required this.currency,
  });

  final List<FinanceCompareMonth> months;
  final FinanceShiftSummary morning;
  final FinanceShiftSummary evening;
  final String currency;

  factory FinanceCompareData.fromJson(Map<String, dynamic> j) {
    final rawMonths = (j['months'] as List?) ?? const [];
    final shifts = _map(j['shifts_last_30_days']);
    return FinanceCompareData(
      months: [
        for (final row in rawMonths)
          if (row is Map) FinanceCompareMonth.fromJson(_map(row)),
      ],
      morning: FinanceShiftSummary.fromJson(_map(shifts['morning'])),
      evening: FinanceShiftSummary.fromJson(_map(shifts['evening'])),
      currency: _str(j['currency']),
    );
  }
}

class BackupRestoreTestResult {
  const BackupRestoreTestResult({
    required this.ok,
    required this.message,
    this.file,
    required this.tables,
    required this.bytes,
  });

  final bool ok;
  final String message;
  final String? file;
  final int tables;
  final int bytes;

  factory BackupRestoreTestResult.fromJson(Map<String, dynamic> j) =>
      BackupRestoreTestResult(
        ok: j['ok'] == true,
        message: _str(j['message']),
        file: j['file'] as String?,
        tables: _int(j['tables']),
        bytes: _int(j['bytes']),
      );
}

// --------------------------------------------------- سفارش‌های تلفنی

class PhoneOrderItem {
  const PhoneOrderItem({
    required this.id,
    this.customerId,
    required this.customerName,
    this.phone,
    required this.breadCount,
    required this.scheduledAt,
    required this.scheduledDisplay,
    this.note,
    required this.status,
    this.smsStatus,
  });

  final int id;
  final int? customerId;
  final String customerName;
  final String? phone;
  final int breadCount;
  final String scheduledAt;
  final String scheduledDisplay;
  final String? note;
  final String status; // pending | ready | done | cancelled
  final String? smsStatus;

  String get statusLabel => switch (status) {
        'pending' => 'در انتظار',
        'ready' => 'آماده',
        'done' => 'تحویل شد',
        'cancelled' => 'لغو شد',
        _ => status,
      };

  factory PhoneOrderItem.fromJson(Map<String, dynamic> j) => PhoneOrderItem(
        id: _int(j['id']),
        customerId: j['customer_id'] == null ? null : _int(j['customer_id']),
        customerName: _str(j['customer_name']).isEmpty
            ? 'مشتری'
            : _str(j['customer_name']),
        phone: j['phone'] as String?,
        breadCount: _int(j['bread_count']),
        scheduledAt: _str(j['scheduled_at']),
        scheduledDisplay: _str(j['scheduled_display']),
        note: j['note'] as String?,
        status: _str(j['status']).isEmpty ? 'pending' : _str(j['status']),
        smsStatus: j['sms_status'] as String?,
      );
}

class PhoneOrdersData {
  const PhoneOrdersData({required this.orders, required this.reminders});

  final List<PhoneOrderItem> orders;
  final List<PhoneOrderItem> reminders;

  factory PhoneOrdersData.fromJson(Map<String, dynamic> j) {
    final rawOrders = (j['orders'] as List?) ?? const [];
    final rawReminders = (j['reminders'] as List?) ?? const [];
    return PhoneOrdersData(
      orders: [
        for (final row in rawOrders)
          if (row is Map) PhoneOrderItem.fromJson(_map(row)),
      ],
      reminders: [
        for (final row in rawReminders)
          if (row is Map) PhoneOrderItem.fromJson(_map(row)),
      ],
    );
  }
}

// --------------------------------------------------- مواد اولیه و ورود آرد

class MaterialItem {
  const MaterialItem({
    required this.key,
    required this.name,
    required this.balanceKg,
    required this.balanceBags,
    required this.bagWeightKg,
    this.lowThresholdKg,
    required this.isLow,
    required this.isEmpty,
  });

  final String key;
  final String name;
  final double balanceKg;
  final double balanceBags;
  final double bagWeightKg;
  final double? lowThresholdKg;
  final bool isLow;
  final bool isEmpty;

  factory MaterialItem.fromJson(Map<String, dynamic> j) => MaterialItem(
        key: _str(j['key']),
        name: _str(j['name']),
        balanceKg: _num(j['balance_kg']),
        balanceBags: _num(j['balance_bags']),
        bagWeightKg: _num(j['bag_weight_kg']),
        lowThresholdKg: _numOrNull(j['low_threshold_kg']),
        isLow: j['is_low'] == true,
        isEmpty: j['is_empty'] == true,
      );
}

class MaterialsData {
  const MaterialsData({required this.items, required this.alerts});

  final List<MaterialItem> items;
  final List<String> alerts;

  factory MaterialsData.fromJson(Map<String, dynamic> j) {
    final rawItems = (j['items'] as List?) ?? const [];
    final rawAlerts = (j['alerts'] as List?) ?? const [];
    return MaterialsData(
      items: [
        for (final row in rawItems)
          if (row is Map) MaterialItem.fromJson(_map(row)),
      ],
      alerts: [for (final a in rawAlerts) _str(a)],
    );
  }
}
