import 'package:flutter/material.dart';
import 'package:shamsi_date/shamsi_date.dart';

import '../../../services/api_client.dart';
import '../../../services/bakery_api.dart';
import '../../../utils/formatters.dart';
import '../../../utils/json.dart';
import '../../../widgets/common.dart';
import '../admin_home_screen.dart';
import 'record_edit_screen.dart';
import 'record_widgets.dart';

IconData recordIcon(String? name) => switch (name) {
      'chane' => Icons.grain_rounded,
      'dough' => Icons.bakery_dining_outlined,
      'attendance' => Icons.how_to_reg_outlined,
      'clock' => Icons.schedule_rounded,
      'truck' => Icons.local_shipping_outlined,
      'money_out' => Icons.payments_outlined,
      'warehouse' => Icons.warehouse_outlined,
      'swap' => Icons.swap_horiz_rounded,
      'quota' => Icons.pie_chart_outline_rounded,
      'fuel' => Icons.local_gas_station_outlined,
      'people' => Icons.groups_outlined,
      'store' => Icons.store_outlined,
      'bank' => Icons.account_balance_outlined,
      'ledger' => Icons.receipt_long_outlined,
      'loan' => Icons.request_quote_outlined,
      'pie' => Icons.donut_small_outlined,
      'person' => Icons.badge_outlined,
      'calendar' => Icons.event_outlined,
      _ => Icons.edit_note_rounded,
    };

/// عادی‌سازی متن و ارقام فارسی/عربی برای جستجوی سریع و بی‌خطا در سوابق.
String normalizeRecordSearch(String value) => latinDigits(value)
    .toLowerCase()
    .replaceAll('ي', 'ی')
    .replaceAll('ك', 'ک')
    .replaceAll('ة', 'ه')
    .replaceAll('\u200c', ' ')
    .replaceAll(RegExp(r'\s+'), ' ')
    .trim();

String _compactSearch(String value) => normalizeRecordSearch(value)
    .replaceAll(',', '')
    .replaceAll('٬', '')
    .replaceAll('،', '')
    .replaceAll(' ', '');

/// بررسی تطابق یک رکورد با عبارت جستجو (نام، توضیح، دسته، تاریخ شمسی یا مبلغ).
bool recordMatchesQuery(Map<String, dynamic> item, String query) {
  final normalizedQuery = normalizeRecordSearch(query);
  if (normalizedQuery.isEmpty) return true;
  final compactQuery = _compactSearch(query);

  final fields = <Object?>[
    item['title'],
    item['subtitle'],
    item['date'],
    item['amount'],
    item['category'],
    item['category_label'],
    item['note'],
    item['description'],
    item['person'],
    item['user_name'],
    item['seller_name'],
    item['customer_name'],
    item['supplier_name'],
  ];

  final combined = fields
      .where((f) => f != null && '$f'.trim().isNotEmpty)
      .map((f) => '$f')
      .join(' ');

  if (normalizeRecordSearch(combined).contains(normalizedQuery)) return true;
  if (compactQuery.isNotEmpty &&
      _compactSearch(combined).contains(compactQuery)) {
    return true;
  }
  return false;
}

class _RecordSearchField extends StatelessWidget {
  const _RecordSearchField({
    required this.fieldKey,
    required this.clearKey,
    required this.controller,
    required this.hintText,
    required this.onChanged,
    required this.onClear,
  });

  final Key fieldKey;
  final Key clearKey;
  final TextEditingController controller;
  final String hintText;
  final ValueChanged<String> onChanged;
  final VoidCallback onClear;

  @override
  Widget build(BuildContext context) {
    return TextField(
      key: fieldKey,
      controller: controller,
      onChanged: onChanged,
      textInputAction: TextInputAction.search,
      decoration: InputDecoration(
        isDense: true,
        hintText: hintText,
        prefixIcon: const Icon(Icons.search_rounded),
        suffixIcon: controller.text.isEmpty
            ? null
            : IconButton(
                key: clearKey,
                tooltip: 'پاک کردن جستجو',
                icon: const Icon(Icons.close_rounded),
                onPressed: onClear,
              ),
        border: OutlineInputBorder(borderRadius: BorderRadius.circular(12)),
        contentPadding:
            const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
      ),
    );
  }
}

