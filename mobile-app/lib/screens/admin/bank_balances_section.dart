import 'package:flutter/material.dart';

import '../../models/bank_account.dart';
import '../../services/bakery_api.dart';
import '../../theme/app_theme.dart';
import '../../utils/formatters.dart';
import '../../widgets/bank_fee_field.dart';
import 'admin_home_screen.dart';
import 'bank_statement_screen.dart';

/// موجودی حساب‌های بانکی و صندوق نقد همراه با ثبت انتقال بین حساب‌ها.
class BankBalancesSection extends StatefulWidget {
  const BankBalancesSection({
    super.key,
    required this.api,
    this.currency = Currency.rial,
  });

  final BakeryApi api;
  final Currency currency;

  @override
  State<BankBalancesSection> createState() => _BankBalancesSectionState();
}

class _BankBalancesSectionState extends State<BankBalancesSection> {
  late Future<BankBalances> _balances;

  @override
  void initState() {
    super.initState();
    _balances = widget.api.bankBalances();
  }

  Future<void> _openTransferSheet(List<BankAccount> activeAccounts) async {
    final transferred = await showBankTransferSheet(
      context,
      api: widget.api,
      activeAccounts: activeAccounts,
      currency: widget.currency,
    );
    if (transferred == true && mounted) {
      setState(() {
        _balances = widget.api.bankBalances();
      });
    }
  }

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<BankBalances>(
      future: _balances,
      builder: (context, snapshot) {
        if (snapshot.connectionState == ConnectionState.waiting) {
          return const AdminSection(
            title: 'موجودی بانک',
            icon: Icons.account_balance_rounded,
            children: [AdminRow(label: 'در حال بارگذاری', value: '…')],
          );
        }

        if (snapshot.hasError) {
          return const SizedBox.shrink();
        }

        final balances = snapshot.data!;

        if (balances.isEmpty) {
          return const AdminSection(
            title: 'موجودی بانک',
            icon: Icons.account_balance_rounded,
            children: [
              AdminRow(
                label: 'وضعیت',
                value: 'حساب بانکی ثبت نشده است',
              ),
            ],
          );
        }

        final active = balances.accounts.where((a) => a.isActive).toList();
        final closed = balances.accounts.where((a) => !a.isActive).toList();

        return AdminSection(
          title: 'موجودی بانک',
          icon: Icons.account_balance_rounded,
          children: [
            for (final account in active)
              AdminRow(
                label: _nameOf(account),
                value: account.balanceFormatted,
                color: account.isOverdrawn ? AppColors.moneyOut : null,
                onTap: () => Navigator.push(
                  context,
                  MaterialPageRoute(
                    builder: (_) => BankStatementScreen(
                      api: widget.api,
                      account: account,
                    ),
                  ),
                ),
              ),
            if (active.length > 1)
              AdminRow(
                label: 'جمع کل',
                value: balances.totalFormatted,
                emphasise: true,
              ),
            for (final account in closed)
              AdminRow(
                label: '${_nameOf(account)} (بسته)',
                value: account.balanceFormatted,
              ),
            if (active.length >= 2) ...[
              const Divider(height: 1),
              AdminRow(
                key: const Key('bank-transfer-trigger'),
                label: 'انتقال بین حساب‌ها',
                value: 'ثبت انتقال',
                icon: Icons.swap_horiz_rounded,
                color: Theme.of(context).colorScheme.primary,
                onTap: () => _openTransferSheet(active),
              ),
            ],
          ],
        );
      },
    );
  }

  String _nameOf(BankAccount account) {
    final name = account.label?.trim().isNotEmpty == true
        ? account.label!.trim()
        : account.title;

    return account.isDefault ? '$name  •  پیش‌فرض' : name;
  }
}

/// فرم پایین‌صفحهٔ «انتقال بین حساب‌ها» (صندوق ↔ بانک و بانک ↔ بانک).
Future<bool?> showBankTransferSheet(
  BuildContext context, {
  required BakeryApi api,
  required List<BankAccount> activeAccounts,
  Currency currency = Currency.rial,
}) {
  return showModalBottomSheet<bool>(
    context: context,
    isScrollControlled: true,
    useSafeArea: true,
    builder: (_) => _BankTransferSheet(
      api: api,
      activeAccounts: activeAccounts,
      currency: currency,
    ),
  );
}

class _BankTransferSheet extends StatefulWidget {
  const _BankTransferSheet({
    required this.api,
    required this.activeAccounts,
    required this.currency,
  });

  final BakeryApi api;
  final List<BankAccount> activeAccounts;
  final Currency currency;

  @override
  State<_BankTransferSheet> createState() => _BankTransferSheetState();
}

class _BankTransferSheetState extends State<_BankTransferSheet> {
  final _formKey = GlobalKey<FormState>();
  final _amountController = TextEditingController();
  final _feeController = TextEditingController();
  final _noteController = TextEditingController();

  late int _fromId;
  late int _toId;
  bool _submitting = false;

  @override
  void initState() {
    super.initState();
    _fromId = widget.activeAccounts.first.id;
    _toId = widget.activeAccounts
        .firstWhere(
          (a) => a.id != _fromId,
          orElse: () => widget.activeAccounts.first,
        )
        .id;
  }

