import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'package:bakery_app/models/power_outage.dart';
import 'package:bakery_app/widgets/power_outage_card.dart';

Widget _host(Widget child) => MaterialApp(
      theme: ThemeData.dark(useMaterial3: true),
      home: Directionality(
        textDirection: TextDirection.rtl,
        child: Scaffold(
            body: Padding(padding: const EdgeInsets.all(16), child: child)),
      ),
    );

PowerOutageOverview _alertOverview() => PowerOutageOverview.fromJson({
      'has_outage_today': true,
      'all_normal_today': false,
      'last_checked_at': '2026-12-27T13:00:00+03:30',
      'server_now': '2026-12-27T12:40:00+03:30',
      'areas': [
        {
          'area_key': 'hidooch',
          'area_name': 'شهر هیدوچ',
          'bill_id': '7077112309126',
          'status': 'scheduled',
          'outage_date': '2026-12-27',
          'start_time': '14:00',
          'end_time': '16:00',
          'reason': 'مدیریت بار',
          'source': 'manual',
          'checked_at': '2026-12-27T13:00:00+03:30',
          'is_today': true,
        },
        {
          'area_key': 'sib',
          'area_name': 'شهر سیب',
          'bill_id': '7030068209120',
          'status': 'normal',
          'outage_date': null,
          'start_time': null,
          'end_time': null,
          'reason': null,
          'source': 'manual',
          'checked_at': '2026-12-27T13:00:00+03:30',
          'is_today': false,
        },
      ],
    });

PowerOutageOverview _normalOverview() => PowerOutageOverview.fromJson({
      'has_outage_today': false,
      'all_normal_today': true,
      'last_checked_at': '2026-12-27T13:00:00+03:30',
      'server_now': '2026-12-27T13:05:00+03:30',
      'areas': [
        {
          'area_key': 'hidooch',
          'area_name': 'شهر هیدوچ',
          'bill_id': '7077112309126',
          'status': 'normal',
          'source': 'manual',
          'checked_at': '2026-12-27T13:00:00+03:30',
          'is_today': false,
        },
        {
          'area_key': 'sib',
          'area_name': 'شهر سیب',
          'bill_id': '7030068209120',
          'status': 'normal',
          'source': 'manual',
          'checked_at': '2026-12-27T13:00:00+03:30',
          'is_today': false,
        },
      ],
    });

PowerOutageOverview _unknownOverview() => PowerOutageOverview.fromJson({
      'has_outage_today': false,
      'all_normal_today': false,
      'last_checked_at': null,
      'server_now': '2026-12-27T13:00:00+03:30',
      'areas': [
        {
          'area_key': 'hidooch',
          'area_name': 'شهر هیدوچ',
          'bill_id': '7077112309126',
          'status': 'unknown',
          'source': 'manual',
          'checked_at': null,
          'is_today': false,
        },
        {
          'area_key': 'sib',
          'area_name': 'شهر سیب',
          'bill_id': '7030068209120',
          'status': 'unknown',
          'source': 'manual',
          'checked_at': null,
          'is_today': false,
        },
      ],
    });