/// «ویرایش سوابق»: همهٔ بخش‌هایی که مدیر می‌تواند اصلاح یا حذف کند.
class RecordsHubScreen extends StatefulWidget {
  const RecordsHubScreen({super.key, required this.api});

  final BakeryApi api;

  @override
  State<RecordsHubScreen> createState() => _RecordsHubScreenState();
}

class _RecordsHubScreenState extends State<RecordsHubScreen> {
  late Future<Map<String, dynamic>> _hub = widget.api.recordsHub();
  final _search = TextEditingController();
  String _query = '';

  @override
  void dispose() {
    _search.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('ویرایش سوابق'), actions: [
        IconButton(
          tooltip: 'تاریخچهٔ تغییرها',
          icon: const Icon(Icons.history_rounded),
          onPressed: () => Navigator.of(context).push(MaterialPageRoute(
              builder: (_) => AuditHistoryScreen(api: widget.api))),
        ),
      ]),
      body: FutureBuilder<Map<String, dynamic>>(
        future: _hub,
        builder: (context, snap) {
          if (snap.hasError) {
            return ErrorBox(
                message: '${snap.error}',
                onRetry: () =>
                    setState(() => _hub = widget.api.recordsHub()));
          }
          if (!snap.hasData) {
            return const Center(child: CircularProgressIndicator());
          }
          final groups = rowList(snap.data!['groups']);
          final normalizedQuery = normalizeRecordSearch(_query);
          final filteredGroups = <({String label, List<Map<String, dynamic>> types})>[];
          for (final g in groups) {
            final groupLabel = '${g['label'] ?? ''}';
            final allTypes = rowList(g['types']);
            if (normalizedQuery.isEmpty ||
                normalizeRecordSearch(groupLabel).contains(normalizedQuery)) {
              filteredGroups.add((label: groupLabel, types: allTypes));
            } else {
              final matching = allTypes
                  .where((t) => normalizeRecordSearch('${t['label'] ?? ''}')
                      .contains(normalizedQuery))
                  .toList();
              if (matching.isNotEmpty) {
                filteredGroups.add((label: groupLabel, types: matching));
              }
            }
          }
          return ListView(
            padding: const EdgeInsets.all(16),
            children: [
              const Padding(
                padding: EdgeInsets.only(bottom: 12),
                child: Text(
                    'هر ویرایش و حذف دلیل می‌خواهد و پیش از ذخیره، قبل و بعد و اثرش را می‌بینید.'),
              ),
              Padding(
                padding: const EdgeInsets.only(bottom: 14),
                child: _RecordSearchField(
                  fieldKey: const Key('records-hub-search'),
                  clearKey: const Key('records-hub-search-clear'),
                  controller: _search,
                  hintText: 'جستجوی بخش (فروش، هزینه، خرید...)',
                  onChanged: (v) => setState(() => _query = v),
                  onClear: () {
                    _search.clear();
                    setState(() => _query = '');
                  },
                ),
              ),
              if (filteredGroups.isEmpty)
                const EmptyState(
                  icon: Icons.search_off_rounded,
                  title: 'بخشی با این جستجو پیدا نشد.',
                )
              else
                for (final g in filteredGroups) ...[
                  AdminSection(
                    title: g.label,
                    icon: Icons.folder_open_rounded,
                    children: [
                      for (final t in g.types)
                        AdminRow(
                          label: '${t['label']}',
                          value: '',
                          icon: recordIcon(t['icon'] as String?),
                          onTap: () => Navigator.of(context).push(
                              MaterialPageRoute(
                                  builder: (_) => RecordListScreen(
                                      api: widget.api,
                                      type: '${t['key']}',
                                      title: '${t['label']}'))),
                        ),
                    ],
                  ),
                  const SizedBox(height: 18),
                ],
            ],
          );
        },
      ),
    );
  }
}

/// فهرست یک بخش با فیلتر ماه، و قلم ✎ و منوی ⋮ روی هر ردیف.
class RecordListScreen extends StatefulWidget {
  const RecordListScreen(
      {super.key, required this.api, required this.type, required this.title});

