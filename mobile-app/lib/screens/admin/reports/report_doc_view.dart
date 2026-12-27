import 'dart:math' as math;

import 'package:fl_chart/fl_chart.dart';
import 'package:flutter/material.dart';

import '../../../theme/app_theme.dart';
import '../../../utils/formatters.dart';
import '../../../utils/json.dart';

/// فهرستِ ساده (عنوان ستون، برچسب، عدد)، هر شکلی که از سرور آمده باشد.
List<Object?> plainList(dynamic value) => switch (value) {
      List list => list,
      Map map => map.values.toList(),
      _ => const [],
    };

/// رنگِ یک «لحن» از سند گزارش: خوب، بد، هشدار یا کم‌رنگ.
Color? toneColor(BuildContext context, Object? tone) {
  final dark = Theme.of(context).brightness == Brightness.dark;

  return switch (tone) {
    'pos' => dark ? AppColors.successDark : AppColors.success,
    'neg' => Theme.of(context).colorScheme.error,
    'warn' => Colors.orange.shade700,
    'muted' => Theme.of(context).hintColor,
    _ => null,
  };
}

/// عادی‌سازی متن و ارقام فارسی/عربی برای جستجوی سریع در جدول‌های گزارش.
String normalizeReportSearch(String value) => latinDigits(value)
    .toLowerCase()
    .replaceAll('ي', 'ی')
    .replaceAll('ك', 'ک')
    .replaceAll('ة', 'ه')
    .replaceAll('\u200c', ' ')
    .replaceAll(RegExp(r'\s+'), ' ')
    .trim();

String _compactReportSearch(String value) => normalizeReportSearch(value)
    .replaceAll(',', '')
    .replaceAll('٬', '')
    .replaceAll('،', '')
    .replaceAll(' ', '');

/// استخراج عدد از متن فارسی/انگلیسی خانهٔ جدول برای مرتب‌سازی هوشمند.
double? parseReportNumeric(Object? cell) {
  if (cell is Map) {
    final raw = cell['raw'];
    if (raw is num) return raw.toDouble();
  }
  final text = cell is Map ? '${cell['text'] ?? ''}' : '${cell ?? ''}';
  final cleaned = latinDigits(text)
      .replaceAll('٬', '')
      .replaceAll(',', '')
      .replaceAll('،', '')
      .replaceAll('٫', '.')
      .replaceAll('−', '-')
      .replaceAll('▲', '')
      .replaceAll('▼', '')
      .replaceAll('٪', '')
      .replaceAll('%', '')
      .trim();
  if (cleaned.isEmpty || cleaned == '—' || cleaned == '-') return null;
  final direct = double.tryParse(cleaned);
  if (direct != null) return direct;
  // اگر واحد کنار عدد است (مثلاً «۱۲ کیسه» یا «۵۰۰۰۰۰ ریال»)، عدد اول را بخوان
  final match = RegExp(r'^-?\d+(?:\.\d+)?').firstMatch(cleaned);
  if (match == null) return null;
  // تاریخ مثل 1405/09/12 را به عنوان عدد ساده تلقی نکن
  if (cleaned.contains('/')) return null;
  return double.tryParse(match.group(0)!);
}

/// مقایسهٔ دو خانهٔ جدول برای مرتب‌سازی صعودی/نزولی.
int compareReportCells(Object? a, Object? b) {
  final na = parseReportNumeric(a);
  final nb = parseReportNumeric(b);
  if (na != null && nb != null) return na.compareTo(nb);
  final ta = normalizeReportSearch(a is Map ? '${a['text'] ?? ''}' : '${a ?? ''}');
  final tb = normalizeReportSearch(b is Map ? '${b['text'] ?? ''}' : '${b ?? ''}');
  return ta.compareTo(tb);
}

/// قالب فشردهٔ محور عمودی نمودار به فارسی تا روی گوشی‌های کوچک بریده نشود.
String formatCompactPersianAxis(double value) {
  final abs = value.abs();
  final sign = value < 0 ? '−' : '';
  String fmt(double v) {
    final s = v.toStringAsFixed(v == v.roundToDouble() ? 0 : 1);
    return persianDigits(s.replaceAll('.', '٫'));
  }

  if (abs >= 1e9) return '$sign${fmt(abs / 1e9)} م‌د';
  if (abs >= 1e6) return '$sign${fmt(abs / 1e6)} م';
  if (abs >= 1e3) return '$sign${fmt(abs / 1e3)} هـ';
  return '$sign${fmt(abs)}';
}

