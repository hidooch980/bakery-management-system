import 'dart:async';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../models/smart_finance.dart';
import '../services/api_client.dart';
import '../services/bakery_api.dart';
import '../theme/app_theme.dart';
import '../utils/formatters.dart';
import 'common.dart';

/// تایمر استراحت خمیر شاطر (پیش‌نمایش تأییدشده): عدد بزرگ، نوار پیشرفت
/// و هشدار صدادار+لرزش در پایان. پایان تایمر روی گوشی می‌ماند تا بستن
/// برنامه یا خاموش شدن صفحه آن را گم نکند. شمارش بار تنور و یادداشت
/// سریع شاطر یک لمس عمیق‌ترند و از همان صف آفلاین می‌روند.
class DoughRestTimer extends StatefulWidget {
  const DoughRestTimer({super.key, required this.api});

  final BakeryApi api;

  @override
  State<DoughRestTimer> createState() => _DoughRestTimerState();
}

class _DoughRestTimerState extends State<DoughRestTimer> {
  static const _endKey = 'dough_rest_end_at';
  static const _totalKey = 'dough_rest_total_seconds';
  static const _ovenKey = 'oven_batches_today';
  static const _ovenDayKey = 'oven_batches_day';

  Timer? _ticker;
  DateTime? _endsAt;
  int _totalSeconds = 0;
  bool _alerted = false;
  int _ovenBatches = 0;
  DateTime? _lastOvenExit;

  Duration get _remaining {
    if (_endsAt == null) return Duration.zero;
    final left = _endsAt!.difference(DateTime.now());
    return left.isNegative ? Duration.zero : left;
  }

  bool get _running => _endsAt != null && _remaining > Duration.zero;
  bool get _finished => _endsAt != null && _remaining == Duration.zero;

  @override
  void initState() {
    super.initState();
    _restore();
  }

  Future<void> _restore() async {
    final prefs = await SharedPreferences.getInstance();
    final end = prefs.getString(_endKey);
    final today = JalaliFormat.date(DateTime.now());
    if (!mounted) return;
    setState(() {
      _endsAt = end == null ? null : DateTime.tryParse(end);
      _totalSeconds = prefs.getInt(_totalKey) ?? 0;
      _ovenBatches = prefs.getString(_ovenDayKey) == today
          ? prefs.getInt(_ovenKey) ?? 0
          : 0;
    });
    if (_running) _startTicker();
  }

  void _startTicker() {
    _ticker?.cancel();
    _ticker = Timer.periodic(const Duration(seconds: 1), (_) {
      if (!mounted) return;
      setState(() {});
      if (_finished && !_alerted) {
        _alerted = true;
        _alert();
      }
      if (!_running) _ticker?.cancel();
    });
  }

  Future<void> _alert() async {
    // هشدار صدادار: صدای سیستم + لرزش، چند بار تا شنیده شود.
    for (var i = 0; i < 3; i++) {
      SystemSound.play(SystemSoundType.alert);
      HapticFeedback.heavyImpact();
      await Future<void>.delayed(const Duration(milliseconds: 600));
    }
    if (mounted) {
      showMessage(context, 'استراحت خمیر تمام شد؛ آمادهٔ پخت است.');
    }
  }

  Future<void> _start(int minutes) async {
    final prefs = await SharedPreferences.getInstance();
    final end = DateTime.now().add(Duration(minutes: minutes));
    await prefs.setString(_endKey, end.toIso8601String());
    await prefs.setInt(_totalKey, minutes * 60);
    if (!mounted) return;
    setState(() {
      _endsAt = end;
      _totalSeconds = minutes * 60;
      _alerted = false;
    });
    _startTicker();
  }

  Future<void> _stop() async {
    final prefs = await SharedPreferences.getInstance();
    await prefs.remove(_endKey);
    _ticker?.cancel();
    if (mounted) {
      setState(() {
        _endsAt = null;
        _alerted = false;
      });
    }
  }

