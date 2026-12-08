import 'dart:io';
import 'dart:ui' as ui;

import 'package:bakery_app/models/bakery.dart';
import 'package:bakery_app/models/delivery.dart';
import 'package:bakery_app/models/owner_home.dart';
import 'package:bakery_app/screens/admin/complete_delivery_sheet.dart';
import 'package:bakery_app/screens/admin/owner_home_tab.dart';
import 'package:bakery_app/screens/shared/deliveries_screen.dart';
import 'package:bakery_app/screens/shared/delivery_form_screen.dart';
import 'package:bakery_app/services/api_client.dart';
import 'package:bakery_app/services/bakery_api.dart';
import 'package:bakery_app/theme/app_theme.dart';
import 'package:bakery_app/widgets/role_home_scaffold.dart';
import 'package:flutter/material.dart';
import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';

/// «ثبت تحویل بار»: فروشنده فقط مقدار می‌نویسد، مدیر قیمت را کامل می‌کند.
/// همهٔ داده‌ها نمونهٔ آزمونی است، نه دادهٔ واقعی نانوایی.

Map<String, dynamic> _options() => {
      'date_display': 'سه‌شنبه ۱۸ آذر ۱۴۰۵',
      'receiver': {'id': 4, 'name': 'فروشندهٔ نمونه'},
      'goods': [
        {
          'key': 'flour',
          'name': 'آرد',
          'unit': 'کیسه',
          'bag_weight_kg': 40,
          'stock_bags': 38,
          'per_day_bags': 12,
          'days_cover': 3,
          'last': {'quantity': 80, 'date_display': '۱۴ آذر'},
          'usual': 80,
          'recent': [],
        },
        {
          'key': 'salt',
          'name': 'نمک',
          'unit': 'کیسه',
          'bag_weight_kg': 25,
          'stock_bags': 2,
          'per_day_bags': null,
          'days_cover': null,
          'last': {'quantity': 4, 'date_display': 'دیروز'},
          'usual': 4,
          'recent': [
            {'quantity': 4, 'date_display': 'دیروز'}
          ],
        },
        {
          'key': 'yeast_dry',
          'name': 'خمیرمایه',
          'unit': 'کیسه',
          'bag_weight_kg': 0,
          'stock_bags': 1,
          'last': null,
          'usual': null,
          'recent': [],
        },
      ],
      'diesel': {
        'key': 'diesel',
        'name': 'گازوئیل',
        'unit': 'لیتر',
        'quota': {
          'month_label': 'آذر',
          'delivered_litres': 2000,
          'total_litres': 6000
        },
        'last': {'quantity': 2000, 'date_display': '۲ آذر'},
        'usual': 2000,
        'recent': [],
        'docket_missing': 2,
        'docket_sample': 5,
      },
    };

Map<String, dynamic> _history({required bool money}) => {
      'pending_count': 2,
      'shows_money': money,
      'rows': [
        {
          'type': 'purchase',
          'id': 11,
          'item_key': 'flour',
          'name': 'آرد',
          'quantity_display': '۸۰',
          'unit': 'کیسه',
          'date': '2026-12-08',
          'day_label': 'امروز',
          'time': '۰۹:۴۰',
          'who': 'تحویل‌گیرنده: فروشندهٔ نمونه',
          'status': 'pending',
          'status_label': 'بدون قیمت',
          'amount_formatted': null,
        },
        {
          'type': 'diesel',
          'id': 5,
          'item_key': 'diesel',
          'name': 'گازوئیل',
          'quantity_display': '۲،۰۰۰',
          'unit': 'لیتر',
          'date': '2026-12-08',
          'day_label': 'امروز',
          'time': '۰۹:۴۰',
          'who': 'تحویل‌گیرنده: فروشندهٔ نمونه',
          'status': 'no_docket',
          'status_label': 'بدون حواله',
          'amount_formatted': null,
        },
        {
          'type': 'purchase',
          'id': 9,
          'item_key': 'salt',
          'name': 'نمک',
          'quantity_display': '۴',
          'unit': 'کیسه',
          'date': '2026-12-07',
          'day_label': 'دیروز',
          'time': null,
          'who': 'ثبت: مدیر',
          'status': 'priced',
          'status_label': 'قیمت ✓',
          'amount_formatted': money ? '۱،۲۰۰،۰۰۰ ریال' : null,
        },
      ],
    };