/// بدنهٔ یک سند گزارش: کارت‌های رقم، یادداشت‌ها، جدول‌ها و نمودارها.
///
/// همان سندی است که پنل، اکسل و PDF نشان می‌دهند؛ اپ فقط آن را می‌چیند و
/// هیچ رقمی را خودش حساب نمی‌کند، تا دو جا دو عدد نشان ندهند.
class ReportDocView extends StatelessWidget {
  const ReportDocView({super.key, required this.doc});

  final Map<String, dynamic> doc;

  @override
  Widget build(BuildContext context) {
    final kpis = rowList(doc['kpis']);
    final notes = rowList(doc['notes']);
    final sections = rowList(doc['sections']);
    final previous =
        doc['previous'] is Map ? keyedGroup(doc['previous']) : null;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (previous != null)
          Padding(
            padding: const EdgeInsets.only(bottom: 8),
            child: Text('مقایسه با ${previous['label']}',
                style: Theme.of(context).textTheme.bodySmall),
          ),
        if (kpis.isNotEmpty)
          Wrap(
            spacing: 8,
            runSpacing: 8,
            children: [for (final k in kpis) _KpiCard(kpi: k)],
          ),
        for (final n in notes) _NoteBox(note: n),
        for (final s in sections) _SectionCard(section: s),
      ],
    );
  }
}

class _KpiCard extends StatelessWidget {
  const _KpiCard({required this.kpi});

  final Map kpi;

  @override
  Widget build(BuildContext context) {
    final change = kpi['change'] is Map ? keyedGroup(kpi['change']) : null;
    final width = (MediaQuery.sizeOf(context).width - 40) / 2;

    return SizedBox(
      width: width.clamp(140, 260).toDouble(),
      child: Card(
        margin: EdgeInsets.zero,
        child: Padding(
          padding: const EdgeInsets.all(10),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text('${kpi['label']}',
                  style: Theme.of(context).textTheme.bodySmall),
              const SizedBox(height: 4),
              Text(
                '${kpi['value']}',
                style: Theme.of(context).textTheme.titleMedium?.copyWith(
                      fontWeight: FontWeight.bold,
                      color: toneColor(context, kpi['tone']),
                    ),
              ),
              if (change != null && change['text'] != null)
                Text('${change['text']}',
                    style: TextStyle(
                        fontSize: 12,
                        color: toneColor(context, change['tone']))),
              if (kpi['note'] != null)
                Text('${kpi['note']}',
                    style: Theme.of(context).textTheme.bodySmall),
            ],
          ),
        ),
      ),
    );
  }
}

class _NoteBox extends StatelessWidget {
  const _NoteBox({required this.note});

  final Map note;

  @override
  Widget build(BuildContext context) {
    final kind = note['kind'];
    final text = '${note['text'] ?? ''}';
    final color = kind == 'bad'
        ? Theme.of(context).colorScheme.error
        : kind == 'warn'
            ? Colors.orange.shade700
            : AppColors.info;

    final isSmart = text.startsWith('تحلیل هوشمند') ||
        text.startsWith('میانگین روزانه') ||
        text.startsWith('هشدار') ||
        text.startsWith('افت بازده');
    final icon = kind == 'bad'
        ? Icons.error_outline_rounded
        : kind == 'warn'
            ? Icons.warning_amber_rounded
            : Icons.auto_awesome_rounded;

    return Container(
      margin: const EdgeInsets.only(top: 10),
      padding: const EdgeInsets.all(10),
      decoration: BoxDecoration(
        border: BorderDirectional(start: BorderSide(color: color, width: 4)),
        color: color.withValues(alpha: 0.08),
        borderRadius: BorderRadius.circular(8),
      ),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          if (isSmart) ...[
            Padding(
              padding: const EdgeInsets.only(top: 2, left: 8),
              child: Icon(icon, size: 18, color: color),
            ),
          ],
          Expanded(child: Text(text)),
        ],
      ),
    );
  }
}

class _SectionCard extends StatefulWidget {
  const _SectionCard({required this.section});

  final Map section;

  @override
  State<_SectionCard> createState() => _SectionCardState();
}

class _SectionCardState extends State<_SectionCard> {
  final TextEditingController _search = TextEditingController();
  int? _sortColumn;
  bool _sortAscending = false;

  @override
  void dispose() {
    _search.dispose();
    super.dispose();
  }

