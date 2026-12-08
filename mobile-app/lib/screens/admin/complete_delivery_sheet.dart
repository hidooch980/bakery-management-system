import 'package:flutter/material.dart';

import '../../models/delivery.dart';
import '../../services/api_client.dart';
import '../../services/bakery_api.dart';
import '../../theme/app_theme.dart';
import '../../utils/formatters.dart';
import '../../widgets/common.dart';
import '../shared/delivery_form_screen.dart';

/// «تکمیل تحویل»: مدیر قیمت باری را که فروشنده بی‌قیمت نوشته کامل می‌کند.
///
/// همان شکل «ثبت محموله» است: تحویل‌گیرنده، تأمین‌کننده (پیشنهادی از
/// سابقه)، و نرخ هر کیسه با آخرین نرخ کنارش. مبلغ گازوئیل خالی یعنی سهمیه‌ای؛
/// جمع پولی برای گازوئیل نشان داده نمی‌شود چون مبلغ‌های ثبت‌شده‌اش قابل اتکا
/// نیست.
class CompleteDeliverySheet extends StatefulWidget {
  const CompleteDeliverySheet({super.key, required this.api});

  final BakeryApi api;

  static Future<bool> open(BuildContext context, BakeryApi api) async {
    final saved = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      showDragHandle: true,
      builder: (_) => CompleteDeliverySheet(api: api),
    );
    return saved ?? false;
  }

  @override
  State<CompleteDeliverySheet> createState() => _CompleteDeliverySheetState();
}

class _CompleteDeliverySheetState extends State<CompleteDeliverySheet> {
  late Future<PendingDeliveries> _pending;
  final Map<int, TextEditingController> _price = {};
  final Map<int, int?> _supplier = {};
  final Map<int, TextEditingController> _dieselAmount = {};
  final Map<int, TextEditingController> _docket = {};
  bool _saving = false;

  @override
  void initState() {
    super.initState();
    _pending = widget.api.pendingDeliveries();
  }

  @override
  void dispose() {
    for (final c in [..._price.values, ..._dieselAmount.values, ..._docket.values]) {
      c.dispose();
    }
    super.dispose();
  }

  double _money(TextEditingController? c) =>
      MoneyFormat.parseInput(c?.text) ?? 0;

  Future<void> _save(PendingDeliveries p) async {
    setState(() => _saving = true);
    try {
      final left = await widget.api.completeDeliveries(
        purchases: [
          for (final purchase in p.purchases)
            {
              'id': purchase.id,
              if (_supplier[purchase.id] != null)
                'supplier_id': _supplier[purchase.id],
              'lines': [
                for (final line in purchase.lines)
                  if (_money(_price[line.id]) > 0)
                    {'id': line.id, 'price_per_bag': _money(_price[line.id])}
              ],
            }
        ],
        diesel: [
          for (final d in p.diesel)
            {
              'id': d.id,
              if (_money(_dieselAmount[d.id]) > 0)
                'amount': _money(_dieselAmount[d.id]),
              'docket_number': _docket[d.id]?.text.trim() ?? d.docketNumber,
            }
        ],
      );
      if (!mounted) return;
      showMessage(
          context,
          left == 0
              ? 'قیمت تحویل ثبت شد.'
              : persianDigits('ثبت شد؛ $left تحویل هنوز بی‌قیمت است.'));
      Navigator.of(context).pop(true);
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message, isError: true);
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Padding(
      padding: EdgeInsets.only(bottom: MediaQuery.of(context).viewInsets.bottom),
      child: SafeArea(
        child: FutureBuilder<PendingDeliveries>(
          future: _pending,
          builder: (context, snapshot) {
            if (snapshot.connectionState == ConnectionState.waiting) {
              return const Padding(
                  padding: EdgeInsets.symmetric(vertical: 40),
                  child: Center(child: CircularProgressIndicator()));
            }
            if (snapshot.hasError) {
              return Padding(
                padding: const EdgeInsets.all(20),
                child: ErrorBox(
                    message: '${snapshot.error}',
                    onRetry: () => setState(
                        () => _pending = widget.api.pendingDeliveries())),
              );
            }
            return _body(context, snapshot.data!);
          },
        ),
      ),
    );
  }

  Widget _body(BuildContext context, PendingDeliveries p) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final day = p.purchases.firstOrNull?.dayLabel ?? p.diesel.firstOrNull?.dayLabel ?? '';

