import 'dart:convert';
import 'dart:io';
import 'dart:ui' as ui;

import 'package:bakery_app/models/bakery.dart';
import 'package:bakery_app/models/owner_home.dart';
import 'package:bakery_app/providers/auth_provider.dart';
import 'package:bakery_app/providers/theme_provider.dart';
import 'package:bakery_app/screens/admin/admin_home_screen.dart';
import 'package:bakery_app/screens/admin/owner_home_tab.dart';
import 'package:bakery_app/services/api_client.dart';
import 'package:bakery_app/services/bakery_api.dart';
import 'package:bakery_app/services/connection_status.dart';
import 'package:bakery_app/theme/app_theme.dart';
import 'package:bakery_app/widgets/role_home_scaffold.dart';
import 'package:flutter/material.dart';
import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:provider/provider.dart';

/// نمونهٔ آزمونی (نه دادهٔ واقعی) به همان شکلی که سرور می‌فرستد.
Map<String, dynamic> _payload({bool tasks = true}) => {
      'title': 'خانه مدیر',
      'today_label': 'امروز',
      'date': 'سه‌شنبه ۱۷ آذر ۱۴۰۵',
      'currency': 'rial',
      'figures': [
        {
          'key': 'profit',
          'label': 'سود این ماه',
          'amount': 12200000,
          'tone': 'good'
        },
        {
          'key': 'cash_bank',
          'label': 'پول نقد و بانک',
          'amount': 55000000,
          'tone': null
        },
        {'key': 'debts', 'label': 'بدهی‌ها', 'amount': 14000000, 'tone': null},
      ],
      'path': {
        'has_data': true,
        'sentence': {
          'text':
              'روز قبل فروش بهتر شد، ولی بازده پایین آمد و کسری از حد گذشت.',
          'parts': [
            {'text': 'روز قبل ', 'tone': null},
            {'text': 'فروش بهتر شد', 'tone': 'good'},
            {'text': '، ولی ', 'tone': null},
            {'text': 'بازده پایین آمد', 'tone': 'warn'},
            {'text': ' و ', 'tone': null},
            {'text': 'کسری از حد گذشت', 'tone': 'bad'},
            {'text': '.', 'tone': null},
          ],
        },
        'steps': [
          {
            'key': 'flour',
            'label': 'آرد خمیرگیری',
            'value': '۱۲',
            'unit': 'کیسه',
            'note': null,
            'tone': null
          },
          {
            'key': 'chane',
            'label': 'چانه',
            'value': '۸۵۵',
            'unit': null,
            'note': '۷۱٫۲ در کیسه',
            'tone': 'warn'
          },
          {
            'key': 'sold',
            'label': 'نان فروخته',
            'value': '۷۴۳',
            'unit': null,
            'note': null,
            'tone': null
          },
          {
            'key': 'shortage',
            'label': 'نان کسری',
            'value': '۱۱۲',
            'unit': null,
            'note': null,
            'tone': 'bad'
          },
        ],
        'trend': {
          'text': 'میانگین ماهانهٔ بازده: ۷۸٫۱ چانه در کیسه مرداد ← ۷۱٫۹ آذر'
        },
      },
      'tasks': tasks
          ? [
              {
                'key': 'shortage',
                'tone': 'bad',
                'title': 'علت کسری را بررسی کنید',
                'detail': 'بیشترین کسری در فروشِ حسن',
                'action': 'بررسی',
                'app': {
                  'type': 'report',
                  'key': 'yield',
                  'title': 'بازده و ضایعات'
                }
              },
              {
                'key': 'nanino',
                'tone': 'warn',
                'title': 'رقم نانینو ۱ تا ۱۰ آذر را ثبت کنید',
                'detail': '۷ روز از پایان دوره گذشته',
                'action': 'ثبت',
                'app': {
                  'type': 'report',
                  'key': 'card-system',
                  'title': 'کارتخوان و سامانه'
                }
              },
              {
                'key': 'flour',
                'tone': 'warn',
                'title': 'آرد سفارش دهید',
                'detail': '۳۸ کیسه مانده؛ برای حدود ۱٫۵ روز کافی است',
                'action': 'سفارش',
                'app': {'type': 'tab', 'key': 'warehouse', 'title': 'انبار'}
              },
              {
                'key': 'extra',
                'tone': 'warn',
                'title': 'کار چهارم',
                'detail': null,
                'action': 'ثبت',
                'app': {'type': 'tab', 'key': 'x'}
              },
            ]
          : [],
      'empty_tasks': 'امروز کاری لازم نیست',
    };

class _Api extends BakeryApi {
  _Api(this.payload) : super(ApiClient(baseUrl: 'https://server.test/api/v1'));
  final Map<String, dynamic> payload;

  @override
  Future<OwnerHome> ownerHome() async => OwnerHome.fromJson(payload);

  @override
  Future<Bakery?> bakery() async => null;
}

