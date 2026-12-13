import 'dart:io';

import 'package:flutter/material.dart';
import 'package:open_filex/open_filex.dart';
import 'package:path_provider/path_provider.dart';

import '../../../services/api_client.dart';
import '../../../services/bakery_api.dart';
import '../../../utils/json.dart';
import '../../../widgets/common.dart';
import '../../../widgets/jalali_date_range.dart';
import '../../../widgets/pos_device_report_section.dart';
import 'report_doc_view.dart';

/// انتخاب دوره در اپ: همان پنج نوعِ پنل.
const reportKinds = {
  'day': 'روز',
  'week': 'هفته',
  'month': 'ماه شمسی',
  'quota': 'دورهٔ سهمیه',
  'custom': 'بازهٔ دلخواه',
};

String _ymd(DateTime d) =>
    '${d.year.toString().padLeft(4, '0')}-${d.month.toString().padLeft(2, '0')}-${d.day.toString().padLeft(2, '0')}';

/// یک گزارش با دورهٔ مشترک، قبلی/بعدی، مقایسه و خروجی اکسل و PDF.
class ReportDocScreen extends StatefulWidget {
  const ReportDocScreen({
    super.key,
    required this.api,
    required this.reportKey,
    required this.title,
    this.ignoresPeriod = false,
  });

  final BakeryApi api;
  final String reportKey;
  final String title;
  final bool ignoresPeriod;

  @override
  State<ReportDocScreen> createState() => _ReportDocScreenState();
}

class _ReportDocScreenState extends State<ReportDocScreen> {
  Map<String, dynamic> _query = {'kind': 'quota'};
  bool _compare = true;
  Map<String, dynamic> _options = {};
  late Future<Map<String, dynamic>> _doc;
  bool _downloading = false;

  @override
  void initState() {
    super.initState();
    _doc = _load();
  }

  Map<String, dynamic> get _fullQuery => {
        ..._query,
        'compare': _compare ? 1 : 0,
        for (final e in _options.entries)
          if (e.value != null) e.key: e.value,
      };

  Future<Map<String, dynamic>> _load() =>
      widget.api.reportDoc(widget.reportKey, _fullQuery);

  void _go(Map<String, dynamic> query) {
    setState(() {
      _query = Map<String, dynamic>.from(query);
      _doc = _load();
    });
  }

  void _setOption(String key, Object? value) {
    setState(() {
      _options = {..._options, key: value};
      _doc = _load();
    });
  }

  Future<void> _pickCustom() async {
    final now = DateTime.now();
    final from = await pickJalaliDay(context,
        title: 'از تاریخ', initial: now.subtract(const Duration(days: 30)));
    if (from == null || !mounted) return;
    final to = await pickJalaliDay(context,
        title: 'تا تاریخ', initial: now, first: from);
    if (to == null) return;
    _go({'kind': 'custom', 'from': _ymd(from), 'to': _ymd(to)});
  }

  Future<void> _export(String format) async {
    setState(() => _downloading = true);
    try {
      final bytes =
          await widget.api.reportFile(widget.reportKey, format, _fullQuery);
      final dir = await getApplicationDocumentsDirectory();
      final file = File(
          '${dir.path}/report-${widget.reportKey}-${DateTime.now().millisecondsSinceEpoch}.$format');
      await file.writeAsBytes(bytes, flush: true);
      await OpenFilex.open(file.path);
    } on ApiException catch (e) {
      if (mounted) {
        ScaffoldMessenger.of(context)
            .showSnackBar(SnackBar(content: Text(e.message)));
      }
    } finally {
      if (mounted) setState(() => _downloading = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: Text(widget.title),
        actions: [
          if (_downloading)
            const Padding(
              padding: EdgeInsets.all(14),
              child: SizedBox(
                  width: 20,
                  height: 20,
                  child: CircularProgressIndicator(strokeWidth: 2)),
            )
          else
            PopupMenuButton<String>(
              tooltip: 'خروجی',
              icon: const Icon(Icons.download_rounded),
              onSelected: _export,
              itemBuilder: (_) => const [
                PopupMenuItem(value: 'xlsx', child: Text('اکسل')),
                PopupMenuItem(value: 'pdf', child: Text('PDF / چاپ')),
              ],
            ),
        ],
      ),
      body: FutureBuilder<Map<String, dynamic>>(
        future: _doc,
        builder: (context, snap) {
          if (snap.hasError) {
            final error = snap.error;
            return ErrorBox(
              message: error is ApiException ? error.message : '$error',
              onRetry: () => setState(() => _doc = _load()),
            );
          }
          final doc = snap.data;

          return RefreshIndicator(
            onRefresh: () async {
              setState(() => _doc = _load());
              await _doc;
            },
            child: ListView(
              padding: const EdgeInsets.all(12),
              children: [
                ReportPeriodBar(
                  kind: '${_query['kind']}',
                  label: doc == null
                      ? '…'
                      : '${keyedGroup(doc['period'])['label'] ?? ''}',
                  ignoresPeriod: widget.ignoresPeriod,
                  compare: _compare,
                  onKind: (k) => k == 'custom'
                      ? _pickCustom()
                      : _go({'kind': k, 'anchor': _ymd(DateTime.now())}),
                  onPrevious: doc == null
                      ? null
                      : () => _go(keyedGroup(
                          keyedGroup(doc['period'])['previous_query'])),
                  onNext: doc == null
                      ? null
                      : () => _go(
                          keyedGroup(keyedGroup(doc['period'])['next_query'])),
                  onCompare: (v) => setState(() {
                    _compare = v;
                    _doc = _load();
                  }),
                ),
                if (doc != null) ..._pickers(doc),
                const SizedBox(height: 8),
                if (doc == null)
                  const Padding(
                    padding: EdgeInsets.all(40),
                    child: Center(child: CircularProgressIndicator()),
                  )
                else ...[
                  // «کارتخوان و سامانه»: گزارش روزانهٔ دستگاه بالای جدول ۱۰ روزه.
                  if (widget.reportKey == 'card-system') ...[
                    PosDeviceReportSection(api: widget.api),
                    const SizedBox(height: 8),
                  ],
                  ReportDocView(doc: doc),
                ],
              ],
            ),
          );
        },
      ),
    );
  }

