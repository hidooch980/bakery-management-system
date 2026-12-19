import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:image_picker/image_picker.dart';

import '../models/pos_device_report.dart';
import '../services/api_client.dart';
import '../theme/app_theme.dart';
import '../utils/formatters.dart';
import 'jalali_date_range.dart';
import 'pos_device_report_card.dart';

/// بیشترین تعداد عکس در یک «ارسال چندتایی» (یک ماه).
const posBatchMaxPhotos = 31;

/// انتخاب چند عکس از گالری؛ در آزمون جایگزین می‌شود.
typedef PosMultiPhotoPicker = Future<List<String>> Function();

Future<List<String>> _pickMany() async {
  final files = await ImagePicker().pickMultiImage(
      maxWidth: 1280, imageQuality: 80, limit: posBatchMaxPhotos);
  return [for (final f in files) f.path];
}

/// یک ردیف ارسال چندتایی، برای سنجش پیش از ثبت.
class PosBatchEntry {
  PosBatchEntry(this.photoPath);

  final String photoPath;
  DateTime? date;
  final bread = TextEditingController();
  final charity = TextEditingController();
  bool parsing = false;
  bool mathVerified = false;
  String? ocrWarning;
  String? error;

  int? get breadCount => int.tryParse(latinDigits(bread.text).trim());

  int get charityRial =>
      int.tryParse(
          latinDigits(charity.text).replaceAll(RegExp(r'[^0-9]'), '')) ??
      0;

  void dispose() {
    bread.dispose();
    charity.dispose();
  }
}

/// سنجش همهٔ ردیف‌ها پیش از ثبت: خطای هر ردیف با شمارهٔ ردیف.
///
/// تاریخ و تعداد نان لازم است، تاریخ تکراری در همین دسته پذیرفته نیست،
/// تاریخ باید پیش از امروز باشد و روزی که گزارش دارد دوباره فرستاده نمی‌شود.
Map<int, String> validatePosBatch(
  List<({DateTime? date, int? breadCount})> rows, {
  required Set<String> submittedDates,
  required DateTime today,
}) {
  final errors = <int, String>{};
  final seen = <String, int>{};
  final todayKey = ymd(today);
  for (var i = 0; i < rows.length; i++) {
    final r = rows[i];
    if (r.date == null) {
      errors[i] = 'تاریخ را انتخاب کنید.';
      continue;
    }
    final key = ymd(r.date!);
    if (key.compareTo(todayKey) >= 0) {
      errors[i] = 'تاریخ باید پیش از امروز باشد.';
    } else if (seen.containsKey(key)) {
      errors[i] = persianDigits('این تاریخ در ردیف ${seen[key]! + 1} هم هست.');
    } else if (submittedDates.contains(key)) {
      errors[i] = 'برای این تاریخ گزارش ثبت شده؛ از «ویرایش» استفاده کنید.';
    } else if (r.breadCount == null) {
      errors[i] = 'تعداد نان تافتون را بنویسید.';
    } else if (r.breadCount! > 50000) {
      errors[i] = 'تعداد نان بیش از حد است.';
    }
    seen.putIfAbsent(key, () => i);
  }
  return errors;
}

/// برگهٔ «ارسال چندتایی»: چند عکس از گالری، برای هر کدام تاریخ و تعداد نان.
///
/// ردیف‌ها یکی‌یکی با همان مسیر ارسال تکی فرستاده می‌شوند؛ هر ردیفی که ثبت
/// شد از فهرست می‌رود و ردیفی که سرور نپذیرفت با پیام خودش می‌ماند.
class PosDeviceBatchSheet extends StatefulWidget {
  const PosDeviceBatchSheet({
    super.key,
    required this.status,
    required this.onSubmit,
    this.onParsePhoto,
    this.picker = _pickMany,
    this.today,
    this.initialEntries = const [],
  });

  final PosDeviceStatus status;
  final Future<Object?> Function(PosDeviceSubmission submission) onSubmit;
  final PosPhotoParser? onParsePhoto;
  final PosMultiPhotoPicker picker;
  final DateTime? today;

  /// ردیف‌های آماده (برای آزمون).
  final List<PosBatchEntry> initialEntries;

