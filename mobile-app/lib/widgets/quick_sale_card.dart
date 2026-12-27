import 'package:flutter/material.dart';
import 'package:shared_preferences/shared_preferences.dart';

import '../models/bakery.dart';
import '../models/customer.dart';
import '../services/api_client.dart';
import '../services/bakery_api.dart';
import '../theme/app_theme.dart';
import '../utils/formatters.dart';
import 'common.dart';

/// فروش سریع پیشخوان (پیش‌نمایش تأییدشدهٔ فروشنده): ۱/۲/۴/۱۰ نان،
/// مبلغ بزرگ، نقد/کارتخوان/نسیه و ثبت با دو لمس — یکی تعداد، یکی ثبت.
/// نسیه مشتری می‌خواهد و جستجو با چند حرف نام یا موبایل است. برگشت
/// آخرین فروش با دلیل، یک لمس عمیق‌تر زیر دکمهٔ اصلی است.
class QuickSaleCard extends StatefulWidget {
  const QuickSaleCard({
    super.key,
    required this.api,
    required this.bakery,
    required this.readyBread,
    required this.shiftBread,
    this.onChanged,
  });

  final BakeryApi api;
  final Bakery? bakery;

  /// نان آمادهٔ لحظه‌ای (چانه‌های آمادهٔ فروش) و فروش شیفت.
  final int readyBread;
  final int shiftBread;
  final VoidCallback? onChanged;

  @override
  State<QuickSaleCard> createState() => _QuickSaleCardState();
}

class _QuickSaleCardState extends State<QuickSaleCard> {
  static const _counts = [1, 2, 4, 10];
  static const _lastSaleLabelKey = 'quick_sale_last_label';
  static const _lastSaleIdKey = 'quick_sale_last_id';
  static const _lastSaleDateKey = 'quick_sale_last_date';

  int _count = 2;
  String _payment = 'cash';
  bool _saving = false;
  bool _hasLastSale = false;
  int? _lastSaleId;
  String? _lastSaleDate;
  String? _lastSaleLabel;

  final _search = TextEditingController();
  List<Customer> _customers = const [];
  Customer? _customer;
  bool _customersLoading = false;

  double get _price => widget.bakery?.breadPrice ?? 0;
  Currency get _unit => widget.bakery?.currency ?? Currency.toman;
  double get _amount => _count * _price;

  @override
  void initState() {
    super.initState();
    _restoreLastSale();
  }

  String _todayKey() {
    final now = DateTime.now();
    final m = now.month.toString().padLeft(2, '0');
    final d = now.day.toString().padLeft(2, '0');
    return '${now.year}-$m-$d';
  }

  Future<void> _clearLastSale() async {
    final prefs = await SharedPreferences.getInstance();
    await prefs.remove(_lastSaleLabelKey);
    await prefs.remove(_lastSaleIdKey);
    await prefs.remove(_lastSaleDateKey);
    if (!mounted) return;
    setState(() {
      _hasLastSale = false;
      _lastSaleId = null;
      _lastSaleDate = null;
      _lastSaleLabel = null;
    });
  }

  Future<void> _restoreLastSale() async {
    final prefs = await SharedPreferences.getInstance();
    final savedDate = prefs.getString(_lastSaleDateKey);
    final savedId = prefs.getInt(_lastSaleIdKey);
    final savedLabel = prefs.getString(_lastSaleLabelKey);
    if (savedDate != _todayKey() || savedId == null || savedLabel == null) {
      await prefs.remove(_lastSaleLabelKey);
      await prefs.remove(_lastSaleIdKey);
      await prefs.remove(_lastSaleDateKey);
      return;
    }
    if (!mounted) return;
    setState(() {
      _lastSaleId = savedId;
      _lastSaleDate = savedDate;
      _lastSaleLabel = savedLabel;
      _hasLastSale = true;
    });
  }

  @override
  void dispose() {
    _search.dispose();
    super.dispose();
  }

