import 'package:bakery_app/models/bakery.dart';
import 'package:bakery_app/models/flour_sale.dart';
import 'package:bakery_app/utils/formatters.dart';
import 'package:bakery_app/models/payroll.dart';
import 'package:bakery_app/screens/admin/admin_finance_tab.dart';
import 'package:bakery_app/screens/admin/admin_staff_tab.dart';
import 'package:bakery_app/screens/admin/admin_warehouse_tab.dart';
import 'package:bakery_app/screens/admin/monthly_partner_summary_sheet.dart';
import 'package:bakery_app/screens/admin/records/records_screens.dart';
import 'package:bakery_app/services/api_client.dart';
import 'package:bakery_app/services/bakery_api.dart';
import 'package:bakery_app/theme/app_theme.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';

class _FakeApi extends BakeryApi {
  _FakeApi() : super(ApiClient(baseUrl: 'https://server.test/api/v1'));

  @override
  Future<List<Employee>> payrollEmployees() async => const [
        Employee(
          id: 1,
          name: 'علی احمدی',
          monthlySalary: 20000000,
          monthlySalaryFormatted: '۲۰۰٬۰۰۰٬۰۰۰ ریال',
        ),
      ];

  @override
  Future<Map<String, dynamic>> financialReport({
    String? from,
    String? to,
  }) async =>
      {
        'from_jalali': '1405/09/01',
        'to_jalali': '1405/09/30',
        'income': {
          'bread_formatted': '۲٬۰۰۰٬۰۰۰٬۰۰۰ ریال',
          'flour_formatted': '۱۵۰٬۰۰۰٬۰۰۰ ریال',
          'other_formatted': '۴۳٬۸۰۰٬۰۰۰ ریال',
          'total_formatted': '۲٬۱۹۳٬۸۰۰٬۰۰۰ ریال',
        },
        'expenses': {
          'recorded_formatted': '۱٬۲۰۰٬۰۰۰٬۰۰۰ ریال',
          'salaries_paid_formatted': '۵۰۰٬۰۰۰٬۰۰۰ ریال',
          'purchases_formatted': '۳۰۰٬۰۰۰٬۰۰۰ ریال',
          'total_formatted': '۲٬۰۰۰٬۰۰۰٬۰۰۰ ریال',
          'by_category': [
            {
              'category': 'insurance',
              'label': 'بیمهٔ سرجمع',
              'amount_formatted': '۴۰۰٬۰۰۰٬۰۰۰ ریال',
            },
            {
              'category': 'bank_fee',
              'label': 'کارمزد بانکی',
              'amount_formatted': '۲٬۵۰۰٬۰۰۰ ریال',
            },
            {
              'category': 'owner_withdrawal',
              'label': 'برداشت مالک',
              'amount_formatted': '۱۵۰٬۰۰۰٬۰۰۰ ریال',
            },
          ],
        },
        'profit': {
          'formatted': '۱۹۳٬۸۰۰٬۰۰۰ ریال',
          'is_positive': true,
          'margin_percent': 8.8,
        },
        'outstanding_salaries': {
          'count': 0,
          'formatted': '۰ ریال',
        },
      };

  @override
  Future<Map<String, dynamic>> profitAndLoss({
    String? from,
    String? to,
  }) async =>
      {
        'income': {
          'bread_formatted': '۲٬۰۰۰٬۰۰۰٬۰۰۰ ریال',
          'flour_formatted': '۱۵۰٬۰۰۰٬۰۰۰ ریال',
          'other_formatted': '۴۳٬۸۰۰٬۰۰۰ ریال',
        },
        'income_total_formatted': '۲٬۱۹۳٬۸۰۰٬۰۰۰ ریال',
        'costs': const [],
        'expense_total_formatted': '۲٬۰۰۰٬۰۰۰٬۰۰۰ ریال',
        'profit': 19380000,
        'profit_formatted': '۱۹۳٬۸۰۰٬۰۰۰ ریال',
        'cogs_formatted': '۰ ریال',
        'gross_profit_formatted': '۲٬۱۹۳٬۸۰۰٬۰۰۰ ریال',
      };

