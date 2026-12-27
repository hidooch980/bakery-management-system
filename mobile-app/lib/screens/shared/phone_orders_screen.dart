import 'package:flutter/material.dart';

import '../../models/smart_finance.dart';
import '../../services/api_client.dart';
import '../../services/bakery_api.dart';
import '../../theme/app_theme.dart';
import '../../utils/formatters.dart';
import '../../widgets/common.dart';
import 'requests_screen.dart';

/// فهرست و یادآور سفارش‌های تلفنی (در انتظار، آماده، تحویل‌شده، لغوشده).
class PhoneOrdersScreen extends StatefulWidget {
  const PhoneOrdersScreen({super.key, required this.api});

  final BakeryApi api;

  @override
  State<PhoneOrdersScreen> createState() => _PhoneOrdersScreenState();
}

class _PhoneOrdersScreenState extends State<PhoneOrdersScreen> {
  String? _status;
  late Future<PhoneOrdersData> _data;
  int? _busyOrderId;

  @override
  void initState() {
    super.initState();
    _data = widget.api.phoneOrders(status: _status);
  }

  void _reload() => setState(() {
        _data = widget.api.phoneOrders(status: _status);
      });

  Future<void> _markReady(PhoneOrderItem order) async {
    setState(() => _busyOrderId = order.id);
    try {
      final res = await widget.api.markPhoneOrderReady(order.id);
      if (!mounted) return;
      showMessage(context, res.message);
      _reload();
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message, isError: true);
    } finally {
      if (mounted) setState(() => _busyOrderId = null);
    }
  }

  Future<void> _setStatus(PhoneOrderItem order, String status) async {
    setState(() => _busyOrderId = order.id);
    try {
      await widget.api.updatePhoneOrderStatus(order.id, status);
      if (!mounted) return;
      showMessage(context, 'وضعیت سفارش به‌روز شد.');
      _reload();
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message, isError: true);
    } finally {
      if (mounted) setState(() => _busyOrderId = null);
    }
  }

  Future<void> _createNew() async {
    final created = await Navigator.of(context).push<bool>(
      MaterialPageRoute(builder: (_) => PhoneOrderScreen(api: widget.api)),
    );
    if (created == true && mounted) _reload();
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;

    return Scaffold(
      appBar: AppBar(title: const Text('سفارش‌های تلفنی')),
      bottomNavigationBar: SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(20, 8, 20, 14),
          child: FilledButton.icon(
            key: const ValueKey('phone-orders-new'),
            onPressed: _createNew,
            style: FilledButton.styleFrom(
              padding: const EdgeInsets.symmetric(vertical: 15),
              backgroundColor: AppColors.signalFor(theme.brightness),
              foregroundColor: AppColors.onSignal,
              textStyle: theme.textTheme.titleMedium
                  ?.copyWith(fontWeight: FontWeight.w800),
            ),
            icon: const Icon(Icons.add_call),
            label: const Text('ثبت سفارش تلفنی جدید'),
          ),
        ),
      ),
      body: RefreshIndicator(
        onRefresh: () async => _reload(),
        child: ListView(
          padding: const EdgeInsets.fromLTRB(20, 14, 20, 24),
          children: [
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                for (final (value, label) in const [
                  (null, 'همه'),
                  ('pending', 'در انتظار'),
                  ('ready', 'آماده'),
                  ('done', 'تحویل شد'),
                  ('cancelled', 'لغو شد'),
                ])
                  ChoiceChip(
                    label: Text(label),
                    selected: _status == value,
                    onSelected: (_) {
                      setState(() {
                        _status = value;
                        _data = widget.api.phoneOrders(status: value);
                      });
                    },
                  ),
              ],
            ),
            const SizedBox(height: 14),
            FutureBuilder<PhoneOrdersData>(
              future: _data,
              builder: (context, snapshot) {
                if (snapshot.connectionState == ConnectionState.waiting) {
                  return const Padding(
                    padding: EdgeInsets.symmetric(vertical: 40),
                    child: Center(child: CircularProgressIndicator()),
                  );
                }
                if (snapshot.hasError) {
                  return ErrorBox(
                    message: '${snapshot.error}',
                    onRetry: _reload,
                  );
                }
                final data = snapshot.data!;
                return Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    if (data.reminders.isNotEmpty) ...[
                      Card(
                        shape: RoundedRectangleBorder(
                          borderRadius: BorderRadius.circular(Corner.card),
                          side: const BorderSide(
                              color: AppColors.warning, width: 1.5),
                        ),
                        child: Padding(
                          padding: const EdgeInsets.all(14),
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.start,
                            children: [
                              Row(
                                children: [
                                  const Icon(Icons.notifications_active_rounded,
                                      color: AppColors.warning, size: 20),
                                  const SizedBox(width: 8),
                                  Text(
                                    persianDigits(
                                        'یادآور یک ساعت آینده (${data.reminders.length} سفارش)'),
                                    style: theme.textTheme.titleSmall?.copyWith(
                                      fontWeight: FontWeight.w800,
                                      color: AppColors.warning,
                                    ),
                                  ),
                                ],
                              ),
                              const SizedBox(height: 8),
                              for (final r in data.reminders)
                                Padding(
                                  padding: const EdgeInsets.only(top: 4),
                                  child: Text(
                                    persianDigits(
                                        '• ${r.customerName} — ${r.breadCount} نان (${r.scheduledDisplay})'),
                                    style: theme.textTheme.bodySmall,
                                  ),
                                ),
                            ],
                          ),
                        ),
                      ),
                      const SizedBox(height: 12),
                    ],
                    if (data.orders.isEmpty)
                      Card(
                        child: Padding(
                          padding: const EdgeInsets.all(20),
                          child: Text(
                            'سفارش تلفنی در این فهرست نیست.',
                            style: theme.textTheme.bodyMedium
                                ?.copyWith(color: muted),
                          ),
                        ),
                      )
                    else
                      for (final order in data.orders) ...[
                        _OrderCard(
                          order: order,
                          busy: _busyOrderId == order.id,
                          onReady: () => _markReady(order),
                          onDone: () => _setStatus(order, 'done'),
                          onCancel: () => _setStatus(order, 'cancelled'),
                        ),
                        const SizedBox(height: 10),
                      ],
                  ],
                );
              },
            ),
          ],
        ),
      ),
    );
  }
}

