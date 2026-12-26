import 'dart:io';

import 'package:android_intent_plus/android_intent.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';

import '../../services/bakery_api.dart';
import '../../theme/app_theme.dart';
import '../../utils/formatters.dart';
import '../../utils/json.dart';
import '../../widgets/common.dart';

/// ساخت متن فارسی خوانا و یک‌صفحه‌ای برای کپی یا اشتراک‌گذاری در بله و واتساپ.
String buildMonthlyPartnerSummaryText({
  required String bakeryName,
  required String periodLabel,
  required Map<String, dynamic> report,
  required Map<String, dynamic> split,
}) {
  final income = keyedGroup(report['income']);
  final expenses = keyedGroup(report['expenses']);
  final profit = keyedGroup(report['profit']);
  final byCategory = rowList(expenses['by_category']);
  final holders = rowList(split['holders']);

  final operatingCategories = <Map<String, dynamic>>[];
  Map<String, dynamic>? ownerWithdrawal;
  for (final cat in byCategory) {
    if ('${cat['category'] ?? ''}' == 'owner_withdrawal') {
      ownerWithdrawal = cat;
    } else {
      operatingCategories.add(cat);
    }
  }

  final isPositive = profit['is_positive'] != false;
  final lines = <String>[
    'گزارش مالی پایان ماه — $bakeryName',
    'دوره: $periodLabel',
    '────────────────────',
    'درآمدها:',
    '• فروش نان: ${income['bread_formatted'] ?? '—'}',
    '• فروش آرد: ${income['flour_formatted'] ?? '—'}',
    '• درآمد متفرقه: ${income['other_formatted'] ?? '—'}',
    'جمع درآمد: ${income['total_formatted'] ?? income['sales_formatted'] ?? '—'}',
    '',
    'هزینه‌های نانوایی:',
    '• هزینه‌های ثبت‌شده: ${expenses['recorded_formatted'] ?? '—'}',
    for (final cat in operatingCategories)
      '  - ${cat['label'] ?? cat['category'] ?? ''}: ${cat['amount_formatted'] ?? '—'}',
    '• حقوق پرداخت‌شده: ${expenses['salaries_paid_formatted'] ?? '—'}',
    if (expenses['purchases_formatted'] != null)
      '• فاکتورهای خرید: ${expenses['purchases_formatted']}',
    'جمع هزینه‌ها: ${expenses['total_formatted'] ?? '—'}',
    if (ownerWithdrawal != null) ...[
      '',
      'برداشت مالک (جدا از هزینهٔ نانوایی): ${ownerWithdrawal['amount_formatted'] ?? '—'}',
    ],
    '',
    '${isPositive ? 'سود خالص' : 'زیان خالص'}: ${profit['formatted'] ?? '—'}',
  ];

  if (holders.isNotEmpty) {
    lines.add('');
    lines.add('سهم شرکا:');
    for (final h in holders) {
      final name = '${h['name'] ?? 'شریک'}';
      final dang = '${h['dang_label'] ?? ''}'.trim();
      final amount = '${h['amount_formatted'] ?? '—'}';
      final dangPart = dang.isEmpty ? '' : ' ($dang)';
      lines.add('• $name$dangPart: $amount');
    }
  }

  return persianDigits(lines.join('\n'));
}

/// نمایش برگهٔ یک‌صفحه‌ای خلاصهٔ پایان ماه برای شرکا با دکمهٔ کپی و اشتراک‌گذاری.
Future<void> showMonthlyPartnerSummarySheet(
  BuildContext context, {
  required BakeryApi api,
  required String from,
  required String to,
  String? bakeryName,
  String? periodLabel,
  Map<String, dynamic>? initialReport,
}) {
  return showModalBottomSheet<void>(
    context: context,
    isScrollControlled: true,
    useSafeArea: true,
    showDragHandle: true,
    builder: (_) => MonthlyPartnerSummarySheet(
      api: api,
      from: from,
      to: to,
      bakeryName: bakeryName ?? 'نانوایی',
      periodLabel: periodLabel,
      initialReport: initialReport,
    ),
  );
}

