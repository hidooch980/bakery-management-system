import 'dart:typed_data';

import 'package:bakery_app/providers/auth_provider.dart';
import 'package:bakery_app/providers/theme_provider.dart';
import 'package:bakery_app/screens/admin/admin_home_screen.dart';
import 'package:bakery_app/screens/admin/admin_overview_tab.dart';
import 'package:bakery_app/services/api_client.dart';
import 'package:bakery_app/services/bakery_api.dart';
import 'package:bakery_app/services/connection_status.dart';
import 'package:bakery_app/widgets/chane_comparison.dart';
import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';

/// بازگشت تب «خلاصه» (v5.55.11): نوار پایین پنج تب دارد و «خلاصه امروز»
/// بدون «ثبت سریع» تکراری (که بالای «خانه مدیر» است) کشیده می‌شود.
class _Wire implements HttpClientAdapter {
  final List<String> seen = [];

  static const _bodies = {
    '/reports/dashboard': '{"success":true,"data":{'
        '"today":{"dough_bags":7,"chane_count":1200,"sales_amount":5000000,"attendance_count":6},'
        '"flour_today":{"dough_bags":5.5,"spray_bags":1.5},'
        '"queues":{"pending_dough":2,"pending_chane":1},'
        '"staff":{"total":9,"active":8}}}',
    '/chane-board': '{"success":true,"data":{"waiting":{"chane_count":12,"batches":1},'
        '"today":{"normal_count":300,"nanino_count":900},"queues":{}}}',
  };

  @override
  Future<ResponseBody> fetch(
    RequestOptions options,
    Stream<Uint8List>? requestStream,
    Future<void>? cancelFuture,
  ) async {
    seen.add(options.path);
    return ResponseBody.fromString(
      _bodies[options.path] ?? '{"success":true,"data":null}',
      200,
      headers: {
        Headers.contentTypeHeader: [Headers.jsonContentType],
      },
    );
  }

  @override
  void close({bool force = false}) {}
}

class _OnlineStatus extends ConnectionStatus {
  _OnlineStatus(super.client);
  @override
  bool get online => true;
  @override
  Future<void> refresh() async {}
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  late BakeryApi api;

  setUp(() {
    SharedPreferences.setMockInitialValues({});
    FlutterSecureStorage.setMockInitialValues({});
    final client = ApiClient(baseUrl: 'http://server.test/api/v1');
    client.useAdapterForTest(_Wire());
    api = BakeryApi(client);
  });

  Future<void> pump(WidgetTester tester, Widget home) async {
    tester.view.physicalSize = const Size(420, 1800);
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.resetPhysicalSize);
    addTearDown(tester.view.resetDevicePixelRatio);
    await tester.pumpWidget(MultiProvider(
      providers: [
        ChangeNotifierProvider<AuthProvider>(create: (_) => AuthProvider(api)),
        ChangeNotifierProvider<ConnectionStatus>(
            create: (_) =>
                _OnlineStatus(ApiClient(baseUrl: 'http://server.test/api/v1'))),
        ChangeNotifierProvider<ThemeProvider>(create: (_) => ThemeProvider()),
      ],
      child: MaterialApp(
        home: Directionality(textDirection: TextDirection.rtl, child: home),
      ),
    ));
    await tester.pumpAndSettle();
  }

  testWidgets('«خلاصه» دومین تب نوار پایین است: خانه، خلاصه، مالی، انبار، کارکنان',
      (tester) async {
    await pump(tester, AdminHomeScreen(api: api));

    final bar = tester.widget<NavigationBar>(find.byType(NavigationBar));
    final labels = [
      for (final d in bar.destinations) (d as NavigationDestination).label
    ];
    expect(labels, ['خانه', 'خلاصه', 'مالی', 'انبار', 'کارکنان']);

    await tester.tap(find.text('خلاصه').last);
    await tester.pumpAndSettle();

    expect(find.text('خلاصه امروز'), findsOneWidget);
    expect(find.byType(AdminOverviewTab), findsOneWidget);
  });

  testWidgets('«خلاصه امروز» بخش‌هایش را نشان می‌دهد و «ثبت سریع» ندارد',
      (tester) async {
    await pump(tester, Scaffold(body: AdminOverviewTab(api: api)));

    for (final label in [
      'کیسه خمیر',
      'چانه',
      'فروش امروز',
      'حضور',
      'آرد خمیرگیری',
      'آرد پاششی',
      'صف کاری',
      'کارکنان',
    ]) {
      expect(find.text(label), findsWidgets, reason: label);
    }
    expect(find.byType(ChaneComparison), findsOneWidget);
    expect(find.text('ثبت سریع'), findsNothing);
  });

}
