import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:image_picker/image_picker.dart';

import '../models/pos_device_report.dart';
import '../services/api_client.dart';
import '../services/bakery_api.dart';
import '../theme/app_theme.dart';
import '../utils/formatters.dart';
import 'jalali_date_range.dart';
import 'pos_device_batch_sheet.dart';

/// گرفتن عکس؛ در آزمون جایگزین می‌شود.
typedef PosPhotoPicker = Future<String?> Function(ImageSource source);

/// خواندن خودکار عکس گزارش دستگاه؛ در آزمون جایگزین می‌شود.
typedef PosPhotoParser = Future<PosPhotoParseResult> Function(String photoPath);

Future<String?> _pickWithCamera(ImageSource source) async {
  final file = await ImagePicker()
      .pickImage(source: source, maxWidth: 1280, imageQuality: 80);
  return file?.path;
}

/// پیام روشن فارسی برای خطای باز نشدن دوربین یا گالری.
String posPhotoPickErrorMessage(Object error, {required bool isCamera}) {
  if (error is PlatformException) {
    switch (error.code) {
      case 'camera_access_denied':
        return 'دسترسی به دوربین بسته است. از تنظیمات گوشی مجوز دوربین را برای برنامه فعال کنید یا عکس را از گالری انتخاب کنید.';
      case 'no_available_camera':
        return 'دوربین روی این گوشی در دسترس نیست. می‌توانید عکس را از گالری انتخاب کنید.';
      case 'photo_access_denied':
        return 'دسترسی به گالری بسته است. از تنظیمات گوشی مجوز تصاویر را فعال کنید.';
      case 'already_active':
        return 'پنجرهٔ دوربین یا گالری همین الان باز است؛ لحظه‌ای صبر کنید.';
    }
  }
  return isCamera
      ? 'دوربین باز نشد. دوباره امتحان کنید یا عکس را از گالری انتخاب کنید.'
      : 'گالری باز نشد. دوباره امتحان کنید.';
}

/// آنچه برگهٔ ارسال برمی‌گرداند؛ خیرات به تومان است.
class PosDeviceSubmission {
  const PosDeviceSubmission({
    required this.date,
    required this.breadCount,
    required this.charityToman,
    this.photoPath,
  });

  final DateTime date;
  final int breadCount;
  final int charityToman;
  final String? photoPath;
}

/// یک ردیف مرتب بالای تب «فروش» فروشنده: گزارش دستگاه دیروز.
///
/// وضعیت را خودش می‌پرسد تا صفحهٔ فروش منتظرش نماند؛ اگر نرسید، چیزی
/// نشان نمی‌دهد (این ردیف جلوی فروش را نمی‌گیرد).
class PosDeviceReportCard extends StatefulWidget {
  const PosDeviceReportCard({super.key, required this.api, this.revision = 0});

  final BakeryApi api;
  final int revision;

  @override
  State<PosDeviceReportCard> createState() => _PosDeviceReportCardState();
}

class _PosDeviceReportCardState extends State<PosDeviceReportCard> {
  PosDeviceStatus? _status;

  @override
  void initState() {
    super.initState();
    _load();
  }

  @override
  void didUpdateWidget(covariant PosDeviceReportCard old) {
    super.didUpdateWidget(old);
    if (old.revision != widget.revision) _load();
  }

  Future<void> _load() async {
    try {
      final s = await widget.api.posDeviceStatus();
      if (mounted) setState(() => _status = s);
    } catch (_) {
      // بی‌صدا: این ردیف کمکی است و نبودنش کار فروش را نمی‌خواباند.
    }
  }

  Future<void> _open() async {
    final status = _status;
    if (status == null) return;
    final saved = await PosDeviceReportSheet.open(
      context,
      status: status,
      onParsePhoto: widget.api.parsePosDevicePhoto,
      onSubmit: (s) => widget.api.submitPosDeviceReport(
        date: s.date,
        breadCount: s.breadCount,
        charityToman: s.charityToman,
        photoPath: s.photoPath,
      ),
    );
    if (saved == true) {
      await _load();
      if (mounted) showMessageSafe(context, 'گزارش دستگاه ثبت شد.');
    }
  }

