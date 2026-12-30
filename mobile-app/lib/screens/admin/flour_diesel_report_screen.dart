import 'package:flutter/material.dart';

import '../../services/bakery_api.dart';
import '../../theme/app_theme.dart';
import '../../utils/formatters.dart';
import '../../utils/json.dart';
import '../../widgets/common.dart';
import '../../widgets/jalali_date_range.dart';
import '../shared/purchase_sheet.dart';
import 'reports/report_doc_screen.dart';

/// گزارش کامل آرد و گازوئیل (عکس تأییدشده): یک‌نگاه مدیر، آرد، گازوئیل.
/// هر عدد از سرور و ثبت واقعی است؛ نبود منبع «ثبت نشده» نشان داده می‌شود.
class FlourDieselReportScreen extends StatefulWidget {
  const FlourDieselReportScreen({super.key, required this.api});

  final BakeryApi api;

  @override
  State<FlourDieselReportScreen> createState() =>
      _FlourDieselReportScreenState();
}

class _FlourDieselReportScreenState extends State<FlourDieselReportScreen> {
  late Future<Map<String, dynamic>> _data;
  int _tab = 0;
  String _periodKind = 'month';
  Map<String, dynamic> _query = const {'kind': 'month'};

  @override
  void initState() {
    super.initState();
    _data = widget.api.flourDieselReport(_query);
  }

  void _reload() {
    final data = widget.api.flourDieselReport(_query);
    setState(() {
      _data = data;
    });
  }

  String _ymd(DateTime d) =>
      '${d.year}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';

