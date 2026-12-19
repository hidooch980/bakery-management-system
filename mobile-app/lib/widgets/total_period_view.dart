import 'package:flutter/material.dart';
import 'package:intl/intl.dart' as intl;

import '../theme/app_theme.dart';
import '../utils/formatters.dart';
import 'daily_flour_quota.dart';

/// رنگ‌های استاندارد وضعیت سهمیه در «دوره کل».
const Color _kRemainingGreenDark = Color(0xFF4CBF87);
const Color _kRemainingGreenLight = Color(0xFF1E8753);
const Color _kOverRedDark = Color(0xFFF07C6E);
const Color _kOverRedLight = Color(0xFFC94436);

int _asInt(Object? value) => switch (value) {
      final num n => n.toInt(),
      final String s => int.tryParse(s) ?? 0,
      _ => 0,
    };

String _fmtBread(int value) {
  final formatted = intl.NumberFormat('#,###', 'en_US').format(value.abs());
  return persianDigits(formatted);
}

String _periodShortLabel(Map<String, dynamic> period, int index) {
  final label = (period['label'] as String?)?.trim() ?? '';
  if (label.isNotEmpty) return label;
  final number = _asInt(period['number']);
  final displayNum = number > 0 ? number : index + 1;
  return 'دوره ${persianDigits('$displayNum')}';
}

/// نوار تب‌های انتخاب دوره (دوره‌های تکی + «دوره کل»).
///
/// دوره‌های تکی بدون تغییر باقی می‌مانند و «دوره کل» کنار آن‌ها قرار می‌گیرد.
class PeriodTabsBar extends StatelessWidget {
  const PeriodTabsBar({
    super.key,
    required this.periods,
    required this.hasWholePeriod,
    required this.selectedIndex,
    required this.onSelected,
  });

  final List<Map<String, dynamic>> periods;
  final bool hasWholePeriod;

  /// اندیس دوره تکی انتخاب‌شده، یا -1 برای «دوره کل».
  final int selectedIndex;
  final ValueChanged<int> onSelected;

  static const int wholePeriodIndex = -1;

  @override
  Widget build(BuildContext context) {
    final totalTabs = periods.length + (hasWholePeriod ? 1 : 0);
    if (totalTabs <= 1) return const SizedBox.shrink();

    final pills = <Widget>[
      for (var i = 0; i < periods.length; i++)
        _PeriodPill(
          key: Key('period-tab-$i'),
          label: _periodShortLabel(periods[i], i),
          selected: selectedIndex == i,
          onTap: () => onSelected(i),
        ),
      if (hasWholePeriod)
        _PeriodPill(
          key: const Key('period-tab-whole'),
          label: 'دوره کل',
          selected: selectedIndex == wholePeriodIndex,
          onTap: () => onSelected(wholePeriodIndex),
        ),
    ];

    if (totalTabs <= 4) {
      return Padding(
        padding: const EdgeInsets.only(bottom: 12),
        child: Row(
          children: [
            for (var i = 0; i < pills.length; i++) ...[
              Expanded(child: pills[i]),
              if (i != pills.length - 1) const SizedBox(width: 8),
            ],
          ],
        ),
      );
    }

    return Padding(
      padding: const EdgeInsets.only(bottom: 12),
      child: SingleChildScrollView(
        scrollDirection: Axis.horizontal,
        child: Row(
          children: [
            for (var i = 0; i < pills.length; i++) ...[
              pills[i],
              if (i != pills.length - 1) const SizedBox(width: 8),
            ],
          ],
        ),
      ),
    );
  }
}

class _PeriodPill extends StatelessWidget {
  const _PeriodPill({
    super.key,
    required this.label,
    required this.selected,
    required this.onTap,
  });

  final String label;
  final bool selected;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final bg = selected ? AppColors.signal : scheme.surfaceContainerHighest;
    final fg = selected ? AppColors.onSignal : scheme.onSurfaceVariant;

    return Material(
      color: bg,
      borderRadius: BorderRadius.circular(Corner.control),
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(Corner.control),
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 10),
          child: Center(
            child: Text(
              label,
              maxLines: 1,
              overflow: TextOverflow.ellipsis,
              style: theme.textTheme.labelMedium?.copyWith(
                color: fg,
                fontWeight: selected ? FontWeight.w800 : FontWeight.w600,
              ),
            ),
          ),
        ),
      ),
    );
  }
}

/// نمای ساده، خوانا و بی‌ابهام «دوره کل» برای فروشنده و مدیر.
///
/// به‌جای واژهٔ مبهم «اضافه»، وضعیت دقیقاً با یکی از سه عبارت زیر بیان می‌شود:
/// - «X نان مانده از سهمیه» (سبز)
/// - «X نان بیشتر از سهمیه» (قرمز)
/// - «دقیقاً مطابق سهمیه» (سبز)
class TotalPeriodView extends StatefulWidget {
  const TotalPeriodView({
    super.key,
    required this.wholePeriod,
    this.periods = const [],
    this.showDailyQuota = false,
  });