class _OrderCard extends StatelessWidget {
  const _OrderCard({
    required this.order,
    required this.busy,
    required this.onReady,
    required this.onDone,
    required this.onCancel,
  });

  final PhoneOrderItem order;
  final bool busy;
  final VoidCallback onReady;
  final VoidCallback onDone;
  final VoidCallback onCancel;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final statusColor = switch (order.status) {
      'ready' => AppColors.moneyIn,
      'done' => AppColors.info,
      'cancelled' => AppColors.moneyOut,
      _ => AppColors.warning,
    };

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Row(
              children: [
                Expanded(
                  child: Text(
                    order.customerName,
                    style: theme.textTheme.titleSmall
                        ?.copyWith(fontWeight: FontWeight.w800),
                  ),
                ),
                Container(
                  padding: const EdgeInsets.symmetric(
                      horizontal: 10, vertical: 4),
                  decoration: BoxDecoration(
                    color: statusColor.withValues(alpha: 0.16),
                    borderRadius: BorderRadius.circular(20),
                  ),
                  child: Text(
                    order.statusLabel,
                    style: theme.textTheme.labelSmall?.copyWith(
                      color: statusColor,
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                ),
              ],
            ),
            const SizedBox(height: 6),
            Text(
              persianDigits(
                '${order.breadCount} نان • ${order.scheduledDisplay}'
                '${order.phone != null && order.phone!.isNotEmpty ? ' • ${order.phone}' : ''}',
              ),
              style: theme.textTheme.bodySmall?.copyWith(color: muted),
            ),
            if (order.note != null && order.note!.isNotEmpty) ...[
              const SizedBox(height: 4),
              Text(order.note!,
                  style: theme.textTheme.bodySmall?.copyWith(color: muted)),
            ],
            if (order.status == 'pending' || order.status == 'ready') ...[
              const SizedBox(height: 10),
              Wrap(
                spacing: 8,
                runSpacing: 8,
                children: [
                  if (order.status == 'pending')
                    OutlinedButton.icon(
                      onPressed: busy ? null : onReady,
                      icon: const Icon(Icons.check_circle_outline_rounded,
                          size: 18),
                      label: const Text('آماده شد'),
                    ),
                  OutlinedButton.icon(
                    onPressed: busy ? null : onDone,
                    icon: const Icon(Icons.done_all_rounded, size: 18),
                    label: const Text('تحویل شد'),
                  ),
                  TextButton(
                    onPressed: busy ? null : onCancel,
                    child: Text('لغو',
                        style: TextStyle(color: theme.colorScheme.error)),
                  ),
                ],
              ),
            ],
          ],
        ),
      ),
    );
  }
}
