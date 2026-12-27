import 'dart:convert';
import 'dart:io';

import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:open_filex/open_filex.dart';
import 'package:path_provider/path_provider.dart';

import '../../models/smart_finance.dart';
import '../../services/api_client.dart';
import '../../services/bakery_api.dart';
import '../../theme/app_theme.dart';
import '../../utils/formatters.dart';
import '../../widgets/common.dart';
import 'finance_tools_screens.dart';
import 'nanino_reconciliation_screen.dart';

/// صفحهٔ مالی پیش‌نمایش تأییدشده: سود خالص بزرگ، بهای هر نان، سود هر
/// کیسه آرد، بدهی و بودجه، مقایسه با دورهٔ قبل و شبیه‌ساز قیمت.
/// دوره با یک لمس عوض می‌شود؛ جزئیات قدیمی مالی سر جایشان‌اند.
class SmartFinanceScreen extends StatefulWidget {
  const SmartFinanceScreen({super.key, required this.api, this.currency});

  final BakeryApi api;
  final Currency? currency;

  @override
  State<SmartFinanceScreen> createState() => _SmartFinanceScreenState();
}

class _SmartFinanceScreenState extends State<SmartFinanceScreen> {
  String _period = 'month';
  late Future<FinancePnl> _pnl;

  final _breadPrice = TextEditingController();
  final _flourBagPrice = TextEditingController();
  FinanceSimulation? _simulation;
  bool _simulating = false;
  String? _simulateError;
  bool? _cardToCardEnabled;
  String _cardToCardNote = '';
  bool _togglingCard = false;
  bool _exportingCsv = false;

  Currency get _unit => widget.currency ?? Currency.toman;

  @override
  void initState() {
    super.initState();
    _pnl = widget.api.financePnl(_period);
    _loadCardToCard();
  }

  Future<void> _loadCardToCard() async {
    try {
      final status = await widget.api.cardToCardStatus();
      if (mounted) {
        setState(() {
          _cardToCardEnabled = status.enabled;
          _cardToCardNote = status.note;
        });
      }
    } catch (_) {
      // اگر کاربر دسترسی manage-finance نداشته باشد، کلید نمایش داده نمی‌شود.
    }
  }