  @override
  Future<Map<String, dynamic>> profitSplit({
    String? from,
    String? to,
  }) async =>
      {
        'profit_formatted': '۱۹۳٬۸۰۰٬۰۰۰ ریال',
        'holders': [
          {
            'id': 1,
            'name': 'اسدالله ملازهی',
            'dang_label': '۴ دانگ',
            'amount_formatted': '۱۲۹٬۲۰۰٬۰۰۰ ریال',
            'paid': 0,
            'remaining': 12920000,
          },
          {
            'id': 2,
            'name': 'شریک دوم',
            'dang_label': '۲ دانگ',
            'amount_formatted': '۶۴٬۶۰۰٬۰۰۰ ریال',
            'paid': 0,
            'remaining': 6460000,
          },
        ],
      };

  @override
  Future<List<Map<String, dynamic>>> inventory() async => [
        {
          'key': 'flour',
          'name': 'آرد',
          'balance_bags': 25,
          'unit': 'کیسه',
        },
        {
          'key': 'diesel',
          'name': 'گازوئیل',
          'balance': 400,
          'unit': 'لیتر',
        },
      ];

  @override
  Future<
      ({
        List<FlourSale> sales,
        int count,
        double totalBags,
        String totalFormatted,
      })> todayFlourSales() async => (
        sales: <FlourSale>[],
        count: 0,
        totalBags: 0.0,
        totalFormatted: '۰ ریال',
      );

  @override
  Future<Map<String, dynamic>?> currentFlourAllocation() async => null;

  @override
  Future<Map<String, dynamic>> recordsHub() async => {
        'groups': [
          {
            'label': 'مالی',
            'types': [
              {'key': 'sales', 'label': 'فروش نان', 'icon': 'store'},
              {'key': 'expenses', 'label': 'هزینه‌ها', 'icon': 'money_out'},
            ],
          },
          {
            'label': 'انبار',
            'types': [
              {'key': 'purchases', 'label': 'خریدها و بار', 'icon': 'truck'},
            ],
          },
        ],
      };

  @override
  Future<Map<String, dynamic>> recordList(
    String type, {
    String? month,
    int page = 1,
  }) async =>
      {
        'type': {'key': type, 'label': 'هزینه‌ها', 'dated': true},
        'has_more': false,
        'items': [
          {
            'id': 1,
            'title': 'تعمیر تنور',
            'subtitle': 'استاد کریمی — اجرت تعمیر',
            'date': '1405/09/12',
            'amount': '۵۰۰٬۰۰۰ ریال',
            'tone': 'out',
            'editable': true,
            'deletable': true,
          },
          {
            'id': 2,
            'title': 'بیمهٔ سرجمع',
            'subtitle': 'تأمین اجتماعی آذر',
            'date': '1405/09/25',
            'amount': '۴٬۲۰۰٬۰۰۰ ریال',
            'tone': 'out',
            'editable': true,
            'deletable': true,
          },
          {
            'id': 3,
            'title': 'خرید نمک',
            'subtitle': 'انبار مرکزی',
            'date': '1405/09/18',
            'amount': '۱۲۵٬۰۰۰ ریال',
            'tone': 'out',
            'editable': true,
            'deletable': false,
          },
        ],
      };
}

Widget _wrap(Widget child) => MaterialApp(
      theme: AppTheme.light(),
      home: Directionality(
        textDirection: TextDirection.rtl,
        child: Scaffold(body: child),
      ),
    );