class _OnlineStatus extends ConnectionStatus {
  _OnlineStatus(super.client);
  @override
  bool get online => true;
  @override
  Future<void> refresh() async {}
}

Future<void> _show(WidgetTester tester, Widget page,
    {List<String>? went}) async {
  tester.view.physicalSize = const Size(390, 900);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.resetPhysicalSize);
  addTearDown(tester.view.resetDevicePixelRatio);
  await tester.pumpWidget(MaterialApp(
      theme: AppTheme.light(),
      home: Directionality(
          textDirection: TextDirection.rtl,
          child: HomeTabs(
              goTo: (d) => went?.add(d), child: Scaffold(body: page)))));
  await tester.pumpAndSettle();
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

  testWidgets('سه عدد با رقم فارسی و ریال، بدون میان‌بر گزارش', (tester) async {
    await _show(tester, OwnerHomeTab(api: _Api(_payload())));

    expect(find.text('امروز'), findsOneWidget);
    expect(find.text('سه‌شنبه ۱۷ آذر ۱۴۰۵'), findsOneWidget);
    expect(find.text('سود این ماه'), findsOneWidget);
    expect(find.text('پول نقد و بانک'), findsOneWidget);
    expect(find.text('بدهی‌ها'), findsOneWidget);
    // تومان ذخیره‌شده ×۱۰، با رقم فارسی.
    expect(find.text('۱۲۲،۰۰۰،۰۰۰'), findsOneWidget);
    expect(find.text('ریال'), findsNWidgets(3));
    expect(find.textContaining(RegExp('[0-9]')), findsNothing);
    expect(find.text('باز کن'), findsNothing);
    expect(find.text('ببین'), findsNothing);
  });

  testWidgets('مسیر از راست به چپ است و کسری یک بار می‌آید', (tester) async {
    await _show(tester, OwnerHomeTab(api: _Api(_payload())));

    final sentence = tester.widget<RichText>(find.descendant(
        of: find.byKey(const ValueKey('owner-sentence')),
        matching: find.byType(RichText)));
    expect(sentence.text.toPlainText(),
        'روز قبل فروش بهتر شد، ولی بازده پایین آمد و کسری از حد گذشت.');

    final x = [
      for (final k in ['flour', 'chane', 'sold', 'shortage'])
        tester.getCenter(find.byKey(ValueKey('step-$k'))).dx
    ];
    expect(x[0] > x[1] && x[1] > x[2] && x[2] > x[3], isTrue,
        reason: 'آرد سمت راست و کسری سمت چپ');
    expect(find.textContaining('۱۱۲', findRichText: true), findsOneWidget);
    expect(find.textContaining('میانگین ماهانهٔ بازده'), findsOneWidget);
  });

  testWidgets('حداکثر سه کار، هر کدام با دکمهٔ خودش', (tester) async {
    final went = <String>[];
    await _show(tester, OwnerHomeTab(api: _Api(_payload())), went: went);

    expect(find.byKey(const ValueKey('task-extra')), findsNothing);
    for (final action in ['بررسی', 'ثبت', 'سفارش']) {
      await tester.scrollUntilVisible(
          find.text(action), 200,
          scrollable: find.byType(Scrollable).first);
      expect(
          find.ancestor(
              of: find.text(action),
              matching: find.byWidgetPredicate((w) => w is ButtonStyleButton)),
          findsOneWidget);
    }
    await tester.drag(find.byType(ListView), const Offset(0, -250));
    await tester.pumpAndSettle();
    await tester.tap(find.text('سفارش'));
    await tester.pumpAndSettle();
    expect(went, ['warehouse']);
  });

  testWidgets('وقتی کاری نیست، پیام آرام', (tester) async {
    await _show(tester, OwnerHomeTab(api: _Api(_payload(tasks: false))));
    expect(find.text('امروز کاری لازم نیست'), findsOneWidget);
    expect(find.byWidgetPredicate((w) => w is ButtonStyleButton), findsNothing);
  });

  testWidgets('نوار پایین مدیر چهار تب است (خانه، مالی، انبار، کارکنان)',
      (tester) async {
    await _app(tester, _Api(_payload()));
    expect(find.text('خانه مدیر'), findsOneWidget);
    for (final label in ['خانه', 'مالی', 'انبار', 'کارکنان']) {
      expect(
          find.byTooltip(label).evaluate().isNotEmpty ||
              find.text(label).evaluate().isNotEmpty,
          isTrue,
          reason: label);
    }
    expect(find.text('خلاصه'), findsNothing);
    expect(find.text('گزارش'), findsNothing);
    expect(find.text('از آرد تا نان'), findsOneWidget);
  });

  testWidgets('حضور، صف کاری (فقط وقتی پر است) و ثبت سریع در خانه می‌آیند',
      (tester) async {
    final withQueue = {
      ..._payload(tasks: false),
      'attendance': {'present': 6, 'active': 7},
      'queue': {'pending_dough': 2, 'pending_chane': 1},
    };
    await _show(tester, OwnerHomeTab(api: _Api(withQueue)));
    expect(find.textContaining('حضور ۶ از ۷'), findsOneWidget);
    expect(find.byKey(const Key('owner-home-queue')), findsOneWidget);
    expect(find.textContaining('۲ خمیر منتظر چانه'), findsOneWidget);
    expect(find.textContaining('۱ چانه منتظر فروش'), findsOneWidget);
    final quickFinder = find.byKey(const Key('owner-home-quick-record'));
    expect(quickFinder, findsOneWidget);
    expect(find.text('ثبت سریع'), findsOneWidget);
    // «ثبت سریع» باید درست زیر عنوان صفحه و بالاتر از کارت‌های مالی قرار گیرد.
    expect(
      tester.getTopLeft(quickFinder).dy,
      lessThan(tester.getTopLeft(find.text('سود این ماه')).dy),
      reason: 'ثبت سریع باید بالای کارت‌های مالی در صدر خانه مدیر باشد.',
    );

    // وقتی صف کاری خالی است، اصلاً نشان داده نمی‌شود.
    final emptyQueue = {
      ..._payload(tasks: false),
      'attendance': {'present': 6, 'active': 7},
      'queue': {'pending_dough': 0, 'pending_chane': 0},
    };
    await _show(
        tester,
        OwnerHomeTab(
            key: const ValueKey('empty-queue'), api: _Api(emptyQueue)));
    expect(find.byKey(const Key('owner-home-queue')), findsNothing);
  });

  // فقط وقتی مسیر خروجی داده شود: عکس خانهٔ ساخته‌شده. اگر BAKERY_OWNER_HOME_JSON
  // داده شود، همان پاسخ واقعی سرور (از پایگاه محلی) کشیده می‌شود.
  testWidgets('پیش‌نمایش خانهٔ مدیر', (tester) async {
    final dir = Platform.environment['BAKERY_UI_PREVIEW_DIR'];
    if (dir == null) return;
    final file = Platform.environment['BAKERY_OWNER_HOME_JSON'];
    final payload = file == null
        ? _payload()
        : jsonDecode(File(file).readAsStringSync()) as Map<String, dynamic>;
    payload['tasks'] = (payload['tasks'] as List).take(3).toList();
    // گوشی برای «←» به فونت سیستم برمی‌گردد؛ محیط آزمون فونت سیستم ندارد،
    // پس فقط برای عکس یک فونت پشتیبان از همین دستگاه بار می‌شود.
    await tester.runAsync(() async {
      final dejavu = File('/usr/share/fonts/truetype/dejavu/DejaVuSans.ttf');
      if (dejavu.existsSync()) {
        final bytes = dejavu.readAsBytesSync();
        await (FontLoader('DejaVuSans')
              ..addFont(Future.value(ByteData.sublistView(bytes))))
            .load();
      }
    });
    await _app(tester, _Api(payload), preview: true);
    await tester.runAsync(() async {
      final boundary = tester.renderObject<RenderRepaintBoundary>(
          find.byKey(const ValueKey('preview')));
      final image = await boundary.toImage(pixelRatio: 2);
      final bytes = await image.toByteData(format: ui.ImageByteFormat.png);
      await Directory(dir).create(recursive: true);
      await File('$dir/v4-built-app-raw.png')
          .writeAsBytes(bytes!.buffer.asUint8List());
      image.dispose();
    });
    await tester.pumpWidget(const SizedBox());
    await tester.pump(const Duration(seconds: 30));
  });
}

