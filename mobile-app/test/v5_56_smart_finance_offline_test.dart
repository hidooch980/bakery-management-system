import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'package:bakery_app/models/bakery.dart';
import 'package:bakery_app/models/smart_finance.dart';
import 'package:bakery_app/services/api_client.dart';
import 'package:bakery_app/services/bakery_api.dart';
import 'package:bakery_app/services/offline_queue.dart';
import 'package:bakery_app/services/offline_sync.dart';
import 'package:bakery_app/theme/app_theme.dart';
import 'package:bakery_app/utils/formatters.dart';
import 'package:bakery_app/widgets/dough_rest_timer.dart';
import 'package:bakery_app/widgets/quick_sale_card.dart';

class _Wire implements HttpClientAdapter {
  _Wire(this.behave);

  final ResponseBody Function(RequestOptions options) behave;
  final List<RequestOptions> seen = [];

  @override
  Future<ResponseBody> fetch(
    RequestOptions options,
    Stream<Uint8List>? requestStream,
    Future<void>? cancelFuture,
  ) async {
    seen.add(options);
    return behave(options);
  }

  @override
  void close({bool force = false}) {}
}

ResponseBody _json(Map<String, dynamic> body, [int status = 200]) =>
    ResponseBody.fromString(
      jsonEncode(body),
      status,
      headers: {
        Headers.contentTypeHeader: [Headers.jsonContentType],
      },
    );