  void _onSort(int columnIndex) {
    setState(() {
      if (_sortColumn == columnIndex) {
        _sortAscending = !_sortAscending;
      } else {
        _sortColumn = columnIndex;
        // ستون عددی را پیش‌فرض نزولی (بیشترین به کمترین) مرتب کن
        _sortAscending = columnIndex == 0;
      }
    });
  }

  @override
  Widget build(BuildContext context) {
    final section = widget.section;
    final columns = plainList(section['columns']);
    final allRows = plainList(section['rows']).map(plainList).toList();
    final foot = section['foot'] == null ? null : plainList(section['foot']);
    final chart = section['chart'] is Map ? keyedGroup(section['chart']) : null;
    final showSearch = columns.isNotEmpty && allRows.length > 5;

    final query = _search.text;
    final normQ = normalizeReportSearch(query);
    final compactQ = _compactReportSearch(query);

    var visibleRows = allRows;
    if (showSearch && normQ.isNotEmpty) {
      visibleRows = allRows.where((r) {
        final joined = r.map(_text).join(' ');
        if (normalizeReportSearch(joined).contains(normQ)) return true;
        if (compactQ.isNotEmpty &&
            _compactReportSearch(joined).contains(compactQ)) {
          return true;
        }
        return false;
      }).toList();
    }

    if (_sortColumn != null &&
        _sortColumn! >= 0 &&
        _sortColumn! < columns.length &&
        visibleRows.length > 1) {
      final col = _sortColumn!;
      visibleRows = List<List<Object?>>.from(visibleRows)
        ..sort((a, b) {
          final va = col < a.length ? a[col] : null;
          final vb = col < b.length ? b[col] : null;
          final cmp = compareReportCells(va, vb);
          return _sortAscending ? cmp : -cmp;
        });
    }

    return Card(
      margin: const EdgeInsets.only(top: 12),
      child: Padding(
        padding: const EdgeInsets.all(10),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text('${section['title']}',
                style: Theme.of(context)
                    .textTheme
                    .titleSmall
                    ?.copyWith(fontWeight: FontWeight.bold)),
            if (section['note'] != null)
              Padding(
                padding: const EdgeInsets.only(top: 4),
                child: Text('${section['note']}',
                    style: Theme.of(context).textTheme.bodySmall),
              ),
            if (chart != null) ReportChart(chart: chart),
            if (showSearch) ...[
              const SizedBox(height: 8),
              TextField(
                key: const Key('report-section-search'),
                controller: _search,
                onChanged: (_) => setState(() {}),
                decoration: InputDecoration(
                  isDense: true,
                  hintText: 'جستجو در جدول…',
                  prefixIcon: const Icon(Icons.search_rounded, size: 18),
                  suffixIcon: _search.text.isEmpty
                      ? null
                      : IconButton(
                          key: const Key('report-section-search-clear'),
                          tooltip: 'پاک کردن',
                          onPressed: () => setState(_search.clear),
                          icon: const Icon(Icons.close_rounded, size: 18),
                        ),
                ),
              ),
            ],
            if (columns.isNotEmpty && (allRows.isNotEmpty || foot != null))
              visibleRows.isEmpty && foot == null
                  ? Padding(
                      padding: const EdgeInsets.symmetric(vertical: 12),
                      child: Text(
                        'موردی با این جستجو پیدا نشد.',
                        textAlign: TextAlign.center,
                        style: Theme.of(context).textTheme.bodySmall,
                      ),
                    )
                  : SingleChildScrollView(
                      scrollDirection: Axis.horizontal,
                      child: DataTable(
                        headingRowHeight: 38,
                        dataRowMinHeight: 30,
                        dataRowMaxHeight: 44,
                        columnSpacing: 16,
                        sortColumnIndex: _sortColumn,
                        sortAscending: _sortAscending,
                        columns: [
                          for (var i = 0; i < columns.length; i++)
                            DataColumn(
                              label: Text('${columns[i]}'),
                              onSort: allRows.length > 1
                                  ? (_, __) => _onSort(i)
                                  : null,
                            ),
                        ],
                        rows: [
                          for (final r in visibleRows)
                            _row(context, r, columns.length),
                          if (foot != null)
                            _row(context, foot, columns.length, bold: true),
                        ],
                      ),
                    ),
          ],
        ),
      ),
    );
  }

  DataRow _row(BuildContext context, List cells, int width,
      {bool bold = false}) {
    return DataRow(cells: [
      for (var i = 0; i < width; i++)
        DataCell(Text(
          i < cells.length ? _text(cells[i]) : '',
          style: TextStyle(
            fontWeight: bold ? FontWeight.bold : null,
            color: i < cells.length && cells[i] is Map
                ? toneColor(context, keyedGroup(cells[i])['tone'])
                : null,
          ),
        )),
    ]);
  }

  static String _text(Object? cell) =>
      cell is Map ? '${cell['text'] ?? ''}' : '${cell ?? ''}';
}

