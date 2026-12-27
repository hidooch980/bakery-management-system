import 'package:flutter/material.dart';

import '../models/smart_finance.dart';
import '../services/bakery_api.dart';
import '../theme/app_theme.dart';
import '../utils/formatters.dart';

/// کارت هوشمند خانهٔ مدیر: پیش‌بینی فردا، هشدارها (سهمیه آرد، افت
/// فروش، بدهی عقب‌افتاده)، پیشنهاد شیفت و خلاصهٔ سادهٔ مدیر.
/// اگر سرور هنوز این بخش را ندارد، کارت خودش را نشان نمی‌دهد تا خانه
/// شلوغ و خراب دیده نشود؛ خطا در گزارش کامل مالی گفته می‌شود.
class SmartOverviewCard extends StatefulWidget {
  const SmartOverviewCard({super.key, required this.api, this.onOpenFinance});

  final BakeryApi api;
  final VoidCallback? onOpenFinance;

  @override
  State<SmartOverviewCard> createState() => _SmartOverviewCardState();
}

class _SmartOverviewCardState extends State<SmartOverviewCard> {
  late Future<SmartOverview> _overview;

  @override
  void initState() {
    super.initState();
    _overview = widget.api.smartOverview();
  }

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<SmartOverview>(
      future: _overview,
      builder: (context, snapshot) {
        if (snapshot.connectionState == ConnectionState.waiting) {
          // بدون چرخانک: خانه نباید منتظر این کارت بماند و صفحهٔ خانه
          // با انیمیشن همیشگی هیچ‌وقت «آرام» نمی‌شود.
          return const Card(
            child: Padding(
              padding: EdgeInsets.all(18),
              child: Row(
                children: [
                  Icon(Icons.auto_graph_rounded, size: IconSize.button),
                  SizedBox(width: 10),
                  Expanded(child: Text('پیش‌بینی و هشدارها در راه است…')),
                ],
              ),
            ),
          );
        }
        if (snapshot.hasError ||
            snapshot.data == null ||
            snapshot.data!.isEmpty) {
          return const SizedBox.shrink();
        }
        return _card(context, snapshot.data!);
      },
    );
  }

  Widget _card(BuildContext context, SmartOverview data) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final forecast = data.forecastTomorrow;

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(18),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Row(
              children: [
                const Icon(Icons.auto_graph_rounded, size: IconSize.button),
                const SizedBox(width: 8),
                Text('پیش‌بینی و هشدار هوشمند',
                    style: theme.textTheme.titleSmall
                        ?.copyWith(fontWeight: FontWeight.w800)),
              ],
            ),
            if (forecast != null) ...[
              const SizedBox(height: 12),
              Text(
                persianDigits(
                  'فردا حدود ${forecast.breadCount ?? '—'} نان'
                  '${forecast.doughKg != null ? ' — خمیر ${forecast.doughKg!.toStringAsFixed(1)} کیلو' : ''}'
                  '${forecast.confidencePercent != null ? ' (اطمینان ${forecast.confidencePercent!.round()}٪)' : ''}',
                ),
                style: theme.textTheme.titleMedium
                    ?.copyWith(fontWeight: FontWeight.w700),
              ),
              if (forecast.basis != null && forecast.basis!.isNotEmpty)
                Text(forecast.basis!,
                    style: theme.textTheme.bodySmall?.copyWith(color: muted)),
            ],
            for (final alert in data.alerts) ...[
              const SizedBox(height: 10),
              Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Icon(
                    alert.isDanger
                        ? Icons.error_rounded
                        : Icons.warning_amber_rounded,
                    size: IconSize.row,
                    color: alert.isDanger
                        ? theme.colorScheme.error
                        : AppColors.attention,
                  ),
                  const SizedBox(width: 8),
                  Expanded(child: Text(persianDigits(alert.message))),
                ],
              ),
            ],
            if (data.shiftSuggestion != null &&
                data.shiftSuggestion!.isNotEmpty) ...[
              const SizedBox(height: 10),
              Text('پیشنهاد شیفت: ${data.shiftSuggestion}',
                  style: theme.textTheme.bodyMedium),
            ],
            if (data.managerSummary != null &&
                data.managerSummary!.isNotEmpty) ...[
              const SizedBox(height: 10),
              Text(data.managerSummary!,
                  style: theme.textTheme.bodyMedium?.copyWith(color: muted)),
            ],
            if (widget.onOpenFinance != null) ...[
              const SizedBox(height: 16),
              FilledButton(
                key: const ValueKey('smart-open-finance'),
                onPressed: widget.onOpenFinance,
                style: FilledButton.styleFrom(
                  padding: const EdgeInsets.symmetric(vertical: 15),
                  backgroundColor: AppColors.signalFor(theme.brightness),
                  foregroundColor: AppColors.onSignal,
                  textStyle: theme.textTheme.titleMedium
                      ?.copyWith(fontWeight: FontWeight.w800),
                ),
                child: const Text('گزارش کامل امروز'),
              ),
            ],
          ],
        ),
      ),
    );
  }
}
