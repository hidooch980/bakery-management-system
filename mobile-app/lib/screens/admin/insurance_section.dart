import 'package:flutter/material.dart';

import '../../models/bank_account.dart';
import '../../services/api_client.dart';
import '../../services/bakery_api.dart';
import '../../theme/app_theme.dart';
import '../../utils/formatters.dart';
import '../../utils/json.dart';
import '../../widgets/bank_fee_field.dart';
import '../../widgets/common.dart';
import 'admin_home_screen.dart';

/// پرداخت بیمه (سرجمع کل نانوایی، جدا از حقوق، با فاصلهٔ دو ماهه).
class InsuranceSection extends StatefulWidget {
  const InsuranceSection({
    super.key,
    required this.api,
    required this.accounts,
    this.now,
  });

  final BakeryApi api;
  final List<BankAccount> accounts;
  final DateTime? now;

  @override
  State<InsuranceSection> createState() => _InsuranceSectionState();
}

class _InsuranceMonthRow {
  const _InsuranceMonthRow({
    required this.monthJalali,
    required this.monthLabel,
    required this.status,
    required this.statusLabel,
    this.expenseId,
    this.amount,
    this.amountFormatted,
    this.spentOnJalali,
    this.bankAccountId,
  });

  final String monthJalali;
  final String monthLabel;
  final String status;
  final String statusLabel;
  final int? expenseId;
  final double? amount;
  final String? amountFormatted;
  final String? spentOnJalali;
  final int? bankAccountId;

  bool get isPaid => status == 'paid';

  factory _InsuranceMonthRow.fromJson(Map<String, dynamic> json) {
    final expRaw = keyedGroup(json['expense']);
    final exp = expRaw.isEmpty ? null : expRaw;
    return _InsuranceMonthRow(
      monthJalali: latinDigits('${json['month_jalali'] ?? ''}'),
      monthLabel: persianDigits('${json['month_label'] ?? ''}'),
      status: '${json['status'] ?? 'upcoming'}',
      statusLabel: '${json['status_label'] ?? ''}',
      expenseId: exp == null ? null : int.tryParse('${exp['id']}'),
      amount: exp == null ? null : double.tryParse('${exp['amount']}'),
      amountFormatted: exp == null
          ? null
          : persianDigits('${exp['amount_formatted'] ?? ''}'),
      spentOnJalali: exp == null
          ? null
          : persianDigits('${exp['spent_on_jalali'] ?? ''}'),
      bankAccountId:
          exp == null ? null : int.tryParse('${exp['bank_account_id']}'),
    );
  }
}

class _InsuranceSectionState extends State<InsuranceSection> {
  late Future<Map<String, dynamic>> _summary;
  String? _selectedMonth;
  int? _editingExpenseId;
  int? _accountId;

  bool get _isCashSelected {
    if (_accountId == null) return false;
    for (final a in widget.accounts) {
      if (a.id == _accountId) return a.isCashBox;
    }
    return false;
  }

  Currency get _currency => widget.accounts.isEmpty
      ? Currency.rial
      : Currency.fromLabel(widget.accounts.first.balanceFormatted);
  bool _saving = false;
  final _amount = TextEditingController();
  final _bankFee = TextEditingController();
  late final TextEditingController _spentOn;

  DateTime get _now => widget.now ?? DateTime.now();

  @override
  void initState() {
    super.initState();
    _spentOn = TextEditingController(
      text: persianDigits(JalaliFormat.date(_now)),
    );
    _accountId = widget.accounts.isEmpty ? null : widget.accounts.first.id;
    _summary = _load();
  }

  @override
  void dispose() {
    _amount.dispose();
    _bankFee.dispose();
    _spentOn.dispose();
    super.dispose();
  }

  Future<Map<String, dynamic>> _load() async {
    final data = await widget.api.insuranceSummary();
    if (_selectedMonth == null) {
      final def = latinDigits('${data['default_month_jalali'] ?? ''}');
      if (def.isNotEmpty) _selectedMonth = def;
    }
    return data;
  }

  void _reload() => setState(() {
        _editingExpenseId = null;
        _summary = _load();
      });

  void _startEdit(_InsuranceMonthRow row) {
    setState(() {
      _editingExpenseId = row.expenseId;
      _selectedMonth = row.monthJalali;
      _amount.text = row.amount == null ? '' : row.amount!.toStringAsFixed(0);
      _spentOn.text =
          row.spentOnJalali ?? persianDigits(JalaliFormat.date(_now));
      if (row.bankAccountId != null &&
          widget.accounts.any((a) => a.id == row.bankAccountId)) {
        _accountId = row.bankAccountId;
      }
    });
  }