  @override
  void dispose() {
    _amountController.dispose();
    _feeController.dispose();
    _noteController.dispose();
    super.dispose();
  }

  BankAccount get _fromAccount => widget.activeAccounts.firstWhere(
        (a) => a.id == _fromId,
        orElse: () => widget.activeAccounts.first,
      );

  String _accountLabel(BankAccount a) =>
      a.label?.trim().isNotEmpty == true ? a.label!.trim() : a.title;

  Future<void> _submit() async {
    if (_submitting) return;
    if (!_formKey.currentState!.validate()) return;

    final amount = MoneyFormat.parseInput(_amountController.text);
    if (amount == null || amount <= 0) return;

    final bankFee =
        _fromAccount.isCashBox ? null : BankFeeField.parse(_feeController.text);

    setState(() => _submitting = true);
    try {
      await widget.api.transferBetweenBankAccounts(
        fromAccountId: _fromId,
        toAccountId: _toId,
        amount: amount,
        bankFee: bankFee,
        note: _noteController.text,
      );
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        const SnackBar(content: Text('انتقال بین حساب‌ها ثبت شد.')),
      );
      Navigator.of(context).pop(true);
    } catch (e) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text('خطا در ثبت انتقال: $e')),
      );
    } finally {
      if (mounted) setState(() => _submitting = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final bottomInset = MediaQuery.of(context).viewInsets.bottom;
    final fromIsCashBox = _fromAccount.isCashBox;

    return Padding(
      padding: EdgeInsets.fromLTRB(20, 16, 20, bottomInset + 20),
      child: SingleChildScrollView(
        child: Form(
          key: _formKey,
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(
                'انتقال بین حساب‌ها',
                style: Theme.of(context)
                    .textTheme
                    .titleMedium
                    ?.copyWith(fontWeight: FontWeight.w700),
              ),
              const SizedBox(height: 16),
              DropdownButtonFormField<int>(
                key: const Key('transfer-from-account'),
                initialValue: _fromId,
                decoration: const InputDecoration(labelText: 'از حساب (مبدأ)'),
                items: [
                  for (final a in widget.activeAccounts)
                    DropdownMenuItem(
                      value: a.id,
                      child: Text(_accountLabel(a)),
                    ),
                ],
                onChanged: _submitting
                    ? null
                    : (val) {
                        if (val == null) return;
                        setState(() {
                          _fromId = val;
                          if (_toId == _fromId) {
                            final other = widget.activeAccounts.firstWhere(
                              (a) => a.id != _fromId,
                              orElse: () => widget.activeAccounts.first,
                            );
                            _toId = other.id;
                          }
                          if (_fromAccount.isCashBox) {
                            _feeController.clear();
                          }
                        });
                      },
              ),
              const SizedBox(height: 12),
              DropdownButtonFormField<int>(
                key: ValueKey('transfer-to-$_toId'),
                initialValue: _toId,
                decoration: const InputDecoration(labelText: 'به حساب (مقصد)'),
                items: [
                  for (final a in widget.activeAccounts)
                    DropdownMenuItem(
                      value: a.id,
                      child: Text(_accountLabel(a)),
                    ),
                ],
                validator: (val) =>
                    val == null || val == _fromId ? 'حساب مقصد باید متفاوت باشد' : null,
                onChanged: _submitting
                    ? null
                    : (val) {
                        if (val == null) return;
                        setState(() => _toId = val);
                      },
              ),
              const SizedBox(height: 12),
              TextFormField(
                key: const Key('transfer-amount-field'),
                controller: _amountController,
                enabled: !_submitting,
                keyboardType: TextInputType.number,
                inputFormatters: const [GroupedAmountInputFormatter()],
                decoration: InputDecoration(
                  labelText: 'مبلغ انتقال',
                  hintText: '۰',
                  suffixText: widget.currency.label,
                ),
                validator: (v) {
                  final n = MoneyFormat.parseInput(v);
                  if (n == null || n <= 0) return 'مبلغ معتبر وارد کنید';
                  return null;
                },
              ),
              if (!fromIsCashBox) ...[
                const SizedBox(height: 12),
                BankFeeField(
                  controller: _feeController,
                  enabled: !_submitting,
                  currency: widget.currency,
                ),
              ],
              const SizedBox(height: 12),
              TextFormField(
                key: const Key('transfer-note-field'),
                controller: _noteController,
                enabled: !_submitting,
                maxLength: 200,
                decoration: const InputDecoration(
                  labelText: 'توضیح (اختیاری)',
                  counterText: '',
                ),
              ),
              const SizedBox(height: 16),
              FilledButton.icon(
                key: const Key('transfer-submit-button'),
                onPressed: _submitting ? null : _submit,
                icon: _submitting
                    ? const SizedBox(
                        width: 18,
                        height: 18,
                        child: CircularProgressIndicator(strokeWidth: 2),
                      )
                    : const Icon(Icons.swap_horiz_rounded),
                label: const Text('ثبت انتقال'),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