  /// تعداد گزارش‌های ثبت‌شده را برمی‌گرداند.
  static Future<int?> open(
    BuildContext context, {
    required PosDeviceStatus status,
    required Future<Object?> Function(PosDeviceSubmission) onSubmit,
    PosPhotoParser? onParsePhoto,
  }) =>
      showModalBottomSheet<int>(
        context: context,
        isScrollControlled: true,
        showDragHandle: true,
        builder: (_) => FractionallySizedBox(
          heightFactor: 0.92,
          child: PosDeviceBatchSheet(
            status: status,
            onSubmit: onSubmit,
            onParsePhoto: onParsePhoto,
          ),
        ),
      );

  @override
  State<PosDeviceBatchSheet> createState() => _PosDeviceBatchSheetState();
}

class _PosDeviceBatchSheetState extends State<PosDeviceBatchSheet> {
  final List<PosBatchEntry> _rows = [];
  bool _picking = false;
  bool _saving = false;
  int _saved = 0;
  String? _notice;

  @override
  void initState() {
    super.initState();
    _rows.addAll(widget.initialEntries);
  }

  DateTime get _today {
    final t = widget.today ?? DateTime.now();
    return DateTime(t.year, t.month, t.day);
  }

  @override
  void dispose() {
    for (final r in _rows) {
      r.dispose();
    }
    super.dispose();
  }

  Future<void> _pick() async {
    if (_picking || _saving) return;
    setState(() {
      _picking = true;
      _notice = null;
    });
    try {
      final paths = await widget.picker();
      if (!mounted) return;
      final room = posBatchMaxPhotos - _rows.length;
      final added = [for (final p in paths.take(room)) PosBatchEntry(p)];
      setState(() {
        _rows.addAll(added);
        _notice = paths.length > room
            ? persianDigits(
                'حداکثر $posBatchMaxPhotos عکس؛ بقیه کنار گذاشته شد.')
            : null;
      });
      for (final entry in added) {
        _parseEntry(entry);
      }
    } catch (e) {
      if (mounted) {
        setState(() => _notice = posPhotoPickErrorMessage(e, isCamera: false));
      }
    } finally {
      if (mounted) setState(() => _picking = false);
    }
  }

  Future<void> _parseEntry(PosBatchEntry entry) async {
    final parser = widget.onParsePhoto;
    if (parser == null) return;
    setState(() {
      entry.parsing = true;
      entry.mathVerified = false;
      entry.ocrWarning = null;
    });
    try {
      final res = await parser(entry.photoPath);
      if (!mounted || !_rows.contains(entry)) return;
      setState(() {
        entry.parsing = false;
        if (res.reportDate != null) entry.date = res.reportDate;
        if (res.breadCount != null) entry.bread.text = '${res.breadCount}';
        if (res.charityRial != null) {
          entry.charity.text = res.charityRial! > 0 ? '${res.charityRial}' : '';
        }
        entry.mathVerified = res.mathVerified;
        entry.ocrWarning = res.warning;
        entry.error = null;
      });
    } catch (_) {
      if (!mounted || !_rows.contains(entry)) return;
      setState(() {
        entry.parsing = false;
        entry.mathVerified = false;
        entry.ocrWarning = 'خواندن خودکار انجام نشد؛ دستی وارد کنید.';
      });
    }
  }

  Future<void> _pickDate(PosBatchEntry row) async {
    final last = _today.subtract(const Duration(days: 1));
    final d = await pickJalaliDay(context,
        title: 'تاریخ گزارش', initial: row.date ?? last, last: last);
    if (d != null && mounted) {
      setState(() {
        row.date = d;
        row.error = null;
      });
    }
  }

  bool _validate() {
    final errors = validatePosBatch(
      [for (final r in _rows) (date: r.date, breadCount: r.breadCount)],
      submittedDates: widget.status.submittedDates,
      today: _today,
    );
    setState(() {
      for (var i = 0; i < _rows.length; i++) {
        _rows[i].error = errors[i];
      }
    });
    return errors.isEmpty;
  }