  final BakeryApi api;
  final String type;
  final String title;

  @override
  State<RecordListScreen> createState() => _RecordListScreenState();
}

class _RecordListScreenState extends State<RecordListScreen> {
  Jalali _month = Jalali.now().withDay(1);
  bool _dated = true;
  bool _loading = true;
  String? _error;
  List<Map<String, dynamic>> _items = [];
  Map<String, dynamic> _type = {};
  int _page = 1;
  bool _hasMore = false;
  final _search = TextEditingController();
  String _query = '';

  List<Map<String, dynamic>> get _filteredItems => _query.trim().isEmpty
      ? _items
      : _items.where((item) => recordMatchesQuery(item, _query)).toList();

  @override
  void dispose() {
    _search.dispose();
    super.dispose();
  }

  String get _monthValue =>
      '${_month.year}/${_month.month.toString().padLeft(2, '0')}';

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load({bool more = false}) async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final page = more ? _page + 1 : 1;
      final data = await widget.api
          .recordList(widget.type, month: _monthValue, page: page);
      final rows = rowList(data['items']);
      if (!mounted) return;
      setState(() {
        _type = keyedGroup(data['type']);
        _dated = _type['dated'] != false;
        _items = more ? [..._items, ...rows] : rows;
        _page = page;
        _hasMore = data['has_more'] == true;
        _loading = false;
      });
    } catch (e) {
      if (!mounted) return;
      setState(() {
        _error = '$e';
        _loading = false;
      });
    }
  }

  void _shiftMonth(int delta) {
    var y = _month.year;
    var m = _month.month + delta;
    if (m < 1) {
      m = 12;
      y--;
    } else if (m > 12) {
      m = 1;
      y++;
    }
    setState(() => _month = Jalali(y, m, 1));
    _load();
  }

  Future<void> _edit(Map<String, dynamic> item) async {
    final saved = await Navigator.of(context).push<bool>(MaterialPageRoute(
        builder: (_) => RecordEditScreen(
            api: widget.api, type: widget.type, id: item['id'] as int)));
    if (saved == true) _load();
  }

  Future<void> _history(Map<String, dynamic> item) => Navigator.of(context)
      .push(MaterialPageRoute(
          builder: (_) => AuditHistoryScreen(
              api: widget.api,
              type: widget.type,
              id: item['id'] as int,
              title: 'تاریخچهٔ ${item['title']}')));

  Future<void> _delete(Map<String, dynamic> item) async {
    final done = await deleteRecordFlow(context, widget.api,
        type: widget.type,
        id: item['id'] as int,
        title: '${item['title']}',
        label: '${item['delete_label'] ?? 'حذف'}');
    if (done) _load();
  }

  Future<void> _locked(Map<String, dynamic> item) async {
    final lock = keyedGroup(item['lock']);
    final changed = await showLockDialog(context, widget.api, lock);
    if (changed) _load();
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;

    return Scaffold(
      appBar: AppBar(title: Text(widget.title)),
      body: Column(children: [
        if (_dated)
          Material(
            color: scheme.surfaceContainerHighest,
            child: Row(children: [
              IconButton(
                  tooltip: 'ماه قبل',
                  icon: const Icon(Icons.chevron_right_rounded),
                  onPressed: () => _shiftMonth(-1)),
              Expanded(
                  child: Text(
                      fa('${_month.formatter.mN} ${_month.year}'),
                      textAlign: TextAlign.center,
                      style: Theme.of(context).textTheme.titleSmall?.copyWith(
                          fontWeight: FontWeight.w700,
                          color: scheme.onSurface))),
              IconButton(
                  tooltip: 'ماه بعد',
                  icon: const Icon(Icons.chevron_left_rounded),
                  onPressed: () => _shiftMonth(1)),
            ]),
          ),
        Padding(
          padding: const EdgeInsets.fromLTRB(12, 10, 12, 4),
          child: _RecordSearchField(
            fieldKey: const Key('record-list-search'),
            clearKey: const Key('record-list-search-clear'),
            controller: _search,
            hintText: 'جستجو بر اساس نام، توضیح، تاریخ یا مبلغ...',
            onChanged: (v) => setState(() => _query = v),
            onClear: () {
              _search.clear();
              setState(() => _query = '');
            },
          ),
        ),
        Expanded(child: _body()),
      ]),
    );
  }

  Widget _body() {
    if (_error != null && _items.isEmpty) {
      return ErrorBox(message: _error!, onRetry: _load);
    }
    if (_loading && _items.isEmpty) {
      return const Center(child: CircularProgressIndicator());
    }
    if (_items.isEmpty) {
      return const EmptyState(
          icon: Icons.inbox_outlined, title: 'در این بازه رکوردی نیست.');
    }
    final visible = _filteredItems;
    if (visible.isEmpty) {
      return const EmptyState(
          icon: Icons.search_off_rounded,
          title: 'موردی با این جستجو پیدا نشد.');
    }
    return RefreshIndicator(
      onRefresh: _load,
      child: ListView.builder(
        padding: const EdgeInsets.fromLTRB(12, 8, 12, 32),
        itemCount: visible.length + (_hasMore ? 1 : 0),
        itemBuilder: (context, i) {
          if (i == visible.length) {
            return TextButton(
                onPressed: _loading ? null : () => _load(more: true),
                child: const Text('بیشتر'));
          }
          return _row(visible[i]);
        },
      ),
    );
  }

  Widget _row(Map<String, dynamic> item) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final editable = item['editable'] == true;
    final deletable = item['deletable'] == true;
    final locked = item['locked'] == true;
    final amount = item['amount'] as String?;
    final tone = item['tone'];

    return Card(
      child: InkWell(
        onTap: locked
            ? () => _locked(item)
            : editable
                ? () => _edit(item)
                : null,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(14, 10, 4, 10),
          child: Row(children: [
            Expanded(
              child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(fa(item['title']),
                        style: text.titleSmall
                            ?.copyWith(fontWeight: FontWeight.w700)),
                    if ((item['subtitle'] ?? '').toString().isNotEmpty)
                      Padding(
                        padding: const EdgeInsets.only(top: 2),
                        child: Text(fa(item['subtitle']),
                            style: text.bodySmall
                                ?.copyWith(color: scheme.onSurfaceVariant)),
                      ),
                    const SizedBox(height: 6),
                    Wrap(spacing: 6, runSpacing: 4, children: [
                      if (item['date'] != null)
                        Text(fa(item['date']),
                            style: text.labelSmall
                                ?.copyWith(color: scheme.onSurfaceVariant)),
                      if (item['edited'] == true)
                        RecordChip('ویرایش‌شده',
                            color: Colors.orange.shade800,
                            icon: Icons.edit_rounded),
                      if (locked)
                        RecordChip('قفل',
                            color: scheme.error, icon: Icons.lock_rounded),
                      if (item['past_month'] == true)
                        RecordChip('ماه قبل',
                            color: Colors.purple.shade400,
                            icon: Icons.history_toggle_off_rounded),
                    ]),
                  ]),
            ),
            if (amount != null)
              Padding(
                padding: const EdgeInsets.symmetric(horizontal: 6),
                child: Text(fa(amount),
                    style: text.titleSmall?.copyWith(
                        fontWeight: FontWeight.w800,
                        color: tone == 'in'
                            ? Colors.green.shade700
                            : tone == 'out'
                                ? scheme.error
                                : null)),
              ),
            if (editable)
              IconButton(
                  tooltip: 'ویرایش',
                  icon: const Icon(Icons.edit_outlined),
                  onPressed: () => _edit(item)),
            PopupMenuButton<String>(
              tooltip: 'بیشتر',
              onSelected: (v) => switch (v) {
                'edit' => _edit(item),
                'history' => _history(item),
                'delete' => _delete(item),
                _ => _locked(item),
              },
              itemBuilder: (_) => [
                if (editable)
                  const PopupMenuItem(value: 'edit', child: Text('ویرایش')),
                const PopupMenuItem(
                    value: 'history', child: Text('تاریخچهٔ تغییرها')),
                if (locked)
                  const PopupMenuItem(value: 'lock', child: Text('چرا قفل است؟')),
                if (deletable)
                  PopupMenuItem(
                      value: 'delete',
                      child: Text('${item['delete_label'] ?? 'حذف'}',
                          style: TextStyle(color: scheme.error))),
              ],
            ),
          ]),
        ),
      ),
    );
  }
}

