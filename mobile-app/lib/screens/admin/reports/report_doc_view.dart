import 'package:fl_chart/fl_chart.dart';
import 'package:flutter/material.dart';

import '../../../theme/app_theme.dart';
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
    final color = kind == 'bad'
        ? Theme.of(context).colorScheme.error
        : kind == 'warn'
            ? Colors.orange.shade700
            : AppColors.info;

    return Container(
      margin: const EdgeInsets.only(top: 10),
      padding: const EdgeInsets.all(10),
      decoration: BoxDecoration(
        border: BorderDirectional(start: BorderSide(color: color, width: 4)),
        color: color.withValues(alpha: 0.08),
        borderRadius: BorderRadius.circular(8),
      ),
      child: Text('${note['text']}'),
    );
  }
}

class _SectionCard extends StatelessWidget {
  const _SectionCard({required this.section});

  final Map section;

  @override
  Widget build(BuildContext context) {
    final columns = plainList(section['columns']);
    final rows = plainList(section['rows']).map(plainList).toList();
    final foot = section['foot'] == null ? null : plainList(section['foot']);
    final chart = section['chart'] is Map ? keyedGroup(section['chart']) : null;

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
            if (columns.isNotEmpty && (rows.isNotEmpty || foot != null))
              SingleChildScrollView(
                scrollDirection: Axis.horizontal,
                child: DataTable(
                  headingRowHeight: 36,
                  dataRowMinHeight: 30,
                  dataRowMaxHeight: 44,
                  columnSpacing: 16,
                  columns: [
                    for (final c in columns) DataColumn(label: Text('$c'))
                  ],
                  rows: [
                    for (final r in rows) _row(context, r, columns.length),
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

/// نمودار خطی سادهٔ یک بخش؛ ستونی و خطی هر دو به خط کشیده می‌شوند تا در گوشی خوانا بمانند.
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
    final labels = plainList(chart['labels']);
    if (series.isEmpty || labels.isEmpty) return const SizedBox.shrink();

    final lines = <LineChartBarData>[];
    for (var i = 0; i < series.length; i++) {
      final values = plainList(series[i]['values']);
      lines.add(LineChartBarData(
        spots: [
          for (var x = 0; x < values.length; x++)
            FlSpot(x.toDouble(), (values[x] as num? ?? 0).toDouble()),
        ],
        color: _palette[i % _palette.length],
        barWidth: 2,
        dotData: const FlDotData(show: false),
      ));
    }

    return Column(
      children: [
        SizedBox(
          height: 180,
          child: Padding(
            padding: const EdgeInsets.only(top: 12),
            child: LineChart(LineChartData(
              lineBarsData: lines,
              gridData: const FlGridData(show: false),
              borderData: FlBorderData(show: false),
              titlesData: const FlTitlesData(show: false),
              lineTouchData: const LineTouchData(enabled: false),
            )),
          ),
        ),
        Wrap(spacing: 12, children: [
          for (var i = 0; i < series.length; i++)
            Row(mainAxisSize: MainAxisSize.min, children: [
              Container(
                  width: 10, height: 10, color: _palette[i % _palette.length]),
              const SizedBox(width: 4),
              Text('${series[i]['name']}',
                  style: Theme.of(context).textTheme.bodySmall),
            ]),
        ]),
      ],
    );
  }
}