  Future<void> _toggleCardToCard(bool next) async {
    setState(() => _togglingCard = true);
    try {
      final res = await widget.api.setCardToCard(next);
      if (!mounted) return;
      setState(() => _cardToCardEnabled = res.enabled);
      if (res.message.isNotEmpty) showMessage(context, res.message);
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message, isError: true);
    } finally {
      if (mounted) setState(() => _togglingCard = false);
    }
  }

  Future<void> _openBudget() async {
    final changed = await Navigator.of(context).push<bool>(
      MaterialPageRoute(
        builder: (_) =>
            MonthlyBudgetScreen(api: widget.api, currency: _unit),
      ),
    );
    if (changed == true && mounted) _setPeriod(_period);
  }

  Future<void> _exportCsv() async {
    setState(() => _exportingCsv = true);
    try {
      final bytes = await widget.api.financeExportCsv();
      if (!mounted) return;
      try {
        final dir = await getTemporaryDirectory();
        final now = DateTime.now();
        final stamp =
            '${now.year}${now.month.toString().padLeft(2, '0')}${now.day.toString().padLeft(2, '0')}';
        final file = File('${dir.path}/bakery-finance-$stamp.csv');
        await file.writeAsBytes(bytes, flush: true);
        await OpenFilex.open(file.path);
        if (mounted) showMessage(context, 'فایل CSV مالی ذخیره شد.');
      } catch (_) {
        final text = utf8.decode(bytes, allowMalformed: true);
        await Clipboard.setData(ClipboardData(text: text));
        if (mounted) showMessage(context, 'متن CSV مالی در کلیپ‌بورد کپی شد.');
      }
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message, isError: true);
    } finally {
      if (mounted) setState(() => _exportingCsv = false);
    }
  }

  @override
  void dispose() {
    _breadPrice.dispose();
    _flourBagPrice.dispose();
    super.dispose();
  }

  void _setPeriod(String period) {
    setState(() {
      _period = period;
      _pnl = widget.api.financePnl(period);
    });
  }

  Future<void> _simulate() async {
    final bread = MoneyFormat.parseInput(_breadPrice.text);
    final flour = MoneyFormat.parseInput(_flourBagPrice.text);
    if (bread == null || flour == null || bread <= 0 || flour <= 0) {
      setState(() => _simulateError = 'قیمت نان و قیمت کیسه آرد را وارد کنید.');
      return;
    }
    setState(() {
      _simulating = true;
      _simulateError = null;
    });
    try {
      final result = await widget.api.financeSimulate(
        breadPrice: bread,
        flourBagPrice: flour,
      );
      if (mounted) setState(() => _simulation = result);
    } on ApiException catch (e) {
      if (mounted) setState(() => _simulateError = e.message);
    } finally {
      if (mounted) setState(() => _simulating = false);
    }
  }

  String _money(double? value) => value == null
      ? '—'
      : persianDigits(MoneyFormat.format(value, currency: _unit));

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);

    return Scaffold(
      appBar: AppBar(title: const Text('مالی')),
      body: RefreshIndicator(
        onRefresh: () async => _setPeriod(_period),
        child: ListView(
          padding: const EdgeInsets.fromLTRB(20, 16, 20, 28),
          children: [
            Text(
              persianDigits(JalaliFormat.longDate(DateTime.now())),
              style: theme.textTheme.bodyMedium
                  ?.copyWith(color: theme.colorScheme.onSurfaceVariant),
            ),
            const SizedBox(height: 12),
            Row(
              children: [
                for (final (value, label) in const [
                  ('day', 'امروز'),
                  ('week', 'هفته'),
                  ('month', 'ماه'),
                ]) ...[
                  Expanded(
                    child: ChoiceChip(
                      label: Center(child: Text(label)),
                      selected: _period == value,
                      onSelected: (_) => _setPeriod(value),
                    ),
                  ),
                  if (value != 'month') const SizedBox(width: 10),
                ],
              ],
            ),
            const SizedBox(height: 16),
            FutureBuilder<FinancePnl>(
              future: _pnl,
              builder: (context, snapshot) {
                if (snapshot.connectionState == ConnectionState.waiting) {
                  return const Padding(
                    padding: EdgeInsets.symmetric(vertical: 48),
                    child: Center(child: CircularProgressIndicator()),
                  );
                }
                if (snapshot.hasError) {
                  return ErrorBox(
                    message: '${snapshot.error}',
                    onRetry: () => _setPeriod(_period),
                  );
                }
                return _pnlView(snapshot.data!);
              },
            ),
            const SizedBox(height: 20),
            _simulator(),
            const SizedBox(height: 16),
            _toolsCard(),
            const SizedBox(height: 12),
            OutlinedButton.icon(
              onPressed: () => Navigator.of(context).push(MaterialPageRoute(
                builder: (_) => NaninoReconciliationScreen(
                    api: widget.api, currency: _unit),
              )),
              icon: const Icon(Icons.point_of_sale_rounded),
              label: const Text('مغایرت کارتخوان نانینو و عملکرد فروشنده'),
            ),
          ],
        ),
      ),
    );
  }

  Widget _pnlView(FinancePnl pnl) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final positive = pnl.net >= 0;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Card(
          child: Padding(
            padding: const EdgeInsets.all(20),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text('سود خالص ${pnl.periodLabel}',
                    style: theme.textTheme.bodyMedium?.copyWith(color: muted)),
                const SizedBox(height: 6),
                Text(
                  _money(pnl.net),
                  style: theme.textTheme.headlineLarge?.copyWith(
                    fontWeight: FontWeight.w900,
                    color: positive ? AppColors.moneyIn : AppColors.moneyOut,
                  ),
                ),
                Text(
                  persianDigits(
                      'فروش ${_money(pnl.revenue)} — هزینه ${_money(pnl.expenses)} — ${pnl.breadCount} نان'),
                  style: theme.textTheme.bodySmall?.copyWith(color: muted),
                ),
                if (pnl.comparison != null) ...[
                  const SizedBox(height: 6),
                  Text(persianDigits(pnl.comparison!),
                      style: theme.textTheme.bodySmall?.copyWith(color: muted)),
                ],
              ],
            ),
          ),
        ),
        const SizedBox(height: 12),
        Row(
          children: [
            Expanded(
              child: _tile(
                  'بهای هر نان',
                  _money(pnl.costPerBread),
                  pnl.flourBagsUsed == null
                      ? null
                      : persianDigits(
                          '${pnl.flourBagsUsed!.toStringAsFixed(1)} کیسه آرد مصرف شده')),
            ),
            const SizedBox(width: 12),
            Expanded(
              child:
                  _tile('سود هر کیسه آرد', _money(pnl.profitPerFlourBag), null),
            ),
          ],
        ),
        const SizedBox(height: 12),
        Row(
          children: [
            Expanded(
              child: _tile('بدهی مشتریان', _money(pnl.customerDebt), null),
            ),
            const SizedBox(width: 12),
            Expanded(
              child: _budgetTile(pnl.budgetUsedPercent),
            ),
          ],
        ),
      ],
    );
  }

  Widget _budgetTile(double? usedPercent) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final overrun = usedPercent != null && usedPercent > 100;
    final tone = overrun
        ? AppColors.moneyOut
        : (usedPercent ?? 0) >= 85
            ? AppColors.warning
            : AppColors.moneyIn;

    return Card(
      margin: EdgeInsets.zero,
      child: InkWell(
        key: const ValueKey('finance-budget-tile'),
        borderRadius: BorderRadius.circular(Corner.card),
        onTap: _openBudget,
        child: Padding(
          padding: const EdgeInsets.all(16),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Row(
                children: [
                  Expanded(
                    child: Text('بودجهٔ ماه',
                        style: theme.textTheme.bodyMedium
                            ?.copyWith(color: muted)),
                  ),
                  Icon(Icons.chevron_left_rounded, size: 18, color: muted),
                ],
              ),
              const SizedBox(height: 6),
              Text(
                usedPercent == null
                    ? 'تنظیم نشده'
                    : persianDigits('${usedPercent.round()}٪ مصرف شده'),
                style: theme.textTheme.titleLarge?.copyWith(
                  fontWeight: FontWeight.w900,
                  color: usedPercent == null ? null : tone,
                ),
              ),
              if (usedPercent != null) ...[
                const SizedBox(height: 8),
                ClipRRect(
                  borderRadius: BorderRadius.circular(4),
                  child: LinearProgressIndicator(
                    value: (usedPercent.clamp(0, 100)) / 100,
                    minHeight: 6,
                    color: tone,
                    backgroundColor: theme.colorScheme.surfaceContainerHighest,
                  ),
                ),
              ],
              if (overrun) ...[
                const SizedBox(height: 4),
                Text('از بودجه گذشته است',
                    style: theme.textTheme.bodySmall
                        ?.copyWith(color: AppColors.moneyOut)),
              ],
            ],
          ),
        ),
      ),
    );
  }

  Widget _toolsCard() {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;

    return Card(
      child: Column(
        children: [
          ListTile(
            key: const ValueKey('finance-tool-budget'),
            leading: const Icon(Icons.pie_chart_outline_rounded),
            title: const Text('بودجهٔ ماهانه'),
            subtitle: const Text('سقف ماهانه و درصد مصرف هر بخش'),
            trailing: Icon(Icons.chevron_left_rounded, color: muted),
            onTap: _openBudget,
          ),
          const Divider(height: 1),
          ListTile(
            key: const ValueKey('finance-tool-search'),
            leading: const Icon(Icons.search_rounded),
            title: const Text('جستجوی مالی'),
            subtitle: const Text('فیلتر هزینه، درآمد و فروش'),
            trailing: Icon(Icons.chevron_left_rounded, color: muted),
            onTap: () => Navigator.of(context).push(MaterialPageRoute(
              builder: (_) =>
                  FinanceSearchScreen(api: widget.api, currency: _unit),
            )),
          ),
          const Divider(height: 1),
          ListTile(
            key: const ValueKey('finance-tool-compare'),
            leading: const Icon(Icons.bar_chart_rounded),
            title: const Text('مقایسهٔ دوره‌ها و شیفت‌ها'),
            subtitle: const Text('روند ۶ ماه اخیر و شیفت صبح در برابر عصر'),
            trailing: Icon(Icons.chevron_left_rounded, color: muted),
            onTap: () => Navigator.of(context).push(MaterialPageRoute(
              builder: (_) =>
                  FinanceCompareScreen(api: widget.api, currency: _unit),
            )),
          ),
          const Divider(height: 1),
          ListTile(
            key: const ValueKey('finance-tool-csv'),
            leading: const Icon(Icons.download_rounded),
            title: const Text('خروجی CSV مالی'),
            subtitle: const Text('دریافت فایل اکسل‌خوان هزینه، درآمد و فروش'),
            trailing: _exportingCsv
                ? const SizedBox(
                    width: 18,
                    height: 18,
                    child: CircularProgressIndicator(strokeWidth: 2),
                  )
                : Icon(Icons.chevron_left_rounded, color: muted),
            onTap: _exportingCsv ? null : _exportCsv,
          ),
          if (_cardToCardEnabled != null) ...[
            const Divider(height: 1),
            SwitchListTile(
              key: const ValueKey('finance-tool-card-to-card'),
              secondary: const Icon(Icons.credit_card_rounded),
              title: const Text('کارت‌به‌کارت'),
              subtitle: Text(
                _cardToCardNote.isNotEmpty
                    ? _cardToCardNote
                    : 'خاموش یعنی پیامک بانکی ثبت نمی‌شود.',
                style: theme.textTheme.bodySmall?.copyWith(color: muted),
              ),
              value: _cardToCardEnabled!,
              onChanged: _togglingCard ? null : _toggleCardToCard,
            ),
          ],
        ],
      ),
    );
  }

  Widget _tile(String label, String value, String? subtitle) {
    final theme = Theme.of(context);
    return Card(
      margin: EdgeInsets.zero,
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(label,
                style: theme.textTheme.bodyMedium
                    ?.copyWith(color: theme.colorScheme.onSurfaceVariant)),
            const SizedBox(height: 6),
            Text(value,
                style: theme.textTheme.titleLarge
                    ?.copyWith(fontWeight: FontWeight.w900)),
            if (subtitle != null)
              Text(subtitle,
                  style: theme.textTheme.bodySmall
                      ?.copyWith(color: theme.colorScheme.onSurfaceVariant)),
          ],
        ),
      ),
    );
  }

  Widget _simulator() {
    final theme = Theme.of(context);
    final sim = _simulation?.pnl;

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(18),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text('شبیه‌ساز قیمت',
                style: theme.textTheme.titleSmall
                    ?.copyWith(fontWeight: FontWeight.w800)),
            const SizedBox(height: 4),
            Text(
              'اگر قیمت نان یا کیسه آرد عوض شود، سود چه می‌شود؟',
              style: theme.textTheme.bodySmall
                  ?.copyWith(color: theme.colorScheme.onSurfaceVariant),
            ),
            const SizedBox(height: 14),
            Row(
              children: [
                Expanded(
                  child: TextField(
                    controller: _breadPrice,
                    keyboardType: TextInputType.number,
                    inputFormatters: const [GroupedAmountInputFormatter()],
                    decoration:
                        InputDecoration(labelText: 'قیمت نان (${_unit.label})'),
                  ),
                ),
                const SizedBox(width: 12),
                Expanded(
                  child: TextField(
                    controller: _flourBagPrice,
                    keyboardType: TextInputType.number,
                    inputFormatters: const [GroupedAmountInputFormatter()],
                    decoration: InputDecoration(
                        labelText: 'قیمت کیسه آرد (${_unit.label})'),
                  ),
                ),
              ],
            ),
            const SizedBox(height: 14),
            FilledButton(
              key: const ValueKey('finance-simulate'),
              onPressed: _simulating ? null : _simulate,
              style: FilledButton.styleFrom(
                padding: const EdgeInsets.symmetric(vertical: 15),
                backgroundColor: AppColors.signalFor(theme.brightness),
                foregroundColor: AppColors.onSignal,
                textStyle: theme.textTheme.titleMedium
                    ?.copyWith(fontWeight: FontWeight.w800),
              ),
              child: Text(_simulating ? 'در حال حساب…' : 'حساب کن'),
            ),
            if (_simulateError != null) ...[
              const SizedBox(height: 10),
              Text(_simulateError!,
                  style: TextStyle(color: theme.colorScheme.error)),
            ],
            if (sim != null) ...[
              const SizedBox(height: 14),
              Text('سود خالص با قیمت‌های تازه: ${_money(sim.net)}',
                  style: theme.textTheme.titleMedium
                      ?.copyWith(fontWeight: FontWeight.w800)),
              Text(
                persianDigits(
                    'بهای هر نان ${_money(sim.costPerBread)} — سود هر کیسه آرد ${_money(sim.profitPerFlourBag)}'),
                style: theme.textTheme.bodyMedium
                    ?.copyWith(color: theme.colorScheme.onSurfaceVariant),
              ),
            ],
          ],
        ),
      ),
    );
  }
}
