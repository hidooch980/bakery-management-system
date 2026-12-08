import 'package:flutter/material.dart';

import '../../../services/api_client.dart';
import '../../../services/bakery_api.dart';
import '../../../utils/formatters.dart';
import '../../../utils/json.dart';
import '../../../widgets/common.dart';
import 'record_widgets.dart';
import 'records_screens.dart';

/// فرم ویرایش یک رکورد، ساخته‌شده از خانه‌هایی که سرور می‌فرستد.
///
/// خانهٔ عوض‌شده رنگ می‌گیرد و «قبلاً: …» زیرش می‌آید. ذخیره دو مرحله
/// دارد: اول پیش‌نمایش (همان کار واقعی که سرور برمی‌گرداند)، بعد تأیید.
class RecordEditScreen extends StatefulWidget {
  const RecordEditScreen(
      {super.key, required this.api, required this.type, required this.id});

  final BakeryApi api;
  final String type;
  final int id;

  @override
  State<RecordEditScreen> createState() => _RecordEditScreenState();
}

class _RecordEditScreenState extends State<RecordEditScreen> {
  Map<String, dynamic>? _form;
  String? _error;
  bool _busy = false;
  final _key = GlobalKey<FormState>();
  final _reason = TextEditingController();
  final Map<String, TextEditingController> _text = {};
  final Map<String, Object?> _picked = {};
  final Map<String, Object?> _initial = {};

  List<Map<String, dynamic>> get _fields =>
      rowList(_form?['fields']);

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void dispose() {
    _reason.dispose();
    for (final c in _text.values) {
      c.dispose();
    }
    super.dispose();
  }

  Future<void> _load() async {
    setState(() => _error = null);
    try {
      final form = await widget.api.recordForm(widget.type, widget.id);
      if (!mounted) return;
      for (final c in _text.values) {
        c.dispose();
      }
      _text.clear();
      _picked.clear();
      _initial.clear();
      for (final f in rowList(form['fields'])) {
        final key = '${f['key']}';
        final value = f['value'];
        _initial[key] = value;
        switch (f['type']) {
          case 'select':
          case 'bool':
            _picked[key] = value;
          default:
            _text[key] = TextEditingController(text: _show(f, value))
              ..addListener(() => setState(() {}));
        }
      }
      setState(() => _form = form);
    } catch (e) {
      if (mounted) setState(() => _error = '$e');
    }
  }

  String _show(Map<String, dynamic> f, Object? value) {
    if (value == null) return '';
    if (f['type'] == 'money') {
      return persianDigits(MoneyFormat.plain(value as num));
    }
    if (value is num) {
      final s = value == value.roundToDouble()
          ? value.toInt().toString()
          : value.toString();
      return persianDigits(s);
    }
    return persianDigits('$value');
  }

  Object? _current(Map<String, dynamic> f) {
    final key = '${f['key']}';
    if (_picked.containsKey(key)) return _picked[key];
    final raw = latinDigits(_text[key]?.text.trim() ?? '');
    if (raw.isEmpty) return null;
    return switch (f['type']) {
      'money' || 'decimal' || 'bags' => MoneyFormat.parseInput(raw),
      'int' => MoneyFormat.parseInput(raw)?.toInt(),
      _ => raw,
    };
  }

  bool _changed(Map<String, dynamic> f) {
    final key = '${f['key']}';
    final now = _current(f);
    final was = _initial[key];
    if (now is num || was is num) {
      if (now == null || was == null) return now != was;
      return ((now as num) - (was as num)).abs() > 0.0001;
    }
    return '${now ?? ''}' != '${was ?? ''}';
  }

  Map<String, dynamic> get _changes => {
        for (final f in _fields)
          if (f['readonly'] != true && _changed(f)) '${f['key']}': _current(f),
      };

