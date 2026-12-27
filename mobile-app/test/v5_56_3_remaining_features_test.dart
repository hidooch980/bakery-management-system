import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'package:bakery_app/models/bakery.dart';
import 'package:bakery_app/screens/admin/backup_screen.dart';
import 'package:bakery_app/screens/admin/materials_screen.dart';
import 'package:bakery_app/screens/shared/finance_tools_screens.dart';
import 'package:bakery_app/screens/shared/phone_orders_screen.dart';
import 'package:bakery_app/screens/shared/smart_finance_screen.dart';
import 'package:bakery_app/services/api_client.dart';
import 'package:bakery_app/services/bakery_api.dart';
import 'package:bakery_app/services/offline_queue.dart';
import 'package:bakery_app/services/offline_sync.dart';
import 'package:bakery_app/theme/app_theme.dart';
import 'package:bakery_app/utils/formatters.dart';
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

BakeryApi _api(_Wire wire) {
  final client = ApiClient(baseUrl: 'http://test.local');
  client.transport = wire;
  return BakeryApi(client);
}

Widget _host(Widget child) => MaterialApp(
      theme: AppTheme.dark(),
      home: Directionality(textDirection: TextDirection.rtl, child: child),
    );

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  setUp(() {
    SharedPreferences.setMockInitialValues({});
    FlutterSecureStorage.setMockInitialValues({});
  });

  group('offline sync chunking & client_created_at', () {
    test('chunkSyncBatch splits 450 items into 200, 200, 50', () {
      final list = List<int>.generate(450, (i) => i);
      final chunks = chunkSyncBatch(list);
      expect(chunks.length, 3);
      expect(chunks[0].length, 200);
      expect(chunks[1].length, 200);
      expect(chunks[2].length, 50);
    });

    test('syncItemJson attaches ISO-8601 created_at and client_created_at', () {
      final ts = DateTime.utc(2026, 12, 27, 10, 30, 0);
      final item = QueuedRequest(
        id: 'sale-1',
        path: '/sales',
        body: const {'bread_count': 2},
        label: 'فروش',
        createdAt: ts,
      );
      final json = syncItemJson(item);
      expect(json['created_at'], ts.toIso8601String());
      expect(json['client_created_at'], ts.toIso8601String());
    });

    test('syncQueue sends >200 queued items in sequential <=200 chunks', () async {
      final batchSizes = <int>[];
      final wire = _Wire((opt) {
        if (opt.path == '/offline/sync') {
          final items = (opt.data as Map)['items'] as List;
          batchSizes.add(items.length);
          return _json({
            'data': {
              'results': [
                for (final row in items)
                  {'uuid': (row as Map)['uuid'], 'status': 'created'},
              ],
            },
          });
        }
        return _json({'data': {}});
      });

      final client = ApiClient(baseUrl: 'http://test.local');
      client.transport = wire;
      for (var i = 0; i < 425; i++) {
        await client.queue.enqueue(QueuedRequest(
          id: 'sale-$i',
          path: '/sales',
          body: {'bread_count': 1, 'payment_type': 'cash'},
          label: 'فروش $i',
          createdAt: DateTime.utc(2026, 12, 27, 8, 0, i % 60),
        ));
      }
      final result = await client.syncQueue();
      expect(batchSizes, [200, 200, 25]);
      expect(result.sent, 425);
      expect(result.failed, 0);
      expect(result.remaining, 0);
    });
  });

  group('v5.56.3 remaining screens & polish', () {
    testWidgets('MonthlyBudgetScreen displays budget and saves update', (tester) async {
      final wire = _Wire((opt) {
        if (opt.path == '/finance/budget' && opt.method == 'GET') {
          return _json({
            'data': {
              'month_start': '2026-12-22',
              'month_label': 'دی ۱۴۰۵',
              'overrun': false,
              'budgets': [
                {
                  'category': null,
                  'category_label': 'کل ماه',
                  'budget': 1000000,
                  'spent': 650000,
                  'remaining': 350000,
                  'overrun': false,
                  'used_percent': 65.0,
                },
              ],
            },
          });
        }
        if (opt.path == '/finance/budget' && opt.method == 'POST') {
          return _json({
            'data': {
              'status': {
                'month_start': '2026-12-22',
                'month_label': 'دی ۱۴۰۵',
                'overrun': false,
                'budgets': [
                  {
                    'category': null,
                    'category_label': 'کل ماه',
                    'budget': 2000000,
                    'spent': 650000,
                    'remaining': 1350000,
                    'overrun': false,
                    'used_percent': 32.5,
                  },
                ],
              },
            },
          }, 201);
        }
        return _json({'data': {}});
      });

      final api = _api(wire);
      await tester.pumpWidget(_host(MonthlyBudgetScreen(api: api, currency: Currency.rial)));
      await tester.pumpAndSettle();

      expect(find.text('کل ماه'), findsWidgets);
      expect(find.text('۶۵٪'), findsOneWidget);

      await tester.enterText(find.byKey(const ValueKey('budget-amount-input')), '20000000');
      await tester.tap(find.byKey(const ValueKey('budget-save-button')));
      await tester.pumpAndSettle();

      expect(wire.seen.any((r) => r.path == '/finance/budget' && r.method == 'POST'), isTrue);
      expect(find.text('۳۳٪'), findsOneWidget);
    });

    testWidgets('SmartFinanceScreen shows tools card and card-to-card toggle', (tester) async {
      var cardEnabled = false;
      final wire = _Wire((opt) {
        if (opt.path == '/finance/pnl') {
          return _json({
            'data': {
              'period': 'month',
              'period_label': 'این ماه',
              'revenue': 5000000,
              'expenses': 2000000,
              'net': 3000000,
              'bread_count': 400,
              'budget_used_percent': 72,
            },
          });
        }
        if (opt.path == '/finance/card-to-card' && opt.method == 'GET') {
          return _json({'data': {'enabled': cardEnabled, 'note': 'خاموش است'}});
        }
        if (opt.path == '/finance/card-to-card' && opt.method == 'PUT') {
          cardEnabled = (opt.data as Map)['enabled'] == true;
          return _json({'data': {'enabled': cardEnabled}, 'message': 'کارت‌به‌کارت روشن شد.'});
        }
        return _json({'data': {}});
      });

      final api = _api(wire);
      await tester.pumpWidget(_host(SmartFinanceScreen(api: api, currency: Currency.rial)));
      await tester.pumpAndSettle();

      expect(find.byKey(const ValueKey('finance-budget-tile')), findsOneWidget);
      expect(find.text('۷۲٪ مصرف شده'), findsOneWidget);

      await tester.drag(find.byType(ListView), const Offset(0, -600));
      await tester.pumpAndSettle();
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('finance-tool-search')), findsOneWidget);
      expect(find.byKey(const ValueKey('finance-tool-compare')), findsOneWidget);
      expect(find.byKey(const ValueKey('finance-tool-csv')), findsOneWidget);

      await tester.tap(find.byKey(const ValueKey('finance-tool-card-to-card')));
      await tester.pumpAndSettle();
      expect(cardEnabled, isTrue);
    });

    testWidgets('BackupScreen runs restore-test and shows result', (tester) async {
      final wire = _Wire((opt) {
        if (opt.path == '/backups') {
          return _json({
            'data': {'count': 1, 'is_stale': false, 'hours_since': 1, 'latest_at_display': 'امروز', 'recent': []},
          });
        }
        if (opt.path == '/backups/restore-test') {
          return _json({
            'data': {
              'ok': true,
              'message': 'پشتیبان سالم است.',
              'file': 'backup.sql.gz',
              'tables': 42,
              'bytes': 2097152,
            },
          });
        }
        return _json({'data': {}});
      });

      final api = _api(wire);
      await tester.pumpWidget(_host(BackupScreen(api: api)));
      await tester.pumpAndSettle();

      await tester.tap(find.byKey(const ValueKey('backup-restore-test')));
      await tester.pumpAndSettle();
      expect(find.text('پشتیبان سالم است.'), findsWidgets);
    });

    testWidgets('PhoneOrdersScreen renders reminders & marks order ready', (tester) async {
      final wire = _Wire((opt) {
        if (opt.path == '/phone-orders' && opt.method == 'GET') {
          return _json({
            'data': {
              'reminders': [
                {
                  'id': 7,
                  'customer_name': 'حاج نادر',
                  'phone': '09151234567',
                  'bread_count': 20,
                  'scheduled_at': '2026-12-27T14:00:00+03:30',
                  'scheduled_display': '۱۴:۰۰',
                  'status': 'pending',
                },
              ],
              'orders': [
                {
                  'id': 7,
                  'customer_name': 'حاج نادر',
                  'phone': '09151234567',
                  'bread_count': 20,
                  'scheduled_at': '2026-12-27T14:00:00+03:30',
                  'scheduled_display': '۱۴:۰۰',
                  'status': 'pending',
                },
              ],
            },
          });
        }
        if (opt.path == '/phone-orders/7/ready') {
          return _json({
            'message': 'سفارش آماده شد.',
            'data': {
              'id': 7,
              'customer_name': 'حاج نادر',
              'bread_count': 20,
              'scheduled_at': '2026-12-27T14:00:00+03:30',
              'scheduled_display': '۱۴:۰۰',
              'status': 'ready',
            },
          });
        }
        return _json({'data': {}});
      });

      final api = _api(wire);
      await tester.pumpWidget(_host(PhoneOrdersScreen(api: api)));
      await tester.pumpAndSettle();

      expect(find.textContaining('یادآور یک ساعت آینده'), findsOneWidget);
      expect(find.text('حاج نادر'), findsOneWidget);

      await tester.tap(find.text('آماده شد'));
      await tester.pumpAndSettle();
      expect(wire.seen.any((r) => r.path == '/phone-orders/7/ready'), isTrue);
    });

    testWidgets('MaterialsScreen lists items and submits flour entry', (tester) async {
      final wire = _Wire((opt) {
        if (opt.path == '/inventory/materials') {
          return _json({
            'data': {
              'alerts': ['آرد کم است: 80.0 کیلوگرم مانده.'],
              'items': [
                {
                  'key': 'flour',
                  'name': 'آرد',
                  'balance_kg': 80,
                  'balance_bags': 2,
                  'bag_weight_kg': 40,
                  'low_threshold_kg': 200,
                  'is_low': true,
                  'is_empty': false,
                },
              ],
            },
          });
        }
        if (opt.path == '/inventory/flour-entry') {
          return _json({
            'message': 'ورود آرد ثبت شد.',
            'data': {'balance_kg': 480, 'balance_bags': 12},
          }, 201);
        }
        return _json({'data': {}});
      });

      final api = _api(wire);
      await tester.pumpWidget(_host(MaterialsScreen(api: api)));
      await tester.pumpAndSettle();

      expect(find.text('آرد'), findsOneWidget);
      expect(find.text('کمبود'), findsOneWidget);

      await tester.tap(find.byKey(const ValueKey('materials-flour-entry-open')));
      await tester.pumpAndSettle();
      await tester.enterText(find.byKey(const ValueKey('flour-entry-bags')), '10');
      await tester.tap(find.byKey(const ValueKey('flour-entry-submit')));
      await tester.pumpAndSettle();

      expect(wire.seen.any((r) => r.path == '/inventory/flour-entry'), isTrue);
    });

    testWidgets('QuickSaleCard highlights selected count & payment with yellow border', (tester) async {
      final api = _api(_Wire((_) => _json({'data': {}})));
      const bakery = Bakery(
        name: 'خبازی ملازهی',
        currency: Currency.rial,
        breadPrice: 1000,
      );
      await tester.pumpWidget(_host(Scaffold(
        body: SingleChildScrollView(
          child: QuickSaleCard(
            api: api,
            bakery: bakery,
            readyBread: 50,
            shiftBread: 10,
          ),
        ),
      )));
      await tester.pumpAndSettle();

      final selectedCountCard =
          tester.widget<Card>(find.byKey(const ValueKey('quick-sale-count-2')));
      final shape = selectedCountCard.shape as RoundedRectangleBorder;
      expect(shape.side.color, AppColors.signalFor(Brightness.dark));
      expect(shape.side.width, 2);

      final selectedPayCard =
          tester.widget<Card>(find.byKey(const ValueKey('quick-sale-payment-cash')));
      final payShape = selectedPayCard.shape as RoundedRectangleBorder;
      expect(payShape.side.color, AppColors.signalFor(Brightness.dark));
      expect(payShape.side.width, 2);
    });
  });
}