Future<void> _app(WidgetTester tester, BakeryApi api,
    {bool preview = false}) async {
  tester.view.physicalSize = Size(390, preview ? 1000 : 900);
  tester.view.devicePixelRatio = 1;
  addTearDown(tester.view.resetPhysicalSize);
  addTearDown(tester.view.resetDevicePixelRatio);
  await tester.pumpWidget(MultiProvider(
    providers: [
      ChangeNotifierProvider<AuthProvider>(create: (_) => AuthProvider(api)),
      ChangeNotifierProvider<ConnectionStatus>(
          create: (_) =>
              _OnlineStatus(ApiClient(baseUrl: 'https://server.test/api/v1'))),
      ChangeNotifierProvider<ThemeProvider>(create: (_) => ThemeProvider()),
    ],
    child: MaterialApp(
      theme: preview
          ? AppTheme.light().copyWith(
              textTheme: AppTheme.light()
                  .textTheme
                  .apply(fontFamilyFallback: const ['DejaVuSans']))
          : AppTheme.light(),
      builder: (context, child) => Directionality(
          textDirection: TextDirection.rtl,
          child:
              RepaintBoundary(key: const ValueKey('preview'), child: child!)),
      home: AdminHomeScreen(api: api),
    ),
  ));
  for (var i = 0; i < 10; i++) {
    await tester.pump(const Duration(milliseconds: 100));
  }
}