void main() {
  test('متن خلاصهٔ پایان ماه نام نانوایی، تفکیک برداشت مالک و سهم شرکا را دارد', () {
    final text = buildMonthlyPartnerSummaryText(
      bakeryName: 'خبازی ملازهی',
      periodLabel: 'آذر ۱۴۰۵',
      report: {
        'income': {
          'bread_formatted': '2,000,000 ریال',
          'flour_formatted': '0 ریال',
          'other_formatted': '0 ریال',
          'total_formatted': '2,000,000 ریال',
        },
        'expenses': {
          'recorded_formatted': '500,000 ریال',
          'salaries_paid_formatted': '300,000 ریال',
          'total_formatted': '800,000 ریال',
          'by_category': [
            {
              'category': 'insurance',
              'label': 'بیمهٔ سرجمع',
              'amount_formatted': '200,000 ریال',
            },
            {
              'category': 'owner_withdrawal',
              'label': 'برداشت مالک',
              'amount_formatted': '100,000 ریال',
            },
          ],
        },
        'profit': {
          'formatted': '1,200,000 ریال',
          'is_positive': true,
        },
      },
      split: {
        'holders': [
          {
            'name': 'شریک اول',
            'dang_label': '۳ دانگ',
            'amount_formatted': '600,000 ریال',
          },
        ],
      },
    );
    expect(text, contains('خبازی ملازهی'));
    expect(text, contains('۲,۰۰۰,۰۰۰ ریال'));
    expect(text, contains('بیمهٔ سرجمع'));
    expect(text, contains('برداشت مالک (جدا از هزینهٔ نانوایی): ۱۰۰,۰۰۰ ریال'));
    expect(text, contains('شریک اول (۳ دانگ): ۶۰۰,۰۰۰ ریال'));
  });

  setUp(() => FlutterSecureStorage.setMockInitialValues({}));

  testWidgets('تب کارکنان بخش‌های تکراری را ندارد و گزارش‌های اصلی را حفظ کرده',
      (tester) async {
    tester.view.physicalSize = const Size(420, 1400);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);

    await tester.pumpWidget(_wrap(AdminStaffTab(api: _FakeApi())));
    await tester.pumpAndSettle();

    // بخش‌های تکراری حذف شده‌اند
    expect(find.text('درخواست‌های پرداخت'), findsNothing);
    expect(find.text('گزارش حضور و تأخیر'), findsNothing);
    expect(find.byKey(const ValueKey('report-seller-page')), findsNothing);
    expect(find.text('فروشنده'), findsNothing);

    // بخش‌های غیرتکراری حفظ شده‌اند
    expect(find.text('حضور امروز'), findsOneWidget);
    expect(find.text('بازده کارکنان'), findsOneWidget);
    expect(find.text('گزارش فروشندگان'), findsOneWidget);
    expect(find.text('گزارش کارکنان'), findsOneWidget);
  });

  testWidgets('تب مالی لینک‌های گزارش تکراری را ندارد و دکمهٔ خروجی ماه دارد',
      (tester) async {
    tester.view.physicalSize = const Size(420, 1800);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);

    const bakery = Bakery(
      name: 'خبازی ملازهی',
      currency: Currency.rial,
    );

    await tester.pumpWidget(
        _wrap(AdminFinanceTab(api: _FakeApi(), bakery: bakery)));
    await tester.pumpAndSettle();

    // سه لینک تکراری حذف شده‌اند
    expect(find.text('خلاصهٔ دوره'), findsNothing);
    expect(find.text('گزارش درآمد'), findsNothing);
    expect(find.text('گزارش هزینه‌ها'), findsNothing);

    // گزارش‌های غیرتکراری حفظ شده‌اند
    expect(find.text('تراز مالی'), findsOneWidget);
    expect(find.text('کارتخوان و سامانه'), findsOneWidget);
    expect(find.text('پول و پیش‌بینی'), findsOneWidget);

    // باز کردن بخش «سود و سهم شرکا» و نمایش برگهٔ خروجی خلاصهٔ ماه
    await tester.tap(find.text('سود و سهم شرکا'));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('monthly-partner-summary-btn')), findsOneWidget);

    String? copied;
    tester.binding.defaultBinaryMessenger.setMockMethodCallHandler(
      SystemChannels.platform,
      (call) async {
        if (call.method == 'Clipboard.setData') {
          copied = (call.arguments as Map)['text'] as String?;
        }
        return null;
      },
    );
    addTearDown(() => tester.binding.defaultBinaryMessenger
        .setMockMethodCallHandler(SystemChannels.platform, null));

    await tester.tap(find.byKey(const Key('monthly-partner-summary-btn')));
    await tester.pumpAndSettle();

    expect(find.text('خروجی خلاصهٔ پایان ماه'), findsOneWidget);
    expect(find.textContaining('خبازی ملازهی'), findsWidgets);
    expect(find.text('برداشت مالک'), findsOneWidget);
    expect(find.text('سود خالص ماه'), findsOneWidget);
    expect(find.text('سهم شرکا'), findsOneWidget);

    await tester.tap(find.byKey(const Key('monthly-summary-copy-btn')));
    await tester.pumpAndSettle();

    expect(copied, isNotNull);
    expect(copied, contains('گزارش مالی پایان ماه — خبازی ملازهی'));
    expect(copied, contains('برداشت مالک (جدا از هزینهٔ نانوایی)'));
    expect(copied, contains('اسدالله ملازهی (۴ دانگ)'));
    expect(copied, contains('شریک دوم (۲ دانگ)'));
  });

  testWidgets('تب انبار تحویل بار، سوخت و گازوئیل، موجودی و گزارش انبار را دارد',
      (tester) async {
    tester.view.physicalSize = const Size(420, 1600);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);

    await tester.pumpWidget(_wrap(AdminWarehouseTab(api: _FakeApi())));
    await tester.pumpAndSettle();

    expect(find.text('سوخت و گازوئیل'), findsOneWidget);
    expect(find.text('تحویل‌های بار'), findsOneWidget);
    expect(find.text('موجودی انبار'), findsOneWidget);
    expect(find.text('گزارش انبار'), findsOneWidget);
  });

  testWidgets('جستجوی سریع در ویرایش سوابق با متن و ارقام فارسی و انگلیسی کار می‌کند',
      (tester) async {
    await tester.pumpWidget(MaterialApp(
      theme: AppTheme.light(),
      home: Directionality(
        textDirection: TextDirection.rtl,
        child: RecordsHubScreen(api: _FakeApi()),
      ),
    ));
    await tester.pumpAndSettle();

    // جستجو در هاب ویرایش سوابق
    expect(find.text('فروش نان'), findsOneWidget);
    expect(find.text('هزینه‌ها'), findsOneWidget);
    await tester.enterText(find.byKey(const Key('records-hub-search')), 'هزینه');
    await tester.pumpAndSettle();
    expect(find.text('هزینه‌ها'), findsOneWidget);
    expect(find.text('فروش نان'), findsNothing);

    // پاک کردن جستجو در هاب
    await tester.tap(find.byKey(const Key('records-hub-search-clear')));
    await tester.pumpAndSettle();
    expect(find.text('فروش نان'), findsOneWidget);

    // ورود به فهرست رکوردها و تست جستجو با ارقام فارسی، انگلیسی و جداکننده
    await tester.tap(find.text('هزینه‌ها'));
    await tester.pumpAndSettle();

    expect(find.text('تعمیر تنور'), findsOneWidget);
    expect(find.text('بیمهٔ سرجمع'), findsOneWidget);
    expect(find.text('خرید نمک'), findsOneWidget);

    // جستجو با عدد انگلیسی بدون جداکننده روی مبلغ فارسی با جداکننده
    await tester.enterText(find.byKey(const Key('record-list-search')), '500000');
    await tester.pumpAndSettle();
    expect(find.text('تعمیر تنور'), findsOneWidget);
    expect(find.text('بیمهٔ سرجمع'), findsNothing);

    // جستجو با عدد فارسی با جداکننده
    await tester.enterText(find.byKey(const Key('record-list-search')), '۴٬۲۰۰٬۰۰۰');
    await tester.pumpAndSettle();
    expect(find.text('بیمهٔ سرجمع'), findsOneWidget);
    expect(find.text('تعمیر تنور'), findsNothing);

    // جستجو با تاریخ شمسی فارسی
    await tester.enterText(find.byKey(const Key('record-list-search')), '۱۴۰۵/۰۹/۱۸');
    await tester.pumpAndSettle();
    expect(find.text('خرید نمک'), findsOneWidget);
    expect(find.text('بیمهٔ سرجمع'), findsNothing);

    // جستجو با نام شخص (با حرف عربی ي)
    await tester.enterText(find.byKey(const Key('record-list-search')), 'كريمي');
    await tester.pumpAndSettle();
    expect(find.text('تعمیر تنور'), findsOneWidget);
    expect(find.text('خرید نمک'), findsNothing);

    // حالت بدون نتیجه
    await tester.enterText(find.byKey(const Key('record-list-search')), 'ناموجود۹۹۹');
    await tester.pumpAndSettle();
    expect(find.text('موردی با این جستجو پیدا نشد.'), findsOneWidget);

    // دکمهٔ پاک کردن جستجو
    await tester.tap(find.byKey(const Key('record-list-search-clear')));
    await tester.pumpAndSettle();
    expect(find.text('تعمیر تنور'), findsOneWidget);
    expect(find.text('بیمهٔ سرجمع'), findsOneWidget);
    expect(find.text('خرید نمک'), findsOneWidget);
  });
}
