import 'package:flutter/material.dart';

import '../../models/smart_finance.dart';
import '../../services/api_client.dart';
import '../../services/bakery_api.dart';
import '../../theme/app_theme.dart';
import '../../utils/formatters.dart';
import '../../widgets/common.dart';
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

  Currency get _unit => widget.currency ?? Currency.toman;

  @override
  void initState() {
    super.initState();
    _pnl = widget.api.financePnl(_period);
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
              child: _tile(
                'بودجهٔ ماه',
                pnl.budgetUsedPercent == null
                    ? '—'
                    : persianDigits(
                        '${pnl.budgetUsedPercent!.round()}٪ مصرف شده'),
                pnl.budgetUsedPercent != null && pnl.budgetUsedPercent! > 100
                    ? 'از بودجه گذشته است'
                    : null,
              ),
            ),
          ],
        ),
      ],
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
