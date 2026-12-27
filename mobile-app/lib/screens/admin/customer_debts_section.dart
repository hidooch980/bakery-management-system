import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:android_intent_plus/android_intent.dart';

import '../../utils/formatters.dart';

import '../../services/api_client.dart';
import '../../services/bakery_api.dart';
import '../../utils/one_write.dart';
import '../../widgets/common.dart';
import 'admin_home_screen.dart';
import '../../theme/app_theme.dart';

typedef _Debts = ({
  List<Map<String, dynamic>> customers,
  String totalFormatted,
  int overdueCount,
});

/// What the schools and offices still owe, one figure per buyer.
///
/// Chasing a debt is a conversation with one school about one number, not
/// with a stack of separate receipts, so the sales are summed per customer
/// and the one that has been waiting longest comes first.
class CustomerDebtsSection extends StatefulWidget {
  const CustomerDebtsSection({super.key, required this.api});

  final BakeryApi api;

  @override
  State<CustomerDebtsSection> createState() => _CustomerDebtsSectionState();
}

class _CustomerDebtsSectionState extends State<CustomerDebtsSection> {
  /// نام‌های نوشتن‌هایی که هنوز نگرفته‌اند، تا تلاش دوباره همان را
  /// ببرد و یک جوابِ گم‌شده به دو ردیف تبدیل نشود.
  final _writes = OneWrite();

  late Future<_Debts> _debts;

  /// جستجو/فیلتر سند بدهی با نام یا مبلغ، و صفحه‌بندی فهرست بلند.
  final _search = TextEditingController();
  int _shown = 10;

  /// مشتری‌هایی که همین نشست تسویه شدند؛ نشان «پرداخت شد» می‌گیرند.
  final _paidIds = <int>{};

  @override
  void dispose() {
    _search.dispose();
    super.dispose();
  }

  List<Map<String, dynamic>> _filtered(List<Map<String, dynamic>> all) {
    final q = _search.text.trim();
    if (q.isEmpty) return all;
    final digits = latinDigits(q).replaceAll(RegExp(r'[^0-9]'), '');
    return all.where((c) {
      final name = '${c['name']}';
      final amount = latinDigits('${c['amount_formatted']}')
          .replaceAll(RegExp(r'[^0-9]'), '');
      return name.contains(q) || (digits.isNotEmpty && amount.contains(digits));
    }).toList();
  }

  /// اشتراک رسید بدهی با واتساپ/پیامک از راه اشتراک‌گذاری اندروید؛
  /// اگر نشد، متن رسید کپی می‌شود تا دستی فرستاده شود.
  Future<void> _shareReceipt(Map<String, dynamic> customer) async {
    final paid = _paidIds.contains(customer['customer_id']);
    final text = 'رسید بدهی نانوایی\n'
        'مشتری: ${customer['name']}\n'
        'مبلغ: ${customer['amount_formatted']}\n'
        'تعداد فاکتور: ${customer['sale_count']} — ${customer['bread_count']} نان\n'
        'از ${customer['oldest_date_display']}'
        '${paid ? '\nپرداخت شد' : ''}';
    try {
      await AndroidIntent(
        action: 'android.intent.action.SEND',
        type: 'text/plain',
        arguments: {'android.intent.extra.TEXT': text},
      ).launchChooser('اشتراک رسید بدهی');
    } on Object {
      await Clipboard.setData(ClipboardData(text: text));
      if (mounted) showMessage(context, 'متن رسید کپی شد.');
    }
  }

  @override
  void initState() {
    super.initState();
    _debts = widget.api.customerDebts();
  }

  void _reload() => setState(() => _debts = widget.api.customerDebts());

