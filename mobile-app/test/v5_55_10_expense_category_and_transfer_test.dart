import 'package:bakery_app/models/bank_account.dart';
import 'package:bakery_app/models/ledger_entry.dart';
import 'package:bakery_app/screens/admin/bank_balances_section.dart';
import 'package:bakery_app/screens/admin/expense_category_sheet.dart';
import 'package:bakery_app/services/api_client.dart';
import 'package:bakery_app/services/bakery_api.dart';
import 'package:bakery_app/utils/formatters.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

class _FakeV55510Api extends BakeryApi {
  _FakeV55510Api({
    required this.accounts,
    this.expenseRows = const [],
  }) : super(ApiClient());

  final List<BankAccount> accounts;
  final List<Map<String, dynamic>> expenseRows;

  final List<Map<String, dynamic>> updateCalls = [];
  final List<Map<String, dynamic>> transferCalls = [];
  int balanceFetches = 0;

  @override
  Future<BankBalances> bankBalances() async {
    balanceFetches++;
    return BankBalances(
      accounts: accounts,
      total: accounts.fold(0.0, (s, a) => s + a.balance),
      totalFormatted: '۱۰٬۰۰۰٬۰۰۰ ریال',
    );
  }

  @override
  Future<void> transferBetweenBankAccounts({
    required int fromAccountId,
    required int toAccountId,
    required double amount,
    double? bankFee,
    String? note,
    String? occurredOn,
  }) async {
    transferCalls.add({
      'from_account_id': fromAccountId,
      'to_account_id': toAccountId,
      'amount': amount,
      'bank_fee': bankFee,
      'note': note,
    });
  }

  @override
  Future<List<Map<String, dynamic>>> expenses({
    String? category,
    String? from,
    String? to,
    int page = 1,
  }) async =>
      expenseRows;

  @override
  Future<List<LedgerCategory>> expenseCategories() async => const [
        LedgerCategory(key: 'fuel', label: 'سوخت'),
        LedgerCategory(key: 'other', label: 'سایر'),
        LedgerCategory(key: 'owner_drawing', label: 'برداشت مالک'),
      ];

  @override
  Future<void> updateExpense(
    int id, {
    String? category,
    String? title,
    double? amount,
    String? spentOn,
    String? coveredMonth,
    int? bankAccountId,
    String? note,
  }) async {
    updateCalls.add({'id': id, 'category': category});
  }
}

Widget _wrap(Widget child) => MaterialApp(
      home: Directionality(
        textDirection: TextDirection.rtl,
        child: Scaffold(body: child),
      ),
    );