  Future<void> _openBatch() async {
    final status = _status;
    if (status == null) return;
    final saved = await PosDeviceBatchSheet.open(
      context,
      status: status,
      onParsePhoto: widget.api.parsePosDevicePhoto,
      onSubmit: (s) => widget.api.submitPosDeviceReport(
        date: s.date,
        breadCount: s.breadCount,
        charityToman: s.charityToman,
        photoPath: s.photoPath,
      ),
    );
    if (saved != null && saved > 0) {
      await _load();
      if (mounted) {
        showMessageSafe(context, persianDigits('$saved گزارش دستگاه ثبت شد.'));
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final status = _status;
    if (status == null) return const SizedBox.shrink();
    return Padding(
      padding: const EdgeInsets.only(bottom: 14),
      child: PosDeviceReportRow(
          status: status, onOpen: _open, onBatch: _openBatch),
    );
  }
}

void showMessageSafe(BuildContext context, String text) {
  ScaffoldMessenger.maybeOf(context)
      ?.showSnackBar(SnackBar(content: Text(text)));
}

/// خود ردیف، جدا از بارگیری تا آزمون بتواند بکشدش.
class PosDeviceReportRow extends StatelessWidget {
  const PosDeviceReportRow(
      {super.key, required this.status, required this.onOpen, this.onBatch});

  final PosDeviceStatus status;
  final VoidCallback onOpen;

  /// «ارسال چندتایی»: چند روز با هم (مثلاً یک ماه).
  final VoidCallback? onBatch;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final report = status.report;
    final done = report != null;
    final day = JalaliFormat.date(status.targetDate);
    final green = theme.brightness == Brightness.dark
        ? AppColors.successDark
        : AppColors.success;
    final batch = onBatch == null
        ? null
        : TextButton(
            key: const Key('pos-device-batch'),
            onPressed: onBatch,
            child: const Text('ارسال چندتایی'),
          );

    final title = Row(children: [
      Icon(done ? Icons.check_circle_rounded : Icons.receipt_long_rounded,
          size: IconSize.row, color: done ? green : scheme.onSurfaceVariant),
      const SizedBox(width: 8),
      Expanded(
        child: Text(
          persianDigits(done
              ? 'گزارش دستگاه $day ثبت شد · ${report.breadCount} نان'
              : 'گزارش دستگاه دیروز ($day)'),
          style:
              theme.textTheme.bodyMedium?.copyWith(fontWeight: FontWeight.w600),
        ),
      ),
      if (done)
        TextButton(
          key: const Key('pos-device-edit'),
          onPressed: onOpen,
          child: const Text('ویرایش'),
        ),
      if (done && batch != null) batch,
    ]);

    return Container(
      key: const Key('pos-device-row'),
      padding: const EdgeInsets.fromLTRB(12, 8, 8, 8),
      decoration: BoxDecoration(
        color: done
            ? green.withValues(alpha: 0.08)
            : scheme.surfaceContainerHighest.withValues(alpha: 0.5),
        borderRadius: BorderRadius.circular(Corner.control),
      ),
      child: done
          ? title
          : Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
              title,
              const SizedBox(height: 6),
              Row(children: [
                Expanded(
                  child: FilledButton.icon(
                    key: const Key('pos-device-send'),
                    onPressed: onOpen,
                    icon: const Icon(Icons.photo_camera_rounded,
                        size: IconSize.button),
                    label: const Text('عکس بگیر و ارسال'),
                  ),
                ),
                if (batch != null) ...[const SizedBox(width: 6), batch],
              ]),
            ]),
    );
  }
}

/// برگهٔ ارسال: عکس، تاریخ، تعداد نان، خیرات و محاسبهٔ زنده.
class PosDeviceReportSheet extends StatefulWidget {
  const PosDeviceReportSheet({
    super.key,
    required this.status,
    required this.onSubmit,
    this.onParsePhoto,
    this.picker = _pickWithCamera,
  });