  List<Widget> _pickers(Map<String, dynamic> doc) {
    final options = keyedGroup(doc['options']);
    final widgets = <Widget>[];

    Widget dropdown(
            String label, String key, List<Map<String, dynamic>> list) =>
        Padding(
          padding: const EdgeInsets.only(top: 8),
          child: DropdownButtonFormField<int>(
            initialValue: options[key] as int?,
            decoration: InputDecoration(labelText: label, isDense: true),
            items: [
              for (final p in list)
                DropdownMenuItem(
                    value: p['id'] as int, child: Text('${p['name']}')),
            ],
            onChanged: (v) => _setOption(key, v),
          ),
        );

    if (options['partners'] is List) {
      widgets.add(dropdown('همکار', 'partner', rowList(options['partners'])));
    }
    if (options['people'] is List) {
      widgets.add(
          dropdown('کارنامهٔ ۶ ماهِ', 'person', rowList(options['people'])));
    }
    if (options.containsKey('weeks')) {
      widgets.add(Padding(
        padding: const EdgeInsets.only(top: 8),
        child: SegmentedButton<int>(
          segments: const [
            ButtonSegment(value: 4, label: Text('۴ هفته')),
            ButtonSegment(value: 8, label: Text('۸ هفته')),
            ButtonSegment(value: 12, label: Text('۱۲ هفته')),
          ],
          selected: {options['weeks'] as int? ?? 4},
          onSelectionChanged: (s) => _setOption('weeks', s.first),
        ),
      ));
    }

    return widgets;
  }
}

/// نوار دوره: نوع، قبلی/بعدی، برچسب و کلید مقایسه.
class ReportPeriodBar extends StatelessWidget {
  const ReportPeriodBar({
    super.key,
    required this.kind,
    required this.label,
    required this.onKind,
    required this.compare,
    required this.onCompare,
    this.onPrevious,
    this.onNext,
    this.ignoresPeriod = false,
  });

  final String kind;
  final String label;
  final bool ignoresPeriod;
  final bool compare;
  final ValueChanged<String> onKind;
  final ValueChanged<bool> onCompare;
  final VoidCallback? onPrevious;
  final VoidCallback? onNext;

  @override
  Widget build(BuildContext context) {
    if (ignoresPeriod) {
      return Text(label, style: Theme.of(context).textTheme.titleSmall);
    }

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Wrap(
          spacing: 6,
          runSpacing: 6,
          children: [
            for (final e in reportKinds.entries)
              ChoiceChip(
                label: Text(e.value),
                selected: kind == e.key,
                onSelected: (_) => onKind(e.key),
              ),
          ],
        ),
        const SizedBox(height: 6),
        Row(
          children: [
            IconButton(
              tooltip: 'دورهٔ قبل',
              onPressed: onPrevious,
              icon: const Icon(Icons.chevron_right_rounded),
            ),
            Expanded(
              child: Text(label,
                  textAlign: TextAlign.center,
                  style: Theme.of(context)
                      .textTheme
                      .titleSmall
                      ?.copyWith(fontWeight: FontWeight.bold)),
            ),
            IconButton(
              tooltip: 'دورهٔ بعد',
              onPressed: onNext,
              icon: const Icon(Icons.chevron_left_rounded),
            ),
          ],
        ),
        SwitchListTile(
          dense: true,
          contentPadding: EdgeInsets.zero,
          title: const Text('مقایسه با دورهٔ قبل'),
          value: compare,
          onChanged: onCompare,
        ),
      ],
    );
  }
}
