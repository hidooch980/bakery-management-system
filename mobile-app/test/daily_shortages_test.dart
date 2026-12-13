import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'package:bakery_app/models/settlement_request.dart';
import 'package:bakery_app/widgets/daily_shortages.dart';

DailyShortage _day(int n) => DailyShortage.fromJson({
      'date': '2026-07-${n.toString().padLeft(2, '0')}',
      'date_display': 'روز $n',
      'loaves': n,
      'amount_formatted': '${n * 5}٬۰۰۰ تومان',
    });

Widget _host(List<DailyShortage> days) => MaterialApp(
      home: Directionality(
        textDirection: TextDirection.rtl,
        child: Scaffold(body: SingleChildScrollView(child: DailyShortagesList(days: days))),
      ),
    );

void main() {
  group('DailyShortage', () {
    test('reads one day of open shortage', () {
      final day = DailyShortage.fromJson({
        'date': '2026-07-25',
        'date_display': '۱۴۰۵/۰۵/۰۳',
        'loaves': 12,
        'amount': 60000,
        'amount_formatted': '۶۰٬۰۰۰ تومان',
      });

      expect(day.date, '2026-07-25');
      expect(day.loaves, 12);
      expect(day.amountFormatted, '۶۰٬۰۰۰ تومان');
      expect(day.dayLabel, '۱۴۰۵/۰۵/۰۳');
    });

    test('falls back to the raw date and zero loaves', () {
      final day = DailyShortage.fromJson({'date': '2026-07-25'});

      expect(day.dayLabel, '2026-07-25');
      expect(day.loaves, 0);
    });
  });

  group('DailyShortagesList', () {
    testWidgets('draws nothing when there are no shortages', (tester) async {
      await tester.pumpWidget(_host(const []));

      expect(find.byKey(const Key('daily-shortages')), findsNothing);
      expect(find.text('کسری‌های روزانه'), findsNothing);
    });

    testWidgets('shows each day with loaves and amount', (tester) async {
      await tester.pumpWidget(_host([_day(3), _day(2)]));

      expect(find.text('کسری‌های روزانه'), findsOneWidget);
      expect(find.text('روز 3'), findsOneWidget);
      expect(find.text('۳ نان'), findsOneWidget);
      expect(find.text('15٬۰۰۰ تومان'), findsOneWidget);
      expect(find.byKey(const Key('daily-shortages-toggle')), findsNothing);
    });

    testWidgets('folds a long list behind one toggle', (tester) async {
      await tester.pumpWidget(_host([for (var i = 8; i >= 1; i--) _day(i)]));

      expect(find.text('روز 8'), findsOneWidget);
      expect(find.text('روز 4'), findsOneWidget);
      expect(find.text('روز 3'), findsNothing);
      expect(find.text('نمایش همهٔ ۸ روز'), findsOneWidget);

      await tester.tap(find.byKey(const Key('daily-shortages-toggle')));
      await tester.pump();

      expect(find.text('روز 1'), findsOneWidget);
      expect(find.text('کمتر'), findsOneWidget);
    });
  });
}