  Future<void> _save() async {
    if (!_key.currentState!.validate()) return;
    final values = _changes;
    if (values.isEmpty) {
      showMessage(context, 'چیزی عوض نشده است.', isError: true);
      return;
    }
    final body = {
      'values': values,
      'edit_reason': _reason.text.trim(),
      'expected_updated_at': _form?['updated_at'],
    };

    setState(() => _busy = true);
    try {
      final preview = await widget.api
          .saveRecord(widget.type, widget.id, {...body, 'preview': true});
      if (!mounted) return;
      setState(() => _busy = false);

      final past = await showConfirmSheet(context,
          result: preview, actionLabel: 'ذخیره');
      if (past == null || !mounted) return;

      setState(() => _busy = true);
      await widget.api.saveRecord(
          widget.type, widget.id, {...body, if (past) 'confirm_past': true});
      if (!mounted) return;
      showMessage(context, 'ویرایش ذخیره شد و در تاریخچه ماند.');
      Navigator.pop(context, true);
    } on ApiException catch (e) {
      if (!mounted) return;
      setState(() => _busy = false);
      if (e.code == 'locked' && e.body != null) {
        await showLockDialog(context, widget.api, e.body!);
      } else if (e.code == 'stale') {
        showMessage(context, e.message, isError: true);
        _load();
      } else {
        showMessage(context, e.message, isError: true);
      }
    } catch (e) {
      if (!mounted) return;
      setState(() => _busy = false);
      showMessage(context, '$e', isError: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    final form = _form;
    final record = keyedGroup(form?['record']);
    final type = keyedGroup(form?['type']);

    return Scaffold(
      appBar: AppBar(
        title: Text(form == null ? 'ویرایش' : 'ویرایش ${type['label'] ?? ''}'),
        actions: [
          if (form != null)
            IconButton(
              tooltip: 'تاریخچهٔ تغییرها',
              icon: const Icon(Icons.history_rounded),
              onPressed: () => Navigator.of(context).push(MaterialPageRoute(
                  builder: (_) => AuditHistoryScreen(
                      api: widget.api,
                      type: widget.type,
                      id: widget.id,
                      title: 'تاریخچهٔ ${record['title'] ?? ''}'))),
            ),
        ],
      ),
      body: _error != null
          ? ErrorBox(message: _error!, onRetry: _load)
          : form == null
              ? const Center(child: CircularProgressIndicator())
              : _body(form, record),
    );
  }

  Widget _body(Map<String, dynamic> form, Map<String, dynamic> record) {
    final scheme = Theme.of(context).colorScheme;
    final lockGroup = keyedGroup(record['lock']);
    final lock = lockGroup.isEmpty ? null : lockGroup;
    final warning = form['edit_warning'] as String?;
    final changed = _changes.length;

    return Form(
      key: _key,
      child: ListView(
        padding: const EdgeInsets.fromLTRB(16, 16, 16, 40),
        children: [
          Text(fa(record['title']),
              style: Theme.of(context)
                  .textTheme
                  .titleMedium
                  ?.copyWith(fontWeight: FontWeight.w800)),
          if (record['subtitle'] != null)
            Text(fa(record['subtitle']),
                style: TextStyle(color: scheme.onSurfaceVariant)),
          const SizedBox(height: 8),
          Wrap(spacing: 6, children: [
            if (record['edited'] == true)
              RecordChip('ویرایش‌شده', color: Colors.orange.shade800),
            if (record['past_month'] == true)
              RecordChip('ماه قبل — تأیید جدا می‌خواهد',
                  color: Colors.purple.shade400),
          ]),
          if (lock != null) ...[
            const SizedBox(height: 12),
            Card(
              color: scheme.errorContainer,
              child: ListTile(
                leading: const Icon(Icons.lock_rounded),
                title: Text(fa(lock['message'])),
                onTap: () => showLockDialog(context, widget.api, lock),
              ),
            ),
          ],
          if (warning != null) ...[
            const SizedBox(height: 12),
            Text('⚠ ${fa(warning)}',
                style: TextStyle(color: Colors.orange.shade900)),
          ],
          const SizedBox(height: 12),
          for (final f in _fields) _field(f),
          const SizedBox(height: 8),
          TextFormField(
            controller: _reason,
            maxLines: 2,
            decoration: const InputDecoration(
              labelText: 'دلیل ویرایش (الزامی)',
              hintText: 'مثلاً: مبلغ فاکتور اشتباه وارد شده بود',
              prefixIcon: Icon(Icons.edit_note_rounded),
            ),
            validator: (v) => (v ?? '').trim().length < 3
                ? 'دلیل را بنویسید (دست‌کم ۳ حرف).'
                : null,
          ),
          const SizedBox(height: 20),
          FilledButton.icon(
            onPressed: _busy || lock != null || changed == 0 ? null : _save,
            icon: _busy
                ? const SizedBox(
                    width: 16,
                    height: 16,
                    child: CircularProgressIndicator(strokeWidth: 2))
                : const Icon(Icons.fact_check_outlined),
            label: Text(changed == 0
                ? 'چیزی عوض نشده'
                : 'بررسی ${persianDigits('$changed')} تغییر و ذخیره'),
          ),
        ],
      ),
    );
  }

  Widget _field(Map<String, dynamic> f) {
    final scheme = Theme.of(context).colorScheme;
    final key = '${f['key']}';
    final changed = f['readonly'] != true && _changed(f);
    final readonly = f['readonly'] == true;
    final label = '${f['label']}';
    final suffix = f['suffix'] as String?;
    final help = f['help'] as String?;
    final before = f['display'] as String?;

    Widget input;
    switch (f['type']) {
      case 'select':
        final options = rowList(f['options']);
        final value = _picked[key]?.toString();
        input = DropdownButtonFormField<String>(
          initialValue:
              options.any((o) => '${o['value']}' == value) ? value : null,
          isExpanded: true,
          decoration: InputDecoration(labelText: label),
          items: [
            if (f['nullable'] == true)
              const DropdownMenuItem(value: '', child: Text('—')),
            for (final o in options)
              DropdownMenuItem(
                  value: '${o['value']}', child: Text(fa(o['label']))),
          ],
          onChanged: readonly
              ? null
              : (v) => setState(
                  () => _picked[key] = (v == null || v.isEmpty) ? null : v),
        );
      case 'bool':
        input = SwitchListTile(
          contentPadding: EdgeInsets.zero,
          title: Text(label),
          value: _picked[key] == true,
          onChanged:
              readonly ? null : (v) => setState(() => _picked[key] = v),
        );
      default:
        final numeric =
            ['money', 'int', 'decimal', 'bags'].contains(f['type']);
        input = TextFormField(
          controller: _text[key],
          readOnly: readonly,
          maxLines: f['type'] == 'textarea' ? 3 : 1,
          keyboardType: numeric
              ? const TextInputType.numberWithOptions(decimal: true)
              : f['type'] == 'time' || f['type'] == 'date'
                  ? TextInputType.datetime
                  : TextInputType.text,
          inputFormatters: f['type'] == 'money'
              ? const [GroupedAmountInputFormatter()]
              : null,
          decoration: InputDecoration(
            labelText: label,
            suffixText: suffix,
            hintText: switch (f['type']) {
              'date' => '۱۴۰۵/۰۹/۱۷',
              'time' => '۰۵:۳۰',
              _ => null,
            },
          ),
          validator: (v) {
            final text = latinDigits((v ?? '').trim());
            if (text.isEmpty) {
              return f['nullable'] == true ? null : '«$label» را پر کنید.';
            }
            if (numeric && MoneyFormat.parseInput(text) == null) {
              return 'عدد بنویسید.';
            }
            if (f['type'] == 'time' &&
                !RegExp(r'^\d{1,2}:\d{2}$').hasMatch(text)) {
              return 'ساعت را مثل ۰۵:۳۰ بنویسید.';
            }
            return null;
          },
        );
    }

    return Container(
      margin: const EdgeInsets.only(bottom: 12),
      padding: changed ? const EdgeInsets.all(8) : EdgeInsets.zero,
      decoration: changed
          ? BoxDecoration(
              color: Colors.amber.withValues(alpha: 0.12),
              border: Border.all(color: Colors.amber.shade700),
              borderRadius: BorderRadius.circular(12),
            )
          : null,
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        input,
        if (changed)
          Padding(
            padding: const EdgeInsets.only(top: 4, right: 4),
            child: Text('قبلاً: ${before == null ? '—' : fa(before)}',
                style: TextStyle(
                    color: scheme.error,
                    decoration: TextDecoration.lineThrough,
                    fontSize: 12)),
          )
        else if (help != null)
          Padding(
            padding: const EdgeInsets.only(top: 4, right: 4),
            child: Text(fa(help),
                style:
                    TextStyle(color: scheme.onSurfaceVariant, fontSize: 12)),
          ),
      ]),
    );
  }
}