/// پیام قفل، با راه بعدی اگر باشد (ابطال تسویه، رفتن به فیش).
/// `true` یعنی چیزی عوض شد و فهرست باید تازه شود.
Future<bool> showLockDialog(
    BuildContext context, BakeryApi api, Map<String, dynamic> lock) async {
  final actionGroup = keyedGroup(lock['action']);
  final action = actionGroup.isEmpty ? null : actionGroup;
  final go = await showDialog<bool>(
    context: context,
    builder: (dialogContext) => AlertDialog(
      icon: const Icon(Icons.lock_rounded),
      title: const Text('این رکورد قفل است'),
      content: Text(fa(lock['message'])),
      actions: [
        TextButton(
            onPressed: () => Navigator.pop(dialogContext, false),
            child: const Text('باشه')),
        if (action != null)
          FilledButton(
              onPressed: () => Navigator.pop(dialogContext, true),
              child: Text(fa(action['label'] ??
                  (action['kind'] == 'reverse' ? 'ابطال تسویه' : 'باز کردن')))),
      ],
    ),
  );
  if (go != true || action == null || !context.mounted) return false;

  final type = '${action['type']}';
  final id = action['id'] as int;
  if (action['kind'] == 'reverse') {
    return deleteRecordFlow(context, api,
        type: type, id: id, title: 'تسویهٔ #${fa(id)}', label: 'ابطال تسویه');
  }
  final saved = await Navigator.of(context).push<bool>(MaterialPageRoute(
      builder: (_) => RecordEditScreen(api: api, type: type, id: id)));
  return saved == true;
}

