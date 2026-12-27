import 'package:bakery_app/models/flour_sale.dart';
import 'package:bakery_app/models/owner_home.dart';
import 'package:bakery_app/models/pos_device_report.dart';
import 'package:bakery_app/screens/admin/admin_warehouse_tab.dart';
import 'package:bakery_app/screens/admin/owner_home_tab.dart';
import 'package:bakery_app/screens/admin/reports/report_doc_screen.dart';
import 'package:bakery_app/screens/admin/reports/report_doc_view.dart';
import 'package:bakery_app/services/api_client.dart';
import 'package:bakery_app/services/bakery_api.dart';
import 'package:bakery_app/theme/app_theme.dart';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';

class _FakeV55513Api extends BakeryApi {
  _FakeV55513Api() : super(ApiClient(baseUrl: 'https://server.test/api/v1'));

  int posStatusCalls = 0;

  @override
  Future<Map<String, dynamic>> reportDoc(
    String key,
    Map<String, dynamic> query,
  ) async =>
      {
        'key': key,
        'title': 'خلاصهٔ دوره',
        'period': {
          'label': 'آذر ۱۴۰۵',
          'previous_query': {'kind': 'month', 'anchor': '2026-10-23'},
          'next_query': {'kind': 'month', 'anchor': '2026-12-22'},
        },
        'kpis': [
          {
            'label': 'درآمد',
            'value': '۲٬۰۰۰٬۰۰۰ ریال',
            'tone': 'pos',
            'change': {'text': '▲ ۱۰٪', 'tone': 'pos'},
          },
          {
            'label': 'سود',
            'value': '۵۰۰٬۰۰۰ ریال',
            'tone': 'pos',
          },
        ],
        'notes': [
          {
            'kind': 'info',
            'text': 'تحلیل هوشمند: سود نسبت به دورهٔ قبل ۱۰٪ رشد داشته است.',
          },
        ],
        'sections': [
          {
            'title': 'ریز هزینه‌ها',
            'columns': ['عنوان', 'مبلغ'],
            'rows': [
              [
                {'text': 'بیمه', 'raw': null, 'tone': null},
                {'text': '۴۰۰٬۰۰۰', 'raw': 400000, 'tone': null},
              ],
              [
                {'text': 'تعمیر تنور', 'raw': null, 'tone': null},
                {'text': '۱۰۰٬۰۰۰', 'raw': 100000, 'tone': null},
              ],
              [
                {'text': 'برق', 'raw': null, 'tone': null},
                {'text': '۲۵۰٬۰۰۰', 'raw': 250000, 'tone': null},
              ],
              [
                {'text': 'آب', 'raw': null, 'tone': null},
                {'text': '۵۰٬۰۰۰', 'raw': 50000, 'tone': null},
              ],
              [
                {'text': 'نمک', 'raw': null, 'tone': null},
                {'text': '۱۵۰٬۰۰۰', 'raw': 150000, 'tone': null},
              ],
              [
                {'text': 'گازوئیل', 'raw': null, 'tone': null},
                {'text': '۹۰۰٬۰۰۰', 'raw': 900000, 'tone': null},
              ],
            ],
            'foot': [
              {'text': 'جمع', 'raw': null, 'tone': null},
              {'text': '۱٬۸۵۰٬۰۰۰', 'raw': 1850000, 'tone': null},
            ],
            'chart': {
              'type': 'line',
              'labels': ['۰۱/۰۹', '۰۵/۰۹', '۱۰/۰۹', '۱۵/۰۹', '۲۰/۰۹'],
              'series': [
                {
                  'name': 'درآمد',
                  'values': [120000, 180000, 150000, 220000, 260000],
                },
              ],
              'reference': 170000,
              'reference_label': 'هدف',
            },
          },
        ],
        'options': {},
      };

