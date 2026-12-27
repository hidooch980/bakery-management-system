import 'dart:io';

import 'package:flutter/material.dart';
import 'package:image_picker/image_picker.dart';

import '../../models/smart_finance.dart';
import '../../services/api_client.dart';
import '../../services/bakery_api.dart';
import '../../theme/app_theme.dart';
import '../../utils/formatters.dart';
import '../../widgets/common.dart';

/// مغایرت کارتخوان نانینو (پیش‌نمایش تأییدشده): عکس گزارش دستگاه،
/// خواندن خودکار مبلغ و تعداد با امکان اصلاح دستی پیش از ثبت، مقایسه
/// با فروش کارتی ثبت‌شدهٔ فروشنده، اختلاف و علت، رتبهٔ فروشنده‌ها و
/// تأیید مدیر و بستن شیفت. عکس پیش از ارسال فشرده می‌شود.
class NaninoReconciliationScreen extends StatefulWidget {
  const NaninoReconciliationScreen(
      {super.key, required this.api, this.currency});

  final BakeryApi api;
  final Currency? currency;

  @override
  State<NaninoReconciliationScreen> createState() =>
      _NaninoReconciliationScreenState();
}

class _NaninoReconciliationScreenState
    extends State<NaninoReconciliationScreen> {
  final _deviceAmount = TextEditingController();
  final _deviceCount = TextEditingController();
  final _reason = TextEditingController();

  String? _photoPath;
  bool _reading = false;
  bool _closing = false;
  String? _readWarning;

  late Future<List<SellerPerformanceEntry>> _performance;

  /// فروش کارتی ثبت‌شدهٔ امروز و تعدادش، برای مقایسه با دستگاه.
  double _recordedCardAmount = 0;
  int _recordedCardCount = 0;
  SellerPerformanceEntry? _seller;
  int _shownSellers = 10;

  Currency get _unit => widget.currency ?? Currency.toman;

  @override
  void initState() {
    super.initState();
    _performance = widget.api.sellersPerformance();
    _loadRecordedCard();
    for (final c in [_deviceAmount, _deviceCount]) {
      c.addListener(() => setState(() {}));
    }
  }

  @override
  void dispose() {
    _deviceAmount.dispose();
    _deviceCount.dispose();
    _reason.dispose();
    super.dispose();
  }

  Future<void> _loadRecordedCard() async {
    try {
      final today = await widget.api.todaySales();
      final card = today.sales
          .where((sale) => sale.paymentType.apiValue == 'card')
          .toList();
      if (!mounted) return;
      setState(() {
        _recordedCardAmount =
            card.fold<double>(0, (sum, sale) => sum + (sale.amount ?? 0));
        _recordedCardCount = card.length;
      });
    } on ApiException {
      // مقایسه بدون این رقم هم با ورود دستی ممکن است؛ خطا در فهرست
      // فروشنده‌ها گفته می‌شود.
    }
  }

  double get _deviceAmountToman =>
      MoneyFormat.toToman(MoneyFormat.parseInput(_deviceAmount.text) ?? 0,
          currency: _unit);
  int get _deviceCountValue =>
      int.tryParse(latinDigits(_deviceCount.text.trim())) ?? 0;

  NaninoReconciliation? get _reconciliation {
    final seller = _seller;
    if (seller == null) return null;
    return NaninoReconciliation(
      deviceAmount: _deviceAmountToman,
      deviceCount: _deviceCountValue,
      recordedCardAmount: _recordedCardAmount,
      recordedCardCount: _recordedCardCount,
    );
  }

  Future<void> _pickPhoto(ImageSource source) async {
    final picked = await ImagePicker().pickImage(
      source: source,
      // فشرده‌سازی پیش از ارسال: عکس دستگاه با این اندازه خوانا می‌ماند.
      maxWidth: 1280,
      imageQuality: 80,
    );
    if (picked == null || !mounted) return;
    setState(() {
      _photoPath = picked.path;
      _reading = true;
      _readWarning = null;
    });
    try {
      final parsed = await widget.api.parsePosDevicePhoto(picked.path);
      if (!mounted) return;
      setState(() {
        _readWarning = parsed.warning;
        if (parsed.breadCount != null) {
          _deviceCount.text = '${parsed.breadCount}';
        }
        // مبلغ دستگاه از عکس: کل پرداختی ریال است و به واحد نمایش برمی‌گردد.
        final totalRial = parsed.totalPaidRial;
        if (totalRial != null) {
          final toman = totalRial / Currency.rial.multiplier;
          _deviceAmount.text = MoneyFormat.plain(toman, currency: _unit);
        }
        if (parsed.breadCount == null && totalRial == null) {
          _readWarning ??=
              'از عکس چیزی خوانده نشد؛ مبلغ و تعداد را دستی وارد کنید.';
        }
      });
    } on ApiException catch (e) {
      if (mounted) {
        setState(() => _readWarning =
            'خواندن خودکار نشد: ${e.message} مبلغ و تعداد را دستی وارد کنید.');
      }
    } finally {
      if (mounted) setState(() => _reading = false);
    }
  }

  Future<void> _closeShift() async {
    final seller = _seller;
    final rec = _reconciliation;
    if (seller == null || rec == null) {
      showMessage(context, 'فروشنده را انتخاب کنید.', isError: true);
      return;
    }
    if (_deviceAmountToman <= 0 && _deviceCountValue <= 0) {
      showMessage(context, 'مبلغ یا تعداد دستگاه را وارد کنید.', isError: true);
      return;
    }
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (_) => AlertDialog(
        title: const Text('تأیید و بستن شیفت'),
        content: Text(
          rec.matched
              ? 'مغایرتی نیست. شیفت ${seller.name} بسته شود؟'
              : 'اختلاف ${persianDigits(MoneyFormat.format(rec.amountDifference, currency: _unit))} '
                  'و ${persianDigits('${rec.countDifference}')} تراکنش هست. '
                  'با همین اختلاف شیفت ${seller.name} بسته شود؟',
        ),
        actions: [
          TextButton(
              onPressed: () => Navigator.pop(context, false),
              child: const Text('انصراف')),
          FilledButton(
              onPressed: () => Navigator.pop(context, true),
              child: const Text('تأیید و بستن شیفت')),
        ],
      ),
    );
    if (confirmed != true || !mounted) return;

    if (_deviceCountValue <= 0) {
      showMessage(context, 'تعداد تراکنش دستگاه را وارد کنید.', isError: true);
      return;
    }
    setState(() => _closing = true);
    try {
      // گزارش دستگاه با عکس روی همان سند روزانه ثبت و بعد با تأیید
      // مدیر بسته می‌شود؛ مغایرت را سرور هم حساب و نگه می‌دارد.
      final report = await widget.api.submitPosDeviceReport(
        date: DateTime.now(),
        breadCount: _deviceCountValue,
        charityToman: 0,
        photoPath: _photoPath,
        note: _reason.text.trim().isEmpty
            ? rec.probableCause
            : _reason.text.trim(),
      );
      await widget.api.approvePosDeviceReport(report.id);
      if (!mounted) return;
      showMessage(context, 'شیفت تأیید و بسته شد.');
      Navigator.of(context).pop(true);
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message, isError: true);
    } finally {
      if (mounted) setState(() => _closing = false);
    }
  }

  String _money(double value) =>
      persianDigits(MoneyFormat.format(value, currency: _unit));

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final rec = _reconciliation;

    return Scaffold(
      appBar: AppBar(title: const Text('مغایرت کارتخوان نانینو')),
      body: ListView(
        padding: const EdgeInsets.fromLTRB(20, 16, 20, 28),
        children: [
          Text(
            persianDigits(
                '${JalaliFormat.longDate(DateTime.now())} — پایان شیفت'),
            style: theme.textTheme.bodyMedium?.copyWith(color: muted),
          ),
          const SizedBox(height: 16),
          Card(
            clipBehavior: Clip.antiAlias,
            child: InkWell(
              onTap: _reading ? null : () => _pickPhoto(ImageSource.camera),
              child: SizedBox(
                height: 150,
                child: _photoPath == null
                    ? Center(
                        child: Column(
                          mainAxisSize: MainAxisSize.min,
                          children: [
                            const Icon(Icons.photo_camera_outlined,
                                size: IconSize.large),
                            const SizedBox(height: 8),
                            Text('عکس گزارش دستگاه نانینو',
                                style: theme.textTheme.titleSmall),
                            Text('برای گرفتن عکس لمس کنید',
                                style: theme.textTheme.bodySmall
                                    ?.copyWith(color: muted)),
                          ],
                        ),
                      )
                    : Image.file(File(_photoPath!), fit: BoxFit.cover),
              ),
            ),
          ),
          const SizedBox(height: 8),
          Row(
            children: [
              Expanded(
                child: OutlinedButton.icon(
                  onPressed:
                      _reading ? null : () => _pickPhoto(ImageSource.camera),
                  icon: const Icon(Icons.photo_camera_rounded),
                  label: const Text('گرفتن عکس'),
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: OutlinedButton.icon(
                  onPressed:
                      _reading ? null : () => _pickPhoto(ImageSource.gallery),
                  icon: const Icon(Icons.photo_library_outlined),
                  label: const Text('انتخاب از گالری'),
                ),
              ),
            ],
          ),
          if (_reading) ...[
            const SizedBox(height: 12),
            const Row(
              children: [
                SizedBox(
                    width: 18,
                    height: 18,
                    child: CircularProgressIndicator(strokeWidth: 2)),
                SizedBox(width: 10),
                Text('در حال خواندن مبلغ و تعداد از عکس…'),
              ],
            ),
          ],
          if (_readWarning != null) ...[
            const SizedBox(height: 10),
            Text(_readWarning!, style: TextStyle(color: AppColors.attention)),
          ],
          const SizedBox(height: 16),
          Row(
            children: [
              Expanded(
                child: TextField(
                  controller: _deviceAmount,
                  keyboardType: TextInputType.number,
                  inputFormatters: const [GroupedAmountInputFormatter()],
                  decoration: InputDecoration(
                      labelText: 'مبلغ دستگاه (${_unit.label})'),
                ),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: TextField(
                  controller: _deviceCount,
                  keyboardType: TextInputType.number,
                  decoration:
                      const InputDecoration(labelText: 'تعداد تراکنش دستگاه'),
                ),
              ),
            ],
          ),
          const SizedBox(height: 20),
          Text('عملکرد و رتبهٔ فروشنده‌ها',
              style: theme.textTheme.titleSmall
                  ?.copyWith(fontWeight: FontWeight.w800)),
          const SizedBox(height: 10),
          FutureBuilder<List<SellerPerformanceEntry>>(
            future: _performance,
            builder: (context, snapshot) {
              if (snapshot.connectionState == ConnectionState.waiting) {
                return const Padding(
                  padding: EdgeInsets.symmetric(vertical: 24),
                  child: Center(child: CircularProgressIndicator()),
                );
              }
              if (snapshot.hasError) {
                return ErrorBox(
                  message: '${snapshot.error}',
                  onRetry: () => setState(
                      () => _performance = widget.api.sellersPerformance()),
                );
              }
              final sellers = snapshot.data ?? const [];
              if (sellers.isEmpty) {
                return Text('فروشنده‌ای در این بازه فروش ثبت‌شده ندارد.',
                    style: theme.textTheme.bodyMedium?.copyWith(color: muted));
              }
              return Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  for (final seller in sellers.take(_shownSellers))
                    Card(
                      margin: const EdgeInsets.only(bottom: 8),
                      shape: RoundedRectangleBorder(
                        borderRadius: BorderRadius.circular(Corner.card),
                        side: _seller?.sellerId == seller.sellerId
                            ? BorderSide(
                                color: AppColors.signalFor(theme.brightness),
                                width: 2)
                            : BorderSide.none,
                      ),
                      child: ListTile(
                        onTap: () => setState(() => _seller = seller),
                        leading: CircleAvatar(
                          child: Text(persianDigits('${seller.rank ?? '—'}')),
                        ),
                        title: Text(seller.name.isEmpty
                            ? 'فروشندهٔ ${seller.sellerId}'
                            : seller.name),
                        subtitle: Text(persianDigits(
                            '${seller.breadCount} نان — میانگین هر مشتری '
                            '${seller.averagePerCustomer == null ? '—' : _money(seller.averagePerCustomer!)}'
                            '${seller.drawerDifference != null ? ' — اختلاف صندوق ${_money(seller.drawerDifference!)}' : ''}')),
                        trailing: Text(_money(seller.salesAmount),
                            style: theme.textTheme.bodyMedium
                                ?.copyWith(fontWeight: FontWeight.w800)),
                      ),
                    ),
                  if (sellers.length > _shownSellers)
                    TextButton(
                      onPressed: () => setState(() => _shownSellers += 10),
                      child: const Text('نمایش بیشتر'),
                    ),
                ],
              );
            },
          ),
          if (rec != null) ...[
            const SizedBox(height: 12),
            _row('مبلغ دستگاه', _money(rec.deviceAmount)),
            _row('فروش کارتی ثبت‌شده', _money(rec.recordedCardAmount)),
            _row(
              'اختلاف',
              _money(rec.amountDifference),
              color: rec.matched ? AppColors.moneyIn : theme.colorScheme.error,
            ),
            _row('علت احتمالی', persianDigits(rec.probableCause),
                color: rec.matched ? AppColors.moneyIn : AppColors.attention),
            const SizedBox(height: 12),
            TextField(
              controller: _reason,
              decoration: const InputDecoration(
                labelText: 'دلیل اختلاف (نسیه، برگشت، فروش ثبت‌نشده…)',
              ),
            ),
          ],
          const SizedBox(height: 20),
          FilledButton(
            key: const ValueKey('nanino-close-shift'),
            onPressed: _closing ? null : _closeShift,
            style: FilledButton.styleFrom(
              padding: const EdgeInsets.symmetric(vertical: 17),
              backgroundColor: AppColors.signalFor(theme.brightness),
              foregroundColor: AppColors.onSignal,
              textStyle: theme.textTheme.titleMedium
                  ?.copyWith(fontWeight: FontWeight.w800),
            ),
            child: Text(_closing ? 'در حال بستن…' : 'تأیید و بستن شیفت'),
          ),
        ],
      ),
    );
  }

  Widget _row(String label, String value, {Color? color}) {
    return Card(
      margin: const EdgeInsets.only(bottom: 8),
      child: Padding(
        padding: const EdgeInsets.symmetric(horizontal: 18, vertical: 14),
        child: Row(
          mainAxisAlignment: MainAxisAlignment.spaceBetween,
          children: [
            Text(label),
            Flexible(
              child: Text(
                value,
                textAlign: TextAlign.end,
                style: TextStyle(fontWeight: FontWeight.w800, color: color),
              ),
            ),
          ],
        ),
      ),
    );
  }
}
