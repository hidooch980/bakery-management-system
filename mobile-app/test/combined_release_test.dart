import 'dart:io';
import 'dart:ui' as ui;

import 'package:bakery_app/models/bakery.dart';
import 'package:bakery_app/models/bank_account.dart';
import 'package:bakery_app/models/entries.dart';
import 'package:bakery_app/models/owner_home.dart';
import 'package:bakery_app/models/payroll.dart';
import 'package:bakery_app/models/stock_count.dart';
import 'package:bakery_app/screens/admin/owner_home_tab.dart';
import 'package:bakery_app/screens/admin/payroll_section.dart';
import 'package:bakery_app/screens/admin/salary_settlement_review.dart';
import 'package:bakery_app/screens/admin/seller_page_screen.dart';
import 'package:bakery_app/screens/admin/stock_count_sheet.dart';
import 'package:bakery_app/screens/seller/seller_workbench.dart';
import 'package:bakery_app/services/api_client.dart';
import 'package:bakery_app/services/bakery_api.dart';
import 'package:bakery_app/theme/app_theme.dart';
import 'package:bakery_app/widgets/role_home_scaffold.dart';
import 'package:flutter/material.dart';
import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';

/// نمونهٔ آزمونی (نه دادهٔ واقعی) به همان شکلی که سرور می‌فرستد.
Map<String, dynamic> _home({bool settlement = true}) => {
      'title': 'خانه مدیر',
      'today_label': 'امروز',
      'date': 'سه‌شنبه ۱۷ آذر ۱۴۰۵',
      'currency': 'rial',
      if (settlement)
        'settlement': {
          'id': 7,
          'seller': 'فروشندهٔ نمونه',
          'kind_label': 'تحویل نقدی',
          'amount': 3700000,
          'value': '۳٬۷۰۰٬۰۰۰',
          'unit': 'ریال',
          'time_label': 'امروز ۱۳:۱۸',
          'paid_cash': '۳٬۷۰۰٬۰۰۰ ریال',
          'paid_card': null,
          'needs_account': false,
          'balance_after': '۱۲۰٬۲۹۰٬۰۰۰ ریال',
          'note': null,
          'others': 0,
          'confirm_text':
              'با تأیید، مبلغ به صندوق اضافه می‌شود و از حساب فروشنده کم می‌شود. بدهی باقی‌مانده سر جایش می‌ماند.',
        },
      'figures': [
        {'key': 'profit', 'label': 'سود این ماه', 'amount': 32053800, 'tone': 'good'},
        {'key': 'cash_bank', 'label': 'پول نقد و بانک', 'amount': 57069625, 'tone': null},
        {'key': 'debts', 'label': 'بدهی‌ها', 'amount': 314178800, 'tone': null},
      ],
      'path': {
        'date': 'دوشنبه ۱۶ آذر ۱۴۰۵',
        'has_data': true,
        'sentence': {
          'parts': [
            {'text': 'روز قبل ', 'tone': null},
            {'text': 'فروش کم شد', 'tone': 'warn'},
            {'text': '، نسبت به آخرین روز کاری، ۱۴ آذر.', 'tone': null},
          ],
        },
        'steps': [
          {'key': 'flour', 'label': 'آرد خمیرگیری', 'value': '۱۲', 'unit': 'کیسه', 'note': null, 'tone': null},
          {'key': 'chane', 'label': 'چانه', 'value': '۸۵۵', 'unit': null, 'note': '۷۱٫۳ در کیسه', 'tone': 'warn'},
          {'key': 'sold', 'label': 'نان فروخته', 'value': '۷۴۵', 'unit': null, 'note': null, 'tone': null},
          {'key': 'shortage', 'label': 'نان کسری', 'value': '۸۸', 'unit': null, 'note': null, 'tone': 'bad'},
        ],
        'trend': {
          'text': 'بازده ماهانه: ۷۸٫۶ مرداد ← ۷۱٫۸ آذر',
          'lines': [
            'بازده ماهانه: ۷۸٫۶ مرداد ← ۷۱٫۸ آذر',
            'کسری روزانه: حدود ۲۴ نان مرداد ← ۵۰ نان آذر',
          ],
        },
      },
      'tasks': [
        {
          'key': 'nanino',
          'tone': 'warn',
          'title': 'رقم نانینو ۵ تا ۱۴ آذر را ثبت کنید',
          'detail': '۳ روز از پایان دوره گذشته',
          'action': 'ثبت',
          'app': {'type': 'report', 'key': 'card-system', 'title': 'کارتخوان و سامانه'},
        },
        {
          'key': 'diesel_tank',
          'tone': 'warn',
          'title': 'سطح واقعی باک گازوئیل را ثبت کنید',
          'detail': 'برآورد باک از مهر منفی است',
          'action': 'ثبت',
          'app': {'type': 'tank', 'key': 'warehouse', 'title': 'باک گازوئیل'},
        },
      ],
      'empty_tasks': 'امروز کاری لازم نیست',
    };