Map<String, dynamic> _pending() => {
      'count': 2,
      'currency_label': 'ریال',
      'suppliers': [
        {'id': 1, 'name': 'کارخانهٔ نمونه'},
        {'id': 2, 'name': 'آسیاب دوم'},
      ],
      'purchases': [
        {
          'id': 11,
          'day_label': 'امروز',
          'receiver': 'فروشندهٔ نمونه',
          'supplier_id': 1,
          'supplier_name': 'کارخانهٔ نمونه',
          'lines': [
            {
              'id': 21,
              'item_key': 'flour',
              'name': 'آرد',
              'bags': 80,
              'quantity_kg': 3200,
              'bag_weight_kg': 40,
              'usual_supplier_count': {'supplier_id': 1, 'count': 8, 'of': 10},
              'last_price_per_bag': 460000,
              'last_price_day': '۱۴ آذر',
            }
          ],
        }
      ],
      'diesel': [
        {
          'id': 5,
          'day_label': 'امروز',
          'litres': 2000,
          'receiver': 'فروشندهٔ نمونه',
          'docket_number': null,
        }
      ],
      'quota': {
        'month_label': 'آذر',
        'delivered_litres': 4000,
        'total_litres': 6000
      },
    };

class _Api extends BakeryApi {
  _Api({this.money = false})
      : super(ApiClient(baseUrl: 'https://server.test/api/v1'));

  final bool money;
  Map<String, double>? sentBags;
  double? sentLitres;
  List<Map<String, dynamic>>? sentPurchases;
  List<Map<String, dynamic>>? sentDiesel;

  @override
  Future<DeliveryOptions> deliveryOptions() async =>
      DeliveryOptions.fromJson(_options());

  @override
  Future<({int pendingCount, bool queued})> recordDelivery({
    required Map<String, double> bags,
    double litres = 0,
    String? docketNumber,
  }) async {
    sentBags = bags;
    sentLitres = litres;
    return (pendingCount: 1, queued: false);
  }

  @override
  Future<DeliveryHistory> deliveries({String? item}) async =>
      DeliveryHistory.fromJson(_history(money: money));

  @override
  Future<PendingDeliveries> pendingDeliveries() async =>
      PendingDeliveries.fromJson(_pending());

  @override
  Future<int> completeDeliveries({
    required List<Map<String, dynamic>> purchases,
    required List<Map<String, dynamic>> diesel,
  }) async {
    sentPurchases = purchases;
    sentDiesel = diesel;
    return 0;
  }

  @override
  Future<OwnerHome> ownerHome() async => OwnerHome.fromJson({
        'title': 'خانه مدیر',
        'today_label': 'امروز',
        'date': 'سه‌شنبه ۱۸ آذر ۱۴۰۵',
        'currency': 'rial',
        'figures': [],
        'path': {'has_data': false, 'steps': []},
        'tasks': [
          {
            'key': 'deliveries',
            'tone': 'warn',
            'title': '۲ تحویل بار منتظر قیمت است',
            'detail': 'آرد و گازوئیل · ثبت فروشندهٔ نمونه · امروز ۰۹:۴۰',
            'action': 'بررسی',
            'app': {
              'type': 'deliveries',
              'key': 'warehouse',
              'title': 'تکمیل تحویل'
            }
          }
        ],
        'empty_tasks': 'امروز کاری لازم نیست',
      });

  @override
  Future<Bakery?> bakery() async => null;
}