void main() {
  _smartOutageTests();
  group('کارت وضعیت و ساعت خاموشی برق', () {
    testWidgets('حالت هشدار ساعت خاموشی و شمارش معکوس زنده را نشان می‌دهد',
        (tester) async {
      await tester.pumpWidget(_host(PowerOutageCard(
        initialData: _alertOverview(),
        nowOverride: DateTime(2026, 12, 27, 12, 40),
      )));

      expect(find.text('خاموشی برق امروز'), findsOneWidget);
      expect(find.text('آخرین بررسی ۱۳:۰۰'), findsOneWidget);
      expect(find.text('شهر هیدوچ'), findsOneWidget);
      expect(find.text('۱۴:۰۰ تا ۱۶:۰۰'), findsOneWidget);
      expect(find.text('۱ ساعت و ۲۰ دقیقه دیگر'), findsOneWidget);
      expect(find.text('شهر سیب'), findsOneWidget);
      expect(find.text('بدون خاموشی امروز'), findsOneWidget);
    });

    testWidgets('شمارش معکوس حالت در حال خاموشی و پایان یافته را درست نشان می‌دهد',
        (tester) async {
      await tester.pumpWidget(_host(PowerOutageCard(
        initialData: _alertOverview(),
        nowOverride: DateTime(2026, 12, 27, 14, 30),
      )));
      expect(find.text('در حال خاموشی'), findsOneWidget);

      await tester.pumpWidget(_host(PowerOutageCard(
        initialData: _alertOverview(),
        nowOverride: DateTime(2026, 12, 27, 16, 15),
      )));
      expect(find.text('پایان یافته'), findsOneWidget);
    });

    testWidgets('حالت عادی نوار تک‌ردیفی سبز را نشان می‌دهد', (tester) async {
      await tester.pumpWidget(_host(PowerOutageCard(
        initialData: _normalOverview(),
      )));

      expect(
        find.text('وضعیت برق: عادی — هیدوچ و سیب بدون خاموشی'),
        findsOneWidget,
      );
      expect(find.text('بررسی ۱۳:۰۰'), findsOneWidget);
    });

    testWidgets('حالت بررسی‌نشده نوار خنثی بدون دادهٔ جعلی نشان می‌دهد',
        (tester) async {
      await tester.pumpWidget(_host(PowerOutageCard(
        initialData: _unknownOverview(),
      )));

      expect(find.text('وضعیت برق: بررسی نشده'), findsOneWidget);
      expect(find.text('ثبت یا بررسی'), findsOneWidget);
    });

    testWidgets('لمس کارت برگهٔ جزئیات را باز می‌کند و منطقه را به‌روز می‌کند',
        (tester) async {
      var updatedArea = '';
      var updatedStatus = '';

      await tester.pumpWidget(_host(PowerOutageCard(
        initialData: _unknownOverview(),
        onUpdate: ({
          required String areaKey,
          required String status,
          String? startTime,
          String? endTime,
          String? reason,
        }) async {
          updatedArea = areaKey;
          updatedStatus = status;
          return _normalOverview();
        },
        onRefresh: () async => PowerOutageRefreshResult(
          overview: _unknownOverview(),
          refreshed: false,
          message: 'نیاز به تنظیم توکن برق من دارد.',
        ),
      )));

      await tester.tap(find.text('وضعیت برق: بررسی نشده'));
      await tester.pumpAndSettle();

      expect(find.text('وضعیت خاموشی برق'), findsOneWidget);
      expect(find.text('شناسه قبض: ۷۰۷۷۱۱۲۳۰۹۱۲۶'), findsOneWidget);
      expect(find.text('شناسه قبض: ۷۰۳۰۰۶۸۲۰۹۱۲۰'), findsOneWidget);

      await tester.tap(find.text('به‌روزرسانی از برق من'));
      await tester.pumpAndSettle();
      expect(find.text('نیاز به تنظیم توکن برق من دارد.'), findsOneWidget);

      await tester.tap(find.text('بدون خاموشی امروز').first);
      await tester.pumpAndSettle();

      expect(updatedArea, 'hidooch');
      expect(updatedStatus, 'normal');

      // بستن برگه و بررسی به‌روز شدن کارت خانه.
      await tester.tap(find.byIcon(Icons.close_rounded));
      await tester.pumpAndSettle();
      expect(
        find.text('وضعیت برق: عادی — هیدوچ و سیب بدون خاموشی'),
        findsOneWidget,
      );
    });

    testWidgets('فقط‌خواندنی برای بقیه نقش‌ها: ساعت امروز و فردا بدون هیچ دکمهٔ تغییری',
        (tester) async {
      var refreshCalls = 0;
      final overview = PowerOutageOverview.fromJson({
        'has_outage_today': false,
        'all_normal_today': true,
        'last_checked_at': '2026-12-28T20:00:00+03:30',
        'next_check_at': '2026-12-28T21:00:00+03:30',
        'is_stale': true,
        'connection': {'connected': true},
        'server_now': '2026-12-28T20:25:00+03:30',
        'areas': [
          {
            'area_key': 'hidooch',
            'area_name': 'شهر هیدوچ',
            'status': 'normal',
            'source': 'bargheman',
            'is_today': false,
            'tomorrow': [
              {'date': '2026-12-29', 'start_time': '11:00', 'end_time': '13:00'},
            ],
          },
          {
            'area_key': 'sib',
            'area_name': 'شهر سیب',
            'status': 'normal',
            'source': 'bargheman',
            'is_today': false,
            'tomorrow': [
              {'date': '2026-12-29', 'start_time': '09:00', 'end_time': '11:00'},
            ],
          },
        ],
      });

      await tester.pumpWidget(_host(PowerOutageCard(
        initialData: overview,
        readOnly: true,
        onRefresh: () async {
          refreshCalls++;
          return PowerOutageRefreshResult(
              overview: overview, refreshed: true, message: '');
        },
      )));
      await tester.pump();
      await tester.pump();

      // فردا روی خود کارت دیده می‌شود و دادهٔ کهنه تازه‌سازی نمی‌خواهد.
      expect(find.text('خاموشی برق فردا'), findsOneWidget);
      expect(find.text('فردا: ۱۱:۰۰ تا ۱۳:۰۰'), findsOneWidget);
      expect(find.text('فردا: ۰۹:۰۰ تا ۱۱:۰۰'), findsOneWidget);
      expect(find.text('آخرین بررسی ۲۰:۰۰'), findsOneWidget);
      expect(refreshCalls, 0);

      await tester.tap(find.text('خاموشی برق فردا'));
      await tester.pumpAndSettle();

      expect(find.text('وضعیت خاموشی برق'), findsOneWidget);
      expect(find.textContaining('شناسه قبض'), findsNothing);
      expect(find.text('به‌روزرسانی از برق من'), findsNothing);
      expect(find.textContaining('قطع اتصال'), findsNothing);
      expect(find.textContaining('اتصال حساب برق من'), findsNothing);
      expect(find.text('خاموشی امروز'), findsNothing);
      expect(find.text('تلاش دوبارهٔ همین منطقه'), findsNothing);
    });
  });
}

