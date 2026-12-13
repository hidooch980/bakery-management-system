import 'package:flutter/material.dart';

import '../models/settlement_request.dart';
import '../theme/app_theme.dart';
import '../utils/formatters.dart';

/// «کسری‌های روزانه»: the bread nobody paid for that is still on the
/// seller's account, one row per day, newest first.
///
/// It stands directly above the settlement button, so a seller sees what
/// the handover is for and sends it from the same place. The first
/// [visibleRows] days are shown; any more sit behind one «نمایش همهٔ N روز».
/// Nothing is drawn when there are no shortages.
class DailyShortagesList extends StatefulWidget {
  const DailyShortagesList({
    super.key,
    required this.days,
    this.visibleRows = 5,
  });

  final List<DailyShortage> days;
  final int visibleRows;

  @override
  State<DailyShortagesList> createState() => _DailyShortagesListState();
}

class _DailyShortagesListState extends State<DailyShortagesList> {
  bool _all = false;

  @override
  Widget build(BuildContext context) {
    final days = widget.days;

    if (days.isEmpty) return const SizedBox.shrink();

    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final canFold = days.length > widget.visibleRows;
    final shown = _all || !canFold ? days : days.take(widget.visibleRows);

    return Container(
      key: const Key('daily-shortages'),
      padding: const EdgeInsets.fromLTRB(12, 10, 12, 6),
      decoration: BoxDecoration(
        color: AppColors.moneyOut.withValues(alpha: 0.07),
        borderRadius: BorderRadius.circular(Corner.control),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              const Icon(Icons.remove_shopping_cart_rounded,
                  size: IconSize.row, color: AppColors.moneyOut),
              const SizedBox(width: 8),
              Text(
                'کسری‌های روزانه',
                style: theme.textTheme.titleSmall
                    ?.copyWith(fontWeight: FontWeight.w700),
              ),
            ],
          ),
          const SizedBox(height: 6),
          for (final day in shown)
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 4),
              child: Row(
                children: [
                  Expanded(
                    child: Text(
                      day.dayLabel,
                      style: theme.textTheme.bodySmall,
                    ),
                  ),
                  Text(
                    persianDigits('${day.loaves} نان'),
                    style: theme.textTheme.bodySmall
                        ?.copyWith(color: scheme.onSurfaceVariant),
                  ),
                  const SizedBox(width: 12),
                  SizedBox(
                    width: 104,
                    child: Text(
                      day.amountFormatted,
                      textAlign: TextAlign.end,
                      style: theme.textTheme.bodySmall?.copyWith(
                        fontWeight: FontWeight.w700,
                        color: AppColors.moneyOut,
                      ),
                    ),
                  ),
                ],
              ),
            ),
          if (canFold)
            Align(
              alignment: AlignmentDirectional.centerStart,
              child: TextButton(
                key: const Key('daily-shortages-toggle'),
                onPressed: () => setState(() => _all = !_all),
                child: Text(_all
                    ? 'کمتر'
                    : persianDigits('نمایش همهٔ ${days.length} روز')),
              ),
            ),
        ],
      ),
    );
  }
}