/// حذف (یا ابطال): دلیل ← پیش‌نمایش اثر ← تأیید نهایی.
Future<bool> deleteRecordFlow(BuildContext context, BakeryApi api,
    {required String type,
    required int id,
    required String title,
    required String label}) async {
  final reason = await showModalBottomSheet<String>(
    context: context,
    isScrollControlled: true,
    builder: (_) => _DeleteReasonSheet(
        api: api, type: type, id: id, title: title, label: label),
  );
  if (reason == null || !context.mounted) return false;

  Map<String, dynamic> preview;
  try {
    preview = await api.deleteRecord(
        type, id, {'edit_reason': reason, 'preview': true});
  } on ApiException catch (e) {
    if (context.mounted) await _refusal(context, api, e);
    return false;
  }
  if (!context.mounted) return false;

  final confirmPast = await showConfirmSheet(context,
      result: preview, actionLabel: label, danger: true);
  if (confirmPast == null || !context.mounted) return false;

  try {
    await api.deleteRecord(type, id, {
      'edit_reason': reason,
      if (confirmPast) 'confirm_past': true,
    });
    if (context.mounted) showMessage(context, '$label انجام شد.');
    return true;
  } on ApiException catch (e) {
    if (context.mounted) await _refusal(context, api, e);
    return false;
  }
}

Future<void> _refusal(
    BuildContext context, BakeryApi api, ApiException e) async {
  if (e.code == 'locked' && e.body != null) {
    await showLockDialog(context, api, e.body!);
    return;
  }
  showMessage(context, e.message, isError: true);
}

class _DeleteReasonSheet extends StatefulWidget {
  const _DeleteReasonSheet(
      {required this.api,
      required this.type,
      required this.id,
      required this.title,
      required this.label});

  final BakeryApi api;
  final String type;
  final int id;
  final String title;
  final String label;

  @override
  State<_DeleteReasonSheet> createState() => _DeleteReasonSheetState();
}

class _DeleteReasonSheetState extends State<_DeleteReasonSheet> {
  final _reason = TextEditingController();
  bool _sure = false;
  String? _warning;
  String? _block;

  @override
  void initState() {
    super.initState();
    widget.api.recordForm(widget.type, widget.id).then((form) {
      if (!mounted) return;
      setState(() {
        _warning = form['delete_warning'] as String?;
        _block = form['delete_block'] as String?;
      });
    }).catchError((_) {});
  }

