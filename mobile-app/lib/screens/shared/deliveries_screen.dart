import 'package:flutter/material.dart';

import '../../models/delivery.dart';
import '../../services/bakery_api.dart';
import '../../theme/app_theme.dart';
import '../../widgets/common.dart';
import '../admin/complete_delivery_sheet.dart';
import 'delivery_form_screen.dart';

/// «تحویل‌های بار»: یک فهرست برای مدیر و فروشنده.
///
/// هر ردیف می‌گوید چه رسید، چه کسی تحویل گرفت و قیمتش زده شده یا نه.
/// مبلغ فقط برای مدیر از سرور می‌آید؛ فروشنده همین فهرست را بی‌مبلغ می‌بیند.
class DeliveriesScreen extends StatelessWidget {
  const DeliveriesScreen({super.key, required this.api, this.canComplete = false});

  final BakeryApi api;
  final bool canComplete;

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('تحویل‌های بار')),
      body: ListView(
        padding: const EdgeInsets.fromLTRB(16, 12, 16, 28),
        children: [DeliveriesHistoryView(api: api, canComplete: canComplete)],
      ),
    );
  }
}

class DeliveriesHistoryView extends StatefulWidget {
  const DeliveriesHistoryView(
      {super.key, required this.api, this.canComplete = false});

  final BakeryApi api;

  /// مدیر از نوار «منتظر قیمت» به برگهٔ تکمیل می‌رود.
  final bool canComplete;

  @override
  State<DeliveriesHistoryView> createState() => _DeliveriesHistoryViewState();
}

class _DeliveriesHistoryViewState extends State<DeliveriesHistoryView> {
  static const _filters = [
    (null, 'همه'),
    ('flour', 'آرد'),
    ('diesel', 'گازوئیل'),
    ('salt', 'نمک'),
    ('yeast_dry', 'خمیرمایه'),
  ];

  String? _item;
  late Future<DeliveryHistory> _history;

  @override
  void initState() {
    super.initState();
    _history = widget.api.deliveries();
  }

  void _reload() =>
      setState(() => _history = widget.api.deliveries(item: _item));

  Future<void> _complete() async {
    if (await CompleteDeliverySheet.open(context, widget.api)) _reload();
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;

    return Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
      SingleChildScrollView(
        scrollDirection: Axis.horizontal,
        child: Row(children: [
          for (final (key, label) in _filters)
            Padding(
              padding: const EdgeInsetsDirectional.only(end: 6),
              child: ChoiceChip(
                key: ValueKey('filter-${key ?? 'all'}'),
                label: Text(label),
                selected: _item == key,
                onSelected: (_) {
                  _item = key;
                  _reload();
                },
              ),
            ),
        ]),
      ),
      const SizedBox(height: 10),
      FutureBuilder<DeliveryHistory>(
        future: _history,
        builder: (context, snapshot) {
          if (snapshot.connectionState == ConnectionState.waiting) {
            return const Padding(
                padding: EdgeInsets.all(24),
                child: Center(child: CircularProgressIndicator()));
          }
          if (snapshot.hasError) {
            return ErrorBox(message: '${snapshot.error}', onRetry: _reload);
          }
          final history = snapshot.data!;
          final children = <Widget>[];

          if (history.pendingCount > 0) {
            children.add(Material(
              key: const ValueKey('deliveries-pending'),
              color: AppColors.warning.withValues(alpha: 0.10),
              borderRadius: BorderRadius.circular(Corner.control),
              child: InkWell(
                borderRadius: BorderRadius.circular(Corner.control),
                onTap: widget.canComplete ? _complete : null,
                child: Padding(
                  padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
                  child: Row(children: [
                    Expanded(
                      child: Text(
                          '${faNumber(history.pendingCount.toDouble())} تحویل منتظر قیمت',
                          style: theme.textTheme.bodyMedium
                              ?.copyWith(color: AppColors.warning)),
                    ),
                    if (widget.canComplete)
                      Text('تکمیل',
                          style: theme.textTheme.bodyMedium?.copyWith(
                              color: AppColors.warning,
                              fontWeight: FontWeight.w800)),
                  ]),
                ),
              ),
            ));
          }

          if (history.rows.isEmpty) {
            children.add(Padding(
              padding: const EdgeInsets.all(20),
              child: Text('تحویلی ثبت نشده است.',
                  textAlign: TextAlign.center,
                  style: theme.textTheme.bodyMedium?.copyWith(color: muted)),
            ));
          }

          String? day;
          for (final row in history.rows) {
            if (row.date != day) {
              day = row.date;
              children.add(Padding(
                padding: const EdgeInsets.fromLTRB(4, 12, 4, 6),
                child: Text(row.dayLabel,
                    style: theme.textTheme.labelMedium?.copyWith(color: muted)),
              ));
            }
            children.add(_row(context, row));
          }

          return Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: children);
        },
      ),
    ]);
  }

  Widget _row(BuildContext context, DeliveryRow row) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final (bg, fg) = switch (row.status) {
      'pending' => (AppColors.warning.withValues(alpha: 0.14), AppColors.warning),
      'priced' || 'done' => (AppColors.success.withValues(alpha: 0.12), AppColors.success),
      _ => (theme.colorScheme.surfaceContainerHighest, muted),
    };

    return Card(
      key: ValueKey('delivery-row-${row.type}-${row.id}'),
      margin: const EdgeInsets.only(bottom: 7),
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
        child: Row(children: [
          Container(
            width: 36,
            height: 36,
            decoration: BoxDecoration(
              color: AppColors.signal.withValues(alpha: 0.18),
              borderRadius: BorderRadius.circular(Corner.control),
            ),
            child: Icon(deliveryIcon(row.itemKey),
                size: IconSize.row, color: AppColors.signalInk),
          ),
          const SizedBox(width: 10),
          Expanded(
            child: Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text.rich(TextSpan(children: [
                TextSpan(
                    text: '${row.name} ',
                    style: theme.textTheme.titleSmall
                        ?.copyWith(fontWeight: FontWeight.w800)),
                TextSpan(
                    text: '${row.quantityDisplay} ${row.unit}',
                    style: theme.textTheme.bodySmall?.copyWith(color: muted)),
              ])),
              Text(
                [row.who, if (row.time != null) row.time!].join(' · '),
                style: theme.textTheme.bodySmall?.copyWith(color: muted),
              ),
              if (row.amountFormatted != null)
                Text(row.amountFormatted!,
                    style: theme.textTheme.bodySmall
                        ?.copyWith(fontWeight: FontWeight.w700)),
            ]),
          ),
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 2),
            decoration: BoxDecoration(
              color: bg,
              borderRadius: BorderRadius.circular(Corner.pill),
            ),
            child: Text(row.statusLabel,
                style: theme.textTheme.labelSmall
                    ?.copyWith(color: fg, fontWeight: FontWeight.w700)),
          ),
        ]),
      ),
    );
  }
}