  final Map<String, dynamic> wholePeriod;
  final List<Map<String, dynamic>> periods;
  final bool showDailyQuota;

  static const int initialBreakdownLimit = 4;

  @override
  State<TotalPeriodView> createState() => _TotalPeriodViewState();
}

class _TotalPeriodViewState extends State<TotalPeriodView> {
  bool _showAll = false;

  List<Map<String, dynamic>> _breakdownRows() {
    final raw = widget.wholePeriod['breakdown'];
    if (raw is List && raw.isNotEmpty) {
      return raw.whereType<Map>().map((e) => Map<String, dynamic>.from(e)).toList();
    }
    return widget.periods;
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final dark = theme.brightness == Brightness.dark;

    final allocated = _asInt(widget.wholePeriod['allocated_bread_count']);
    final baked = _asInt(widget.wholePeriod['card_bread_count']);
    final remainder = widget.wholePeriod.containsKey('bread_remainder')
        ? _asInt(widget.wholePeriod['bread_remainder'])
        : allocated - baked;

    final isOver = remainder < 0;
    final isExact = remainder == 0;

    final green = dark ? _kRemainingGreenDark : _kRemainingGreenLight;
    final red = dark ? _kOverRedDark : _kOverRedLight;
    final statusColor = isOver ? red : green;

    final headline = isExact
        ? 'دقیقاً مطابق سهمیه'
        : isOver
            ? '${_fmtBread(remainder)} نان بیشتر از سهمیه'
            : '${_fmtBread(remainder)} نان مانده از سهمیه';

    final hint = isExact
        ? 'جمع پخت همهٔ دوره‌ها دقیقاً برابر با سقف سهمیه است'
        : isOver
            ? '${_fmtBread(remainder)} نان مازاد بر سقف سهمیه پخته شده'
            : '${_fmtBread(remainder)} نان دیگر تا سقف سهمیه جا داری بپزی';

    final signedNet = isExact
        ? '۰'
        : isOver
            ? '-${_fmtBread(remainder)}'
            : '+${_fmtBread(remainder)}';

    final breakdown = _breakdownRows();
    final hasMore = breakdown.length > TotalPeriodView.initialBreakdownLimit;
    final visibleRows = hasMore && !_showAll
        ? breakdown.sublist(breakdown.length - TotalPeriodView.initialBreakdownLimit)
        : breakdown;

    final cardTint = statusColor.withValues(alpha: dark ? 0.14 : 0.10);
    final cardBorder = statusColor.withValues(alpha: dark ? 0.45 : 0.35);

    return Column(
      key: const Key('total-period-view'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (widget.showDailyQuota)
          Padding(
            padding: const EdgeInsets.only(bottom: 10),
            child: DailyFlourQuota(period: widget.wholePeriod),
          ),

        // ۱) کارت وضعیت کل
        Container(
          key: const Key('total-period-status-card'),
          padding: const EdgeInsets.symmetric(horizontal: 18, vertical: 18),
          decoration: BoxDecoration(
            color: cardTint,
            borderRadius: BorderRadius.circular(Corner.card),
            border: Border.all(color: cardBorder),
          ),
          child: Column(
            children: [
              Text(
                'ماندهٔ کل همهٔ دوره‌ها',
                style: theme.textTheme.bodySmall?.copyWith(
                  color: scheme.onSurfaceVariant,
                  fontWeight: FontWeight.w600,
                ),
              ),
              const SizedBox(height: 8),
              Text(
                headline,
                key: const Key('total-period-headline'),
                textAlign: TextAlign.center,
                style: theme.textTheme.titleLarge?.copyWith(
                  color: statusColor,
                  fontWeight: FontWeight.w900,
                ),
              ),
              const SizedBox(height: 6),
              Row(
                mainAxisAlignment: MainAxisAlignment.center,
                mainAxisSize: MainAxisSize.min,
                children: [
                  Icon(
                    isOver
                        ? Icons.error_outline_rounded
                        : Icons.check_circle_outline_rounded,
                    size: 16,
                    color: statusColor,
                  ),
                  const SizedBox(width: 6),
                  Flexible(
                    child: Text(
                      hint,
                      key: const Key('total-period-hint'),
                      textAlign: TextAlign.center,
                      style: theme.textTheme.bodySmall?.copyWith(
                        color: scheme.onSurface,
                        height: 1.5,
                      ),
                    ),
                  ),
                ],
              ),
            ],
          ),
        ),

        const SizedBox(height: 12),

        // ۲) سه عدد کل (کل سهمیه مجاز، کل نان پخته‌شده، ماندهٔ نهایی)
        Card(
          margin: EdgeInsets.zero,
          child: Padding(
            padding: const EdgeInsets.all(14),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(
                  'جمع همهٔ دوره‌ها',
                  style: theme.textTheme.titleSmall?.copyWith(
                    fontWeight: FontWeight.w800,
                  ),
                ),
                const SizedBox(height: 10),
                Row(
                  children: [
                    Expanded(
                      child: _KpiBox(
                        key: const Key('total-kpi-allocated'),
                        label: 'کل سهمیه مجاز',
                        value: _fmtBread(allocated),
                      ),
                    ),
                    const SizedBox(width: 8),
                    Expanded(
                      child: _KpiBox(
                        key: const Key('total-kpi-baked'),
                        label: 'کل نان پخته‌شده',
                        value: _fmtBread(baked),
                      ),
                    ),
                    const SizedBox(width: 8),
                    Expanded(
                      child: _KpiBox(
                        key: const Key('total-kpi-net'),
                        label: 'ماندهٔ نهایی',
                        value: signedNet,
                        valueColor: statusColor,
                      ),
                    ),
                  ],
                ),
              ],
            ),
          ),
        ),

        if (breakdown.isNotEmpty) ...[
          const SizedBox(height: 12),

          // ۳) خلاصهٔ دوره‌ها («چرا این عدد شد؟»)
          Card(
            margin: EdgeInsets.zero,
            child: Padding(
              padding: const EdgeInsets.all(14),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Text(
                    'چرا این عدد شد؟',
                    style: theme.textTheme.titleSmall?.copyWith(
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                  const SizedBox(height: 10),
                  for (var i = 0; i < visibleRows.length; i++) ...[
                    _BreakdownRow(
                      label: _periodShortLabel(visibleRows[i], i),
                      remainder: _asInt(visibleRows[i]['bread_remainder']),
                      green: green,
                      red: red,
                    ),
                    Divider(
                      height: 16,
                      color: scheme.outlineVariant.withValues(alpha: 0.5),
                    ),
                  ],
                  _BreakdownRow(
                    label: 'جمع کل',
                    remainder: remainder,
                    green: green,
                    red: red,
                    bold: true,
                  ),
                  if (hasMore) ...[
                    const SizedBox(height: 8),
                    Align(
                      alignment: Alignment.center,
                      child: TextButton(
                        key: const Key('total-period-toggle-all'),
                        onPressed: () => setState(() => _showAll = !_showAll),
                        child: Text(
                          _showAll
                              ? 'نمایش کمتر'
                              : 'مشاهده همه (${persianDigits('${breakdown.length}')} دوره)',
                        ),
                      ),
                    ),
                  ],
                ],
              ),
            ),
          ),
        ],
      ],
    );
  }
}