  Future<void> _recordOvenBatch() async {
    final count = await showDialog<int>(
      context: context,
      builder: (_) => const _OvenBatchDialog(),
    );
    if (count == null || count <= 0 || !mounted) return;
    try {
      final queued = await widget.api.recordOvenBatch(breadCount: count);
      final prefs = await SharedPreferences.getInstance();
      await prefs.setString(_ovenDayKey, JalaliFormat.date(DateTime.now()));
      await prefs.setInt(_ovenKey, _ovenBatches + 1);
      if (!mounted) return;
      setState(() {
        _ovenBatches++;
        _lastOvenExit = DateTime.now();
      });
      showMessage(
          context,
          queued
              ? 'بار تنور ثبت شد و در صف ارسال است.'
              : 'بار تنور ثبت شد.');
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message, isError: true);
    }
  }

  Future<void> _shaterNote() async {
    final note = await showDialog<String>(
      context: context,
      builder: (_) => const _NoteDialog(),
    );
    if (note == null || note.trim().isEmpty || !mounted) return;
    try {
      final queued = await widget.api.shaterNote(note.trim());
      if (mounted) {
        showMessage(
            context,
            queued
                ? 'یادداشت ثبت شد و در صف ارسال است.'
                : 'یادداشت ثبت شد.');
      }
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message, isError: true);
    }
  }

  @override
  void dispose() {
    _ticker?.cancel();
    super.dispose();
  }

  String get _clock {
    final r = _remaining;
    final m = r.inMinutes.toString().padLeft(2, '0');
    final s = (r.inSeconds % 60).toString().padLeft(2, '0');
    return persianDigits('$m:$s');
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final progress = _totalSeconds > 0
        ? 1 - (_remaining.inSeconds / _totalSeconds).clamp(0.0, 1.0)
        : 0.0;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Card(
          child: Padding(
            padding: const EdgeInsets.all(20),
            child: Column(
              children: [
                Text(
                  _finished
                      ? 'استراحت خمیر تمام شد'
                      : _running
                          ? 'استراحت خمیر'
                          : 'تایمر استراحت خمیر',
                  style: theme.textTheme.titleMedium?.copyWith(color: muted),
                ),
                const SizedBox(height: 6),
                Text(
                  _endsAt == null ? persianDigits('--:--') : _clock,
                  style: theme.textTheme.displayLarge?.copyWith(
                    fontSize: 72,
                    fontWeight: FontWeight.w900,
                    color: _finished ? AppColors.moneyIn : AppColors.emberPale,
                    fontFeatures: const [FontFeature.tabularFigures()],
                  ),
                ),
                Text(
                  _finished
                      ? 'آمادهٔ پخت است'
                      : _running
                          ? 'تا آماده‌شدن برای پخت'
                          : 'مدت استراحت را انتخاب کنید',
                  style: theme.textTheme.bodyMedium?.copyWith(color: muted),
                ),
                const SizedBox(height: 14),
                LinearProgressIndicator(
                  value: _endsAt == null ? 0 : progress,
                  minHeight: 8,
                  borderRadius: BorderRadius.circular(Corner.pill),
                ),
                const SizedBox(height: 16),
                if (_running || _finished)
                  OutlinedButton.icon(
                    onPressed: _stop,
                    icon: const Icon(Icons.stop_rounded),
                    label: Text(_finished ? 'بستن تایمر' : 'لغو تایمر'),
                  )
                else
                  Wrap(
                    spacing: 8,
                    children: [
                      for (final minutes in const [15, 20, 30, 45])
                        ChoiceChip(
                          label: Text(persianDigits('$minutes دقیقه')),
                          selected: false,
                          onSelected: (_) => _start(minutes),
                        ),
                    ],
                  ),
              ],
            ),
          ),
        ),
        const SizedBox(height: 12),
        Row(
          children: [
            Expanded(
              child: Card(
                margin: EdgeInsets.zero,
                child: Padding(
                  padding: const EdgeInsets.all(16),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text('تنور امروز',
                          style: theme.textTheme.bodyMedium
                              ?.copyWith(color: muted)),
                      Text(persianDigits('$_ovenBatches بار'),
                          style: theme.textTheme.headlineSmall
                              ?.copyWith(fontWeight: FontWeight.w900)),
                      Text(
                        _lastOvenExit == null
                            ? 'هنوز باری ثبت نشده'
                            : 'آخرین خروج ${persianDigits(JalaliFormat.time(_lastOvenExit))}',
                        style:
                            theme.textTheme.bodySmall?.copyWith(color: muted),
                      ),
                    ],
                  ),
                ),
              ),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  OutlinedButton.icon(
                    onPressed: _recordOvenBatch,
                    icon: const Icon(Icons.local_fire_department_rounded),
                    label: const Text('ثبت بار تنور'),
                  ),
                  const SizedBox(height: 8),
                  OutlinedButton.icon(
                    onPressed: _shaterNote,
                    icon: const Icon(Icons.note_alt_outlined),
                    label: const Text('یادداشت شاطر'),
                  ),
                ],
              ),
            ),
          ],
        ),
      ],
    );
  }
}

