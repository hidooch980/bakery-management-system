import 'package:flutter/material.dart';

import '../../models/smart_finance.dart';
import '../../services/api_client.dart';
import '../../services/bakery_api.dart';
import '../../theme/app_theme.dart';
import '../../utils/formatters.dart';
import '../../widgets/common.dart';

const Map<String, String> _budgetCategories = {
  '': 'کل ماه',
  'freight': 'حمل و نقل',
  'unloading': 'تخلیه و باربری',
  'fuel': 'سوخت',
  'utilities': 'آب، برق، گاز',
  'rent': 'اجاره',
  'maintenance': 'تعمیرات',
  'equipment': 'تجهیزات',
  'packaging': 'بسته‌بندی',
  'insurance': 'بیمه',
  'tax': 'مالیات و عوارض',
  'salary': 'حقوق کارکنان',
  'bank_fee': 'کارمزد بانکی',
  'other': 'سایر',
};

/// صفحه/برگهٔ بودجهٔ ماهانه: نمایش درصد مصرف بودجه و ثبت/ویرایش سقف بودجه.
class MonthlyBudgetScreen extends StatefulWidget {
  const MonthlyBudgetScreen({super.key, required this.api, this.currency});

  final BakeryApi api;
  final Currency? currency;

  @override
  State<MonthlyBudgetScreen> createState() => _MonthlyBudgetScreenState();
}

class _MonthlyBudgetScreenState extends State<MonthlyBudgetScreen> {
  late Future<MonthlyBudgetStatus> _budget;
  final _amount = TextEditingController();
  String _category = '';
  bool _saving = false;
  bool _changed = false;

  Currency get _unit => widget.currency ?? Currency.toman;

  @override
  void initState() {
    super.initState();
    _budget = widget.api.financeBudget();
  }

  @override
  void dispose() {
    _amount.dispose();
    super.dispose();
  }

  void _reload() => setState(() {
        _budget = widget.api.financeBudget();
      });

  String _money(double value) =>
      persianDigits(MoneyFormat.format(value, currency: _unit));

