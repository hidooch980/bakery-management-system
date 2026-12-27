import 'package:bakery_app/models/owner_home.dart';
import 'package:bakery_app/models/pos_device_report.dart';
import 'package:bakery_app/models/smart_finance.dart';
import 'package:bakery_app/screens/admin/admin_finance_tab.dart';
import 'package:bakery_app/screens/admin/owner_home_tab.dart';
import 'package:bakery_app/services/api_client.dart';
import 'package:bakery_app/services/bakery_api.dart';
import 'package:bakery_app/theme/app_theme.dart';
import 'package:bakery_app/widgets/smart_overview_card.dart';
import 'package:flutter/material.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';

class _MergeFakeApi extends BakeryApi {
  _MergeFakeApi({this.emptySmart = false})
      : super(ApiClient(baseUrl: 'https://server.test/api/v1'));

  final bool emptySmart;
  int posStatusCalls = 0;

  @override
  Future<OwnerHome> ownerHome() async => OwnerHome.fromJson({
        'date': 'یکشنبه ۶ دی ۱۴۰۵',
        'currency': 'rial',
        'figures': [
          {'key': 'income', 'label': 'فروش امروز', 'value': '۳۶٬۸۰۰٬۰۰۰ ریال'},
          {'key': 'profit', 'label': 'سود امروز', 'value': '۸٬۵۰۰٬۰۰۰ ریال'},
          {'key': 'bank', 'label': 'بانک', 'value': '۱۲۰٬۰۰۰٬۰۰۰ ریال'},
        ],
        'path': {
          'date': 'شنبه ۵ دی',
          'flour_bags': 6,
          'chane': 950,
          'sold': 920,
          'shortfall': 30,
        },
        'attendance': {'present': 4, 'total': 4},
        'queue': {'dough_pending': 0, 'chane_pending': 0},
        'tasks': const [],
      });

  @override
  Future<SmartOverview> smartOverview() async {
    if (emptySmart) return const SmartOverview();
    return const SmartOverview(
      forecastTomorrow: SmartForecast(
        breadCount: 1050,
        doughKg: 280.0,
        confidence: 0.84,
        basis: 'بر اساس میانگین دوشنبه‌های اخیر',
      ),
      alerts: [
        SmartAlert(
          type: 'quota',
          level: 'warning',
          message: 'سهمیه آرد تا ۴ روز دیگر به پایان می‌رسد',
        ),
      ],
      shiftSuggestion: 'تقویت شیفت عصر بین ساعت ۱۷ تا ۲۰',
      managerSummary: 'فروش امروز نسبت به میانگین هفته ۸٪ بالاتر است.',
    );
  }

  @override
  Future<PosDeviceStatus> posDeviceStatus() async {
    posStatusCalls++;
    return PosDeviceStatus.fromJson({
      'target_date': '2026-12-26',
      'submitted': false,
      'report': null,
      'bread_price': 10000,
      'recent_charity': const [],
      'submitted_dates': const [],
      'currency': 'rial',
    });
  }

  @override
  Future<Map<String, dynamic>> financialReport({
    String? from,
    String? to,
  }) async =>
      {
        'from_jalali': '1405/10/01',
        'to_jalali': '1405/10/06',
        'income': {
          'bread_formatted': '۱٬۵۰۰٬۰۰۰٬۰۰۰ ریال',
          'flour_formatted': '۱۰۰٬۰۰۰٬۰۰۰ ریال',
          'other_formatted': '۲۰٬۰۰۰٬۰۰۰ ریال',
          'total_formatted': '۱٬۶۲۰٬۰۰۰٬۰۰۰ ریال',
        },
        'expenses': {
          'recorded_formatted': '۹۰۰٬۰۰۰٬۰۰۰ ریال',
          'salaries_paid_formatted': '۳۰۰٬۰۰۰٬۰۰۰ ریال',
          'purchases_formatted': '۲۰۰٬۰۰۰٬۰۰۰ ریال',
          'total_formatted': '۱٬۴۰۰٬۰۰۰٬۰۰۰ ریال',
          'by_category': const [],
        },
        'profit': {
          'formatted': '۲۲۰٬۰۰۰٬۰۰۰ ریال',
          'is_positive': true,
          'margin_percent': 13.6,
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
          'bread_formatted': '۱٬۵۰۰٬۰۰۰٬۰۰۰ ریال',
          'flour_formatted': '۱۰۰٬۰۰۰٬۰۰۰ ریال',
          'other_formatted': '۲۰٬۰۰۰٬۰۰۰ ریال',
        },
        'income_total_formatted': '۱٬۶۲۰٬۰۰۰٬۰۰۰ ریال',
        'costs': const [],
        'expense_total_formatted': '۱٬۴۰۰٬۰۰۰٬۰۰۰ ریال',
        'profit': 22000000,
        'profit_formatted': '۲۲۰٬۰۰۰٬۰۰۰ ریال',
        'cogs_formatted': '۰ ریال',
        'gross_profit_formatted': '۱٬۶۲۰٬۰۰۰٬۰۰۰ ریال',
      };