/// ردیف «وزن چانه استاندارد» پیش‌نمایش شاطر: میانگین امروز کنار
/// استاندارد، و انحراف اگر از محدوده بیرون باشد.
class ChaneWeightDeviationRow extends StatelessWidget {
  const ChaneWeightDeviationRow({
    super.key,
    required this.averageWeightKg,
    required this.standardWeightKg,
  });

  final double averageWeightKg;
  final double? standardWeightKg;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final deviation = chaneWeightDeviationPercent(
      averageWeightKg: averageWeightKg,
      standardWeightKg: standardWeightKg,
    );
    final inRange = deviation != null && deviation.abs() <= 3;

    return Card(
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 18, vertical: 14),
        child: Row(
          mainAxisAlignment: MainAxisAlignment.spaceBetween,
          children: [
            const Text('وزن چانه استاندارد'),
            Text(
              deviation == null
                  ? 'استاندارد ثبت نشده'
                  : inRange
                      ? 'در محدوده'
                      : persianDigits(
                          '${deviation > 0 ? '+' : ''}${deviation.toStringAsFixed(1)}٪ انحراف'),
              style: theme.textTheme.bodyMedium?.copyWith(
                fontWeight: FontWeight.w700,
                color: deviation == null
                    ? theme.colorScheme.onSurfaceVariant
                    : inRange
                        ? AppColors.moneyIn
                        : AppColors.attention,
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _OvenBatchDialog extends StatefulWidget {
  const _OvenBatchDialog();

  @override
  State<_OvenBatchDialog> createState() => _OvenBatchDialogState();
}

class _OvenBatchDialogState extends State<_OvenBatchDialog> {
  final _count = TextEditingController();

  @override
  void dispose() {
    _count.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final value = int.tryParse(latinDigits(_count.text.trim()));
    return AlertDialog(
      title: const Text('ثبت بار تنور'),
      content: TextField(
        controller: _count,
        autofocus: true,
        keyboardType: TextInputType.number,
        decoration: const InputDecoration(labelText: 'تعداد نان این بار'),
        onChanged: (_) => setState(() {}),
      ),
      actions: [
        TextButton(
            onPressed: () => Navigator.pop(context),
            child: const Text('انصراف')),
        FilledButton(
          onPressed: value == null || value <= 0
              ? null
              : () => Navigator.pop(context, value),
          child: const Text('ثبت بار'),
        ),
      ],
    );
  }
}

class _NoteDialog extends StatefulWidget {
  const _NoteDialog();

  @override
  State<_NoteDialog> createState() => _NoteDialogState();
}

class _NoteDialogState extends State<_NoteDialog> {
  final _note = TextEditingController();

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      title: const Text('یادداشت سریع شاطر'),
      content: TextField(
        controller: _note,
        autofocus: true,
        maxLines: 3,
        decoration: const InputDecoration(
          labelText: 'کیفیت آرد، آب، نمک…',
        ),
        onChanged: (_) => setState(() {}),
      ),
      actions: [
        TextButton(
            onPressed: () => Navigator.pop(context),
            child: const Text('انصراف')),
        FilledButton(
          onPressed: _note.text.trim().isEmpty
              ? null
              : () => Navigator.pop(context, _note.text),
          child: const Text('ثبت یادداشت'),
        ),
      ],
    );
  }
}