Future<void> _show(WidgetTester tester, Widget page,
    {List<String>? went, double height = 1400}) async {
  tester.view.physicalSize = Size(390, height);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.resetPhysicalSize);
  addTearDown(tester.view.resetDevicePixelRatio);
  await tester.pumpWidget(MaterialApp(
      theme: AppTheme.light(),
      builder: (context, child) => Directionality(
          textDirection: TextDirection.rtl,
          child: RepaintBoundary(key: const ValueKey('preview'), child: child!)),
      home: HomeTabs(goTo: (d) => went?.add(d), child: page)));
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

  group('نکته‌های زیر هر ردیف', () {
    final options = DeliveryOptions.fromJson(_options());
    DeliveryGood good(String key) =>
        options.goods.firstWhere((g) => g.key == key);

    test('ترتیب فرم: آرد، گازوئیل، نمک، خمیرمایه', () {
      expect(options.goods.map((g) => g.key).toList(),
          ['flour', 'diesel', 'salt', 'yeast_dry']);
      expect(options.receiverName, 'فروشندهٔ نمونه');
    });

    test('مقدار معمول هشدار نمی‌دهد و موجودی بعد از تحویل را می‌گوید', () {
      final checks = deliveryChecks(good('flour'), 80);
      expect(checks.single.tone, CheckTone.ok);
      expect(checks.single.text, contains('۱۱۸ کیسه'));
      expect(checks.single.text, contains('۱۰ روز'));
    });

    test('دو برابر معمول و کمتر از معمول فقط هشدار است', () {
      expect(deliveryChecks(good('flour'), 160).single.tone, CheckTone.warn);
      expect(deliveryChecks(good('flour'), 20).single.tone, CheckTone.warn);
    });

    test('تحویل تکراری دیروز پرسیده می‌شود', () {
      final checks = deliveryChecks(good('salt'), 4);
      expect(checks.map((c) => c.kind), contains('duplicate'));
      expect(checks.firstWhere((c) => c.kind == 'duplicate').text,
          contains('دیروز'));
    });

    test('گازوئیل سهمیه را می‌گوید و حوالهٔ خالی فقط یادآوری است', () {
      final checks = deliveryChecks(good('diesel'), 2000);
      expect(checks.first.text, contains('۴،۰۰۰ از ۶،۰۰۰ لیتر'));
      expect(checks.last.kind, 'docket');
      expect(checks.last.tone, CheckTone.note);
      expect(deliveryChecks(good('diesel'), 2000, docket: '۱۲۳')
          .any((c) => c.kind == 'docket'), isFalse);
    });

    test('خالی هیچ نکته‌ای ندارد', () {
      expect(deliveryChecks(good('flour'), 0), isEmpty);
    });
  });

  testWidgets('فروشنده فقط مقدار می‌نویسد و قیمتی نمی‌بیند', (tester) async {
    final api = _Api();
    await _show(tester, DeliveryFormScreen(api: api));

    expect(find.text('ثبت تحویل بار'), findsOneWidget);
    expect(find.text('فروشندهٔ نمونه'), findsOneWidget);
    expect(find.text('قیمت را مدیر می‌زند'), findsOneWidget);
    expect(find.textContaining('ریال'), findsNothing);

    // «دفعهٔ قبل» مقدار را پر می‌کند.
    await tester.tap(find.byKey(const ValueKey('last-flour')));
    await tester.pumpAndSettle();
    expect(find.textContaining('مثل تحویل‌های معمول'), findsOneWidget);

    await tester.enterText(find.byKey(const ValueKey('qty-diesel')), '2000');
    await tester.pumpAndSettle();
    await _snap(tester, '01-seller-form');

    await tester.tap(find.byKey(const ValueKey('delivery-save')));
    await tester.pumpAndSettle();

    expect(api.sentBags?['flour'], 80);
    expect(api.sentLitres, 2000);
  });

  testWidgets('هشدار جلوی ثبت را نمی‌گیرد، فقط تأیید می‌خواهد', (tester) async {
    final api = _Api();
    await _show(tester, DeliveryFormScreen(api: api));

    await tester.enterText(find.byKey(const ValueKey('qty-flour')), '160');
    await tester.pumpAndSettle();
    expect(find.textContaining('برابر معمول'), findsOneWidget);

    await tester.tap(find.byKey(const ValueKey('delivery-save')));
    await tester.pumpAndSettle();
    // پرسش تأیید می‌آید؛ با تأیید ثبت می‌شود.
    expect(find.byType(AlertDialog), findsOneWidget);
    await tester.tap(find.descendant(
        of: find.byType(AlertDialog), matching: find.byType(FilledButton)));
    await tester.pumpAndSettle();
    expect(api.sentBags?['flour'], 160);
  });

  testWidgets('سابقهٔ فروشنده بی‌مبلغ است', (tester) async {
    await _show(tester,
        Scaffold(body: ListView(children: [DeliveriesHistoryView(api: _Api())])));

    expect(find.text('بدون قیمت'), findsOneWidget);
    expect(find.text('بدون حواله'), findsOneWidget);
    expect(find.text('قیمت ✓'), findsOneWidget);
    expect(find.textContaining('ریال'), findsNothing);
    // فروشنده می‌بیند چند تحویل منتظر قیمت است، ولی دکمهٔ تکمیل ندارد.
    expect(find.byKey(const ValueKey('deliveries-pending')), findsOneWidget);
    expect(find.text('تکمیل'), findsNothing);
    await _snap(tester, '02-deliveries-history-seller');
  });

  testWidgets('مدیر مبلغ و نوار منتظر قیمت را می‌بیند', (tester) async {
    await _show(
        tester,
        Scaffold(
            body: ListView(children: [
          DeliveriesHistoryView(api: _Api(money: true), canComplete: true)
        ])));

    expect(find.byKey(const ValueKey('deliveries-pending')), findsOneWidget);
    expect(find.textContaining('۱،۲۰۰،۰۰۰ ریال'), findsOneWidget);
    await _snap(tester, '02-deliveries-history-manager');
  });

  testWidgets('خانهٔ مدیر یک کار می‌دهد که برگهٔ تکمیل را باز می‌کند',
      (tester) async {
    final went = <String>[];
    await _show(tester, Scaffold(body: OwnerHomeTab(api: _Api())),
        went: went, height: 900);

    expect(find.text('۲ تحویل بار منتظر قیمت است'), findsOneWidget);
    await _snap(tester, '03-owner-home-task');

    await tester.tap(find.text('بررسی'));
    await tester.pumpAndSettle();
    expect(went, isEmpty);
    expect(find.byType(CompleteDeliverySheet), findsOneWidget);
  });

  testWidgets('مدیر نرخ هر کیسه را می‌زند و با آخرین نرخ مقایسه می‌بیند',
      (tester) async {
    final api = _Api();
    await _show(
        tester,
        Scaffold(
            body: SingleChildScrollView(
                child: CompleteDeliverySheet(api: api))));

    expect(find.text('تکمیل تحویل امروز'), findsOneWidget);
    expect(find.textContaining('معمول: ۸ از ۱۰ خرید اخیر'), findsOneWidget);

    await tester.enterText(find.byKey(const ValueKey('price-21')), '480000');
    await tester.pumpAndSettle();
    expect(find.textContaining('حدود ۴٪ بیشتر'), findsOneWidget);
    expect(find.textContaining('۳۸،۴۰۰،۰۰۰'), findsOneWidget);
    await _snap(tester, '04-manager-complete');

    await tester.tap(find.byKey(const ValueKey('complete-save')));
    await tester.pumpAndSettle();
    final line = (api.sentPurchases!.single['lines'] as List).single as Map;
    expect(line['price_per_bag'], 480000);
    expect(api.sentPurchases!.single['supplier_id'], 1);
    // مبلغ گازوئیل خالی = سهمیه‌ای؛ چیزی فرستاده نمی‌شود.
    expect(api.sentDiesel!.single.containsKey('amount'), isFalse);
  });
}