  @override
  Future<Map<String, dynamic>> profitSplit({
    String? from,
    String? to,
  }) async =>
      {
        'profit': 22000000,
        'profit_formatted': '۲۲۰٬۰۰۰٬۰۰۰ ریال',
        'shares': const [],
      };
}

Widget _wrap(Widget child) => MaterialApp(
      theme: AppTheme.dark(),
      home: Directionality(
        textDirection: TextDirection.rtl,
        child: Scaffold(body: child),
      ),
    );

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  setUp(() {
    SharedPreferences.setMockInitialValues({});
    FlutterSecureStorage.setMockInitialValues({});
  });

  testWidgets(
      'خانه مدیر ادغام‌شده هم دکمه‌های کارتخوان ۵.۵۵.۱۳ و هم کارت هوشمند ۵.۵۶.۰ را هم‌زمان نشان می‌دهد',
      (tester) async {
    tester.view.physicalSize = const Size(420, 1600);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);

    final api = _MergeFakeApi();
    await tester.pumpWidget(_wrap(OwnerHomeTab(api: api)));
    await tester.pumpAndSettle();

    // قابلیت‌های نسخه ۵.۵۵.۱۳: ثبت یک‌لمسی عکس و گزارش کارتخوان + چندتایی
    expect(find.byKey(const Key('owner-quick-pos-report')), findsOneWidget);
    expect(find.byKey(const Key('owner-quick-pos-batch')), findsOneWidget);

    // قابلیت‌های نسخه ۵.۵۶.۰: کارت پیش‌بینی و هشدار هوشمند + دکمه گزارش کامل امروز
    expect(find.byType(SmartOverviewCard), findsOneWidget);
    expect(find.text('پیش‌بینی و هشدار هوشمند'), findsOneWidget);
    expect(find.textContaining('۱۰۵۰'), findsOneWidget);
    expect(find.textContaining('سهمیه آرد تا ۴ روز دیگر'), findsOneWidget);
    expect(find.byKey(const ValueKey('smart-open-finance')), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets(
      'تب مالی ادغام‌شده دکمه‌های سود و زیان کامل و مغایرت نانینو ۵.۵۶.۰ را کنار حذف تکراری‌های ۵.۵۵.۱۲ نگه می‌دارد',
      (tester) async {
    tester.view.physicalSize = const Size(420, 1800);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);

    final api = _MergeFakeApi();
    await tester.pumpWidget(_wrap(AdminFinanceTab(api: api)));
    await tester.pumpAndSettle();

    // قابلیت‌های نسخه ۵.۵۶.۰ بالای تب مالی
    expect(find.byKey(const ValueKey('finance-open-smart')), findsOneWidget);
    expect(find.text('سود و زیان کامل'), findsOneWidget);
    expect(find.byKey(const ValueKey('finance-open-nanino')), findsOneWidget);
    expect(find.text('مغایرت نانینو'), findsOneWidget);

    // قابلیت نسخه ۵.۵۵.۱۲: حفظ گزارش‌های غیرتکراری و حذف ۳ لینک تکراری پایین تب مالی
    await tester.scrollUntilVisible(
      find.text('کارتخوان و سامانه'),
      300,
      scrollable: find.byType(Scrollable).first,
    );
    await tester.pumpAndSettle();

    expect(find.text('کارتخوان و سامانه'), findsOneWidget);
    expect(find.text('پول و پیش‌بینی'), findsOneWidget);
    expect(find.text('خلاصهٔ دوره'), findsNothing);
    expect(find.text('گزارش درآمد'), findsNothing);
    expect(find.text('گزارش هزینه‌ها'), findsNothing);
    expect(tester.takeException(), isNull);
  });

  testWidgets('کارت هوشمند در نبود داده هیچ دادهٔ نمونه یا آزمایشی نشان نمی‌دهد',
      (tester) async {
    final api = _MergeFakeApi(emptySmart: true);
    await tester.pumpWidget(_wrap(SmartOverviewCard(api: api)));
    await tester.pumpAndSettle();

    expect(find.text('پیش‌بینی و هشدار هوشمند'), findsNothing);
    expect(find.byKey(const ValueKey('smart-open-finance')), findsNothing);
  });
}