void main() {
  testWidgets(
    'تغییر سریع دستهٔ هزینه از «سایر» به «برداشت مالک» و محافظت از کارمزد متصل',
    (tester) async {
      final api = _FakeV55510Api(
        accounts: const [],
        expenseRows: const [
          {
            'id': 10,
            'category': 'other',
            'category_label': 'سایر',
            'title': 'برداشت شخصی',
            'amount_formatted': '۵٬۰۰۰٬۰۰۰ ریال',
            'spent_on_jalali': '1405/09/25',
            'is_linked_bank_fee': false,
          },
          {
            'id': 11,
            'category': 'bank_fee',
            'category_label': 'کارمزد بانکی',
            'title': 'کارمزد بانکی — سوخت',
            'amount_formatted': '۶٬۰۰۰ ریال',
            'spent_on_jalali': '1405/09/25',
            'is_linked_bank_fee': true,
          },
        ],
      );

      bool? sheetResult;
      await tester.pumpWidget(_wrap(Builder(
        builder: (context) => ElevatedButton(
          onPressed: () async {
            sheetResult = await showCategoryExpensesSheet(
              context,
              api: api,
              category: 'other',
              categoryLabel: 'سایر',
              from: '2026-12-01',
              to: '2026-12-20',
            );
          },
          child: const Text('باز کردن'),
        ),
      )));

      await tester.tap(find.text('باز کردن'));
      await tester.pumpAndSettle();

      expect(find.text('برداشت شخصی'), findsOneWidget);
      expect(find.text('کارمزد متصل'), findsOneWidget);
      expect(find.byKey(const Key('expense-category-chip-10')), findsOneWidget);
      expect(find.byKey(const Key('expense-category-chip-11')), findsNothing);

      // تغییر دسته به برداشت مالک
      await tester.tap(find.byKey(const Key('expense-category-chip-10')));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('expense-cat-option-owner_drawing')), findsOneWidget);
      await tester.tap(find.byKey(const Key('expense-cat-option-owner_drawing')));
      await tester.pumpAndSettle();

      expect(api.updateCalls, hasLength(1));
      expect(api.updateCalls.first, {'id': 10, 'category': 'owner_drawing'});
      expect(find.text('برداشت شخصی'), findsNothing);

      // بستن شیت باید true برگرداند تا گزارش مالی تازه‌سازی شود
      await tester.tap(find.byTooltip('بستن'));
      await tester.pumpAndSettle();
      expect(sheetResult, isTrue);
    },
  );

  testWidgets(
    'دکمهٔ انتقال بین حساب‌ها فقط با ۲ حساب فعال نمایش داده می‌شود',
    (tester) async {
      final apiOne = _FakeV55510Api(
        accounts: const [
          BankAccount(
            id: 1,
            title: 'حساب سفید',
            balance: 1000000,
            balanceFormatted: '۱٬۰۰۰٬۰۰۰ ریال',
            isDefault: true,
          ),
        ],
      );

      await tester.pumpWidget(_wrap(BankBalancesSection(api: apiOne)));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('bank-transfer-trigger')), findsNothing);
    },
  );

  testWidgets(
    'فرم انتقال بین حساب‌ها ارقام فارسی و کارمزد را ثبت می‌کند و برای صندوق نقد کارمزد را مخفی می‌کند',
    (tester) async {
      final api = _FakeV55510Api(
        accounts: const [
          BankAccount(
            id: 1,
            title: 'حساب سفید',
            balance: 8000000,
            balanceFormatted: '۸٬۰۰۰٬۰۰۰ ریال',
            isDefault: true,
            isCashBox: false,
          ),
          BankAccount(
            id: 2,
            title: 'صندوق نقد',
            balance: 2000000,
            balanceFormatted: '۲٬۰۰۰٬۰۰۰ ریال',
            isCashBox: true,
          ),
        ],
      );

      await tester.pumpWidget(_wrap(BankBalancesSection(api: api, currency: Currency.rial)));
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('bank-transfer-trigger')), findsOneWidget);
      await tester.tap(find.byKey(const Key('bank-transfer-trigger')));
      await tester.pumpAndSettle();

      // مبدأ «حساب سفید» (بانکی) است → کادر کارمزد بانکی نمایش داده می‌شود
      expect(find.byKey(const Key('bank-fee-field')), findsOneWidget);

      // ورود ارقام فارسی برای مبلغ و کارمزد
      await tester.enterText(find.byKey(const Key('transfer-amount-field')), '۵۰۰۰۰۰۰');
      await tester.enterText(find.byKey(const Key('bank-fee-field')), '۶۰۰۰');
      await tester.enterText(find.byKey(const Key('transfer-note-field')), 'واریز به صندوق');
      await tester.tap(find.byKey(const Key('transfer-submit-button')));
      await tester.pumpAndSettle();

      expect(api.transferCalls, hasLength(1));
      expect(api.transferCalls.first['from_account_id'], 1);
      expect(api.transferCalls.first['to_account_id'], 2);
      expect(api.transferCalls.first['amount'], 5000000.0);
      expect(api.transferCalls.first['bank_fee'], 6000.0);
      expect(api.balanceFetches, 2);

      // باز کردن دوباره و تغییر مبدأ به «صندوق نقد» → کادر کارمزد مخفی و بدون کارمزد ثبت می‌شود
      await tester.tap(find.byKey(const Key('bank-transfer-trigger')));
      await tester.pumpAndSettle();

      await tester.tap(find.byKey(const Key('transfer-from-account')));
      await tester.pumpAndSettle();
      await tester.tap(find.text('صندوق نقد').last);
      await tester.pumpAndSettle();

      expect(find.byKey(const Key('bank-fee-field')), findsNothing);

      await tester.enterText(find.byKey(const Key('transfer-amount-field')), '۱۰۰۰۰۰۰');
      await tester.tap(find.byKey(const Key('transfer-submit-button')));
      await tester.pumpAndSettle();

      expect(api.transferCalls, hasLength(2));
      expect(api.transferCalls.last['from_account_id'], 2);
      expect(api.transferCalls.last['to_account_id'], 1);
      expect(api.transferCalls.last['amount'], 1000000.0);
      expect(api.transferCalls.last['bank_fee'], isNull);
      expect(api.balanceFetches, 3);
    },
  );
}