  void _cancelEdit(String defaultMonth) {
    setState(() {
      _editingExpenseId = null;
      _selectedMonth = defaultMonth;
      _amount.clear();
      _spentOn.text = persianDigits(JalaliFormat.date(_now));
    });
  }

  Future<void> _submit(List<_InsuranceMonthRow> months) async {
    final amount = MoneyFormat.parseInput(_amount.text.trim());
    if (amount == null || amount <= 0) {
      showMessage(context, 'مبلغ سرجمع بیمه را وارد کنید.', isError: true);
      return;
    }
    final monthJalali = _selectedMonth;
    if (monthJalali == null || monthJalali.isEmpty) {
      showMessage(context, 'ماه بیمه را انتخاب کنید.', isError: true);
      return;
    }
    final row = months.firstWhere(
      (m) => m.monthJalali == monthJalali,
      orElse: () => _InsuranceMonthRow(
        monthJalali: monthJalali,
        monthLabel: persianDigits(monthJalali),
        status: 'due',
        statusLabel: '',
      ),
    );
    final spentOn = latinDigits(_spentOn.text.trim());
    final title = 'بیمه ${row.monthLabel}';

    setState(() => _saving = true);
    try {
      if (_editingExpenseId != null) {
        await widget.api.updateExpense(
          _editingExpenseId!,
          title: title,
          amount: amount,
          spentOn: spentOn,
          coveredMonth: monthJalali,
          bankAccountId: _accountId,
        );
        if (!mounted) return;
        showMessage(context, 'بیمهٔ ${row.monthLabel} به‌روزرسانی شد.');
      } else {
        final queued = await widget.api.recordExpense(
          category: 'insurance',
          title: title,
          amount: amount,
          spentOn: spentOn,
          coveredMonth: monthJalali,
          bankAccountId: _accountId,
          bankFee: _isCashSelected ? null : BankFeeField.parse(_bankFee.text),
        );
        if (!mounted) return;
        showMessage(
          context,
          queued
              ? 'اینترنت وصل نیست؛ بیمه ذخیره شد و با اتصال بعدی ارسال می‌شود.'
              : 'بیمهٔ ${row.monthLabel} ثبت شد.',
        );
      }
      _amount.clear();
      _bankFee.clear();
      _reload();
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message, isError: true);
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  Color _statusColor(String status) => switch (status) {
        'paid' => AppColors.moneyIn,
        'overdue' => AppColors.danger,
        'due' => AppColors.attention,
        _ => AppColors.moneyNeutral,
      };

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return FutureBuilder<Map<String, dynamic>>(
      future: _summary,
      builder: (context, snapshot) {
        if (snapshot.connectionState == ConnectionState.waiting) {
          return const Padding(
            padding: EdgeInsets.symmetric(vertical: 24),
            child: Center(child: CircularProgressIndicator()),
          );
        }
        if (snapshot.hasError) {
          return ErrorBox(message: '${snapshot.error}', onRetry: _reload);
        }
        final data = snapshot.data ?? const <String, dynamic>{};
        final months = rowList(data['months'])
            .map(_InsuranceMonthRow.fromJson)
            .toList();
        final defaultMonth =
            latinDigits('${data['default_month_jalali'] ?? ''}');
        final dueLabel = persianDigits('${data['due_month_label'] ?? ''}');
        final currentLabel =
            persianDigits('${data['current_month_label'] ?? ''}');

        final activeMonth = months.any((m) => m.monthJalali == _selectedMonth)
            ? _selectedMonth
            : (months.isNotEmpty ? months.last.monthJalali : null);
        final activeLabel = months
                .where((m) => m.monthJalali == activeMonth)
                .map((m) => m.monthLabel)
                .firstOrNull ??
            '';

        return Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            AdminSection(
              title: _editingExpenseId == null
                  ? 'ثبت پرداخت بیمه'
                  : 'ویرایش پرداخت بیمه',
              icon: Icons.health_and_safety_outlined,
              children: [
                Container(
                  padding: const EdgeInsets.all(12),
                  decoration: BoxDecoration(
                    color: theme.colorScheme.surfaceContainerHighest
                        .withValues(alpha: 0.45),
                    borderRadius: BorderRadius.circular(10),
                  ),
                  child: Text(
                    'مبلغ بیمه سرجمع کل نانوایی است و اصلاً در حقوق لحاظ نمی‌شود. بیمهٔ هر ماه، دو ماه بعد واریز می‌شود.',
                    style: theme.textTheme.bodySmall,
                  ),
                ),
                const SizedBox(height: 12),
                if (months.isNotEmpty)
                  DropdownButtonFormField<String>(
                    key: const ValueKey('insurance-month-dropdown'),
                    initialValue: activeMonth,
                    isExpanded: true,
                    decoration: const InputDecoration(
                      labelText: 'ماه بیمه',
                      prefixIcon: Icon(Icons.calendar_month_rounded),
                    ),
                    items: [
                      for (final m in months)
                        DropdownMenuItem(
                          value: m.monthJalali,
                          child: Text(
                            m.isPaid
                                ? '${m.monthLabel} — پرداخت‌شده'
                                : m.monthLabel,
                          ),
                        ),
                    ],
                    onChanged: (v) => setState(() => _selectedMonth = v),
                  ),
                const SizedBox(height: 12),
                TextField(
                  key: const ValueKey('insurance-amount-field'),
                  controller: _amount,
                  keyboardType:
                      const TextInputType.numberWithOptions(decimal: false),
                  inputFormatters: [GroupedAmountInputFormatter()],
                  decoration: const InputDecoration(
                    labelText: 'مبلغ سرجمع (ریال)',
                  ),
                ),
                const SizedBox(height: 12),
                TextField(
                  key: const ValueKey('insurance-date-field'),
                  controller: _spentOn,
                  decoration: const InputDecoration(
                    labelText: 'تاریخ پرداخت',
                    hintText: '۱۴۰۵/۰۹/۲۸',
                  ),
                ),
                if (widget.accounts.isNotEmpty) ...[
                  const SizedBox(height: 12),
                  DropdownButtonFormField<int>(
                    key: const ValueKey('insurance-account-dropdown'),
                    initialValue: _accountId,
                    isExpanded: true,
                    decoration: const InputDecoration(
                      labelText: 'حساب بانکی',
                      prefixIcon: Icon(Icons.account_balance_rounded),
                    ),
                    items: [
                      for (final a in widget.accounts)
                        DropdownMenuItem(value: a.id, child: Text(a.title)),
                    ],
                    onChanged: (v) => setState(() {
                      _accountId = v;
                      if (_isCashSelected) _bankFee.clear();
                    }),
                  ),
                ],
                if (_editingExpenseId == null && !_isCashSelected) ...[
                  const SizedBox(height: 12),
                  BankFeeField(
                    controller: _bankFee,
                    enabled: !_saving,
                    currency: _currency,
                  ),
                ],
                const SizedBox(height: 14),
                FilledButton(
                  key: const ValueKey('insurance-submit-btn'),
                  onPressed: _saving ? null : () => _submit(months),
                  child: Text(
                    _saving
                        ? 'در حال ثبت...'
                        : (_editingExpenseId == null
                            ? 'ثبت بیمهٔ $activeLabel'
                            : 'ذخیره تغییرات بیمهٔ $activeLabel'),
                  ),
                ),
                if (_editingExpenseId != null)
                  TextButton(
                    onPressed: () => _cancelEdit(defaultMonth),
                    child: const Text('انصراف از ویرایش'),
                  ),
              ],
            ),
            const SizedBox(height: 12),
            AdminSection(
              title: 'وضعیت ماهانهٔ بیمه',
              icon: Icons.fact_check_outlined,
              children: [
                if (currentLabel.isNotEmpty && dueLabel.isNotEmpty)
                  Padding(
                    padding: const EdgeInsets.only(bottom: 8),
                    child: Text(
                      'واریز $currentLabel ← بیمهٔ $dueLabel',
                      style: theme.textTheme.bodySmall
                          ?.copyWith(color: AppColors.moneyNeutral),
                    ),
                  ),
                for (final m in months)
                  AdminRow(
                    label: m.monthLabel,
                    value: m.isPaid
                        ? '${m.statusLabel} (${m.spentOnJalali ?? '—'} — ${m.amountFormatted ?? '—'})'
                        : m.statusLabel,
                    icon: m.isPaid
                        ? Icons.check_circle_rounded
                        : (m.status == 'overdue'
                            ? Icons.warning_amber_rounded
                            : Icons.schedule_rounded),
                    color: _statusColor(m.status),
                    onTap: m.isPaid && m.expenseId != null
                        ? () => _startEdit(m)
                        : () => setState(() {
                              _editingExpenseId = null;
                              _selectedMonth = m.monthJalali;
                            }),
                  ),
              ],
            ),
          ],
        );
      },
    );
  }
}