  @override
  Future<List<Map<String, dynamic>>> inventory() async => [
        {'key': 'flour', 'name': 'آرد', 'balance_bags': 20, 'unit': 'کیسه'},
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
  Future<OwnerHome> ownerHome() async => OwnerHome.fromJson({
        'date': 'یکشنبه ۷ دی ۱۴۰۵',
        'currency': 'rial',
        'figures': [
          {'key': 'income', 'label': 'فروش امروز', 'value': '۱٬۰۰۰٬۰۰۰ ریال'},
          {'key': 'profit', 'label': 'سود امروز', 'value': '۳۰۰٬۰۰۰ ریال'},
          {'key': 'bank', 'label': 'بانک', 'value': '۵٬۰۰۰٬۰۰۰ ریال'},
        ],
        'path': {
          'date': 'شنبه ۶ دی',
          'flour_bags': 10,
          'chane': 950,
          'sold': 940,
          'shortfall': 10,
        },
        'attendance': {'present': 3, 'total': 4},
        'queue': {'dough_pending': 0, 'chane_pending': 0},
        'tasks': const [],
      });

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
}

Widget _wrap(Widget child, {double textScale = 1.0}) => MaterialApp(
      theme: AppTheme.light(),
      builder: (context, widget) => MediaQuery(
        data: MediaQuery.of(context)
            .copyWith(textScaler: TextScaler.linear(textScale)),
        child: Directionality(
          textDirection: TextDirection.rtl,
          child: widget!,
        ),
      ),
      home: child,
    );

void main() {
  setUp(() => FlutterSecureStorage.setMockInitialValues({}));

  test('formatCompactPersianAxis و parseReportNumeric درست کار می‌کنند', () {
    expect(formatCompactPersianAxis(1500000), '۱٫۵ م');
    expect(formatCompactPersianAxis(45000), '۴۵ هـ');
    expect(formatCompactPersianAxis(-2000000000), '−۲ م‌د');
    expect(parseReportNumeric({'text': '۴۰۰٬۰۰۰', 'raw': 400000}), 400000);
    expect(parseReportNumeric({'text': '۱۲٫۵ کیسه'}), 12.5);
    expect(parseReportNumeric({'text': '۱۴۰۵/۰۹/۱۲'}), isNull);
  });

  test('buildReportDocSummaryText متن مرتب فارسی می‌سازد', () async {
    final doc = await _FakeV55513Api().reportDoc('summary', {});
    final text = buildReportDocSummaryText(doc, title: 'خلاصهٔ دوره');
    expect(text, contains('گزارش خلاصهٔ دوره — آذر ۱۴۰۵'));
    expect(text, contains('درآمد: ۲٬۰۰۰٬۰۰۰ ریال (▲ ۱۰٪)'));
    expect(text, contains('تحلیل هوشمند'));
    expect(text, contains('ریز هزینه‌ها:'));
    expect(text, contains('جمع — جمع: ۱٬۸۵۰٬۰۰۰'));
  });

  testWidgets(
      'گزارش جدول بالای ۵ ردیف را جستجو و مرتب می‌کند، نمودار بدون سرریز است و خلاصهٔ متنی کپی می‌شود',
      (tester) async {
    tester.view.physicalSize = const Size(360, 1200);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);

    final api = _FakeV55513Api();
    await tester.pumpWidget(_wrap(
      ReportDocScreen(api: api, reportKey: 'summary', title: 'خلاصهٔ دوره'),
      textScale: 2.0,
    ));
    await tester.pumpAndSettle();

    // نمودار و تحلیل هوشمند بدون خطای سرریز نمایش داده شدند
    expect(find.byType(ReportChart), findsOneWidget);
    expect(find.textContaining('تحلیل هوشمند'), findsOneWidget);
    expect(tester.takeException(), isNull);

    // کادر جستجوی جدول برای جدول‌های بالای ۵ ردیف ظاهر شده است
    expect(find.byKey(const Key('report-section-search')), findsOneWidget);
    await tester.enterText(
        find.byKey(const Key('report-section-search')), '۹۰۰۰۰۰');
    await tester.pumpAndSettle();
    expect(find.text('گازوئیل'), findsOneWidget);
    expect(find.text('بیمه'), findsNothing);
    // ردیف جمع همیشه ثابت می‌ماند
    expect(find.text('جمع'), findsOneWidget);

    // پاک کردن جستجو و مرتب‌سازی روی ستون مبلغ
    await tester.tap(find.byKey(const Key('report-section-search-clear')));
    await tester.pumpAndSettle();
    expect(find.text('بیمه'), findsOneWidget);

    await tester.ensureVisible(find.text('مبلغ'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('مبلغ'));
    await tester.pumpAndSettle();
    // بعد از مرتب‌سازی نزولی، گازوئیل (۹۰۰٬۰۰۰) بالاتر از آب (۵۰٬۰۰۰) است
    expect(
      tester.getTopLeft(find.text('گازوئیل')).dy,
      lessThan(tester.getTopLeft(find.text('آب')).dy),
    );

    // کپی خلاصهٔ متنی از منوی خروجی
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

    await tester.tap(find.byKey(const Key('report-export-menu')));
    await tester.pumpAndSettle();
    expect(find.text('کپی خلاصهٔ متنی'), findsOneWidget);
    expect(find.text('اشتراک‌گذاری متنی'), findsOneWidget);

    await tester.tap(find.text('کپی خلاصهٔ متنی'));
    await tester.pumpAndSettle();
    expect(copied, isNotNull);
    expect(copied, contains('گزارش خلاصهٔ دوره — آذر ۱۴۰۵'));
  });

  testWidgets('تب انبار بخش سوخت و گازوئیل را دارد', (tester) async {
    tester.view.physicalSize = const Size(420, 1400);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);

    await tester.pumpWidget(_wrap(Scaffold(body: AdminWarehouseTab(api: _FakeV55513Api()))));
    await tester.pumpAndSettle();

    expect(find.text('سوخت و گازوئیل'), findsOneWidget);
  });

  testWidgets('خانهٔ مدیر دکمهٔ ثبت عکس و گزارش کارتخوان دارد و فرم را باز می‌کند',
      (tester) async {
    tester.view.physicalSize = const Size(420, 1400);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);

    final api = _FakeV55513Api();
    await tester.pumpWidget(_wrap(Scaffold(body: OwnerHomeTab(api: api))));
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('owner-quick-pos-report')), findsOneWidget);
    expect(find.byKey(const Key('owner-quick-pos-batch')), findsOneWidget);

    await tester.tap(find.byKey(const Key('owner-quick-pos-report')));
    await tester.pumpAndSettle();

    expect(api.posStatusCalls, 1);
    // فرم ثبت گزارش کارتخوان باز شده است
    expect(find.textContaining('گزارش'), findsWidgets);
  });
}