  Future<void> _settle(Map<String, dynamic> customer) async {
    final ok = await showDialog<bool>(
      context: context,
      builder: (_) => AlertDialog(
        title: Text('تسویه بدهی ${customer['name']}'),
        content: Text(
          'کل بدهی ${customer['amount_formatted']} '
          '(${customer['sale_count']} فاکتور) دریافت شده است؟',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context, false),
            child: const Text('انصراف'),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(context, true),
            child: const Text('تسویه شد'),
          ),
        ],
      ),
    );

    if (ok != true) return;

    try {
      final id = customer['customer_id'] as int;
      final intent = 'customer-debt-$id';

      await widget.api.settleCustomerDebt(
        id,
        attemptKey: _writes.nameFor(intent),
      );

      _writes.done(intent);

      if (!mounted) return;
      setState(() => _paidIds.add(id));
      showMessage(context, 'بدهی تسویه شد — پرداخت شد.');
      _reload();
    } on ApiException catch (e) {
      if (!mounted) return;
      showMessage(context, e.message, isError: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<_Debts>(
      future: _debts,
      builder: (context, snapshot) {
        if (snapshot.connectionState == ConnectionState.waiting) {
          return const Padding(
            padding: EdgeInsets.symmetric(vertical: 24),
            child: Center(child: CircularProgressIndicator()),
          );
        }

        if (snapshot.hasError) {
          return ErrorBox(message: '${snapshot.error}', onRetry: _reload);
        }

        final data = snapshot.data!;

        if (data.customers.isEmpty) {
          return const AdminSection(
            title: 'بدهی معوقه مدارس و ادارات',
            icon: Icons.school_rounded,
            children: [
              AdminRow(label: 'وضعیت', value: 'بدهی معوقه‌ای ثبت نشده است'),
            ],
          );
        }

        return AdminSection(
          title: 'بدهی معوقه مدارس و ادارات',
          icon: Icons.school_rounded,
          trailing: data.overdueCount > 0
              ? Text(
                  '${data.overdueCount} معوق',
                  style: Theme.of(context).textTheme.bodySmall?.copyWith(
                        color: AppColors.moneyOut,
                        fontWeight: FontWeight.w700,
                      ),
                )
              : null,
          children: [
            Padding(
              padding: const EdgeInsets.fromLTRB(14, 12, 14, 0),
              child: TextField(
                controller: _search,
                onChanged: (_) => setState(() => _shown = 10),
                decoration: const InputDecoration(
                  labelText: 'جستجوی بدهی (نام یا مبلغ)',
                  prefixIcon: Icon(Icons.search_rounded),
                  isDense: true,
                ),
              ),
            ),
            if (_filtered(data.customers).isEmpty)
              const Padding(
                padding: EdgeInsets.fromLTRB(14, 12, 14, 0),
                child: AdminRow(
                    label: 'نتیجه', value: 'بدهی‌ای با این جستجو پیدا نشد'),
              ),
            for (final customer in _filtered(data.customers).take(_shown))
              Padding(
                padding: const EdgeInsets.fromLTRB(14, 12, 14, 0),
                child: _DebtTile(
                  customer: customer,
                  paid: _paidIds.contains(customer['customer_id']),
                  onSettle: () => _settle(customer),
                  onShare: () => _shareReceipt(customer),
                ),
              ),
            if (_filtered(data.customers).length > _shown)
              TextButton(
                onPressed: () => setState(() => _shown += 10),
                child: const Text('نمایش بیشتر'),
              ),
            Padding(
              padding: const EdgeInsets.fromLTRB(14, 6, 14, 0),
              child: AdminRow(
                label: 'جمع کل بدهی',
                value: data.totalFormatted,
                emphasise: true,
              ),
            ),
          ],
        );
      },
    );
  }
}

class _DebtTile extends StatelessWidget {
  const _DebtTile({
    required this.customer,
    required this.onSettle,
    required this.onShare,
    this.paid = false,
  });

  final Map<String, dynamic> customer;
  final VoidCallback onSettle;
  final VoidCallback onShare;
  final bool paid;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final overdue = customer['is_overdue'] == true;
    final days = (customer['oldest_days'] as num?)?.toInt() ?? 0;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Row(
          children: [
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(
                    '${customer['name']}',
                    style: Theme.of(context)
                        .textTheme
                        .bodyMedium
                        ?.copyWith(fontWeight: FontWeight.w800),
                  ),
                  Text(
                    '${customer['type_label']}'
                    '  •  ${customer['sale_count']} فاکتور'
                    '  •  ${customer['bread_count']} نان',
                    style: Theme.of(context).textTheme.bodySmall?.copyWith(
                          color: scheme.onSurfaceVariant,
                        ),
                  ),
                ],
              ),
            ),
            Column(
              crossAxisAlignment: CrossAxisAlignment.end,
              children: [
                Text(
                  '${customer['amount_formatted']}',
                  style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                        fontWeight: FontWeight.w800,
                        color: paid ? AppColors.moneyIn : AppColors.moneyOut,
                      ),
                ),
                if (paid)
                  Chip(
                    label: const Text('پرداخت شد'),
                    visualDensity: VisualDensity.compact,
                    backgroundColor: AppColors.moneyIn.withValues(alpha: 0.15),
                    side: BorderSide.none,
                  ),
              ],
            ),
          ],
        ),
        const SizedBox(height: 6),
        Row(
          children: [
            Icon(
              overdue ? Icons.warning_amber_rounded : Icons.schedule_rounded,
              size: IconSize.inline,
              color: overdue ? AppColors.moneyOut : scheme.onSurfaceVariant,
            ),
            const SizedBox(width: 6),
            Expanded(
              child: Text(
                // How long the oldest unpaid receipt has been waiting is
                // what decides who gets called first.
                'از ${customer['oldest_date_display']} — $days روز'
                '${overdue ? ' (معوق)' : ''}',
                style: Theme.of(context).textTheme.bodySmall?.copyWith(
                      color: overdue
                          ? AppColors.moneyOut
                          : scheme.onSurfaceVariant,
                    ),
              ),
            ),
            IconButton(
              onPressed: onShare,
              icon: const Icon(Icons.share_outlined, size: IconSize.row),
              tooltip: 'اشتراک رسید بدهی',
            ),
            TextButton(
              onPressed: paid ? null : onSettle,
              child: const Text('تسویه'),
            ),
          ],
        ),
        const Divider(height: 18),
      ],
    );
  }
}