  final PosDeviceStatus status;
  final Future<Object?> Function(PosDeviceSubmission submission) onSubmit;
  final PosPhotoParser? onParsePhoto;
  final PosPhotoPicker picker;

  static Future<bool?> open(
    BuildContext context, {
    required PosDeviceStatus status,
    required Future<Object?> Function(PosDeviceSubmission) onSubmit,
    PosPhotoParser? onParsePhoto,
  }) =>
      showModalBottomSheet<bool>(
        context: context,
        isScrollControlled: true,
        showDragHandle: true,
        builder: (_) => PosDeviceReportSheet(
          status: status,
          onSubmit: onSubmit,
          onParsePhoto: onParsePhoto,
        ),
      );

  @override
  State<PosDeviceReportSheet> createState() => _PosDeviceReportSheetState();
}

class _PosDeviceReportSheetState extends State<PosDeviceReportSheet> {
  late DateTime _date;
  final _bread = TextEditingController();
  final _charity = TextEditingController();
  String? _photo;
  bool _picking = false;
  bool _parsing = false;
  bool _mathVerified = false;
  String? _ocrWarning;
  int _parseSeq = 0;
  bool _saving = false;
  String? _photoError;
  String? _error;

  @override
  void initState() {
    super.initState();
    _date = widget.status.targetDate;
    final r = widget.status.report;
    if (r != null) {
      _bread.text = '${r.breadCount}';
      if (r.charityAmount > 0) {
        _charity.text = '${r.charityAmount * Currency.rial.multiplier}';
      }
    }
  }

  @override
  void dispose() {
    _bread.dispose();
    _charity.dispose();
    super.dispose();
  }

  int get _breadCount => int.tryParse(latinDigits(_bread.text).trim()) ?? 0;

  int get _charityRial =>
      int.tryParse(
          latinDigits(_charity.text).replaceAll(RegExp(r'[^0-9]'), '')) ??
      0;

  /// ویرایش گزارشی که همین تاریخ را دارد؛ آن‌وقت عکس تازه لازم نیست.
  bool get _editingExisting {
    final r = widget.status.report;
    return r != null && ymd(r.reportDate) == ymd(_date);
  }

  Future<void> _pick(ImageSource source) async {
    if (_picking || _saving) return;
    setState(() {
      _picking = true;
      _photoError = null;
      _error = null;
    });
    try {
      final path = await widget.picker(source);
      if (path != null && mounted) {
        setState(() {
          _photo = path;
          _photoError = null;
          _mathVerified = false;
          _ocrWarning = null;
        });
        _parsePhoto(path);
      }
    } catch (e) {
      if (mounted) {
        setState(() => _photoError = posPhotoPickErrorMessage(
              e,
              isCamera: source == ImageSource.camera,
            ));
      }
    } finally {
      if (mounted) setState(() => _picking = false);
    }
  }

  Future<void> _parsePhoto(String path) async {
    final parser = widget.onParsePhoto;
    if (parser == null) return;
    final seq = ++_parseSeq;
    setState(() {
      _parsing = true;
      _mathVerified = false;
      _ocrWarning = null;
    });
    try {
      final res = await parser(path);
      if (!mounted || seq != _parseSeq) return;
      setState(() {
        _parsing = false;
        if (res.reportDate != null) {
          _date = res.reportDate!;
        }
        if (res.breadCount != null) {
          _bread.text = '${res.breadCount}';
        }
        if (res.charityRial != null) {
          _charity.text = res.charityRial! > 0 ? '${res.charityRial}' : '';
        }
        _mathVerified = res.mathVerified;
        _ocrWarning = res.warning;
      });
    } catch (_) {
      if (!mounted || seq != _parseSeq) return;
      setState(() {
        _parsing = false;
        _mathVerified = false;
        _ocrWarning = 'خواندن خودکار عکس انجام نشد؛ عددها را دستی وارد کنید.';
      });
    }
  }

  Future<void> _pickDate() async {
    final d = await pickJalaliDay(context,
        title: 'تاریخ گزارش', initial: _date, last: widget.status.targetDate);
    if (d != null && mounted) setState(() => _date = d);
  }