  @override
  void dispose() {
    _reason.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final ready = _reason.text.trim().length >= 3 && _sure && _block == null;

    return Padding(
      padding: EdgeInsets.fromLTRB(
          20, 20, 20, 20 + MediaQuery.viewInsetsOf(context).bottom),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text('${widget.label}: ${fa(widget.title)}',
              style: Theme.of(context)
                  .textTheme
                  .titleMedium
                  ?.copyWith(fontWeight: FontWeight.w700)),
          const SizedBox(height: 12),
          if (_block != null)
            _Banner(text: _block!, color: scheme.error, icon: Icons.block)
          else if (_warning != null)
            _Banner(
                text: _warning!,
                color: Colors.orange.shade800,
                icon: Icons.warning_amber_rounded),
          const SizedBox(height: 12),
          TextField(
            controller: _reason,
            maxLines: 2,
            onChanged: (_) => setState(() {}),
            decoration: const InputDecoration(
                labelText: 'دلیل (الزامی)',
                hintText: 'مثلاً: دو بار ثبت شده بود'),
          ),
          CheckboxListTile(
            value: _sure,
            contentPadding: EdgeInsets.zero,
            onChanged: (v) => setState(() => _sure = v ?? false),
            title: Text('مطمئنم؛ ${widget.label} برگشت‌پذیر نیست و در تاریخچه می‌ماند.'),
          ),
          const SizedBox(height: 8),
          FilledButton(
            style: FilledButton.styleFrom(backgroundColor: scheme.error),
            onPressed:
                ready ? () => Navigator.pop(context, _reason.text.trim()) : null,
            child: const Text('بررسی اثر'),
          ),
        ],
      ),
    );
  }
}

class _Banner extends StatelessWidget {
  const _Banner({required this.text, required this.color, required this.icon});

  final String text;
  final Color color;
  final IconData icon;

  @override
  Widget build(BuildContext context) => Container(
        padding: const EdgeInsets.all(10),
        decoration: BoxDecoration(
            color: color.withValues(alpha: 0.1),
            borderRadius: BorderRadius.circular(10)),
        child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          Icon(icon, color: color, size: 18),
          const SizedBox(width: 8),
          Expanded(child: Text(fa(text))),
        ]),
      );
}

/// مرحلهٔ تأیید: قبل/بعد، اثر مالی، و تأیید جدای ماه گذشته.
///
/// `null` یعنی انصراف؛ وگرنه اینکه تأیید ماه گذشته زده شد یا نه.
Future<bool?> showConfirmSheet(BuildContext context,
    {required Map<String, dynamic> result,
    required String actionLabel,
    bool danger = false}) {
  return showModalBottomSheet<bool>(
    context: context,
    isScrollControlled: true,
    builder: (_) => ConfirmSheet(
        result: result, actionLabel: actionLabel, danger: danger),
  );
}

class ConfirmSheet extends StatefulWidget {
  const ConfirmSheet(
      {super.key,
      required this.result,
      required this.actionLabel,
      this.danger = false});

  final Map<String, dynamic> result;
  final String actionLabel;
  final bool danger;

  @override
  State<ConfirmSheet> createState() => _ConfirmSheetState();
}

class _ConfirmSheetState extends State<ConfirmSheet> {
  bool _past = false;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final r = widget.result;
    final needsPast = r['needs_past_confirmation'] == true;
    final pastMonths = r['past_months'];
    final months = pastMonths is List ? pastMonths.join('، ') : '';
    final changes = rowList(r['changes']);
    final effects =
        [for (final e in rowListOrStrings(r['effects'])) e];

