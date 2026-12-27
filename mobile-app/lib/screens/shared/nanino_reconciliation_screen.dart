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
/// با فروش کارتی ثبت‌شده (کل نانوایی یا فروشندهٔ انتخابی) برای روز هدف،
/// اختلاف و علت، رتبهٔ فروشنده‌ها و تأیید مدیر و بستن شیفت.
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
  final _breadCount = TextEditingController();
  final _deviceCount = TextEditingController();
  final _reason = TextEditingController();

  String? _photoPath;
  bool _reading = false;
  bool _closing = false;
  bool _loadingCard = false;
  String? _readWarning;

  late DateTime _reportDate;
  double _breadPriceToman = 0;

  late Future<List<SellerPerformanceEntry>> _performance;

  /// فروش کارتی ثبت‌شدهٔ روز انتخابی و تعداد تراکنشش، از سرور.
  double _recordedCardAmount = 0;
  int _recordedCardBreadCount = 0;
  int _recordedCardCount = 0;
  SellerPerformanceEntry? _seller;
  int _shownSellers = 10;

  Currency get _unit => widget.currency ?? Currency.toman;

  DateTime _yesterday() {
    final now = DateTime.now();
    return DateTime(now.year, now.month, now.day)
        .subtract(const Duration(days: 1));
  }

  bool get _canStepForward {
    final next = _reportDate.add(const Duration(days: 1));
    final max = _yesterday();
    return !next.isAfter(max);
  }

  @override
  void initState() {
    super.initState();
    _reportDate = _yesterday();
    _performance = widget.api.sellersPerformance();
    _bootstrap();
    for (final c in [_deviceAmount, _breadCount, _deviceCount]) {
      c.addListener(() => setState(() {}));
    }
  }

  @override
  void dispose() {
    _deviceAmount.dispose();
    _breadCount.dispose();
    _deviceCount.dispose();
    _reason.dispose();
    super.dispose();
  }

  Future<void> _bootstrap() async {
    try {
      final status = await widget.api.posDeviceStatus();
      if (!mounted) return;
      final max = _yesterday();
      final target = DateTime(
        status.targetDate.year,
        status.targetDate.month,
        status.targetDate.day,
      );
      setState(() {
        _reportDate = target.isAfter(max) ? max : target;
        _breadPriceToman = status.breadPrice;
      });
    } on ApiException {
      // با پیش‌فرض دیروز ادامه می‌دهد.
    }
    await _loadRecordedCard();
  }

  Future<void> _loadRecordedCard() async {
    if (mounted) setState(() => _loadingCard = true);
    try {
      final summary = await widget.api.posDeviceCardSummary(
        date: _reportDate,
        sellerId: _seller?.sellerId,
      );
      if (!mounted) return;
      setState(() {
        _recordedCardAmount = summary.amount;
        _recordedCardBreadCount = summary.breadCount;
        _recordedCardCount = summary.transactions;
      });
    } on ApiException {
      // در صورت خطای شبکه، ورود دستی همچنان باز می‌ماند.
    } finally {
      if (mounted) setState(() => _loadingCard = false);
    }
  }

  void _stepDate(int deltaDays) {
    final candidate = _reportDate.add(Duration(days: deltaDays));
    final max = _yesterday();
    if (candidate.isAfter(max)) return;
    setState(() => _reportDate = candidate);
    _loadRecordedCard();
  }

  void _selectSeller(SellerPerformanceEntry? seller) {
    if (_seller?.sellerId == seller?.sellerId) return;
    setState(() => _seller = seller);
    _loadRecordedCard();
  }

  double get _deviceAmountToman =>
      MoneyFormat.toToman(MoneyFormat.parseInput(_deviceAmount.text) ?? 0,
          currency: _unit);
  int get _breadCountValue =>
      int.tryParse(latinDigits(_breadCount.text.trim())) ?? 0;
  int get _deviceCountValue =>
      int.tryParse(latinDigits(_deviceCount.text.trim())) ?? 0;

  int get _effectiveBreadCount {
    if (_breadCountValue > 0) return _breadCountValue;
    if (_deviceAmountToman > 0 && _breadPriceToman > 0) {
      return (_deviceAmountToman / _breadPriceToman).round();
    }
    return 0;
  }

  NaninoReconciliation get _reconciliation => NaninoReconciliation(
        deviceAmount: _deviceAmountToman,
        deviceCount: _deviceCountValue,
        recordedCardAmount: _recordedCardAmount,
        recordedCardCount: _recordedCardCount,
      );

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
      var dateChanged = false;
      setState(() {
        _readWarning = parsed.warning;
        if (parsed.breadCount != null) {
          _breadCount.text = '${parsed.breadCount}';
        }
        // مبلغ دستگاه از عکس: کل پرداختی ریال است و به واحد نمایش برمی‌گردد.
        final totalRial = parsed.totalPaidRial;
        if (totalRial != null) {
          final toman = totalRial / Currency.rial.multiplier;
          _deviceAmount.text = MoneyFormat.plain(toman, currency: _unit);
        }
        if (parsed.reportDate != null) {
          final max = _yesterday();
          final d = DateTime(
            parsed.reportDate!.year,
            parsed.reportDate!.month,
            parsed.reportDate!.day,
          );
          if (!d.isAfter(max)) {
            _reportDate = d;
            dateChanged = true;
          }
        }
        if (parsed.breadCount == null && totalRial == null) {
          _readWarning ??=
              'از عکس چیزی خوانده نشد؛ مبلغ و تعداد را دستی وارد کنید.';
        }
      });
      if (dateChanged) {
        await _loadRecordedCard();
      }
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
    final rec = _reconciliation;
    if (_deviceAmountToman <= 0 &&
        _effectiveBreadCount <= 0 &&
        _deviceCountValue <= 0) {
      showMessage(context, 'مبلغ یا تعداد نان/تراکنش دستگاه را وارد کنید.',
          isError: true);
      return;
    }
    final scopeLabel = _seller == null ? 'کل نانوایی' : _seller!.name;
    final dateLabel = persianDigits(JalaliFormat.longDate(_reportDate));
    final confirmed = await showDialog<bool>(
      context: context,
      builder: (_) => AlertDialog(
        title: const Text('تأیید و بستن شیفت'),
        content: Text(
          rec.matched
              ? 'مغایرتی نیست. گزارش $dateLabel برای $scopeLabel تأیید و بسته شود؟'
              : 'اختلاف ${persianDigits(MoneyFormat.format(rec.amountDifference, currency: _unit))} '
                  'و ${persianDigits('${rec.countDifference}')} تراکنش هست. '
                  'با همین اختلاف گزارش $dateLabel برای $scopeLabel بسته شود؟',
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

    setState(() => _closing = true);
    try {
      // گزارش دستگاه روی روز هدف (قبل از امروز) ثبت و با تأیید مدیر
      // بسته می‌شود؛ مبلغ و تعداد تراکنش جدا از تعداد نان فرستاده می‌شوند.
      final report = await widget.api.submitPosDeviceReport(
        date: _reportDate,
        breadCount: _effectiveBreadCount,
        charityToman: 0,
        deviceAmountToman: _deviceAmountToman > 0 ? _deviceAmountToman : null,
        transactionCount: _deviceCountValue > 0 ? _deviceCountValue : null,
        sellerId: _seller?.sellerId,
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
          Card(
            child: Padding(
              padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 6),
              child: Row(
                children: [
                  IconButton(
                    key: const ValueKey('nanino-prev-day'),
                    tooltip: 'روز قبل',
                    onPressed: () => _stepDate(-1),
                    icon: const Icon(Icons.chevron_right_rounded),
                  ),
                  Expanded(
                    child: Column(
                      children: [
                        Text(
                          persianDigits(JalaliFormat.longDate(_reportDate)),
                          key: const ValueKey('nanino-report-date'),
                          textAlign: TextAlign.center,
                          style: theme.textTheme.titleSmall
                              ?.copyWith(fontWeight: FontWeight.w800),
                        ),
                        Text(
                          _seller == null
                              ? 'مقایسه با کل فروش کارتی نانوایی'
                              : 'مقایسه با فروش کارتی ${_seller!.name}',
                          style: theme.textTheme.bodySmall
                              ?.copyWith(color: muted),
                        ),
                      ],
                    ),
                  ),
                  IconButton(
                    key: const ValueKey('nanino-next-day'),
                    tooltip: 'روز بعد',
                    onPressed: _canStepForward ? () => _stepDate(1) : null,
                    icon: const Icon(Icons.chevron_left_rounded),
                  ),
                ],
              ),
            ),
          ),
          const SizedBox(height: 14),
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
          TextField(
            key: const ValueKey('nanino-device-amount'),
            controller: _deviceAmount,
            keyboardType: TextInputType.number,
            inputFormatters: const [GroupedAmountInputFormatter()],
            decoration: InputDecoration(
                labelText: 'مبلغ دستگاه (${_unit.label})'),
          ),
          const SizedBox(height: 12),
          Row(
            children: [
              Expanded(
                child: TextField(
                  key: const ValueKey('nanino-bread-count'),
                  controller: _breadCount,
                  keyboardType: TextInputType.number,
                  decoration:
                      const InputDecoration(labelText: 'تعداد نان دستگاه'),
                ),
              ),
              const SizedBox(width: 12),
              Expanded(
                child: TextField(
                  key: const ValueKey('nanino-tx-count'),
                  controller: _deviceCount,
                  keyboardType: TextInputType.number,
                  decoration:
                      const InputDecoration(labelText: 'تعداد تراکنش دستگاه'),
                ),
              ),
            ],
          ),
          const SizedBox(height: 20),
          Row(
            mainAxisAlignment: MainAxisAlignment.spaceBetween,
            children: [
              Text('محدودهٔ مقایسه و عملکرد فروشنده‌ها',
                  style: theme.textTheme.titleSmall
                      ?.copyWith(fontWeight: FontWeight.w800)),
              if (_seller != null)
                TextButton(
                  onPressed: () => _selectSeller(null),
                  child: const Text('کل نانوایی'),
                ),
            ],
          ),
          const SizedBox(height: 8),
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
                      key: ValueKey('nanino-seller-${seller.sellerId}'),
                      margin: const EdgeInsets.only(bottom: 8),
                      shape: RoundedRectangleBorder(
                        borderRadius: BorderRadius.circular(Corner.card),
                        side: _seller?.sellerId == seller.sellerId
                            ? BorderSide(
                                color: AppColors.signalFor(theme.brightness),
                                width: 2)
                            : BorderSide(
                                color: theme.colorScheme.outlineVariant,
                                width: 1),
                      ),
                      child: ListTile(
                        onTap: () => _selectSeller(
                          _seller?.sellerId == seller.sellerId ? null : seller,
                        ),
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
          const SizedBox(height: 12),
          if (_loadingCard)
            const Padding(
              padding: EdgeInsets.symmetric(vertical: 8),
              child: LinearProgressIndicator(),
            ),
          _row('مبلغ دستگاه', _money(rec.deviceAmount)),
          _row(
            'فروش کارتی ثبت‌شده',
            '${_money(rec.recordedCardAmount)} (${persianDigits('$_recordedCardBreadCount')} نان · ${persianDigits('$_recordedCardCount')} تراکنش)',
          ),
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
