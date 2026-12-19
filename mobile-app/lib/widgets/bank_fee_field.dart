import 'package:flutter/material.dart';

import '../utils/formatters.dart';

/// کادر اختیاری «کارمزد بانکی» برای تمام پرداخت‌های خروجی.
///
/// اگر خالی یا صفر بماند هیچ کارمزدی ارسال و ثبت نمی‌شود؛ اگر عددی وارد شود
/// جداگانه به‌عنوان هزینهٔ «کارمزد بانکی» از همان حساب بانکی کسر می‌شود تا
/// به پای نیرو یا طرف حساب نوشته نشود.
class BankFeeField extends StatelessWidget {
  const BankFeeField({
    super.key,
    required this.controller,
    this.enabled = true,
    this.currency = Currency.rial,
  });

  final TextEditingController controller;
  final bool enabled;
  final Currency currency;

  /// مقدار عددی کارمزد به واحد نمایش نانوایی؛ اگر خالی یا صفر باشد null.
  static double? parse(String? raw) {
    final value = MoneyFormat.parseInput(raw);
    if (value == null || value <= 0) return null;
    return value;
  }

  @override
  Widget build(BuildContext context) {
    return TextFormField(
      key: const Key('bank-fee-field'),
      controller: controller,
      enabled: enabled,
      keyboardType: TextInputType.number,
      inputFormatters: const [GroupedAmountInputFormatter()],
      decoration: InputDecoration(
        labelText: 'کارمزد بانکی (اختیاری)',
        hintText: '۰',
        suffixText: currency.label,
        helperText: 'جداگانه به‌عنوان هزینهٔ بانکی از همان حساب کسر می‌شود',
        helperMaxLines: 2,
      ),
      validator: (v) {
        if (v == null || v.trim().isEmpty) return null;
        final n = MoneyFormat.parseInput(v);
        if (n == null || n < 0) return 'مبلغ کارمزد نامعتبر است';
        return null;
      },
    );
  }
}