  Future<void> _submitAll() async {
    if (_rows.isEmpty || !_validate()) return;
    setState(() => _saving = true);
    final failed = <PosBatchEntry>[];
    for (final row in List.of(_rows)) {
      try {
        await widget.onSubmit(PosDeviceSubmission(
          date: row.date!,
          breadCount: row.breadCount!,
          charityToman: rialToToman(row.charityRial),
          photoPath: row.photoPath,
        ));
        _saved++;
        if (mounted) setState(() => _rows.remove(row));
        row.dispose();
      } on ApiException catch (e) {
        row.error = e.message;
        failed.add(row);
      } catch (e) {
        row.error = '$e';
        failed.add(row);
      }
    }
    if (!mounted) return;
    if (failed.isEmpty) {
      Navigator.of(context).pop(_saved);
      return;
    }
    setState(() {
      _saving = false;
      _notice = persianDigits(
          '$_saved گزارش ثبت شد؛ ${failed.length} ردیف ثبت نشد. خطای هر ردیف را ببینید.');
    });
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;

    return PopScope(
      canPop: !_saving,
      onPopInvokedWithResult: (didPop, _) {},
      child: Padding(
        padding: EdgeInsets.fromLTRB(
            16, 0, 16, 16 + MediaQuery.of(context).viewInsets.bottom),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Row(children: [
              Expanded(
                child: Text('ارسال چندتایی گزارش دستگاه',
                    style: theme.textTheme.titleMedium
                        ?.copyWith(fontWeight: FontWeight.w800)),
              ),
              if (_saved > 0)
                TextButton(
                  onPressed:
                      _saving ? null : () => Navigator.of(context).pop(_saved),
                  child: const Text('بستن'),
                ),
            ]),
            const SizedBox(height: 4),
            Text(
                'برای هر عکس، تاریخ و عدد سبز داخل پرانتز را از روی خود عکس بنویسید. با لمس عکس بزرگ می‌شود.',
                style: theme.textTheme.bodySmall
                    ?.copyWith(color: scheme.onSurfaceVariant)),
            const SizedBox(height: 8),
            OutlinedButton.icon(
              key: const Key('pos-batch-pick'),
              onPressed:
                  _saving || _picking || _rows.length >= posBatchMaxPhotos
                      ? null
                      : _pick,
              icon: const Icon(Icons.photo_library_outlined,
                  size: IconSize.button),
              label: Text(_rows.isEmpty
                  ? 'انتخاب عکس‌ها از گالری'
                  : persianDigits(
                      'افزودن عکس (${_rows.length} از $posBatchMaxPhotos)')),
            ),
            if (_notice != null)
              Padding(
                padding: const EdgeInsets.only(top: 6),
                child: Text(_notice!,
                    key: const Key('pos-batch-notice'),
                    style: theme.textTheme.bodySmall
                        ?.copyWith(color: AppColors.warning)),
              ),
            const SizedBox(height: 8),
            Expanded(
              child: _rows.isEmpty
                  ? Center(
                      child: Text('هنوز عکسی انتخاب نشده.',
                          style: theme.textTheme.bodyMedium
                              ?.copyWith(color: scheme.onSurfaceVariant)))
                  : ListView.separated(
                      itemCount: _rows.length,
                      separatorBuilder: (_, __) => const SizedBox(height: 8),
                      itemBuilder: (context, i) => _rowTile(context, i),
                    ),
            ),
            const SizedBox(height: 8),
            FilledButton(
              key: const Key('pos-batch-submit'),
              onPressed: _saving || _rows.isEmpty ? null : _submitAll,
              child: _saving
                  ? const SizedBox(
                      width: 18,
                      height: 18,
                      child: CircularProgressIndicator(strokeWidth: 2))
                  : Text(_rows.isEmpty
                      ? 'ثبت همه'
                      : persianDigits('ثبت همه (${_rows.length})')),
            ),
          ],
        ),
      ),
    );
  }

  Widget _rowTile(BuildContext context, int i) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final row = _rows[i];
    final digits = [FilteringTextInputFormatter.allow(RegExp(r'[0-9۰-۹]'))];
    final hasError = row.error != null;

    return Container(
      key: Key('pos-batch-row-$i'),
      padding: const EdgeInsets.all(8),
      decoration: BoxDecoration(
        color: hasError
            ? scheme.error.withValues(alpha: 0.06)
            : scheme.surfaceContainerHighest.withValues(alpha: 0.45),
        borderRadius: BorderRadius.circular(Corner.control),
      ),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
          InkWell(
            key: Key('pos-batch-thumb-$i'),
            onTap: () => _zoom(context, row.photoPath),
            child: ClipRRect(
              borderRadius: BorderRadius.circular(Corner.chip),
              child: Image.file(File(row.photoPath),
                  width: 64,
                  height: 64,
                  fit: BoxFit.cover,
                  errorBuilder: (_, __, ___) => Container(
                      width: 64,
                      height: 64,
                      color: scheme.surfaceContainerHighest,
                      child: const Icon(Icons.image_outlined))),
            ),
          ),
          const SizedBox(width: 8),
          Expanded(
            child: Column(children: [
              OutlinedButton.icon(
                key: Key('pos-batch-date-$i'),
                onPressed: _saving ? null : () => _pickDate(row),
                icon: const Icon(Icons.event_rounded, size: IconSize.inline),
                label: Text(row.date == null
                    ? 'انتخاب تاریخ'
                    : persianDigits(JalaliFormat.date(row.date))),
              ),
              const SizedBox(height: 6),
              Row(children: [
                Expanded(
                  child: TextField(
                    key: Key('pos-batch-bread-$i'),
                    controller: row.bread,
                    enabled: !_saving,
                    keyboardType: TextInputType.number,
                    inputFormatters: digits,
                    decoration: const InputDecoration(
                        labelText: 'تعداد نان تافتون', isDense: true),
                  ),
                ),
                const SizedBox(width: 6),
                Expanded(
                  child: TextField(
                    key: Key('pos-batch-charity-$i'),
                    controller: row.charity,
                    enabled: !_saving,
                    keyboardType: TextInputType.number,
                    inputFormatters: digits,
                    decoration: const InputDecoration(
                        labelText: 'مبلغ خیرات (ریال)', isDense: true),
                  ),
                ),
              ]),
            ]),
          ),
          IconButton(
            key: Key('pos-batch-remove-$i'),
            tooltip: 'حذف این عکس',
            onPressed: _saving
                ? null
                : () => setState(() => _rows.removeAt(i).dispose()),
            icon: const Icon(Icons.close_rounded),
          ),
        ]),
        if (row.parsing)
          Padding(
            padding: const EdgeInsets.only(top: 4),
            child: Row(
              key: Key('pos-batch-ocr-loading-$i'),
              children: [
                const SizedBox(
                  width: 12,
                  height: 12,
                  child: CircularProgressIndicator(strokeWidth: 2),
                ),
                const SizedBox(width: 6),
                Text(
                  'در حال خواندن خودکار عکس…',
                  style: theme.textTheme.bodySmall
                      ?.copyWith(color: scheme.onSurfaceVariant),
                ),
              ],
            ),
          )
        else if (row.mathVerified)
          Padding(
            padding: const EdgeInsets.only(top: 4),
            child: Row(
              key: Key('pos-batch-ocr-verified-$i'),
              children: [
                Icon(
                  Icons.verified_rounded,
                  size: 14,
                  color: theme.brightness == Brightness.dark
                      ? AppColors.successDark
                      : AppColors.success,
                ),
                const SizedBox(width: 4),
                Text(
                  'تأیید ریاضی شد ✓',
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: theme.brightness == Brightness.dark
                        ? AppColors.successDark
                        : AppColors.success,
                    fontWeight: FontWeight.w700,
                  ),
                ),
              ],
            ),
          )
        else if (row.ocrWarning != null)
          Padding(
            padding: const EdgeInsets.only(top: 4),
            child: Text(
              row.ocrWarning!,
              key: Key('pos-batch-ocr-warning-$i'),
              style:
                  theme.textTheme.bodySmall?.copyWith(color: AppColors.warning),
            ),
          ),
        if (hasError)
          Padding(
            padding: const EdgeInsets.only(top: 4),
            child: Text(row.error!,
                style:
                    theme.textTheme.bodySmall?.copyWith(color: scheme.error)),
          ),
      ]),
    );
  }

  Future<void> _zoom(BuildContext context, String path) => showDialog<void>(
        context: context,
        builder: (dialogContext) => Dialog.fullscreen(
          backgroundColor: Colors.black,
          child: Stack(children: [
            Positioned.fill(
              child: InteractiveViewer(
                maxScale: 6,
                child: Center(child: Image.file(File(path))),
              ),
            ),
            PositionedDirectional(
              top: 8,
              end: 8,
              child: SafeArea(
                child: IconButton(
                  color: Colors.white,
                  tooltip: 'بستن',
                  onPressed: () => Navigator.of(dialogContext).pop(),
                  icon: const Icon(Icons.close_rounded),
                ),
              ),
            ),
          ]),
        ),
      );
}