Map<String, dynamic> _tank() => {
      'estimate_litres': 0,
      'estimate_display': 'نامشخص — سطح واقعی ثبت شود',
      'is_negative': true,
      'negative_since': 'مهر',
      'last_reading': null,
      'note':
          'برآورد منفی یعنی عدد سیستم با باک واقعی نمی‌خواند. سطح واقعی، مبنا را درست می‌کند.',
    };

Map<String, dynamic> _sellerPage() => {
      'sellers': [
        {'id': 3, 'name': 'فروشندهٔ نمونه'}
      ],
      'page': {
        'seller': {'id': 3, 'name': 'فروشندهٔ نمونه'},
        'date': '۱۷ آذر ۱۴۰۵',
        'currency_label': 'ریال',
        'balance': {'value': '۱۲۳٬۹۹۰٬۰۰۰', 'amount': 123990000, 'tone': 'bad'},
        'open_shortage_loaves': '۱٬۲۶۱',
        'cash_held': '۰',
        'summary': {
          'text': '',
          'parts': [
            {'text': 'مانده تقریباً همه ', 'tone': null},
            {'text': 'کسری نان', 'tone': 'bad'},
            {'text': ' است. از ۱ آذر، کسری ', 'tone': null},
            {'text': 'بیشتر از تسویه', 'tone': 'bad'},
            {'text': ' بوده و ', 'tone': null},
            {'text': 'روزهای اخیر کسری بیشتر شده', 'tone': 'warn'},
            {'text': '.', 'tone': null},
          ],
        },
        'tiles': [
          {'key': 'shortage', 'value': '۷۹٬۶۰۰٬۰۰۰', 'label': 'کسری ۱ تا ۱۷ آذر', 'tone': 'bad'},
          {'key': 'settled', 'value': '۶۱٬۴۵۰٬۰۰۰', 'label': 'تسویهٔ ۱ تا ۱۷ آذر', 'tone': null},
        ],
        'trend': 'کسری روزانه: ۳۵ نان اوایل آذر ← ۶۹ نان روزهای اخیر',
        'task': {
          'id': 7,
          'title': 'درخواست تسویه را بررسی کنید',
          'detail': '۳٬۷۰۰٬۰۰۰ ریال، هنوز تأیید نشده',
          'action': 'بررسی',
        },
        'recent': [
          {'date': '2026-12-08', 'day': '۱۷ آذر', 'card': '۷۴۸', 'short': '۷۰', 'short_tone': 'bad', 'settled': 'در انتظار'},
          {'date': '2026-12-07', 'day': '۱۶ آذر', 'card': '۷۴۵', 'short': '۸۸', 'short_tone': 'bad', 'settled': '—'},
          {'date': '2026-12-05', 'day': '۱۴ آذر', 'card': '۸۸۲', 'short': '۹۷', 'short_tone': 'bad', 'settled': '۸٬۵۰۰٬۰۰۰'},
          {'date': '2026-12-04', 'day': '۱۳ آذر', 'card': '۷۷۸', 'short': '۴۹', 'short_tone': 'bad', 'settled': '۱۱٬۲۵۰٬۰۰۰'},
        ],
        'school_credit': 'تسویهٔ مدارس ۱۰٬۵۰۰٬۰۰۰ ریال جدا از این مانده است.',
      },
    };