  Future<void> _loadCustomers() async {
    if (_customers.isNotEmpty || _customersLoading) return;
    setState(() => _customersLoading = true);
    try {
      final list = await widget.api.customers(buyersOnly: true);
      if (mounted) setState(() => _customers = list);
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message, isError: true);
    } finally {
      if (mounted) setState(() => _customersLoading = false);
    }
  }

  List<Customer> get _matches {
    final q = latinDigits(_search.text.trim());
    if (q.isEmpty) return _customers.take(6).toList();
    return _customers
        .where((c) =>
            c.name.contains(_search.text.trim()) ||
            latinDigits(c.phone ?? '').contains(q))
        .take(6)
        .toList();
  }

  Future<void> _register() async {
    if (_saving) return;
    if (_price <= 0) {
      showMessage(context, 'قیمت نان در تنظیمات نانوایی ثبت نشده است.',
          isError: true);
      return;
    }
    if (_payment == 'credit' && _customer == null) {
      showMessage(context, 'برای نسیه، مشتری را انتخاب کنید.', isError: true);
      return;
    }
    setState(() => _saving = true);
    try {
      final result = await widget.api.quickSaleWithId(
        breadCount: _count,
        paymentType: _payment,
        customerId: _payment == 'credit' ? _customer?.id : null,
      );
      final queued = result.queued;
      final label =
          '$_count نان — ${MoneyFormat.format(_amount, currency: _unit)}';
      if (!queued && result.saleId != null) {
        final today = _todayKey();
        final prefs = await SharedPreferences.getInstance();
        await prefs.setString(_lastSaleLabelKey, label);
        await prefs.setInt(_lastSaleIdKey, result.saleId!);
        await prefs.setString(_lastSaleDateKey, today);
        if (mounted) {
          setState(() {
            _hasLastSale = true;
            _lastSaleId = result.saleId;
            _lastSaleDate = today;
            _lastSaleLabel = label;
          });
        }
      }
      if (!mounted) return;
      showMessage(
          context,
          queued
              ? 'فروش ثبت شد و در صف ارسال است؛ با آمدن اینترنت می‌رود.'
              : 'فروش ثبت شد.');
      widget.onChanged?.call();
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message, isError: true);
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  Future<void> _undo() async {
    if (!_hasLastSale) return;
    if (_lastSaleDate != _todayKey() || _lastSaleId == null) {
      await _clearLastSale();
      if (mounted) {
        showMessage(context, 'فقط فروش‌های امروز قابل برگشت سریع‌اند.',
            isError: true);
      }
      return;
    }
    final reason = await showDialog<String>(
      context: context,
      builder: (_) => _ReasonDialog(label: _lastSaleLabel ?? 'آخرین فروش'),
    );
    if (reason == null || reason.trim().isEmpty || !mounted) return;
    try {
      await widget.api.undoLastSale(
        reason: reason.trim(),
        saleId: _lastSaleId,
      );
      await _clearLastSale();
      if (!mounted) return;
      showMessage(context, 'آخرین فروش برگشت خورد.');
      widget.onChanged?.call();
    } on ApiException catch (e) {
      if (!mounted) return;
      showMessage(
        context,
        e.isConnectivityError
            ? 'برگشت فروش فقط در حالت آنلاین ممکن است؛ اینترنت را وصل کنید.'
            : e.message,
        isError: true,
      );
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Text(
          persianDigits(
              'نان آماده: ${widget.readyBread} عدد — فروش شیفت: ${widget.shiftBread} نان'),
          style: theme.textTheme.bodyMedium?.copyWith(color: muted),
        ),
        const SizedBox(height: 12),
        Row(
          children: [
            for (final count in _counts) ...[
              Expanded(child: _countTile(count)),
              if (count != _counts.last) const SizedBox(width: 10),
            ],
          ],
        ),
        const SizedBox(height: 12),
        Card(
          child: Padding(
            padding: const EdgeInsets.all(18),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text('مبلغ قابل پرداخت',
                    style: theme.textTheme.bodyMedium?.copyWith(color: muted)),
                const SizedBox(height: 4),
                Text(
                  _price > 0
                      ? persianDigits(
                          MoneyFormat.format(_amount, currency: _unit))
                      : 'قیمت نان ثبت نشده',
                  style: theme.textTheme.headlineMedium
                      ?.copyWith(fontWeight: FontWeight.w900),
                ),
                if (_price > 0)
                  Text(
                    persianDigits(
                        '$_count نان × ${MoneyFormat.format(_price, currency: _unit)}'),
                    style: theme.textTheme.bodySmall?.copyWith(color: muted),
                  ),
              ],
            ),
          ),
        ),
        const SizedBox(height: 12),
        Row(
          children: [
            for (final (value, label) in const [
              ('cash', 'نقد'),
              ('card', 'کارتخوان'),
              ('credit', 'نسیه'),
            ]) ...[
              Expanded(child: _paymentTile(value, label)),
              if (value != 'credit') const SizedBox(width: 10),
            ],
          ],
        ),
        if (_payment == 'credit') ...[
          const SizedBox(height: 12),
          TextField(
            controller: _search,
            onChanged: (_) => setState(() {}),
            decoration: const InputDecoration(
              labelText: 'جستجوی مشتری نسیه (نام یا موبایل)',
              prefixIcon: Icon(Icons.search_rounded),
            ),
          ),
          const SizedBox(height: 8),
          if (_customersLoading)
            const Center(child: CircularProgressIndicator())
          else if (_matches.isEmpty)
            Text('مشتری‌ای پیدا نشد.',
                style: theme.textTheme.bodySmall?.copyWith(color: muted))
          else
            Wrap(
              spacing: 8,
              runSpacing: 8,
              children: [
                for (final c in _matches)
                  ChoiceChip(
                    label: Text(c.phone == null || c.phone!.isEmpty
                        ? c.name
                        : '${c.name} — ${persianDigits(c.phone!)}'),
                    selected: _customer?.id == c.id,
                    side: BorderSide(
                      color: _customer?.id == c.id
                          ? AppColors.signalFor(theme.brightness)
                          : theme.colorScheme.outlineVariant,
                      width: _customer?.id == c.id ? 2 : 1,
                    ),
                    onSelected: (_) => setState(() => _customer = c),
                  ),
              ],
            ),
        ],
        const SizedBox(height: 16),
        FilledButton(
          key: const ValueKey('quick-sale-register'),
          onPressed: _saving ? null : _register,
          style: FilledButton.styleFrom(
            padding: const EdgeInsets.symmetric(vertical: 17),
            backgroundColor: AppColors.signalFor(theme.brightness),
            foregroundColor: AppColors.onSignal,
            textStyle: theme.textTheme.titleMedium
                ?.copyWith(fontWeight: FontWeight.w800),
          ),
          child: Text(_saving ? 'در حال ثبت…' : 'ثبت فروش'),
        ),
        if (_hasLastSale)
          TextButton.icon(
            key: const ValueKey('quick-sale-undo'),
            onPressed: _undo,
            icon: const Icon(Icons.undo_rounded, size: IconSize.button),
            label: Text(
                'برگشت آخرین فروش${_lastSaleLabel == null ? '' : ' ($_lastSaleLabel)'}'),
          ),
      ],
    );
  }

  Widget _countTile(int count) {
    final theme = Theme.of(context);
    final selected = _count == count;
    return Card(
      key: ValueKey('quick-sale-count-$count'),
      margin: EdgeInsets.zero,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(Corner.card),
        side: selected
            ? BorderSide(color: AppColors.signalFor(theme.brightness), width: 2)
            : BorderSide(color: theme.colorScheme.outlineVariant, width: 1),
      ),
      child: InkWell(
        borderRadius: BorderRadius.circular(Corner.card),
        onTap: () => setState(() => _count = count),
        child: Padding(
          padding: const EdgeInsets.symmetric(vertical: 16),
          child: Column(
            children: [
              Text(persianDigits('$count'),
                  style: theme.textTheme.headlineSmall
                      ?.copyWith(fontWeight: FontWeight.w900)),
              Text('نان',
                  style: theme.textTheme.bodySmall
                      ?.copyWith(color: theme.colorScheme.onSurfaceVariant)),
            ],
          ),
        ),
      ),
    );
  }

  Widget _paymentTile(String value, String label) {
    final theme = Theme.of(context);
    final selected = _payment == value;
    return Card(
      key: ValueKey('quick-sale-payment-$value'),
      margin: EdgeInsets.zero,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(Corner.card),
        side: selected
            ? BorderSide(color: AppColors.signalFor(theme.brightness), width: 2)
            : BorderSide(color: theme.colorScheme.outlineVariant, width: 1),
      ),
      child: InkWell(
        borderRadius: BorderRadius.circular(Corner.card),
        onTap: () {
          setState(() => _payment = value);
          if (value == 'credit') _loadCustomers();
        },
        child: Padding(
          padding: const EdgeInsets.symmetric(vertical: 14),
          child: Text(label,
              textAlign: TextAlign.center,
              style: theme.textTheme.titleSmall
                  ?.copyWith(fontWeight: FontWeight.w700)),
        ),
      ),
    );
  }
}

class _ReasonDialog extends StatefulWidget {
  const _ReasonDialog({required this.label});

  final String label;

  @override
  State<_ReasonDialog> createState() => _ReasonDialogState();
}

class _ReasonDialogState extends State<_ReasonDialog> {
  final _reason = TextEditingController();

  @override
  void dispose() {
    _reason.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      title: const Text('برگشت آخرین فروش'),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(widget.label),
          const SizedBox(height: 12),
          TextField(
            controller: _reason,
            autofocus: true,
            decoration: const InputDecoration(labelText: 'دلیل برگشت'),
            onChanged: (_) => setState(() {}),
          ),
        ],
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(context),
          child: const Text('انصراف'),
        ),
        FilledButton(
          onPressed: _reason.text.trim().isEmpty
              ? null
              : () => Navigator.pop(context, _reason.text),
          child: const Text('برگشت بزن'),
        ),
      ],
    );
  }
}
