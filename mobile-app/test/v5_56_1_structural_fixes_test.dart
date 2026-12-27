import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'package:bakery_app/models/bakery.dart';
import 'package:bakery_app/screens/shared/nanino_reconciliation_screen.dart';
import 'package:bakery_app/screens/shater/shater_home_screen.dart';
import 'package:bakery_app/services/api_client.dart';
import 'package:bakery_app/services/bakery_api.dart';
import 'package:bakery_app/theme/app_theme.dart';
import 'package:bakery_app/utils/formatters.dart';
import 'package:bakery_app/widgets/quick_sale_card.dart';

class _Wire implements HttpClientAdapter {
  _Wire(this.behave);

  final ResponseBody Function(RequestOptions options) behave;

  @override
  Future<ResponseBody> fetch(
    RequestOptions options,
    Stream<Uint8List>? requestStream,
    Future<void>? cancelFuture,
  ) async =>
      behave(options);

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

Widget _app(Widget home) => MaterialApp(
      locale: const Locale('fa'),
      supportedLocales: const [Locale('fa')],
      localizationsDelegates: const [
        GlobalMaterialLocalizations.delegate,
        GlobalWidgetsLocalizations.delegate,
        GlobalCupertinoLocalizations.delegate,
      ],
      theme: AppTheme.dark(),
      home: Directionality(textDirection: TextDirection.rtl, child: home),
    );

void main() {
  setUp(() {
    SharedPreferences.setMockInitialValues({});
    FlutterSecureStorage.setMockInitialValues({});
  });

  group('v5.56.1 structural fixes', () {
    testWidgets('ShaterHomeScreen hides new-dough button without permission',
        (tester) async {
      final client = ApiClient(baseUrl: 'http://test.local');
      client.useAdapterForTest(_Wire((options) {
        if (options.path == '/chane-board') {
          return _json({
            'success': true,
            'data': {
              'date': '2026-12-27',
              'date_display': '۱۴۰۵/۱۰/۰۶',
              'waiting_chane': 120,
              'waiting_batches': 2,
              'pending_dough_batches': 0,
              'pending_dough_bags': 0,
              'normal_count': 120,
              'nanino_count': 0,
              'total_weight_kg': 51.6,
              'dough_bags_today': 2,
            },
          });
        }
        return _json({'success': true, 'data': {'name': 'خبازی'}});
      }));

      await tester.pumpWidget(_app(ShaterHomeScreen(
        api: BakeryApi(client),
        canRecordDough: false,
      )));
      await tester.pumpAndSettle();

      expect(find.byKey(const ValueKey('shater-new-dough')), findsNothing);
    });

    testWidgets('ShaterHomeScreen shows new-dough button with permission',
        (tester) async {
      final client = ApiClient(baseUrl: 'http://test.local');
      client.useAdapterForTest(_Wire((options) {
        if (options.path == '/chane-board') {
          return _json({
            'success': true,
            'data': {
              'date': '2026-12-27',
              'date_display': '۱۴۰۵/۱۰/۰۶',
              'waiting_chane': 80,
              'waiting_batches': 1,
              'pending_dough_batches': 0,
              'pending_dough_bags': 0,
              'normal_count': 80,
              'nanino_count': 0,
              'total_weight_kg': 34.4,
              'dough_bags_today': 1,
            },
          });
        }
        return _json({'success': true, 'data': {'name': 'خبازی'}});
      }));

      await tester.pumpWidget(_app(ShaterHomeScreen(
        api: BakeryApi(client),
        canRecordDough: true,
      )));
      await tester.pumpAndSettle();

      await tester.scrollUntilVisible(
        find.byKey(const ValueKey('shater-new-dough')),
        300,
        scrollable: find.byType(Scrollable).first,
      );
      expect(find.byKey(const ValueKey('shater-new-dough')), findsOneWidget);
    });

    testWidgets(
        'QuickSaleCard clears yesterday undo state and sends exact sale_id online',
        (tester) async {
      SharedPreferences.setMockInitialValues({
        'quick_sale_last_label': '۲ نان — ۵٬۰۰۰ تومان',
        'quick_sale_last_id': 99,
        'quick_sale_last_date': '2020-01-01',
      });

      Map? undoBody;
      final client = ApiClient(baseUrl: 'http://test.local');
      client.useAdapterForTest(_Wire((options) {
        if (options.path == '/sales/quick') {
          return _json({
            'success': true,
            'data': {'sale': {'id': 42}, 'ready_bread': 98},
          });
        }
        if (options.path == '/sales/undo-last') {
          undoBody = options.data as Map;
          return _json({'success': true, 'data': {'sale_id': 42}});
        }
        return _json({'success': true, 'data': {}});
      }));

      await tester.pumpWidget(_app(Scaffold(
        body: SingleChildScrollView(
          child: QuickSaleCard(
            api: BakeryApi(client),
            bakery: const Bakery(name: 'نانوایی', breadPrice: 2500),
            readyBread: 100,
            shiftBread: 0,
          ),
        ),
      )));
      await tester.pumpAndSettle();

      // فروش دیروز پاک شده و دکمهٔ برگشت دیده نمی‌شود.
      expect(find.byKey(const ValueKey('quick-sale-undo')), findsNothing);

      // ثبت فروش جدید با شناسهٔ ۴۲:
      await tester.tap(find.byKey(const ValueKey('quick-sale-register')));
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('quick-sale-undo')), findsOneWidget);

      // برگشت فروش باید دقیقاً sale_id: 42 را بفرستد.
      await tester.tap(find.byKey(const ValueKey('quick-sale-undo')));
      await tester.pumpAndSettle();
      await tester.enterText(find.byType(TextField).last, 'تست برگشت');
      await tester.pump();
      await tester.tap(find.text('برگشت بزن'));
      await tester.pumpAndSettle();

      expect(undoBody?['sale_id'], 42);
      expect(undoBody?['reason'], 'تست برگشت');
      expect(find.byKey(const ValueKey('quick-sale-undo')), findsNothing);
    });

    test('undoLastSale does NOT queue offline when network fails', () async {
      final client = ApiClient(baseUrl: 'http://test.local');
      client.useAdapterForTest(_Wire((options) {
        throw DioException(
          requestOptions: options,
          type: DioExceptionType.connectionError,
        );
      }));
      final api = BakeryApi(client);

      await expectLater(
        () => api.undoLastSale(reason: 'اشتباه', saleId: 42),
        throwsA(isA<ApiException>()
            .having((e) => e.isConnectivityError, 'isConnectivityError', true)),
      );
      expect(await client.queue.count(), 0);
    });

    test('readyStock reads exact remaining ready_bread from backend', () async {
      final client = ApiClient(baseUrl: 'http://test.local');
      client.useAdapterForTest(_Wire((options) {
        expect(options.path, '/sales/ready-stock');
        return _json({
          'success': true,
          'data': {'ready_bread': 96, 'shaped_today': 100, 'sold_today': 4},
        });
      }));

      final ready = await BakeryApi(client).readyStock();
      expect(ready, 96);
    });

    testWidgets(
        'NaninoReconciliationScreen uses targetDate from status and recorded_card_summary',
        (tester) async {
      final calls = <String>[];
      Map<String, dynamic>? submittedFields;
      final client = ApiClient(baseUrl: 'http://test.local');
      client.useAdapterForTest(_Wire((options) {
        calls.add(options.path);
        if (options.path == '/pos-device-reports/status') {
          return _json({
            'success': true,
            'data': {
              'target_date': '2026-12-26',
              'submitted': false,
              'report': null,
              'bread_price': 3000,
              'recent_charity': [],
              'submitted_dates': [],
            },
          });
        }
        if (options.path == '/pos-device-reports' && options.method == 'GET') {
          return _json({
            'success': true,
            'data': {
              'recorded_card_summary': {
                'seller_id': null,
                'amount': 900000,
                'bread_count': 300,
                'transactions': 12,
              },
              'days': [],
              'summary': {},
            },
          });
        }
        if (options.path == '/sellers/performance') {
          return _json({'success': true, 'data': {'sellers': []}});
        }
        if (options.path == '/pos-device-reports' && options.method == 'POST') {
          final form = options.data as FormData;
          submittedFields = {
            for (final entry in form.fields) entry.key: entry.value,
          };
          return _json({
            'success': true,
            'data': {
              'id': 77,
              'report_date': '2026-12-26',
              'bread_count': 300,
              'charity_amount': 0,
            },
          });
        }
        if (options.path == '/pos-device-reports/77/approve') {
          return _json({'success': true, 'data': {'status': 'matched'}});
        }
        return _json({'success': true, 'data': {}});
      }));

      await tester.pumpWidget(_app(NaninoReconciliationScreen(
        api: BakeryApi(client),
        currency: Currency.toman,
      )));
      await tester.pumpAndSettle();

      // هرگز نباید به /sales/today درخواست بزند.
      expect(calls.contains('/sales/today'), isFalse);
      expect(calls.contains('/pos-device-reports/status'), isTrue);
      expect(calls.contains('/pos-device-reports'), isTrue);

      await tester.enterText(
          find.byKey(const ValueKey('nanino-device-amount')), '900000');
      await tester.enterText(
          find.byKey(const ValueKey('nanino-bread-count')), '300');
      await tester.enterText(
          find.byKey(const ValueKey('nanino-tx-count')), '12');
      await tester.pump();

      await tester.scrollUntilVisible(
        find.byKey(const ValueKey('nanino-close-shift')),
        300,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.tap(find.byKey(const ValueKey('nanino-close-shift')));
      await tester.pumpAndSettle();

      // تأیید در دیالوگ:
      await tester.tap(find.text('تأیید و بستن شیفت').last);
      await tester.pumpAndSettle();

      expect(submittedFields?['report_date'], '2026-12-26');
      expect(submittedFields?['bread_count'], '300');
      expect(submittedFields?['transaction_count'], '12');
      expect(calls.contains('/pos-device-reports/77/approve'), isTrue);
    });
  });
}