/// نمودار خطی تعاملی با محورهای خوانا و نمایش عدد دقیق با لمس.
class ReportChart extends StatelessWidget {
  const ReportChart({super.key, required this.chart});

  final Map chart;

  static const _palette = [
    Color(0xFF15803D),
    Color(0xFFB91C1C),
    Color(0xFFD97706),
    Color(0xFF2563EB),
    Color(0xFF7C3AED),
    Color(0xFF0D9488),
  ];

  @override
  Widget build(BuildContext context) {
    final series = rowList(chart['series']);
    final labels = plainList(chart['labels']).map((e) => '$e').toList();
    if (series.isEmpty || labels.isEmpty) return const SizedBox.shrink();

    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final singleSeries = series.length == 1;
    final lines = <LineChartBarData>[];
    var minY = double.infinity;
    var maxY = double.negativeInfinity;

    for (var i = 0; i < series.length; i++) {
      final values = plainList(series[i]['values']);
      final color = _palette[i % _palette.length];
      final spots = <FlSpot>[];
      for (var x = 0; x < values.length; x++) {
        final y = (values[x] as num? ?? 0).toDouble();
        if (y < minY) minY = y;
        if (y > maxY) maxY = y;
        spots.add(FlSpot(x.toDouble(), y));
      }
      lines.add(LineChartBarData(
        spots: spots,
        color: color,
        barWidth: 2.4,
        isCurved: spots.length > 2,
        preventCurveOverShooting: true,
        dotData: FlDotData(show: spots.length <= 12),
        belowBarData: BarAreaData(
          show: singleSeries,
          color: color.withValues(alpha: 0.12),
        ),
      ));
    }

    final ref = chart['reference'];
    final refVal = ref is num ? ref.toDouble() : null;
    if (refVal != null) {
      minY = math.min(minY, refVal);
      maxY = math.max(maxY, refVal);
    }
    if (!minY.isFinite || !maxY.isFinite) {
      minY = 0;
      maxY = 1;
    }
    final span = (maxY - minY).abs();
    final pad = span < 1e-6 ? math.max(1.0, maxY.abs() * 0.15) : span * 0.12;
    final chartMinY = minY >= 0 && (minY - pad) < 0 ? 0.0 : minY - pad;
    final chartMaxY = maxY + pad;

    // فقط برچسب اول، وسط و آخر محور افقی نشان داده شود تا روی گوشی همپوشانی نکند.
    final lastIdx = labels.length - 1;
    final midIdx = lastIdx >= 2 ? lastIdx ~/ 2 : -1;

    return Column(
      children: [
        SizedBox(
          height: 205,
          child: Padding(
            padding: const EdgeInsets.only(top: 14, right: 8, left: 4),
            child: Directionality(
              textDirection: TextDirection.ltr,
              child: LineChart(LineChartData(
                minY: chartMinY,
                maxY: chartMaxY,
                lineBarsData: lines,
                gridData: FlGridData(
                  show: true,
                  drawVerticalLine: false,
                  getDrawingHorizontalLine: (_) => FlLine(
                    color: muted.withValues(alpha: 0.16),
                    strokeWidth: 1,
                    dashArray: const [4, 4],
                  ),
                ),
                borderData: FlBorderData(
                  show: true,
                  border: Border(
                    bottom: BorderSide(color: muted.withValues(alpha: 0.25)),
                    left: BorderSide(color: muted.withValues(alpha: 0.25)),
                  ),
                ),
                extraLinesData: refVal == null
                    ? const ExtraLinesData()
                    : ExtraLinesData(horizontalLines: [
                        HorizontalLine(
                          y: refVal,
                          color: Colors.orange.shade700.withValues(alpha: 0.7),
                          strokeWidth: 1.5,
                          dashArray: const [6, 4],
                        ),
                      ]),
                titlesData: FlTitlesData(
                  topTitles: const AxisTitles(
                      sideTitles: SideTitles(showTitles: false)),
                  rightTitles: const AxisTitles(
                      sideTitles: SideTitles(showTitles: false)),
                  leftTitles: AxisTitles(
                    sideTitles: SideTitles(
                      showTitles: true,
                      reservedSize: 48,
                      getTitlesWidget: (val, meta) {
                        if (val == meta.min || val == meta.max) {
                          return const SizedBox.shrink();
                        }
                        return SideTitleWidget(
                          axisSide: meta.axisSide,
                          space: 4,
                          child: Text(
                            formatCompactPersianAxis(val),
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: TextStyle(fontSize: 10, color: muted),
                          ),
                        );
                      },
                    ),
                  ),
                  bottomTitles: AxisTitles(
                    sideTitles: SideTitles(
                      showTitles: true,
                      reservedSize: 26,
                      interval: 1,
                      getTitlesWidget: (val, meta) {
                        final idx = val.round();
                        if ((val - idx).abs() > 0.01 ||
                            idx < 0 ||
                            idx >= labels.length) {
                          return const SizedBox.shrink();
                        }
                        final show = labels.length <= 3 ||
                            idx == 0 ||
                            idx == lastIdx ||
                            idx == midIdx;
                        if (!show) return const SizedBox.shrink();
                        return SideTitleWidget(
                          axisSide: meta.axisSide,
                          space: 4,
                          child: ConstrainedBox(
                            constraints: const BoxConstraints(maxWidth: 64),
                            child: Text(
                              persianDigits(labels[idx]),
                              maxLines: 1,
                              overflow: TextOverflow.ellipsis,
                              textAlign: TextAlign.center,
                              style: TextStyle(fontSize: 10, color: muted),
                            ),
                          ),
                        );
                      },
                    ),
                  ),
                ),
                lineTouchData: LineTouchData(
                  enabled: true,
                  handleBuiltInTouches: true,
                  touchTooltipData: LineTouchTooltipData(
                    fitInsideHorizontally: true,
                    fitInsideVertically: true,
                    getTooltipItems: (touchedSpots) {
                      return [
                        for (var k = 0; k < touchedSpots.length; k++)
                          LineTooltipItem(
                            _tooltipLine(
                              touchedSpots[k],
                              labels,
                              series,
                              includeHeader: k == 0,
                            ),
                            TextStyle(
                              color: Colors.white,
                              fontSize: 11,
                              fontWeight:
                                  k == 0 ? FontWeight.w700 : FontWeight.w500,
                            ),
                          ),
                      ];
                    },
                  ),
                ),
              )),
            ),
          ),
        ),
        const SizedBox(height: 6),
        Wrap(spacing: 12, runSpacing: 4, children: [
          for (var i = 0; i < series.length; i++)
            Row(mainAxisSize: MainAxisSize.min, children: [
              Container(
                  width: 10, height: 10, color: _palette[i % _palette.length]),
              const SizedBox(width: 4),
              Text('${series[i]['name']}',
                  style: Theme.of(context).textTheme.bodySmall),
            ]),
          if (refVal != null && chart['reference_label'] != null)
            Row(mainAxisSize: MainAxisSize.min, children: [
              Container(width: 10, height: 2, color: Colors.orange.shade700),
              const SizedBox(width: 4),
              Text('${chart['reference_label']}',
                  style: Theme.of(context).textTheme.bodySmall),
            ]),
        ]),
      ],
    );
  }

  static String _tooltipLine(
    LineBarSpot spot,
    List<String> labels,
    List<Map<String, dynamic>> series, {
    required bool includeHeader,
  }) {
    final idx = spot.x.round();
    final xLabel =
        idx >= 0 && idx < labels.length ? persianDigits(labels[idx]) : '';
    final name = spot.barIndex < series.length
        ? '${series[spot.barIndex]['name'] ?? ''}'
        : '';
    final val = persianDigits(
      spot.y == spot.y.roundToDouble()
          ? _groupedInt(spot.y.round())
          : spot.y.toStringAsFixed(1).replaceAll('.', '٫'),
    );
    final line = name.isEmpty ? val : '$name: $val';
    return includeHeader && xLabel.isNotEmpty ? '$xLabel\n$line' : line;
  }

  static String _groupedInt(int value) {
    final neg = value < 0;
    final digits = value.abs().toString();
    final buf = StringBuffer();
    for (var i = 0; i < digits.length; i++) {
      final left = digits.length - i;
      if (i > 0 && left % 3 == 0) buf.write('٬');
      buf.write(digits[i]);
    }
    return neg ? '−${buf.toString()}' : buf.toString();
  }
}