  Future<void> _save() async {
    if (_bread.text.trim().isEmpty) {
      setState(() => _error = 'تعداد نان تافتون را بنویسید.');
      return;
    }
    if (_photo == null && !_editingExisting) {
      setState(() => _error = 'عکس صفحهٔ «گزارش از سامانه» لازم است.');
      return;
    }
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      await widget.onSubmit(PosDeviceSubmission(
        date: _date,
        breadCount: _breadCount,
        charityToman: rialToToman(_charityRial),
        photoPath: _photo,
      ));
      if (mounted) Navigator.of(context).pop(true);
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.message);
    } catch (e) {
      if (mounted) setState(() => _error = '$e');
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final price = widget.status.breadPrice;
    final charityToman = rialToToman(_charityRial);
    final payout = posBakerPayout(_breadCount, price, charityToman);
    final fiveDays = widget.status.charityFiveDays(_date, charityToman);
    String rial(num toman) =>
        MoneyFormat.format(toman, currency: Currency.rial);

    return Padding(
      padding: EdgeInsets.fromLTRB(
          20, 0, 20, 20 + MediaQuery.of(context).viewInsets.bottom),
      child: SingleChildScrollView(
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text('گزارش دستگاه کارتخوان',
                style: theme.textTheme.titleMedium
                    ?.copyWith(fontWeight: FontWeight.w800)),
            const SizedBox(height: 12),
            if (_photo != null)
              ClipRRect(
                borderRadius: BorderRadius.circular(Corner.control),
                child: Image.file(File(_photo!),
                    key: const Key('pos-device-preview'),
                    height: 180,
                    fit: BoxFit.cover,
                    errorBuilder: (_, __, ___) => Container(
                        height: 60,
                        alignment: Alignment.center,
                        child: const Text('عکس انتخاب شد'))),
              ),
            if (_photo != null) const SizedBox(height: 8),
            Row(children: [
              Expanded(
                child: FilledButton.icon(
                  key: const Key('pos-device-camera'),
                  onPressed: _saving || _picking
                      ? null
                      : () => _pick(ImageSource.camera),
                  icon: const Icon(Icons.photo_camera_rounded,
                      size: IconSize.button),
                  label: const Text('گرفتن عکس با دوربین'),
                ),
              ),
              const SizedBox(width: 8),
              OutlinedButton.icon(
                key: const Key('pos-device-gallery'),
                style: OutlinedButton.styleFrom(
                  minimumSize: const Size(0, 48),
                  padding: const EdgeInsets.symmetric(horizontal: 12),
                ),
                onPressed: _saving || _picking
                    ? null
                    : () => _pick(ImageSource.gallery),
                icon: const Icon(Icons.photo_library_outlined,
                    size: IconSize.button),
                label: const Text('انتخاب از گالری'),
              ),
            ]),
            if (_photoError != null)
              Padding(
                padding: const EdgeInsets.only(top: 6),
                child: Text(
                  _photoError!,
                  key: const Key('pos-device-photo-error'),
                  style:
                      theme.textTheme.bodySmall?.copyWith(color: scheme.error),
                ),
              ),
            if (_parsing)
              Padding(
                padding: const EdgeInsets.only(top: 8),
                child: Row(
                  key: const Key('pos-ocr-loading'),
                  children: [
                    const SizedBox(
                      width: 14,
                      height: 14,
                      child: CircularProgressIndicator(strokeWidth: 2),
                    ),
                    const SizedBox(width: 8),
                    Text(
                      'در حال خواندن خودکار عکس…',
                      style: theme.textTheme.bodySmall
                          ?.copyWith(color: scheme.onSurfaceVariant),
                    ),
                  ],
                ),
              )
            else if (_mathVerified)
              Padding(
                padding: const EdgeInsets.only(top: 8),
                child: Row(
                  key: const Key('pos-ocr-verified'),
                  children: [
                    Icon(
                      Icons.verified_rounded,
                      size: 16,
                      color: theme.brightness == Brightness.dark
                          ? AppColors.successDark
                          : AppColors.success,
                    ),
                    const SizedBox(width: 6),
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
            else if (_ocrWarning != null)
              Padding(
                padding: const EdgeInsets.only(top: 8),
                child: Row(
                  key: const Key('pos-ocr-warning'),
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    const Padding(
                      padding: EdgeInsets.only(top: 1),
                      child: Icon(Icons.info_outline_rounded,
                          size: 16, color: AppColors.warning),
                    ),
                    const SizedBox(width: 6),
                    Expanded(
                      child: Text(
                        _ocrWarning!,
                        style: theme.textTheme.bodySmall
                            ?.copyWith(color: AppColors.warning),
                      ),
                    ),
                  ],
                ),
              ),
            if (_editingExisting &&
                _photo == null &&
                widget.status.report?.photoUrl != null)
              Padding(
                padding: const EdgeInsets.only(top: 4),
                child: Text('عکس قبلی می‌ماند مگر عکس تازه بگیرید.',
                    style: theme.textTheme.bodySmall
                        ?.copyWith(color: scheme.onSurfaceVariant)),
              ),
            const SizedBox(height: 12),
            OutlinedButton.icon(
              key: const Key('pos-device-date'),
              onPressed: _saving ? null : _pickDate,
              icon: const Icon(Icons.event_rounded, size: IconSize.button),
              label: Text(
                  persianDigits('تاریخ گزارش: ${JalaliFormat.date(_date)}')),
            ),
            const SizedBox(height: 12),
            TextField(
              key: const Key('pos-device-bread'),
              controller: _bread,
              keyboardType: TextInputType.number,
              inputFormatters: [
                FilteringTextInputFormatter.allow(RegExp(r'[0-9۰-۹]'))
              ],
              decoration: const InputDecoration(
                labelText: 'تعداد نان تافتون',
                helperText: 'عدد سبز داخل پرانتز پایین صفحهٔ گزارش از سامانه',
              ),
              onChanged: (_) => setState(() {}),
            ),
            const SizedBox(height: 10),
            TextField(
              key: const Key('pos-device-charity'),
              controller: _charity,
              keyboardType: TextInputType.number,
              inputFormatters: [
                FilteringTextInputFormatter.allow(RegExp(r'[0-9۰-۹]'))
              ],
              decoration: const InputDecoration(
                labelText: 'مبلغ خیرات (ریال)',
                helperText: 'اگر صفر است خالی بگذارید',
              ),
              onChanged: (_) => setState(() {}),
            ),
            const SizedBox(height: 12),
            Container(
              padding: const EdgeInsets.all(12),
              decoration: BoxDecoration(
                color: scheme.surfaceContainerHighest.withValues(alpha: 0.5),
                borderRadius: BorderRadius.circular(Corner.control),
              ),
              child: Column(children: [
                _line(context, 'مبلغ دریافتی نانوا (واریزی فردا)', rial(payout),
                    const Key('pos-device-payout')),
                const SizedBox(height: 6),
                _line(context, 'مبلغ خیرات (۵ روزه)', rial(fiveDays),
                    const Key('pos-device-charity5')),
              ]),
            ),
            if (_error != null)
              Padding(
                padding: const EdgeInsets.only(top: 10),
                child: Text(_error!, style: TextStyle(color: scheme.error)),
              ),
            const SizedBox(height: 14),
            FilledButton(
              key: const Key('pos-device-submit'),
              onPressed: _saving ? null : _save,
              child: _saving
                  ? const SizedBox(
                      width: 18,
                      height: 18,
                      child: CircularProgressIndicator(strokeWidth: 2))
                  : const Text('ارسال گزارش'),
            ),
          ],
        ),
      ),
    );
  }

  Widget _line(BuildContext context, String label, String value, Key key) {
    final theme = Theme.of(context);
    return Row(children: [
      Expanded(child: Text(label, style: theme.textTheme.bodySmall)),
      Text(value,
          key: key,
          style: theme.textTheme.bodyMedium
              ?.copyWith(fontWeight: FontWeight.w700)),
    ]);
  }
}
