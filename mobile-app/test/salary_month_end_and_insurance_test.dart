import 'package:bakery_app/models/bank_account.dart';
import 'package:bakery_app/models/payroll.dart';
import 'package:bakery_app/screens/admin/payroll_section.dart';
import 'package:bakery_app/services/api_client.dart';
import 'package:bakery_app/services/bakery_api.dart';
import 'package:flutter/material.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';

class _FakeApi extends BakeryApi {
  _FakeApi() : super(ApiClient(baseUrl: 'https://server.test/api/v1'));

  Map<String, dynamic>? recordedExpense;

  @override
  Future<List<Employee>> payrollEmployees() async => const [
        Employee(
          id: 1,
          name: 'جلیل',
          monthlySalary: 150000000,
          monthlySalaryFormatted: '۱۵۰٬۰۰۰٬۰۰۰ ریال',
          advanceOutstanding: 0,
          advanceOutstandingFormatted: '۰ ریال',
          breadOutstanding: 0,
          breadOutstandingFormatted: '۰ ریال',
        ),
      ];

  @override
  Future<List<Payslip>> payslips({String? status}) async => const [
        Payslip(
          id: 21,
          userId: 1,
          userName: 'جلیل',
          periodLabel: 'آبان 1405',
          periodStartJalali: '1405/08/01',
          netAmount: 150000000,
          netAmountFormatted: '۱۵۰٬۰۰۰٬۰۰۰ ریال',
          isPaid: true,
        ),
      ];

  @override
  Future<BankBalances> bankBalances() async => const BankBalances(
        accounts: [
          BankAccount(
            id: 1,
            title: 'سپه',
            balance: 500000000,
            balanceFormatted: '۵۰۰٬۰۰۰٬۰۰۰ ریال',
            isDefault: true,
            isActive: true,
          ),
        ],
        total: 500000000,
        totalFormatted: '۵۰۰٬۰۰۰٬۰۰۰ ریال',
      );

  @override
  Future<Map<String, dynamic>> insuranceSummary() async => {
        'current_month_jalali': '1405/09/01',
        'current_month_label': 'آذر 1405',
        'due_month_jalali': '1405/07/01',
        'due_month_label': 'مهر 1405',
        'default_month_jalali': '1405/05/01',
        'default_month_label': 'مرداد 1405',
        'months': [
          {
            'month_start': '2026-05-22',
            'month_jalali': '1405/03/01',
            'month_label': 'خرداد 1405',
            'status': 'paid',
            'status_label': 'پرداخت‌شده',
            'expense': {
              'id': 45,
              'amount': 384076035,
              'amount_formatted': '۳۸۴٬۰۷۶٬۰۳۵ ریال',
              'spent_on_jalali': '1405/05/28',
              'bank_account_id': 1,
            },
          },
          {
            'month_start': '2026-07-23',
            'month_jalali': '1405/05/01',
            'month_label': 'مرداد 1405',
            'status': 'overdue',
            'status_label': 'عقب‌افتاده',
            'expense': null,
          },
          {
            'month_start': '2026-09-23',
            'month_jalali': '1405/07/01',
            'month_label': 'مهر 1405',
            'status': 'due',
            'status_label': 'سررسید این ماه',
            'expense': null,
          },
        ],
      };

  @override
  Future<bool> recordExpense({
    required String category,
    required String title,
    required double amount,
    String? spentOn,
    String? coveredMonth,
    int? bankAccountId,
    String? note,
    bool force = false,
    double? bankFee,
  }) async {
    recordedExpense = {
      'category': category,
      'title': title,
      'amount': amount,
      'spent_on': spentOn,
      'covered_month': coveredMonth,
      'bank_account_id': bankAccountId,
    };
    return false;
  }
}

void main() {
  setUp(() {
    SharedPreferences.setMockInitialValues({});
    FlutterSecureStorage.setMockInitialValues({});
  });

  test('defaultSalaryPeriod uses previous month mid-month and current month on last day', () {
    // 28 Azar 1405 = 2026-12-19 -> Aban (1405/08/01)
    expect(defaultSalaryPeriod(DateTime(2026, 12, 19)), '1405/08/01');
    expect(isSalaryPeriodPayable('1405/09/01', DateTime(2026, 12, 19)), isFalse);
    expect(isSalaryPeriodPayable('1405/08/01', DateTime(2026, 12, 19)), isTrue);

    // 30 Azar 1405 = 2026-12-21 -> Azar (1405/09/01)
    expect(defaultSalaryPeriod(DateTime(2026, 12, 21)), '1405/09/01');
    expect(isSalaryPeriodPayable('1405/09/01', DateTime(2026, 12, 21)), isTrue);

    // 1 Dey 1405 = 2026-12-22 -> Azar (1405/09/01)
    expect(defaultSalaryPeriod(DateTime(2026, 12, 22)), '1405/09/01');
  });

  testWidgets('blocks Azar salary on 28 Azar and allows recording separate lump-sum insurance',
      (tester) async {
    final api = _FakeApi();
    await tester.pumpWidget(
      MaterialApp(
        home: Directionality(
          textDirection: TextDirection.rtl,
          child: Scaffold(
            body: SingleChildScrollView(
              child: PayrollSection(api: api, now: DateTime(2026, 12, 19)),
            ),
          ),
        ),
      ),
    );
    await tester.pumpAndSettle();

    // Default month on 28 Azar is Aban (already paid)
    expect(find.text('پرداخت حقوق آبان ۱۴۰۵'), findsOneWidget);
    expect(find.text('پرداخت شد'), findsOneWidget);

    // Switch dropdown to Azar -> blocked before last day of Azar
    await tester.tap(find.byKey(const ValueKey('salary-month-dropdown')));
    await tester.pumpAndSettle();
    await tester.tap(find.text('آذر ۱۴۰۵ — پرداخت‌نشده').last);
    await tester.pumpAndSettle();

    expect(find.byKey(const ValueKey('salary-month-blocked')), findsOneWidget);
    expect(find.textContaining('از روز آخر'), findsOneWidget);

    // Switch to Insurance tab
    await tester.tap(find.text('پرداخت بیمه'));
    await tester.pumpAndSettle();

    expect(find.textContaining('سرجمع کل نانوایی'), findsOneWidget);
    expect(find.text('عقب‌افتاده'), findsOneWidget);
    expect(find.text('سررسید این ماه'), findsOneWidget);

    await tester.enterText(
      find.byKey(const ValueKey('insurance-amount-field')),
      '385535772',
    );
    await tester.ensureVisible(find.byKey(const ValueKey('insurance-submit-btn')));
    await tester.tap(find.byKey(const ValueKey('insurance-submit-btn')));
    await tester.pumpAndSettle();

    expect(api.recordedExpense, isNotNull);
    expect(api.recordedExpense!['category'], 'insurance');
    expect(api.recordedExpense!['covered_month'], '1405/05/01');
    expect(api.recordedExpense!['amount'], 385535772.0);
  });
}