    return SingleChildScrollView(
      padding: const EdgeInsets.fromLTRB(20, 0, 20, 22),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Row(children: [
          Icon(Icons.local_shipping_rounded,
              color: AppColors.stock, size: IconSize.large),
          const SizedBox(width: 10),
          Expanded(
            child: Text(day.isEmpty ? 'تکمیل تحویل' : 'تکمیل تحویل $day',
                style: theme.textTheme.titleMedium
                    ?.copyWith(fontWeight: FontWeight.w800)),
          ),
        ]),
        const SizedBox(height: 12),
        if (p.isEmpty)
          Padding(
            padding: const EdgeInsets.symmetric(vertical: 24),
            child: Text('تحویلی منتظر قیمت نیست.',
                textAlign: TextAlign.center,
                style: theme.textTheme.bodyMedium?.copyWith(color: muted)),
          )
        else ...[
          if (p.receiver != null)
            Card(
              child: ListTile(
                dense: true,
                title: const Text('تحویل‌گیرنده'),
                trailing: Text(p.receiver!,
                    style: theme.textTheme.bodyMedium
                        ?.copyWith(fontWeight: FontWeight.w800)),
              ),
            ),
          for (final purchase in p.purchases)
            for (final line in purchase.lines) _line(context, p, purchase, line),
          for (final d in p.diesel) _diesel(context, p, d),
          const SizedBox(height: 8),
          FilledButton(
            key: const ValueKey('complete-save'),
            onPressed: _saving ? null : () => _save(p),
            child: _saving
                ? const SizedBox(
                    width: 20,
                    height: 20,
                    child: CircularProgressIndicator(strokeWidth: 2))
                : const Text('ثبت قیمت و تأیید'),
          ),
          const SizedBox(height: 10),
          Text('بعد از رسیدن بار، شمارش انبار و سطح واقعی باک را هم ثبت کنید.',
              style: theme.textTheme.bodySmall?.copyWith(color: muted)),
        ],
      ]),
    );
  }

  Widget _head(BuildContext context, String key, String title, String sub) {
    final theme = Theme.of(context);
    return Row(children: [
      Container(
        width: 38,
        height: 38,
        decoration: BoxDecoration(
          color: AppColors.signal.withValues(alpha: 0.18),
          borderRadius: BorderRadius.circular(Corner.chip),
        ),
        child: Icon(deliveryIcon(key), color: AppColors.signalInk),
      ),
      const SizedBox(width: 10),
      Expanded(
        child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Text(title,
              style: theme.textTheme.titleSmall
                  ?.copyWith(fontWeight: FontWeight.w800)),
          Text(sub,
              style: theme.textTheme.bodySmall
                  ?.copyWith(color: theme.colorScheme.onSurfaceVariant)),
        ]),
      ),
    ]);
  }

  Widget _line(BuildContext context, PendingDeliveries p, PendingPurchase purchase,
      PendingLine line) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final price = _price.putIfAbsent(line.id, TextEditingController.new);
    _supplier.putIfAbsent(purchase.id, () => purchase.supplierId);
    final typed = _money(price);
    final last = line.lastPricePerBag;
    final currency = p.currencyLabel;

    String? compare;
    if (last != null && last > 0) {
      compare = 'آخرین نرخ: ${faNumber(last, decimals: 0)} $currency'
          '${line.lastPriceDay == null ? '' : ' (${line.lastPriceDay})'}';
      if (typed > 0) {
        final change = (typed - last) / last * 100;
        if (change.abs() >= 1) {
          compare += ' · حدود ${faNumber(change.abs(), decimals: 0)}٪ ${change > 0 ? 'بیشتر' : 'کمتر'}';
        }
      }
    }

    final usualLabel = line.usualCount != null && line.usualOf != null
        ? 'تأمین‌کننده (معمول: ${faNumber(line.usualCount!.toDouble())} از ${faNumber(line.usualOf!.toDouble())} خرید اخیر)'
        : 'تأمین‌کننده';

    return Card(
      key: ValueKey('complete-line-${line.id}'),
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          _head(context, line.itemKey,
              '${line.name} · ${faNumber(line.bags)} کیسه',
              '${faNumber(line.quantityKg, decimals: 0)} کیلوگرم'),
          const SizedBox(height: 12),
          DropdownButtonFormField<int?>(
            initialValue: _supplier[purchase.id],
            isExpanded: true,
            decoration: InputDecoration(labelText: usualLabel, isDense: true),
            items: [
              for (final s in p.suppliers)
                DropdownMenuItem(value: s.id, child: Text(s.name)),
            ],
            onChanged: (v) => setState(() => _supplier[purchase.id] = v),
          ),
          const SizedBox(height: 10),
          TextField(
            key: ValueKey('price-${line.id}'),
            controller: price,
            keyboardType: TextInputType.number,
            onChanged: (_) => setState(() {}),
            decoration: InputDecoration(
              labelText: 'نرخ هر کیسه',
              hintText: last == null ? null : 'آخرین: ${faNumber(last, decimals: 0)}',
              suffixText: currency,
              isDense: true,
            ),
          ),
          if (compare != null) ...[
            const SizedBox(height: 6),
            Text(compare, style: theme.textTheme.bodySmall?.copyWith(color: muted)),
          ],
          if (typed > 0) ...[
            const SizedBox(height: 8),
            Row(children: [
              Text('جمع ${line.name}',
                  style: theme.textTheme.bodySmall?.copyWith(color: muted)),
              const Spacer(),
              Text('${faNumber(typed * line.bags, decimals: 0)} $currency',
                  style: theme.textTheme.titleSmall
                      ?.copyWith(fontWeight: FontWeight.w800)),
            ]),
          ],
        ]),
      ),
    );
  }

  Widget _diesel(BuildContext context, PendingDeliveries p, PendingDiesel d) {
    final amount = _dieselAmount.putIfAbsent(d.id, TextEditingController.new);
    final docket = _docket.putIfAbsent(
        d.id, () => TextEditingController(text: d.docketNumber ?? ''));
    final q = p.quota;

    return Card(
      key: ValueKey('complete-diesel-${d.id}'),
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          _head(
              context,
              'diesel',
              'گازوئیل · ${faNumber(d.litres, decimals: 0)} لیتر',
              q == null
                  ? 'لیتر'
                  : 'سهمیهٔ ${q.monthLabel}: ${faNumber(q.deliveredLitres, decimals: 0)} از ${faNumber(q.totalLitres, decimals: 0)} لیتر'),
          const SizedBox(height: 12),
          TextField(
            controller: amount,
            keyboardType: TextInputType.number,
            decoration: InputDecoration(
              labelText: 'مبلغ',
              hintText: 'خالی = سهمیه‌ای',
              suffixText: p.currencyLabel,
              isDense: true,
            ),
          ),
          const SizedBox(height: 10),
          TextField(
            controller: docket,
            decoration: const InputDecoration(
                labelText: 'شماره حواله', isDense: true),
          ),
        ]),
      ),
    );
  }
}