  Future<void> _save() async {
    final amount = MoneyFormat.parseInput(_amount.text);
    if (amount == null || amount < 0) {
      showMessage(context, 'مبلغ بودجه را به درستی وارد کنید.', isError: true);
      return;
    }
    setState(() => _saving = true);
    try {
      final updated = await widget.api.saveFinanceBudget(
        amount: amount,
        category: _category.isEmpty ? null : _category,
      );
      if (!mounted) return;
      _amount.clear();
      _changed = true;
      setState(() {
        _budget = Future.value(updated);
      });
      showMessage(context, 'بودجهٔ ماهانه ثبت شد.');
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message, isError: true);
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;

    return PopScope(
      canPop: false,
      onPopInvokedWithResult: (didPop, _) {
        if (!didPop) Navigator.of(context).pop(_changed);
      },
      child: Scaffold(
        appBar: AppBar(title: const Text('بودجهٔ ماهانه')),
        body: RefreshIndicator(
          onRefresh: () async => _reload(),
          child: ListView(
            padding: const EdgeInsets.fromLTRB(20, 16, 20, 28),
            children: [
              FutureBuilder<MonthlyBudgetStatus>(
                future: _budget,
                builder: (context, snapshot) {
                  if (snapshot.connectionState == ConnectionState.waiting) {
                    return const Padding(
                      padding: EdgeInsets.symmetric(vertical: 32),
                      child: Center(child: CircularProgressIndicator()),
                    );
                  }
                  if (snapshot.hasError) {
                    return ErrorBox(
                      message: '${snapshot.error}',
                      onRetry: _reload,
                    );
                  }
                  final status = snapshot.data!;
                  return Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      if (status.monthLabel.isNotEmpty)
                        Padding(
                          padding: const EdgeInsets.only(bottom: 10),
                          child: Text(
                            persianDigits('ماه ${status.monthLabel}'),
                            style: theme.textTheme.bodyMedium
                                ?.copyWith(color: muted),
                          ),
                        ),
                      if (status.budgets.isEmpty)
                        Card(
                          child: Padding(
                            padding: const EdgeInsets.all(18),
                            child: Text(
                              'برای این ماه هنوز بودجه‌ای ثبت نشده است.',
                              style: theme.textTheme.bodyMedium
                                  ?.copyWith(color: muted),
                            ),
                          ),
                        )
                      else
                        for (final row in status.budgets) ...[
                          _BudgetCard(row: row, formatMoney: _money),
                          const SizedBox(height: 10),
                        ],
                    ],
                  );
                },
              ),
              const SizedBox(height: 16),
              Card(
                child: Padding(
                  padding: const EdgeInsets.all(18),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      Text('ثبت یا ویرایش بودجهٔ ماه',
                          style: theme.textTheme.titleSmall
                              ?.copyWith(fontWeight: FontWeight.w800)),
                      const SizedBox(height: 14),
                      DropdownButtonFormField<String>(
                        initialValue: _category,
                        decoration: const InputDecoration(labelText: 'بخش'),
                        items: [
                          for (final entry in _budgetCategories.entries)
                            DropdownMenuItem(
                              value: entry.key,
                              child: Text(entry.value),
                            ),
                        ],
                        onChanged: (v) {
                          if (v != null) setState(() => _category = v);
                        },
                      ),
                      const SizedBox(height: 12),
                      TextField(
                        key: const ValueKey('budget-amount-input'),
                        controller: _amount,
                        keyboardType: TextInputType.number,
                        inputFormatters: const [GroupedAmountInputFormatter()],
                        decoration: InputDecoration(
                          labelText: 'سقف بودجه (${_unit.label})',
                        ),
                      ),
                      const SizedBox(height: 16),
                      FilledButton(
                        key: const ValueKey('budget-save-button'),
                        onPressed: _saving ? null : _save,
                        style: FilledButton.styleFrom(
                          padding: const EdgeInsets.symmetric(vertical: 15),
                          backgroundColor:
                              AppColors.signalFor(theme.brightness),
                          foregroundColor: AppColors.onSignal,
                          textStyle: theme.textTheme.titleMedium
                              ?.copyWith(fontWeight: FontWeight.w800),
                        ),
                        child: Text(_saving ? 'در حال ثبت…' : 'ذخیرهٔ بودجه'),
                      ),
                    ],
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _BudgetCard extends StatelessWidget {
  const _BudgetCard({required this.row, required this.formatMoney});

  final MonthlyBudgetRow row;
  final String Function(double) formatMoney;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final pct = (row.usedPercent ?? 0).clamp(0, 100) / 100;
    final tone = row.overrun
        ? AppColors.moneyOut
        : (row.usedPercent ?? 0) >= 85
            ? AppColors.warning
            : AppColors.moneyIn;

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(16),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Row(
              children: [
                Expanded(
                  child: Text(
                    row.categoryLabel,
                    style: theme.textTheme.titleSmall
                        ?.copyWith(fontWeight: FontWeight.w800),
                  ),
                ),
                Text(
                  row.usedPercent == null
                      ? '—'
                      : persianDigits('${row.usedPercent!.round()}٪'),
                  style: theme.textTheme.titleSmall?.copyWith(
                    fontWeight: FontWeight.w900,
                    color: tone,
                  ),
                ),
              ],
            ),
            const SizedBox(height: 8),
            ClipRRect(
              borderRadius: BorderRadius.circular(6),
              child: LinearProgressIndicator(
                value: pct,
                minHeight: 8,
                color: tone,
                backgroundColor: theme.colorScheme.surfaceContainerHighest,
              ),
            ),
            const SizedBox(height: 10),
            Text(
              persianDigits(
                'مصرف ${formatMoney(row.spent)} از ${formatMoney(row.budget)}'
                ' — مانده ${formatMoney(row.remaining)}',
              ),
              style: theme.textTheme.bodySmall?.copyWith(color: muted),
            ),
          ],
        ),
      ),
    );
  }
}

/// جستجوی مالی در هزینه‌ها، درآمدها و فروش‌ها.
class FinanceSearchScreen extends StatefulWidget {
  const FinanceSearchScreen({super.key, required this.api, this.currency});

  final BakeryApi api;
  final Currency? currency;

  @override
  State<FinanceSearchScreen> createState() => _FinanceSearchScreenState();
}

class _FinanceSearchScreenState extends State<FinanceSearchScreen> {
  final _query = TextEditingController();
  final _min = TextEditingController();
  final _max = TextEditingController();
  String? _type;
  bool _loading = false;
  String? _error;
  List<FinanceSearchRow>? _rows;

  Currency get _unit => widget.currency ?? Currency.toman;

  @override
  void initState() {
    super.initState();
    _search();
  }

  @override
  void dispose() {
    _query.dispose();
    _min.dispose();
    _max.dispose();
    super.dispose();
  }