class MonthlyPartnerSummarySheet extends StatefulWidget {
  const MonthlyPartnerSummarySheet({
    super.key,
    required this.api,
    required this.from,
    required this.to,
    required this.bakeryName,
    this.periodLabel,
    this.initialReport,
  });

  final BakeryApi api;
  final String from;
  final String to;
  final String bakeryName;
  final String? periodLabel;
  final Map<String, dynamic>? initialReport;

  @override
  State<MonthlyPartnerSummarySheet> createState() =>
      _MonthlyPartnerSummarySheetState();
}

typedef _SummaryBundle = ({
  Map<String, dynamic> report,
  Map<String, dynamic> split,
});

class _MonthlyPartnerSummarySheetState
    extends State<MonthlyPartnerSummarySheet> {
  late Future<_SummaryBundle> _future;

  @override
  void initState() {
    super.initState();
    _future = _load();
  }

  Future<_SummaryBundle> _load() async {
    final reportFuture = widget.initialReport != null
        ? Future.value(widget.initialReport!)
        : widget.api.financialReport(from: widget.from, to: widget.to);
    final splitFuture = widget.api
        .profitSplit(from: widget.from, to: widget.to)
        .catchError((_) => <String, dynamic>{'holders': <dynamic>[]});

    final results = await Future.wait<Map<String, dynamic>>([
      reportFuture,
      splitFuture,
    ]);
    final report = results[0];
    var split = results[1];
    if (rowList(split['holders']).isEmpty) {
      final fallback = keyedGroup(report['profit_split']);
      if (rowList(fallback['holders']).isNotEmpty) {
        split = fallback;
      }
    }
    return (report: report, split: split);
  }

  String _resolvedPeriod(Map<String, dynamic> report) {
    final fromJ = '${report['from_jalali'] ?? ''}'.trim();
    final toJ = '${report['to_jalali'] ?? ''}'.trim();
    if (fromJ.isNotEmpty && toJ.isNotEmpty) {
      return fromJ == toJ ? persianDigits(fromJ) : persianDigits('$fromJ تا $toJ');
    }
    if ((widget.periodLabel ?? '').trim().isNotEmpty) {
      return persianDigits(widget.periodLabel!.trim());
    }
    return persianDigits('${widget.from} تا ${widget.to}');
  }

  Future<void> _copyText(String text) async {
    await Clipboard.setData(ClipboardData(text: text));
    if (!mounted) return;
    showMessage(context, 'خلاصهٔ ماه کپی شد؛ در بله یا واتساپ بچسبانید.');
  }

  Future<void> _shareText(String text, String subject) async {
    if (Platform.isAndroid) {
      try {
        final intent = AndroidIntent(
          action: 'android.intent.action.SEND',
          type: 'text/plain',
          arguments: <String, dynamic>{
            'android.intent.extra.SUBJECT': subject,
            'android.intent.extra.TEXT': text,
          },
        );
        await intent.launch();
        return;
      } catch (_) {
        // در صورت نبود اپ اشتراک‌گذاری، متن را کپی می‌کنیم تا کار کاربر متوقف نشود.
      }
    }
    await _copyText(text);
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final textTheme = Theme.of(context).textTheme;

    return DraggableScrollableSheet(
      expand: false,
      initialChildSize: 0.85,
      minChildSize: 0.5,
      maxChildSize: 0.95,
      builder: (context, scrollController) {
        return FutureBuilder<_SummaryBundle>(
          future: _future,
          builder: (context, snap) {
            if (snap.connectionState == ConnectionState.waiting) {
              return const Padding(
                padding: EdgeInsets.all(32),
                child: Center(child: CircularProgressIndicator()),
              );
            }
            if (snap.hasError || !snap.hasData) {
              return Padding(
                padding: const EdgeInsets.all(20),
                child: ErrorBox(
                  message: '${snap.error ?? 'خطا در دریافت خلاصهٔ ماه'}',
                  onRetry: () => setState(() => _future = _load()),
                ),
              );
            }

            final bundle = snap.data!;
            final report = bundle.report;
            final split = bundle.split;
            final period = _resolvedPeriod(report);
            final income = keyedGroup(report['income']);
            final expenses = keyedGroup(report['expenses']);
            final profit = keyedGroup(report['profit']);
            final byCategory = rowList(expenses['by_category']);
            final holders = rowList(split['holders']);

            final operatingCategories = <Map<String, dynamic>>[];
            Map<String, dynamic>? ownerWithdrawal;
            for (final cat in byCategory) {
              if ('${cat['category'] ?? ''}' == 'owner_withdrawal') {
                ownerWithdrawal = cat;
              } else {
                operatingCategories.add(cat);
              }
            }

            final isPositive = profit['is_positive'] != false;
            final formattedText = buildMonthlyPartnerSummaryText(
              bakeryName: widget.bakeryName,
              periodLabel: period,
              report: report,
              split: split,
            );

            return Column(
              children: [
                Expanded(
                  child: ListView(
                    controller: scrollController,
                    padding: const EdgeInsets.fromLTRB(20, 4, 20, 16),
                    children: [
                      Text(
                        'خروجی خلاصهٔ پایان ماه',
                        style: textTheme.titleLarge?.copyWith(
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                      const SizedBox(height: 4),
                      Text(
                        '${widget.bakeryName}  •  $period',
                        style: textTheme.bodySmall?.copyWith(
                          color: scheme.onSurfaceVariant,
                        ),
                      ),
                      const SizedBox(height: 14),
                      _SummaryCard(
                        title: 'درآمدها',
                        rows: [
                          ('فروش نان', '${income['bread_formatted'] ?? '—'}'),
                          ('فروش آرد', '${income['flour_formatted'] ?? '—'}'),
                          ('درآمد متفرقه', '${income['other_formatted'] ?? '—'}'),
                        ],
                        totalLabel: 'جمع درآمد',
                        totalValue:
                            '${income['total_formatted'] ?? income['sales_formatted'] ?? '—'}',
                        totalColor: AppColors.moneyIn,
                      ),
                      const SizedBox(height: 12),
                      _SummaryCard(
                        title: 'هزینه‌های نانوایی',
                        rows: [
                          ('هزینه‌های ثبت‌شده', '${expenses['recorded_formatted'] ?? '—'}'),
                          for (final cat in operatingCategories)
                            (
                              '  • ${cat['label'] ?? cat['category'] ?? ''}',
                              '${cat['amount_formatted'] ?? '—'}',
                            ),
                          ('حقوق پرداخت‌شده', '${expenses['salaries_paid_formatted'] ?? '—'}'),
                          if (expenses['purchases_formatted'] != null)
                            ('فاکتورهای خرید', '${expenses['purchases_formatted']}'),
                        ],
                        totalLabel: 'جمع هزینه‌ها',
                        totalValue: '${expenses['total_formatted'] ?? '—'}',
                        totalColor: AppColors.moneyOut,
                      ),
                      if (ownerWithdrawal != null) ...[
                        const SizedBox(height: 10),
                        Card(
                          child: ListTile(
                            dense: true,
                            title: const Text('برداشت مالک'),
                            subtitle: const Text('جدا از هزینهٔ نانوایی'),
                            trailing: Text(
                              persianDigits('${ownerWithdrawal['amount_formatted'] ?? '—'}'),
                              style: textTheme.titleSmall?.copyWith(
                                fontWeight: FontWeight.w700,
                              ),
                            ),
                          ),
                        ),
                      ],
                      const SizedBox(height: 12),
                      Card(
                        color: (isPositive ? AppColors.moneyIn : AppColors.moneyOut)
                            .withValues(alpha: 0.1),
                        child: Padding(
                          padding: const EdgeInsets.symmetric(
                              horizontal: 16, vertical: 14),
                          child: Row(
                            children: [
                              Expanded(
                                child: Text(
                                  isPositive ? 'سود خالص ماه' : 'زیان خالص ماه',
                                  style: textTheme.titleMedium?.copyWith(
                                    fontWeight: FontWeight.w700,
                                  ),
                                ),
                              ),
                              Text(
                                persianDigits('${profit['formatted'] ?? '—'}'),
                                style: textTheme.titleMedium?.copyWith(
                                  fontWeight: FontWeight.w800,
                                  color: isPositive
                                      ? AppColors.moneyIn
                                      : AppColors.moneyOut,
                                ),
                              ),
                            ],
                          ),
                        ),
                      ),
                      if (holders.isNotEmpty) ...[
                        const SizedBox(height: 12),
                        _SummaryCard(
                          title: 'سهم شرکا',
                          rows: [
                            for (final h in holders)
                              (
                                '${h['name'] ?? 'شریک'}${('${h['dang_label'] ?? ''}'.trim().isEmpty) ? '' : ' (${h['dang_label']})'}',
                                '${h['amount_formatted'] ?? '—'}',
                              ),
                          ],
                        ),
                      ],
                    ],
                  ),
                ),
                Padding(
                  padding: const EdgeInsets.fromLTRB(20, 8, 20, 16),
                  child: Row(
                    children: [
                      Expanded(
                        child: FilledButton.icon(
                          key: const Key('monthly-summary-copy-btn'),
                          onPressed: () => _copyText(formattedText),
                          icon: const Icon(Icons.copy_rounded,
                              size: IconSize.button),
                          label: const Text('کپی متن'),
                        ),
                      ),
                      const SizedBox(width: 10),
                      Expanded(
                        child: OutlinedButton.icon(
                          key: const Key('monthly-summary-share-btn'),
                          onPressed: () => _shareText(
                            formattedText,
                            'خلاصهٔ مالی ${widget.bakeryName} — $period',
                          ),
                          icon: const Icon(Icons.share_rounded,
                              size: IconSize.button),
                          label: const Text('اشتراک‌گذاری'),
                        ),
                      ),
                    ],
                  ),
                ),
              ],
            );
          },
        );
      },
    );
  }
}

class _SummaryCard extends StatelessWidget {
  const _SummaryCard({
    required this.title,
    required this.rows,
    this.totalLabel,
    this.totalValue,
    this.totalColor,
  });

  final String title;
  final List<(String, String)> rows;
  final String? totalLabel;
  final String? totalValue;
  final Color? totalColor;

  @override
  Widget build(BuildContext context) {
    final textTheme = Theme.of(context).textTheme;
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              title,
              style: textTheme.titleSmall?.copyWith(fontWeight: FontWeight.w700),
            ),
            const SizedBox(height: 8),
            for (final (label, value) in rows)
              Padding(
                padding: const EdgeInsets.symmetric(vertical: 3),
                child: Row(
                  children: [
                    Expanded(
                      child: Text(
                        persianDigits(label),
                        style: textTheme.bodyMedium,
                      ),
                    ),
                    const SizedBox(width: 8),
                    Text(
                      persianDigits(value),
                      style: textTheme.bodyMedium?.copyWith(
                        fontWeight: FontWeight.w600,
                      ),
                    ),
                  ],
                ),
              ),
            if (totalLabel != null && totalValue != null) ...[
              const Divider(height: 16),
              Row(
                children: [
                  Expanded(
                    child: Text(
                      totalLabel!,
                      style: textTheme.titleSmall
                          ?.copyWith(fontWeight: FontWeight.w700),
                    ),
                  ),
                  Text(
                    persianDigits(totalValue!),
                    style: textTheme.titleSmall?.copyWith(
                      fontWeight: FontWeight.w800,
                      color: totalColor,
                    ),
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