  Future<void> _pickPeriod(String kind) async {
    if (kind == 'custom') {
      final now = DateTime.now();
      final from = await pickJalaliDay(context,
          title: 'از تاریخ', initial: now.subtract(const Duration(days: 30)));
      if (from == null || !mounted) return;
      final to = await pickJalaliDay(context,
          title: 'تا تاریخ', initial: now, first: from);
      if (to == null || !mounted) return;
      setState(() {
        _periodKind = kind;
        _query = {'kind': 'custom', 'from': _ymd(from), 'to': _ymd(to)};
      });
    } else {
      setState(() {
        _periodKind = kind;
        _query = {'kind': kind, 'anchor': _ymd(DateTime.now())};
      });
    }
    _reload();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('گزارش آرد و گازوئیل')),
      body: FutureBuilder<Map<String, dynamic>>(
        future: _data,
        builder: (context, snapshot) {
          if (snapshot.connectionState == ConnectionState.waiting) {
            return const Center(child: CircularProgressIndicator());
          }
          if (snapshot.hasError) {
            return ListView(padding: const EdgeInsets.all(20), children: [
              ErrorBox(message: '${snapshot.error}', onRetry: _reload),
            ]);
          }
          final d = snapshot.data!;
          return RefreshIndicator(
            onRefresh: () async => _reload(),
            child: ListView(
              padding: const EdgeInsets.fromLTRB(20, 16, 20, 28),
              children: [
                SegmentedButton<String>(
                  segments: const [
                    ButtonSegment(value: 'day', label: Text('امروز')),
                    ButtonSegment(value: 'month', label: Text('این ماه')),
                    ButtonSegment(value: 'custom', label: Text('بازه انتخابی')),
                  ],
                  selected: {_periodKind},
                  onSelectionChanged: (sel) => _pickPeriod(sel.first),
                ),
                const SizedBox(height: 10),
                SegmentedButton<int>(
                  segments: const [
                    ButtonSegment(value: 0, label: Text('یک‌نگاه')),
                    ButtonSegment(value: 1, label: Text('آرد')),
                    ButtonSegment(value: 2, label: Text('گازوئیل')),
                  ],
                  selected: {_tab},
                  onSelectionChanged: (s) => setState(() => _tab = s.first),
                ),
                const SizedBox(height: 16),
                if (_tab == 0) ..._manager(d),
                if (_tab == 1) ..._flour(d),
                if (_tab == 2) ..._diesel(d),
              ],
            ),
          );
        },
      ),
    );
  }

  Map<String, dynamic> _m(Map<String, dynamic> d, String k) =>
      keyedGroup(d[k]);

  String _n(dynamic v, {int dec = 0}) =>
      v is num ? persianDigits(_group(v, dec)) : 'ثبت نشده';

  String _group(num v, int dec) {
    final s = v.toStringAsFixed(dec);
    final parts = s.split('.');
    final buf = StringBuffer();
    final digits = parts[0].replaceAll('-', '');
    for (var i = 0; i < digits.length; i++) {
      if (i > 0 && (digits.length - i) % 3 == 0) buf.write('٬');
      buf.write(digits[i]);
    }
    return '${v < 0 ? '−' : ''}$buf${parts.length > 1 ? '٫${parts[1]}' : ''}';
  }

  String _money(dynamic v) => v is num ? '${_n(v)} تومان' : 'ثبت نشده';

  Widget _cards(List<(String, String, String?)> items) => GridView.count(
        crossAxisCount: 2,
        shrinkWrap: true,
        physics: const NeverScrollableScrollPhysics(),
        mainAxisSpacing: 10,
        crossAxisSpacing: 10,
        childAspectRatio: 1.25,
        children: [
          for (final (label, value, sub) in items)
            Card(
              margin: EdgeInsets.zero,
              child: Padding(
                padding: const EdgeInsets.all(14),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: [
                    Text(label,
                        style: Theme.of(context).textTheme.bodySmall),
                    const SizedBox(height: 4),
                    FittedBox(
                      fit: BoxFit.scaleDown,
                      alignment: AlignmentDirectional.centerStart,
                      child: Text(value,
                          style: Theme.of(context)
                              .textTheme
                              .titleLarge
                              ?.copyWith(fontWeight: FontWeight.bold)),
                    ),
                    if (sub != null)
                      Text(sub,
                          style: Theme.of(context).textTheme.bodySmall),
                  ],
                ),
              ),
            ),
        ],
      );

  Widget _alerts(Map<String, dynamic> d) {
    final alerts = rowList(d['alerts']);
    if (alerts.isEmpty) return const SizedBox.shrink();
    return Column(children: [
      for (final a in alerts)
        Container(
          width: double.infinity,
          margin: const EdgeInsets.only(top: 10),
          padding: const EdgeInsets.all(14),
          decoration: BoxDecoration(
            color: AppColors.warning.withValues(alpha: 0.15),
            border: Border.all(color: AppColors.warning),
            borderRadius: BorderRadius.circular(16),
          ),
          child: Text('${a['text'] ?? ''}',
              style: const TextStyle(
                  color: AppColors.warning, fontWeight: FontWeight.bold)),
        ),
    ]);
  }

  Widget _row(String label, String value) => Card(
        margin: const EdgeInsets.only(top: 8),
        child: ListTile(title: Text(label), trailing: Text(value)),
      );

  Widget _exportButtons() => Row(children: [
        Expanded(
          child: FilledButton(
            onPressed: () => Navigator.of(context).push(MaterialPageRoute(
              builder: (_) => ReportDocScreen(
                api: widget.api,
                reportKey: 'flour-diesel',
                title: 'گزارش کامل آرد و گازوئیل',
                initialQuery: _query,
              ),
            )),
            child: const Text('خروجی اکسل / چاپ'),
          ),
        ),
      ]);

  List<Widget> _periodSummary(Map<String, dynamic> d) {
    final per = _m(d, 'period');
    if (per.isEmpty) return const [];
    return [
      const SizedBox(height: 18),
      Text('دورهٔ انتخابی — ${persianDigits('${per['label'] ?? ''}')}',
          style: Theme.of(context).textTheme.titleMedium),
      _row('مصرف آرد دوره',
          '${_n(per['flour_bags'])} کیسه • ${_n(per['flour_kg'])} کیلوگرم'),
      _row('ورود آرد دوره',
          '${_n(per['flour_in_bags'])} کیسه • ${_n(per['flour_in_kg'])} کیلوگرم'),
      _row('نان دوره', '${_n(per['bread'])} نان'),
      _row('مصرف گازوئیل دوره', '${_n(per['diesel_litres'])} لیتر'),
      _row('تحویل گازوئیل دوره',
          '${_n(per['diesel_delivered_litres'])} لیتر • ${_n(per['diesel_deliveries_count'])} تحویل'),
      _row('میانگین قیمت هر لیتر دوره',
          _money(per['diesel_avg_price_per_litre'])),
    ];
  }

  List<Widget> _manager(Map<String, dynamic> d) {
    final f = _m(d, 'flour');
    final g = _m(d, 'diesel');
    final series = rowList(d['series_7_days']);
    final maxFlour = series.fold<double>(
        0, (m, r) => (r['flour_bags'] as num? ?? 0) > m ? (r['flour_bags'] as num).toDouble() : m);
    final maxDiesel = series.fold<double>(
        0, (m, r) => (r['diesel_litres'] as num? ?? 0) > m ? (r['diesel_litres'] as num).toDouble() : m);
    return [
      _cards([
        ('آرد موجود', '${_n(f['stock_bags'])} کیسه', '${_n(f['stock_kg'])} کیلوگرم'),
        ('گازوئیل موجود', '${_n(g['tank_litres'])} لیتر',
            g['tank_days_left'] is num ? 'مخزن • حدود ${_n(g['tank_days_left'])} روز' : 'مخزن (برآورد)'),
        ('مصرف امروز آرد', '${_n(f['today_bags'])} کیسه', '${_n(f['today_kg'])} کیلوگرم'),
        ('مصرف امروز گازوئیل', '${_n(g['today_litres'])} لیتر', 'شیفت صبح و عصر'),
      ]),
      _alerts(d),
      const SizedBox(height: 18),
      Text('مصرف ۷ روز اخیر',
          style: Theme.of(context).textTheme.titleMedium),
      Card(
        margin: const EdgeInsets.only(top: 8),
        child: Padding(
          padding: const EdgeInsets.all(14),
          child: Column(children: [
            const Row(
              mainAxisAlignment: MainAxisAlignment.spaceBetween,
              children: [
                Flexible(
                  child: Text('آرد (کیسه)',
                      overflow: TextOverflow.ellipsis,
                      style: TextStyle(color: AppColors.signal)),
                ),
                Flexible(
                  child: Text('گازوئیل (لیتر)',
                      overflow: TextOverflow.ellipsis,
                      style: TextStyle(color: AppColors.info)),
                ),
              ],
            ),
            const SizedBox(height: 12),
            SizedBox(
              height: 110,
              child: Row(
                crossAxisAlignment: CrossAxisAlignment.end,
                children: [
                  for (final r in series.reversed)
                    Expanded(
                      child: Column(
                        mainAxisAlignment: MainAxisAlignment.end,
                        children: [
                          Row(
                            mainAxisAlignment: MainAxisAlignment.center,
                            crossAxisAlignment: CrossAxisAlignment.end,
                            children: [
                              _bar((r['flour_bags'] as num? ?? 0).toDouble(),
                                  maxFlour, AppColors.signal),
                              const SizedBox(width: 3),
                              _bar((r['diesel_litres'] as num? ?? 0).toDouble(),
                                  maxDiesel, AppColors.info),
                            ],
                          ),
                          const SizedBox(height: 6),
                          Text('${r['weekday'] ?? ''}',
                              style: Theme.of(context).textTheme.bodySmall),
                        ],
                      ),
                    ),
                ],
              ),
            ),
          ]),
        ),
      ),
      const SizedBox(height: 18),
      Text('خلاصه هزینه', style: Theme.of(context).textTheme.titleMedium),
      _row('هزینه آرد و گازوئیل هر نان', _money(d['cost_per_bread'])),
      _row('سود هر کیسه آرد', _money(d['profit_per_bag'])),
      _row('مصرف گازوئیل هر ۱٬۰۰۰ نان',
          g['per_1000_bread'] is num ? '${_n(g['per_1000_bread'], dec: 1)} لیتر' : 'ثبت نشده'),
      ..._periodSummary(d),
      const SizedBox(height: 16),
      _exportButtons(),
    ];
  }

  Widget _bar(double v, double max, Color color) => Container(
        width: 12,
        height: max <= 0 ? 4 : 8 + 72 * (v / max),
        decoration: BoxDecoration(
            color: color, borderRadius: BorderRadius.circular(6)),
      );

  List<Widget> _flour(Map<String, dynamic> d) {
    final f = _m(d, 'flour');
    final last = f['last_in'] is Map ? keyedGroup(f['last_in']) : null;
    final morning = _m(f, 'shift_morning');
    final evening = _m(f, 'shift_evening');
    String shiftLabel(String name, Map<String, dynamic> s) {
      final workers = rowList(s['workers']).map((w) => '${w['name'] ?? ''}').join('، ');
      return workers.isEmpty ? name : '$name • $workers';
    }

    return [
      Card(
        margin: EdgeInsets.zero,
        child: ListTile(
          title: Text(last == null
              ? 'آخرین ورود آرد ثبت نشده'
              : 'آخرین ورود آرد • ${last['date_label']}'),
          subtitle: last == null
              ? null
              : Text(
                  '${_n(last['bags'])} کیسه • ${_n(last['kg'])} کیلوگرم\n${last['factory'] ?? ''} • ${_money(last['amount'])}'),
        ),
      ),
      const SizedBox(height: 10),
      _cards([
        ('مصرف امروز', '${_n(f['today_bags'])} کیسه', '${_n(f['today_kg'])} کیلوگرم'),
        ('مصرف این ماه', '${_n(f['month_bags'])} کیسه', '${_n(f['month_kg'])} کیلوگرم'),
        ('نان هر کیسه',
            f['bread_per_bag'] is num ? '${_n(f['bread_per_bag'])} نان' : 'ثبت نشده',
            'میانگین این ماه'),
        ('موجودی انبار', '${_n(f['stock_bags'])} کیسه', '${_n(f['stock_kg'])} کیلوگرم'),
      ]),
      _alerts(d),
      const SizedBox(height: 18),
      Text('سهمیه و مصرف شیفت',
          style: Theme.of(context).textTheme.titleMedium),
      _row('سهمیه مانده سامانه آرد', '${_n(f['quota_remaining_kg'])} کیلوگرم'),
      _row(shiftLabel('شیفت صبح', morning),
          '${_n(morning['bags'])} کیسه • ${_n(morning['bread'])} نان'),
      _row(shiftLabel('شیفت عصر', evening),
          '${_n(evening['bags'])} کیسه • ${_n(evening['bread'])} نان'),
      const SizedBox(height: 18),
      Text('هزینه و سود', style: Theme.of(context).textTheme.titleMedium),
      _row('هزینه آرد هر نان', _money(f['cost_per_bread'])),
      _row('سود هر کیسه آرد', _money(f['profit_per_bag'])),
      ..._periodSummary(d),
      const SizedBox(height: 16),
      Row(children: [
        Expanded(
          child: FilledButton(
            onPressed: () async {
              if (await PurchaseSheet.open(context, widget.api)) _reload();
            },
            child: const Text('+ ورود آرد'),
          ),
        ),
        const SizedBox(width: 10),
        Expanded(child: _exportButtons()),
      ]),
    ];
  }

  List<Widget> _diesel(Map<String, dynamic> d) {
    final g = _m(d, 'diesel');
    final last = g['last_in'] is Map ? keyedGroup(g['last_in']) : null;
    final vs = g['month_vs_prev_percent'];
    return [
      Card(
        margin: EdgeInsets.zero,
        child: ListTile(
          title: Text(last == null
              ? 'آخرین خرید گازوئیل ثبت نشده'
              : 'آخرین خرید گازوئیل • ${last['date_label']}'),
          subtitle: last == null
              ? null
              : Text(
                  '${_n(last['litres'])} لیتر\nقیمت هر لیتر ${_money(last['price_per_litre'])} • جمع ${_money(last['amount'])}'),
        ),
      ),
      const SizedBox(height: 10),
      _cards([
        ('مصرف امروز', '${_n(g['today_litres'])} لیتر',
            'صبح ${_n(g['shift_morning_litres'])} • عصر ${_n(g['shift_evening_litres'])}'),
        ('مصرف این ماه', '${_n(g['month_litres'])} لیتر',
            g['month_daily_avg'] is num ? 'میانگین روزی ${_n(g['month_daily_avg'])} لیتر' : null),
        ('موجودی مخزن (باک)',
            g['tank_needs_calibration'] == true
                ? 'نامشخص'
                : '${_n(g['tank_litres'])} لیتر',
            g['tank_needs_calibration'] == true
                ? 'سطح واقعی ثبت شود'
                : g['tank_days_left'] is num
                    ? 'حدود ${_n(g['tank_days_left'])} روز دیگر'
                    : 'برآورد'),
        ('مصرف هر کیسه آرد', '${_n(g['litres_per_bag'], dec: 1)} لیتر',
            g['per_1000_bread'] is num ? 'هر ۱٬۰۰۰ نان: ${_n(g['per_1000_bread'], dec: 1)} لیتر' : null),
      ]),
      _alerts(d),
      const SizedBox(height: 18),
      Text('مصرف شیفت و مقایسه ماه',
          style: Theme.of(context).textTheme.titleMedium),
      _row('شیفت صبح امروز', '${_n(g['shift_morning_litres'])} لیتر'),
      _row('شیفت عصر امروز', '${_n(g['shift_evening_litres'])} لیتر'),
      _row(
          'این ماه نسبت به ماه قبل',
          vs is num
              ? '${_n(vs.abs(), dec: 1)}٪ ${vs < 0 ? 'کمتر' : 'بیشتر'}'
              : 'ثبت نشده'),
      _row('مصرف غیرعادی', g['abnormal_today'] == true ? 'دیده شد' : 'دیده نشد'),
      const SizedBox(height: 18),
      Text('سهمیه و باک — دو ماندهٔ جدا',
          style: Theme.of(context).textTheme.titleMedium),
      _row('ماندهٔ سهمیهٔ قابل دریافت',
          g['quota_remaining_litres'] is num ? '${_n(g['quota_remaining_litres'])} لیتر' : 'ثبت نشده'),
      _row('ماندهٔ باک',
          g['tank_needs_calibration'] == true
              ? 'نامشخص — سطح واقعی ثبت شود'
              : '${_n(g['tank_litres'])} لیتر'),
      _row('تحویل بعدی تا',
          g['next_delivery_label'] == null
              ? 'ثبت نشده'
              : persianDigits('${g['next_delivery_label']}')),
      _row('مصرف واقعی هر کیسه (از سطح باک)',
          g['real_litres_per_bag'] is num
              ? '${_n(g['real_litres_per_bag'], dec: 2)} لیتر • نرخ سهمیه ${_n(g['litres_per_bag'], dec: 1)} لیتر'
              : 'با دو ثبت سطح واقعی حساب می‌شود'),
      _row('جمع تحویل این ماه',
          '${_n(g['delivery_month_litres'])} لیتر • ${_n(g['delivery_month_count'])} تحویل'),
      _row('میانگین قیمت هر لیتر این ماه',
          _money(g['delivery_month_avg_price'])),
      ..._periodSummary(d),
      const SizedBox(height: 16),
      Row(children: [
        Expanded(
          child: FilledButton(
            onPressed: _dieselEntry,
            child: const Text('+ ورود گازوئیل'),
          ),
        ),
        const SizedBox(width: 10),
        Expanded(child: _exportButtons()),
      ]),
    ];
  }

  Future<void> _dieselEntry() async {
    final litres = TextEditingController();
    final amount = TextEditingController();
    final ok = await showDialog<bool>(
      context: context,
      builder: (ctx) => AlertDialog(
        title: const Text('ورود گازوئیل'),
        content: Column(mainAxisSize: MainAxisSize.min, children: [
          TextField(
            controller: litres,
            keyboardType: TextInputType.number,
            decoration: const InputDecoration(labelText: 'لیتر'),
          ),
          TextField(
            controller: amount,
            keyboardType: TextInputType.number,
            decoration:
                const InputDecoration(labelText: 'مبلغ کل (تومان، اختیاری)'),
          ),
        ]),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(ctx, false),
              child: const Text('لغو')),
          FilledButton(
              onPressed: () => Navigator.pop(ctx, true),
              child: const Text('ثبت')),
        ],
      ),
    );
    if (ok != true) return;
    final l = double.tryParse(latinDigits(litres.text).replaceAll(',', ''));
    if (l == null || l <= 0) return;
    await widget.api.recordDieselDelivery(
      litres: l,
      amount: double.tryParse(latinDigits(amount.text).replaceAll(',', '')),
    );
    _reload();
  }
}