  Future<void> _search() async {
    setState(() {
      _loading = true;
      _error = null;
    });
    try {
      final rows = await widget.api.financeSearch(
        query: _query.text,
        type: _type,
        minAmount: MoneyFormat.parseInput(_min.text),
        maxAmount: MoneyFormat.parseInput(_max.text),
      );
      if (mounted) setState(() => _rows = rows);
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.message);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;

    return Scaffold(
      appBar: AppBar(title: const Text('جستجوی مالی')),
      body: ListView(
        padding: const EdgeInsets.fromLTRB(20, 16, 20, 28),
        children: [
          Card(
            child: Padding(
              padding: const EdgeInsets.all(16),
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  TextField(
                    key: const ValueKey('finance-search-query'),
                    controller: _query,
                    textInputAction: TextInputAction.search,
                    onSubmitted: (_) => _search(),
                    decoration: const InputDecoration(
                      labelText: 'عنوان، نام مشتری یا توضیح',
                      prefixIcon: Icon(Icons.search_rounded),
                    ),
                  ),
                  const SizedBox(height: 12),
                  Wrap(
                    spacing: 8,
                    runSpacing: 8,
                    children: [
                      for (final (value, label) in const [
                        (null, 'همه'),
                        ('expense', 'هزینه'),
                        ('income', 'درآمد'),
                        ('sale', 'فروش'),
                      ])
                        ChoiceChip(
                          label: Text(label),
                          selected: _type == value,
                          onSelected: (_) {
                            setState(() => _type = value);
                            _search();
                          },
                        ),
                    ],
                  ),
                  const SizedBox(height: 12),
                  Row(
                    children: [
                      Expanded(
                        child: TextField(
                          controller: _min,
                          keyboardType: TextInputType.number,
                          inputFormatters: const [
                            GroupedAmountInputFormatter()
                          ],
                          decoration: InputDecoration(
                              labelText: 'حداقل (${_unit.label})'),
                        ),
                      ),
                      const SizedBox(width: 10),
                      Expanded(
                        child: TextField(
                          controller: _max,
                          keyboardType: TextInputType.number,
                          inputFormatters: const [
                            GroupedAmountInputFormatter()
                          ],
                          decoration: InputDecoration(
                              labelText: 'حداکثر (${_unit.label})'),
                        ),
                      ),
                    ],
                  ),
                  const SizedBox(height: 14),
                  FilledButton(
                    key: const ValueKey('finance-search-submit'),
                    onPressed: _loading ? null : _search,
                    style: FilledButton.styleFrom(
                      padding: const EdgeInsets.symmetric(vertical: 14),
                      backgroundColor: AppColors.signalFor(theme.brightness),
                      foregroundColor: AppColors.onSignal,
                      textStyle: theme.textTheme.titleMedium
                          ?.copyWith(fontWeight: FontWeight.w800),
                    ),
                    child: Text(_loading ? 'در حال جستجو…' : 'جستجو'),
                  ),
                ],
              ),
            ),
          ),
          const SizedBox(height: 14),
          if (_error != null)
            ErrorBox(message: _error!, onRetry: _search)
          else if (_loading && _rows == null)
            const Padding(
              padding: EdgeInsets.symmetric(vertical: 32),
              child: Center(child: CircularProgressIndicator()),
            )
          else if (_rows != null && _rows!.isEmpty)
            Card(
              child: Padding(
                padding: const EdgeInsets.all(18),
                child: Text('موردی با این شرط پیدا نشد.',
                    style: theme.textTheme.bodyMedium?.copyWith(color: muted)),
              ),
            )
          else if (_rows != null)
            for (final row in _rows!)
              Card(
                margin: const EdgeInsets.only(bottom: 8),
                child: ListTile(
                  title: Text(row.title.isEmpty ? row.typeLabel : row.title,
                      style: theme.textTheme.bodyLarge
                          ?.copyWith(fontWeight: FontWeight.w700)),
                  subtitle: Text(
                    persianDigits(
                        '${row.typeLabel} • ${row.dateDisplay.isEmpty ? row.date : row.dateDisplay}'
                        '${row.paidStamp == null ? '' : ' • ${row.paidStamp}'}'),
                    style: theme.textTheme.bodySmall?.copyWith(color: muted),
                  ),
                  trailing: Text(
                    persianDigits(row.amountFormatted.isNotEmpty
                        ? row.amountFormatted
                        : MoneyFormat.format(row.amount, currency: _unit)),
                    style: theme.textTheme.bodyMedium?.copyWith(
                      fontWeight: FontWeight.w800,
                      color: row.type == 'expense'
                          ? AppColors.moneyOut
                          : AppColors.moneyIn,
                    ),
                  ),
                ),
              ),
        ],
      ),
    );
  }
}