Map<String, dynamic> _counts() => {
      'item': {'key': 'flour', 'name': 'آرد'},
      'expected': {'bags': 17.5, 'base': 700, 'base_unit': 'کیلوگرم', 'display': '۱۷٫۵ کیسه'},
      'last_counted_at': '۱۴۰۵/۰۹/۰۵',
      'days_since_count': 12,
      'counts': [
        {'id': 2, 'counted_at': '۱۴۰۵/۰۹/۰۵', 'counted': {'display': '۱۳ کیسه'}, 'expected': {'display': '۱۷٫۵ کیسه'}, 'difference': {'display': '۴٫۵ کیسه'}, 'is_exact': false},
        {'id': 1, 'counted_at': '۱۴۰۵/۰۷/۱۶', 'counted': {'display': '۱۳ کیسه'}, 'expected': {'display': '۵۹٫۵ کیسه'}, 'difference': {'display': '۴۶٫۵ کیسه'}, 'is_exact': false},
      ],
      'last': {
        'date': '۵ آذر',
        'counted': '۱۳ کیسه',
        'expected': '۱۷٫۵ کیسه',
        'difference': '۴٫۵ کیسه کمتر',
        'tone': 'bad',
      },
      'history_note':
          'از ۶ شمارش، ۵ تا با سیستم فرق داشته. بزرگ‌ترین اختلاف ۱۶ مهر بود: شمارش ۱۳ کیسه و سیستم ۵۹٫۵ کیسه.',
      'waste': {
        'month_loaves': 0,
        'month_display': '۰ نان',
        'never_recorded': true,
        'hint': 'اگر نان سوخت یا خراب شد، با نوع «ضایعات» ثبت شود تا داخل کسری نرود.',
      },
    };

class _Api extends BakeryApi {
  _Api({this.seller = true})
      : super(ApiClient(baseUrl: 'https://server.test/api/v1'));

  final bool seller;
  int confirmed = 0;
  String? rejectedWith;
  double? tankLitres;
  int? chaneGir;
  bool? sentSellerDebt;

  @override
  Future<OwnerHome> ownerHome() async => OwnerHome.fromJson(_home());

  @override
  Future<void> confirmSettlement(int requestId, {int? bankAccountId}) async =>
      confirmed++;

  @override
  Future<void> rejectSettlement(int requestId, String reason) async =>
      rejectedWith = reason;

  @override
  Future<Map<String, dynamic>> dieselTank() async => _tank();

  @override
  Future<Map<String, dynamic>> recordTankReading(double litres,
      {String? note}) async {
    tankLitres = litres;
    return _tank();
  }

  @override
  Future<Map<String, dynamic>> sellerPage({int? sellerId}) async =>
      _sellerPage();

  @override
  Future<StockCountBook> stockCounts({String item = 'flour'}) async =>
      StockCountBook.fromJson(_counts());

  @override
  Future<Map<String, dynamic>> chaneShapers() async => {
        'shapers': [
          {'id': 11, 'name': 'سعید غلامزهی'},
          {'id': 12, 'name': 'رضا نمونه'},
        ],
        'default_id': 11,
        'hint':
            'با این انتخاب، بازده هر چانه‌گیر جدا دیده می‌شود.',
      };

  @override
  Future<({double? weightKg, bool queued})> recordChane({
    required int doughEntryId,
    required int chaneCount,
    int naninoChaneCount = 0,
    required double sprayFlourKg,
    List<int>? trays,
    int? chaneGirId,
    bool force = false,
  }) async {
    chaneGir = chaneGirId;
    return (weightKg: 100.0, queued: false);
  }