    return DraggableScrollableSheet(
      expand: false,
      initialChildSize: 0.8,
      maxChildSize: 0.95,
      builder: (context, controller) => ListView(
        controller: controller,
        padding: const EdgeInsets.all(20),
        children: [
          Text('تأیید ${widget.actionLabel}',
              style: Theme.of(context)
                  .textTheme
                  .titleLarge
                  ?.copyWith(fontWeight: FontWeight.w800)),
          const SizedBox(height: 6),
          Text('دلیل: ${fa(r['reason'])}'),
          if (r['warning'] != null) ...[
            const SizedBox(height: 10),
            _Banner(
                text: '${r['warning']}',
                color: Colors.orange.shade800,
                icon: Icons.warning_amber_rounded),
          ],
          const SizedBox(height: 14),
          for (final c in changes) AuditEntryCard(entry: c),
          const SizedBox(height: 10),
          EffectsCard(effects: effects),
          if (needsPast) ...[
            const SizedBox(height: 14),
            _Banner(
                text:
                    'این تغییر به ماه گذشته ($months) می‌رسد و گزارش و جمع آن ماه را عوض می‌کند.',
                color: Colors.purple.shade400,
                icon: Icons.history_toggle_off_rounded),
            CheckboxListTile(
              value: _past,
              contentPadding: EdgeInsets.zero,
              onChanged: (v) => setState(() => _past = v ?? false),
              title: const Text('می‌دانم ماه گذشته عوض می‌شود.'),
            ),
          ],
          const SizedBox(height: 16),
          Row(children: [
            Expanded(
              child: OutlinedButton(
                  onPressed: () => Navigator.pop(context),
                  child: const Text('برگشت')),
            ),
            const SizedBox(width: 12),
            Expanded(
              flex: 2,
              child: FilledButton(
                style: widget.danger
                    ? FilledButton.styleFrom(backgroundColor: scheme.error)
                    : null,
                onPressed: needsPast && !_past
                    ? null
                    : () => Navigator.pop(context, _past),
                child: Text('تأیید و ${widget.actionLabel}'),
              ),
            ),
          ]),
        ],
      ),
    );
  }
}

/// تاریخچهٔ تغییرها؛ همه، یا فقط یک رکورد.
class AuditHistoryScreen extends StatefulWidget {
  const AuditHistoryScreen(
      {super.key, required this.api, this.type, this.id, this.title});

  final BakeryApi api;
  final String? type;
  final int? id;
  final String? title;

  @override
  State<AuditHistoryScreen> createState() => _AuditHistoryScreenState();
}

class _AuditHistoryScreenState extends State<AuditHistoryScreen> {
  final List<Map<String, dynamic>> _items = [];
  int _page = 0;
  bool _hasMore = true;
  bool _loading = false;
  String? _error;

  @override
  void initState() {
    super.initState();
    _more();
  }

  Future<void> _more() async {
    if (_loading || !_hasMore) return;
    setState(() => _loading = true);
    try {
      final data = await widget.api
          .auditLogs(type: widget.type, id: widget.id, page: _page + 1);
      if (!mounted) return;
      setState(() {
        _items.addAll(rowList(data['items']));
        _page++;
        _hasMore = data['has_more'] == true;
        _loading = false;
        _error = null;
      });
    } catch (e) {
      if (!mounted) return;
      setState(() {
        _loading = false;
        _error = '$e';
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: Text(fa(widget.title ?? 'تاریخچهٔ تغییرها'))),
      body: _error != null && _items.isEmpty
          ? ErrorBox(message: _error!, onRetry: _more)
          : _items.isEmpty && !_loading
              ? const EmptyState(
                  icon: Icons.history_rounded,
                  title: 'هنوز تغییری ثبت نشده است.')
              : ListView.builder(
                  padding: const EdgeInsets.all(12),
                  itemCount: _items.length + 1,
                  itemBuilder: (context, i) {
                    if (i == _items.length) {
                      if (_loading) {
                        return const Padding(
                            padding: EdgeInsets.all(16),
                            child: Center(child: CircularProgressIndicator()));
                      }
                      return _hasMore
                          ? TextButton(
                              onPressed: _more, child: const Text('بیشتر'))
                          : const SizedBox.shrink();
                    }
                    return AuditEntryCard(
                        entry: _items[i], showSection: widget.id == null);
                  },
                ),
    );
  }
}

/// برای دکمهٔ میان‌بر در تب‌ها.
String jalaliMonthLabel(Jalali month) =>
    persianDigits('${month.formatter.mN} ${month.year}');

/// خطوط متنی سرور (مثل «اثر») — هر چیزی جز فهرست، فهرست خالی است.
List<String> rowListOrStrings(Object? value) =>
    value is Iterable ? [for (final e in value) '$e'] : const [];
