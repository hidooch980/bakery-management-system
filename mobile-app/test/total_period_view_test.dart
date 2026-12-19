import 'package:bakery_app/widgets/total_period_view.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

Widget _wrap(Widget child, {ThemeData? theme}) => MaterialApp(
      theme: theme ?? ThemeData.dark(),
      home: Directionality(
        textDirection: TextDirection.rtl,
        child: Scaffold(
          body: SingleChildScrollView(
            padding: const EdgeInsets.all(16),
            child: child,
          ),
        ),
      ),
    );

void main() {
  testWidgets(
      'جمع دوره‌ها با مانده مثبت (+۲۰۰ و -۵۰ => +۱۵۰) به‌صورت شفاف و بدون واژه اضافه نمایش داده می‌شود',
      (tester) async {
    final whole = {
      'number': 0,
      'label': 'کل دوره (۵ تا ۴ ماه بعد)',
      'allocated_bread_count': 9000,
      'card_bread_count': 8850,
      'bread_remainder': 150,
      'breakdown': [
        {
          'number': 1,
          'label': 'دوره ۱',
          'allocated_bread_count': 4500,
          'card_bread_count': 4300,
          'bread_remainder': 200,
        },
        {
          'number': 2,
          'label': 'دوره ۲',
          'allocated_bread_count': 4500,
          'card_bread_count': 4550,
          'bread_remainder': -50,
        },
      ],
    };

    await tester.pumpWidget(_wrap(TotalPeriodView(wholePeriod: whole)));
    await tester.pumpAndSettle();

    expect(find.text('۱۵۰ نان مانده از سهمیه'), findsOneWidget);
    expect(find.text('۱۵۰ نان دیگر تا سقف سهمیه جا داری بپزی'), findsOneWidget);
    expect(find.text('کل سهمیه مجاز'), findsOneWidget);
    expect(find.text('کل نان پخته‌شده'), findsOneWidget);
    expect(find.text('ماندهٔ نهایی'), findsOneWidget);
    expect(find.text('۹,۰۰۰'), findsOneWidget);
    expect(find.text('۸,۸۵۰'), findsOneWidget);
    expect(find.text('+۱۵۰'), findsOneWidget);

    // خلاصه دوره‌ها
    expect(find.text('دوره ۱'), findsOneWidget);
    expect(find.text('۲۰۰ نان مانده'), findsOneWidget);
    expect(find.text('دوره ۲'), findsOneWidget);
    expect(find.text('۵۰ نان بیشتر'), findsOneWidget);
    expect(find.text('جمع کل'), findsOneWidget);
    expect(find.text('۱۵۰ نان مانده'), findsOneWidget);

    // واژهٔ مبهم «اضافه» نباید هیچ‌جا ظاهر شود.
    expect(find.textContaining('اضافه'), findsNothing);

    // رنگ تیتر در تم تیره سبز استاندارد (#4CBF87) است.
    final headlineText =
        tester.widget<Text>(find.byKey(const Key('total-period-headline')));
    expect(headlineText.style?.color, const Color(0xFF4CBF87));
  });

  testWidgets('وقتی پخت از سهمیه بیشتر است با رنگ قرمز و متن روشن نمایش می‌دهد',
      (tester) async {
    final whole = {
      'allocated_bread_count': 9000,
      'card_bread_count': 9050,
      'bread_remainder': -50,
      'breakdown': [
        {'number': 1, 'label': 'دوره ۱', 'bread_remainder': -50},
      ],
    };

    await tester.pumpWidget(_wrap(TotalPeriodView(wholePeriod: whole)));
    await tester.pumpAndSettle();

    expect(find.text('۵۰ نان بیشتر از سهمیه'), findsOneWidget);
    expect(find.text('۵۰ نان مازاد بر سقف سهمیه پخته شده'), findsOneWidget);
    expect(find.text('-۵۰'), findsOneWidget);
    expect(find.textContaining('اضافه'), findsNothing);

    final headlineText =
        tester.widget<Text>(find.byKey(const Key('total-period-headline')));
    expect(headlineText.style?.color, const Color(0xFFF07C6E));
  });

  testWidgets('وقتی مانده دقیقاً صفر است متن دقیقاً مطابق سهمیه می‌آید',
      (tester) async {
    final whole = {
      'allocated_bread_count': 6000,
      'card_bread_count': 6000,
      'bread_remainder': 0,
      'breakdown': [
        {'number': 1, 'label': 'دوره ۱', 'bread_remainder': 0},
      ],
    };

    await tester.pumpWidget(_wrap(TotalPeriodView(wholePeriod: whole)));
    await tester.pumpAndSettle();

    expect(find.text('دقیقاً مطابق سهمیه'), findsOneWidget);
    expect(find.text('۰'), findsOneWidget);
    expect(find.textContaining('اضافه'), findsNothing);
  });

  testWidgets(
      'وقتی بیش از ۴ دوره وجود دارد ۴ دوره آخر نمایش داده می‌شود و با «مشاهده همه» باز می‌شود',
      (tester) async {
    final breakdown = [
      for (var i = 1; i <= 6; i++)
        {
          'number': i,
          'label': 'دوره $i',
          'allocated_bread_count': 1000,
          'card_bread_count': 950,
          'bread_remainder': 50,
        },
    ];
    final whole = {
      'allocated_bread_count': 6000,
      'card_bread_count': 5700,
      'bread_remainder': 300,
      'breakdown': breakdown,
    };

    await tester.pumpWidget(_wrap(TotalPeriodView(wholePeriod: whole)));
    await tester.pumpAndSettle();

    // پیش‌فرض: فقط ۴ دوره آخر (۳، ۴، ۵، ۶) دیده می‌شود.
    expect(find.text('دوره 1'), findsNothing);
    expect(find.text('دوره 2'), findsNothing);
    expect(find.text('دوره 3'), findsOneWidget);
    expect(find.text('دوره 6'), findsOneWidget);

    final toggle = find.byKey(const Key('total-period-toggle-all'));
    expect(toggle, findsOneWidget);
    expect(find.text('مشاهده همه (۶ دوره)'), findsOneWidget);

    await tester.ensureVisible(toggle);
    await tester.tap(toggle);
    await tester.pumpAndSettle();

    // پس از باز کردن: همه ۶ دوره دیده می‌شوند.
    expect(find.text('دوره 1'), findsOneWidget);
    expect(find.text('دوره 2'), findsOneWidget);
    expect(find.text('نمایش کمتر'), findsOneWidget);

    await tester.tap(toggle);
    await tester.pumpAndSettle();
    expect(find.text('دوره 1'), findsNothing);
  });
}