class _KpiBox extends StatelessWidget {
  const _KpiBox({
    super.key,
    required this.label,
    required this.value,
    this.valueColor,
  });

  final String label;
  final String value;
  final Color? valueColor;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;

    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 6, vertical: 12),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerHighest.withValues(alpha: 0.55),
        borderRadius: BorderRadius.circular(Corner.control),
      ),
      child: Column(
        children: [
          Text(
            label,
            textAlign: TextAlign.center,
            maxLines: 2,
            overflow: TextOverflow.ellipsis,
            style: theme.textTheme.bodySmall?.copyWith(
              color: scheme.onSurfaceVariant,
              fontSize: 11,
            ),
          ),
          const SizedBox(height: 6),
          Text(
            value,
            textAlign: TextAlign.center,
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            style: theme.textTheme.titleMedium?.copyWith(
              fontWeight: FontWeight.w900,
              color: valueColor ?? scheme.onSurface,
              fontFeatures: const [FontFeature.tabularFigures()],
            ),
          ),
        ],
      ),
    );
  }
}

class _BreakdownRow extends StatelessWidget {
  const _BreakdownRow({
    required this.label,
    required this.remainder,
    required this.green,
    required this.red,
    this.bold = false,
  });

  final String label;
  final int remainder;
  final Color green;
  final Color red;
  final bool bold;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final isOver = remainder < 0;
    final isExact = remainder == 0;
    final color = isOver ? red : green;

    final deltaText = isExact
        ? 'مطابق سهمیه'
        : isOver
            ? '${_fmtBread(remainder)} نان بیشتر'
            : '${_fmtBread(remainder)} نان مانده';

    return Row(
      children: [
        Expanded(
          child: Text(
            label,
            style: theme.textTheme.bodyMedium?.copyWith(
              fontWeight: bold ? FontWeight.w800 : FontWeight.w500,
            ),
          ),
        ),
        Text(
          deltaText,
          style: theme.textTheme.bodyMedium?.copyWith(
            color: color,
            fontWeight: bold ? FontWeight.w900 : FontWeight.w700,
            fontFeatures: const [FontFeature.tabularFigures()],
          ),
        ),
      ],
    );
  }
}