Widget _app(Widget child) => MaterialApp(
      theme: AppTheme.dark(),
      home: Directionality(
        textDirection: TextDirection.rtl,
        child: Scaffold(body: SingleChildScrollView(child: child)),
      ),
    );

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  setUp(() {
    SharedPreferences.setMockInitialValues({});
    FlutterSecureStorage.setMockInitialValues({});
  });

  group('offline sync contract', () {
    test('queued sale and chane map to contract types with same uuid', () {
      final sale = QueuedRequest(
        id: 'u-1',
        path: '/sales',
        body: const {'bread_count': 2},
        label: 'فروش',
        createdAt: DateTime(2026, 12, 27, 7),
      );
      final chane = QueuedRequest(
        id: 'u-2',
        path: '/chane-entries',
        body: const {'chane_count': 100},
        label: 'چانه',
        createdAt: DateTime(2026, 12, 27, 7),
      );
      final dough = QueuedRequest(
        id: 'u-3',
        path: '/dough-entries',
        body: const {'bag_count': 3},
        label: 'خمیر',
        createdAt: DateTime(2026, 12, 27, 7),
      );

      expect(syncItemJson(sale)['type'], 'sale');
      expect(syncItemJson(sale)['uuid'], 'u-1');
      expect(syncItemJson(chane)['type'], 'chane');
      expect(isSyncItem(dough), isFalse);
    });

    test('per-item results: sent, conflict and waiting stay apart', () {
      QueuedRequest item(String id) => QueuedRequest(
            id: id,
            path: '/offline/sync',
            body: const {'type': 'sale', 'payload': {}},
            label: id,
            createdAt: DateTime(2026, 12, 27),
          );
      final results = parseSyncResults(
        {
          'data': {
            'results': [
              {'uuid': 'a', 'status': 'ok'},
              {'uuid': 'b', 'status': 'conflict', 'message': 'تکراری است'},
            ],
          },
        },
        [item('a'), item('b'), item('c')],
      );

      expect(results[0].outcome, SyncItemOutcome.sent);
      expect(results[1].outcome, SyncItemOutcome.conflict);
      expect(results[1].message, 'تکراری است');
      // بی‌وضعیت در صف می‌ماند تا گم نشود.
      expect(results[2].outcome, SyncItemOutcome.waiting);
    });

    test('offline quick sale queues and survives a fresh client', () async {
      final client = ApiClient(baseUrl: 'http://test.local');
      client.transport = _Wire((options) {
        throw DioException(
          requestOptions: options,
          type: DioExceptionType.connectionError,
        );
      });
      final api = BakeryApi(client);

      final queued =
          await api.quickSale(breadCount: 4, paymentType: 'cash');
      expect(queued, isTrue);
      expect(await client.queue.count(), 1);

      // بستن و باز کردن برنامه: صف همان است.
      final reopened = ApiClient(baseUrl: 'http://test.local');
      expect(await reopened.queue.count(), 1);
      final held = (await reopened.queue.all()).single;
      expect(held.path, '/sales/quick');
      expect(held.body['bread_count'], 4);
    });

    test('sync sends batch and surfaces conflict to rejected list', () async {
      final client = ApiClient(baseUrl: 'http://test.local');
      await client.queue.enqueue(QueuedRequest(
        id: 'ok-1',
        path: '/sales',
        body: const {'bread_count': 2},
        label: 'فروش — ۲ نان',
        createdAt: DateTime(2026, 12, 27, 7),
      ));
      await client.queue.enqueue(QueuedRequest(
        id: 'bad-1',
        path: '/chane-entries',
        body: const {'chane_count': 10},
        label: 'چانه — ۱۰ عدد',
        createdAt: DateTime(2026, 12, 27, 7, 1),
      ));

      final wire = _Wire((options) {
        expect(options.path, '/offline/sync');
        final items = (options.data as Map)['items'] as List;
        expect(items, hasLength(2));
        return _json({
          'success': true,
          'data': {
            'results': [
              {'uuid': 'ok-1', 'status': 'accepted'},
              {
                'uuid': 'bad-1',
                'status': 'conflict',
                'message': 'این دسته قبلاً ثبت شده است',
              },
            ],
          },
        });
      });
      client.transport = wire;

      final result = await client.syncQueue();
      expect(result.sent, 1);
      expect(result.failed, 1);
      expect(result.remaining, 0);

      final rejected = await client.queue.rejected();
      expect(rejected.single.request.id, 'bad-1');
      expect(rejected.single.reason, 'این دسته قبلاً ثبت شده است');
    });
  });

  group('smart and finance models', () {
    test('overview parses forecast, alerts and summary', () {
      final overview = SmartOverview.fromJson({
        'forecast_tomorrow': {
          'bread_count': '1940',
          'dough_kg': 210.5,
          'confidence': 0.82,
          'basis': 'یکشنبه‌های گذشته',
        },
        'alerts': [
          {
            'type': 'quota',
            'level': 'warning',
            'message': 'سهمیه رو به پایان است'
          },
        ],
        'shift_suggestion': 'صبح یک نفر بیشتر',
        'manager_summary': 'فروش از هفتهٔ قبل بیشتر است',
      });

      expect(overview.forecastTomorrow?.breadCount, 1940);
      expect(overview.forecastTomorrow?.confidencePercent, closeTo(82, 0.1));
      expect(overview.alerts.single.isWarning, isTrue);
      expect(overview.isEmpty, isFalse);
    });

    test('pnl parses string numbers and comparison map', () {
      final pnl = FinancePnl.fromJson({
        'revenue': '96500000',
        'expenses': 78080000,
        'net': 18420000,
        'bread_count': 1940,
        'cost_per_bread': 1980,
        'flour_bags_used': 42,
        'profit_per_flour_bag': 410000,
        'comparison': {'net_change_percent': 12},
      }, period: 'month');

      expect(pnl.net, 18420000);
      expect(pnl.costPerBread, 1980);
      expect(pnl.comparison, contains('12'));
      expect(pnl.periodLabel, 'این ماه');
    });

    test('seller performance ranks by sales and averages per customer', () {
      final ranked = SellerPerformanceEntry.ranked([
        SellerPerformanceEntry.fromJson({
          'seller_id': 1,
          'name': 'رضا',
          'sales_amount': 3000000,
          'bread_count': 1200,
          'sale_count': 300,
          'card_amount': 3190000,
        }),
        SellerPerformanceEntry.fromJson({
          'seller_id': 2,
          'name': 'علی',
          'sales_amount': 5000000,
          'sale_count': 250,
        }),
      ]);

      expect(ranked.first.name, 'علی');
      expect(ranked.first.rank, 1);
      expect(ranked.last.averagePerCustomer, 10000);
    });
  });

  group('nanino reconciliation calc', () {
    test('difference and probable cause read like the preview', () {
      const rec = NaninoReconciliation(
        deviceAmount: 3240000,
        deviceCount: 130,
        recordedCardAmount: 3190000,
        recordedCardCount: 129,
      );
      expect(rec.amountDifference, 50000);
      expect(rec.countDifference, 1);
      expect(rec.matched, isFalse);
      expect(rec.probableCause, contains('ثبت‌نشده'));
    });

    test('matched shift has no difference', () {
      const rec = NaninoReconciliation(
        deviceAmount: 100,
        deviceCount: 4,
        recordedCardAmount: 100,
        recordedCardCount: 4,
      );
      expect(rec.matched, isTrue);
      expect(rec.probableCause, 'بدون مغایرت');
    });

    test('chane weight deviation needs a standard', () {
      expect(
          chaneWeightDeviationPercent(
              averageWeightKg: 0.3, standardWeightKg: null),
          isNull);
      expect(
          chaneWeightDeviationPercent(
              averageWeightKg: 0.285, standardWeightKg: 0.285),
          0);
      expect(
          chaneWeightDeviationPercent(
              averageWeightKg: 0.3135, standardWeightKg: 0.285),
          closeTo(10, 0.01));
    });
  });

  group('formatting', () {
    test('amounts are grouped and full Jalali date is written out', () {
      expect(MoneyFormat.format(4850000), '4،850،000 تومان');
      expect(MoneyFormat.plain(1230000), '1،230،000');
      final label = JalaliFormat.longDate(DateTime(2026, 12, 27));
      expect(label, contains('1405'));
      expect(label, contains('دی'));
      expect(persianDigits('1940'), '۱۹۴۰');
    });
  });

  group('quick sale and timer widgets', () {
    testWidgets('quick sale: two taps register, amount follows count',
        (tester) async {
      final client = ApiClient(baseUrl: 'http://test.local');
      Map? sentBody;
      String? sentPath;
      client.transport = _Wire((options) {
        sentBody = options.data as Map;
        sentPath = options.path;
        return _json({
          'success': true,
          'data': {'sale': {'id': 1}, 'ready_bread': 256},
        });
      });

      await tester.pumpWidget(_app(QuickSaleCard(
        api: BakeryApi(client),
        bakery: const Bakery(name: 'نانوایی', breadPrice: 2500),
        readyBread: 260,
        shiftBread: 980,
      )));
      await tester.pump();

      expect(find.textContaining('نان آماده'), findsOneWidget);
      // پیش‌فرض ۲ نان: ۵٬۰۰۰ تومان
      expect(find.textContaining('۵'), findsWidgets);

      await tester.tap(find.text('۴'));
      await tester.pump();
      await tester.tap(find.byKey(const ValueKey('quick-sale-register')));
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 100));

      expect(sentPath, '/sales/quick');
      expect(sentBody!['bread_count'], 4);
      expect(sentBody!['payment_type'], 'cash');
      // برگشت آخرین فروش بعد از ثبت دیده می‌شود.
      expect(find.byKey(const ValueKey('quick-sale-undo')), findsOneWidget);
    });

    testWidgets('dough rest timer starts and counts down', (tester) async {
      final client = ApiClient(baseUrl: 'http://test.local');
      await tester.pumpWidget(_app(DoughRestTimer(api: BakeryApi(client))));
      await tester.pump();

      expect(find.text('تایمر استراحت خمیر'), findsOneWidget);
      await tester.tap(find.textContaining('۲۰ دقیقه'));
      await tester.pump();
      expect(find.text('استراحت خمیر'), findsOneWidget);
      expect(find.textContaining('۱۹:۵'), findsOneWidget);

      await tester.pumpWidget(const SizedBox.shrink());
    });
  });
}