void _smartOutageTests() {
  test('اتصال برق من و خاموشی فردا و پیشنهاد خمیر خوانده می‌شود', () {
    final overview = PowerOutageOverview.fromJson({
      'has_outage_today': true,
      'all_normal_today': false,
      'last_checked_at': '2026-12-27T13:00:00+03:30',
      'server_now': '2026-12-27T12:40:00+03:30',
      'connection': {'connected': true, 'mobile': '09123456789'},
      'planning_hint': 'خاموشی شهر هیدوچ ساعت 14:00 تا 16:00 است',
      'areas': [
        {
          'area_key': 'hidooch',
          'area_name': 'شهر هیدوچ',
          'status': 'scheduled',
          'start_time': '14:00',
          'end_time': '16:00',
          'source': 'bargheman',
          'is_today': true,
          'tomorrow': [
            {
              'date': '2026-12-28',
              'start_time': '10:00',
              'end_time': '12:00',
            },
          ],
        },
      ],
    });

    expect(overview.connected, isTrue);
    expect(overview.planningHint, contains('خاموشی'));
    expect(overview.areas.first.tomorrow.single.timeRangeLabel,
        '۱۰:۰۰ تا ۱۲:۰۰');
  });

  testWidgets('خطای سیب روی کارت با دلیل دقیق دیده می‌شود', (tester) async {
    final overview = PowerOutageOverview.fromJson({
      'has_outage_today': false,
      'all_normal_today': false,
      'server_now': '2026-12-28T08:00:00+03:30',
      'areas': [
        {
          'area_key': 'hidooch',
          'area_name': 'شهر هیدوچ',
          'status': 'normal',
          'source': 'bargheman',
          'is_today': false,
          'sync_error': null,
          'bill_in_account': true,
        },
        {
          'area_key': 'sib',
          'area_name': 'شهر سیب',
          'status': 'unknown',
          'source': 'manual',
          'is_today': false,
          'sync_error':
              'شناسهٔ قبض شهر سیب در حساب «برق من» شما نیست؛ در اپ «برق من» اضافه کنید.',
          'bill_in_account': false,
        },
      ],
    });
    await tester.pumpWidget(_host(PowerOutageCard(initialData: overview)));
    expect(find.text('به‌روز نشد'), findsOneWidget);
    expect(find.textContaining('در حساب «برق من» شما نیست'), findsOneWidget);
    expect(overview.areas.last.billInAccount, isFalse);
  });

  testWidgets('دادهٔ کهنه با بازشدن اپ خودکار تازه می‌شود', (tester) async {
    var refreshCalls = 0;
    final stale = PowerOutageOverview.fromJson({
      'has_outage_today': false,
      'all_normal_today': true,
      'is_stale': true,
      'connection': {'connected': true},
      'server_now': '2026-12-28T08:00:00+03:30',
      'areas': [
        {
          'area_key': 'hidooch',
          'area_name': 'شهر هیدوچ',
          'status': 'normal',
          'source': 'bargheman',
          'is_today': false,
        },
        {
          'area_key': 'sib',
          'area_name': 'شهر سیب',
          'status': 'normal',
          'source': 'bargheman',
          'is_today': false,
        },
      ],
    });
    await tester.pumpWidget(_host(PowerOutageCard(
      initialData: stale,
      onRefresh: () async {
        refreshCalls++;
        return PowerOutageRefreshResult(
          overview: stale,
          refreshed: true,
          message: 'به‌روز شد',
        );
      },
    )));
    await tester.pump();
    await tester.pump();
    expect(refreshCalls, 1);
  });
}