  @override
  Future<List<Employee>> payrollEmployees() async => [
        Employee(
            id: 1,
            name: 'فروشندهٔ نمونه',
            monthlySalary: 30000000,
            monthlySalaryFormatted: '۳۰٬۰۰۰٬۰۰۰ ریال',
            advanceOutstanding: 10000000,
            advanceOutstandingFormatted: '۱۰٬۰۰۰٬۰۰۰ ریال',
            isSeller: seller,
            sellerDebtOutstanding: 25000000,
            sellerDebtOutstandingFormatted: '۲۵٬۰۰۰٬۰۰۰ ریال')
      ];

  @override
  Future<List<Payslip>> payslips({String? status}) async => [];

  @override
  Future<BankBalances> bankBalances() async =>
      const BankBalances(accounts: [], total: 0, totalFormatted: '۰ ریال');

  @override
  Future<Map<String, dynamic>> staffAccount(int id) async => {
        'currency_label': 'ریال',
        'summary': {
          'advance_outstanding': 10000000,
          'bread_outstanding': 0,
          'seller_debt_outstanding': 25000000,
        },
        'payslips': [],
      };

  @override
  Future<Payslip> recordSalary(
      {required int userId,
      required String periodStart,
      required double baseAmount,
      double bonus = 0,
      double deduction = 0,
      String? paidOn,
      int? bankAccountId,
      String? note,
      String? attemptKey,
      bool recoverAdvances = true,
      bool recoverBread = true,
      bool recoverSellerDebt = false,
      double? bankFee}) async {
    sentSellerDebt = recoverSellerDebt;
    return const Payslip(
        id: 9,
        userId: 1,
        userName: 'فروشندهٔ نمونه',
        periodLabel: '',
        periodStartJalali: '',
        netAmount: 0,
        netAmountFormatted: '۰ ریال',
        isPaid: true);
  }

  @override
  Future<Bakery?> bakery() async => null;
}

Future<void> _show(WidgetTester tester, Widget page,
    {double height = 1400}) async {
  tester.view.physicalSize = Size(390, height);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.resetPhysicalSize);
  addTearDown(tester.view.resetDevicePixelRatio);
  await tester.pumpWidget(MaterialApp(
      theme: AppTheme.light(),
      builder: (context, child) => Directionality(
          textDirection: TextDirection.rtl,
          child:
              RepaintBoundary(key: const ValueKey('preview'), child: child!)),
      home: HomeTabs(goTo: (_) {}, child: page)));
  await tester.pumpAndSettle();
}

/// فقط وقتی BAKERY_UI_PREVIEW_DIR داده شود عکس صفحهٔ ساخته‌شده ذخیره می‌شود.
Future<void> _snap(WidgetTester tester, String name) async {
  final dir = Platform.environment['BAKERY_UI_PREVIEW_DIR'];
  if (dir == null) return;
  await tester.runAsync(() async {
    final boundary = tester.renderObject<RenderRepaintBoundary>(
        find.byKey(const ValueKey('preview')));
    final image = await boundary.toImage(pixelRatio: 2);
    final bytes = await image.toByteData(format: ui.ImageByteFormat.png);
    await Directory(dir).create(recursive: true);
    await File('$dir/$name.png').writeAsBytes(bytes!.buffer.asUint8List());
    image.dispose();
  });
}