/// مقایسهٔ ۶ ماه اخیر و شیفت صبح در برابر عصر.
class FinanceCompareScreen extends StatefulWidget {
  const FinanceCompareScreen({super.key, required this.api, this.currency});

  final BakeryApi api;
  final Currency? currency;

  @override
  State<FinanceCompareScreen> createState() => _FinanceCompareScreenState();
}

class _FinanceCompareScreenState extends State<FinanceCompareScreen> {
  late Future<FinanceCompareData> _data;

  Currency get _unit => widget.currency ?? Currency.toman;

  @override
  void initState() {
    super.initState();
    _data = widget.api.financeCompare();
  }

  void _reload() => setState(() {
        _data = widget.api.financeCompare();
      });

  String _money(double value) =>
      persianDigits(MoneyFormat.format(value, currency: _unit));

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;

    return Scaffold(
      appBar: AppBar(title: const Text('مقایسهٔ دوره‌ها و شیفت‌ها')),
      body: RefreshIndicator(
        onRefresh: () async => _reload(),
        child: FutureBuilder<FinanceCompareData>(
          future: _data,
          builder: (context, snapshot) {
            if (snapshot.connectionState == ConnectionState.waiting) {
              return const Center(child: CircularProgressIndicator());
            }
            if (snapshot.hasError) {
              return ListView(
                padding: const EdgeInsets.all(20),
                children: [
                  ErrorBox(message: '${snapshot.error}', onRetry: _reload)
                ],
              );
            }
            final compare = snapshot.data!;
            return ListView(
              padding: const EdgeInsets.fromLTRB(20, 16, 20, 28),
              children: [
                Text('شیفت صبح و عصر (۳۰ روز اخیر)',
                    style: theme.textTheme.titleSmall
                        ?.copyWith(fontWeight: FontWeight.w800)),
                const SizedBox(height: 10),
                Row(
                  children: [
                    Expanded(
                      child: _ShiftCard(
                        title: 'شیفت صبح',
                        shift: compare.morning,
                        formatMoney: _money,
                      ),
                    ),
                    const SizedBox(width: 12),
                    Expanded(
                      child: _ShiftCard(
                        title: 'شیفت عصر',
                        shift: compare.evening,
                        formatMoney: _money,
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 20),
                Text('روند ۶ ماه اخیر',
                    style: theme.textTheme.titleSmall
                        ?.copyWith(fontWeight: FontWeight.w800)),
                const SizedBox(height: 10),
                for (final m in compare.months) ...[
                  Card(
                    margin: const EdgeInsets.only(bottom: 10),
                    child: Padding(
                      padding: const EdgeInsets.all(16),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: [
                          Row(
                            children: [
                              Expanded(
                                child: Text(
                                  persianDigits(m.monthLabel),
                                  style: theme.textTheme.titleSmall
                                      ?.copyWith(fontWeight: FontWeight.w800),
                                ),
                              ),
                              Text(
                                _money(m.net),
                                style: theme.textTheme.titleSmall?.copyWith(
                                  fontWeight: FontWeight.w900,
                                  color: m.net >= 0
                                      ? AppColors.moneyIn
                                      : AppColors.moneyOut,
                                ),
                              ),
                            ],
                          ),
                          const SizedBox(height: 6),
                          Text(
                            persianDigits(
                                'درآمد ${_money(m.revenue)} — هزینه ${_money(m.expenses)}'),
                            style: theme.textTheme.bodySmall
                                ?.copyWith(color: muted),
                          ),
                        ],
                      ),
                    ),
                  ),
                ],
              ],
            );
          },
        ),
      ),
    );
  }
}

class _ShiftCard extends StatelessWidget {
  const _ShiftCard({
    required this.title,
    required this.shift,
    required this.formatMoney,
  });

  final String title;
  final FinanceShiftSummary shift;
  final String Function(double) formatMoney;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    return Card(
      margin: EdgeInsets.zero,
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(title, style: theme.textTheme.bodyMedium?.copyWith(color: muted)),
            const SizedBox(height: 6),
            Text(formatMoney(shift.amount),
                style: theme.textTheme.titleMedium
                    ?.copyWith(fontWeight: FontWeight.w900)),
            const SizedBox(height: 4),
            Text(
              persianDigits(
                  '${shift.breadCount} نان • ${shift.transactions} فروش'),
              style: theme.textTheme.bodySmall?.copyWith(color: muted),
            ),
          ],
        ),
      ),
    );
  }
}