void main() {
  setUpAll(() async {
    for (final weight in ['Regular', 'Medium', 'Bold']) {
      final loader = FontLoader('Vazirmatn')
        ..addFont(rootBundle.load('assets/fonts/Vazirmatn-$weight.ttf'));
      await loader.load();
    }
    final icons = FontLoader('MaterialIcons')
      ..addFont(rootBundle.load('fonts/MaterialIcons-Regular.otf'));
    await icons.load();
  });
  setUp(() => FlutterSecureStorage.setMockInitialValues({}));

  group('تسویهٔ بدهی فروشنده از حقوق', () {
    test('پیش‌فرض خاموش است و چیزی کم نمی‌شود', () {
      const s = SalarySettlement(
          base: 1000,
          bonus: 0,
          deduction: 0,
          advanceOwed: 0,
          breadOwed: 0,
          recoverAdvances: true,
          recoverBread: true,
          sellerDebtOwed: 500);
      expect(s.sellerDebt, 0);
      expect(s.net, 1000);
    });

    test('بعد از مساعده کم می‌شود، خالص منفی نمی‌شود و باقی می‌ماند', () {
      const s = SalarySettlement(
          base: 3000,
          bonus: 0,
          deduction: 0,
          advanceOwed: 1000,
          breadOwed: 0,
          recoverAdvances: true,
          recoverBread: true,
          sellerDebtOwed: 2500,
          recoverSellerDebt: true);
      expect(s.advance, 1000);
      expect(s.sellerDebt, 2000);
      expect(s.net, 0);
      expect(s.sellerDebtRemaining, 500);
    });

    testWidgets('گزینه فقط برای فروشنده و خاموش؛ روشن کردنش فرستاده می‌شود',
        (tester) async {
      final api = _Api();
      await _show(tester,
          Scaffold(body: SingleChildScrollView(child: PayrollSection(api: api))),
          height: 1500);
      await tester.tap(find.text('فروشندهٔ نمونه'));
      await tester.pumpAndSettle();

      final box = find.byKey(const ValueKey('recover-seller-debt'));
      expect(box, findsOneWidget);
      expect(tester.widget<CheckboxListTile>(box).value, isFalse);
      expect(find.text('تسویهٔ بدهی فروشنده'), findsNothing);

      await tester.tap(box);
      await tester.pumpAndSettle();
      expect(find.text('تسویهٔ بدهی فروشنده'), findsOneWidget);
      expect(find.byKey(const ValueKey('seller-debt-left')), findsOneWidget);
      await _snap(tester, 'salary-seller-debt-app');

      await tester.ensureVisible(find.text('پیش‌نمایش تسویه'));
      await tester.tap(find.text('پیش‌نمایش تسویه'));
      await tester.pumpAndSettle();
      expect(find.textContaining('تسویهٔ بدهی فروشنده:'), findsOneWidget);
      await tester.tap(find.text('تأیید و ثبت تسویه'));
      await tester.pumpAndSettle();
      expect(api.sentSellerDebt, isTrue);
    });

    testWidgets('برای غیر فروشنده گزینه‌ای نیست', (tester) async {
      final api = _Api(seller: false);
      await _show(tester,
          Scaffold(body: SingleChildScrollView(child: PayrollSection(api: api))));
      await tester.tap(find.text('فروشندهٔ نمونه'));
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('recover-seller-debt')), findsNothing);
    });
  });

  group('خانهٔ مدیر با تأیید تسویه', () {
    testWidgets('کارت تسویه بالای خانه، مبلغ یک بار، روند دو خط',
        (tester) async {
      final api = _Api();
      await _show(tester, Scaffold(body: OwnerHomeTab(api: api)),
          height: 1500);

      expect(find.byKey(const ValueKey('staff-requests-card')), findsOneWidget);
      expect(find.text('فروشندهٔ نمونه'), findsOneWidget);
      // مبلغ فقط روی کارت یکپارچهٔ درخواست‌های کارکنان است.
      expect(find.text('۳٬۷۰۰٬۰۰۰ ریال'), findsOneWidget);
      expect(find.text('کسری روزانه: حدود ۲۴ نان مرداد ← ۵۰ نان آذر'),
          findsOneWidget);
      expect(find.byKey(const ValueKey('task-diesel_tank')), findsOneWidget);
      await _snap(tester, 'owner-home-app');

      await tester.tap(find.byKey(const ValueKey('staff-request-approve-settlement-7')));
      await tester.pumpAndSettle();
      expect(find.text('تأیید تسویهٔ فروشندهٔ نمونه'), findsOneWidget);
      expect(find.text('بدهی فروشنده بعد از تأیید'), findsOneWidget);
      await _snap(tester, 'settlement-confirm-app');
      expect(api.confirmed, 0);

      await tester.tap(find.byKey(const ValueKey('settlement-sheet-confirm')));
      await tester.pumpAndSettle();
      expect(api.confirmed, 1);
    });

    testWidgets('رد بدون دلیل ممکن نیست', (tester) async {
      final api = _Api();
      await _show(tester, Scaffold(body: OwnerHomeTab(api: api)),
          height: 1500);
      await tester.tap(find.byKey(const ValueKey('staff-request-reject-settlement-7')));
      await tester.pumpAndSettle();

      final send = find.byKey(const ValueKey('settlement-reject-send'));
      expect(tester.widget<FilledButton>(send).onPressed, isNull);
      await tester.enterText(
          find.byKey(const ValueKey('settlement-reason')), 'مبلغ نمی‌خواند');
      await tester.pumpAndSettle();
      await _snap(tester, 'settlement-reject-app');
      await tester.tap(send);
      await tester.pumpAndSettle();
      expect(api.rejectedWith, 'مبلغ نمی‌خواند');
      expect(api.confirmed, 0);
    });

    testWidgets('کار باک فرم سطح واقعی را باز می‌کند و ثبت می‌کند',
        (tester) async {
      final api = _Api();
      await _show(tester, Scaffold(body: OwnerHomeTab(api: api)),
          height: 1500);
      await tester.ensureVisible(find.byKey(const ValueKey('task-diesel_tank')));
      await tester.tap(find.descendant(
          of: find.byKey(const ValueKey('task-diesel_tank')),
          matching: find.text('ثبت')));
      await tester.pumpAndSettle();

      expect(find.text('برآورد فعلی سیستم'), findsOneWidget);
      expect(find.text('نامشخص — سطح واقعی ثبت شود'), findsOneWidget);
      expect(find.text('مهر'), findsOneWidget);
      await _snap(tester, 'diesel-tank-app');

      await tester.enterText(find.byKey(const ValueKey('tank-litres')), '320');
      await tester.tap(find.byKey(const ValueKey('tank-save')));
      await tester.pumpAndSettle();
      expect(api.tankLitres, 320);
    });
  });

  testWidgets('شمارش آرد: اختلاف به کیسه، یادداشت تاریخچه و ضایعات',
      (tester) async {
    final api = _Api();
    await _show(tester, Scaffold(body: StockCountSheet(api: api)),
        height: 1700);
    expect(find.text('آخرین شمارش، ۵ آذر'), findsOneWidget);
    expect(find.text('۴٫۵ کیسه کمتر'), findsOneWidget);
    expect(find.textContaining('از ۶ شمارش'), findsOneWidget);
    expect(find.byKey(const ValueKey('stock-waste')), findsOneWidget);
    expect(find.textContaining('«ضایعات»'), findsOneWidget);
    await _snap(tester, 'stock-count-app');
  });

  testWidgets('ثبت چانه با انتخاب چانه‌گیر', (tester) async {
    final api = _Api();
    await _show(
        tester,
        Scaffold(
            body: ChaneSheet(
                api: api,
                dough: const DoughEntry(id: 5, bagCount: 12, status: 'pending'))),
        height: 900);
    expect(find.text('سعید غلامزهی'), findsOneWidget);
    await tester.enterText(find.byType(TextFormField).first, '855');
    await tester.pumpAndSettle();
    await _snap(tester, 'chane-gir-app');
    await tester.tap(find.text('ثبت'));
    await tester.pumpAndSettle();
    expect(api.chaneGir, 11);
  });

  testWidgets('صفحهٔ فروشنده همان بخش‌های طرح', (tester) async {
    final api = _Api();
    await _show(tester, SellerPageScreen(api: api), height: 1700);
    expect(find.text('ماندهٔ حساب'), findsOneWidget);
    expect(find.text('جمع‌بندی'), findsOneWidget);
    expect(find.text('کار امروز'), findsOneWidget);
    expect(find.text('روزهای اخیر'), findsOneWidget);
    expect(find.text('دفتر حساب'), findsOneWidget);
    expect(find.text('ریز روزانه'), findsOneWidget);
    expect(find.text('در انتظار'), findsOneWidget);
    await _snap(tester, 'seller-page-app');
  });
}
