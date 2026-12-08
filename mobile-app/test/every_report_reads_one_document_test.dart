import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

import 'package:bakery_app/screens/admin/reports/report_doc_screen.dart';
import 'package:bakery_app/screens/admin/reports/report_doc_view.dart';

/// گزارش‌های اپ همان سندِ پنل را می‌چینند و خودشان رقمی حساب نمی‌کنند.
Map<String, dynamic> _doc() => {
      'key': 'summary',
      'title': 'خلاصهٔ دوره',
      'period': {
        'label': 'هفتهٔ ۱۴۰۵/۰۸/۲۳ تا ۱۴۰۵/۰۸/۲۹',
        'previous_query': {'kind': 'week', 'anchor': '2026-11-07'},
        'next_query': {'kind': 'week', 'anchor': '2026-11-21'},
      },
      'previous': {'label': 'هفتهٔ ۱۴۰۵/۰۸/۱۶ تا ۱۴۰۵/۰۸/۲۲'},
      'kpis': [
        {
          'label': 'درآمد',
          'value': '۸۰۰،۰۰۰،۰۰۰ ریال',
          'tone': null,
          'note': null,
          'change': {'text': '▲ ۱۲٫۵٪', 'tone': 'pos'},
        },
      ],
      'notes': [
        {
          'text': 'برای ۲ دورهٔ تمام‌شده رقم سامانه وارد نشده است.',
          'kind': 'bad'
        },
      ],
      'sections': [
        {
          'title': 'درآمد و هزینه',
          'columns': ['', 'این دوره', 'دورهٔ قبل', 'تغییر'],
          'rows': [
            [
              {'text': 'فروش نان', 'tone': null},
              {'text': '۸۰۰،۰۰۰،۰۰۰', 'tone': null},
              {'text': '۰', 'tone': null},
              {'text': '—', 'tone': 'muted'},
            ],
          ],
          'foot': null,
          'note': null,
          'chart': {
            'type': 'bars',
            'labels': ['۱', '۲'],
            'series': [
              {
                'name': 'درآمد',
                'values': [1, 2]
              },
            ],
          },
        },
      ],
      'options': {},
    };

void main() {
  testWidgets('سند گزارش رقم‌ها، یادداشت، جدول و نمودار را نشان می‌دهد',
      (tester) async {
    await tester.pumpWidget(MaterialApp(
      home: Directionality(
        textDirection: TextDirection.rtl,
        child: Scaffold(
            body: SingleChildScrollView(child: ReportDocView(doc: _doc()))),
      ),
    ));

    expect(find.text('درآمد'), findsWidgets);
    expect(find.text('۸۰۰،۰۰۰،۰۰۰ ریال'), findsOneWidget);
    expect(find.text('▲ ۱۲٫۵٪'), findsOneWidget);
    expect(find.textContaining('رقم سامانه وارد نشده'), findsOneWidget);
    expect(find.text('فروش نان'), findsOneWidget);
    expect(find.textContaining('مقایسه با'), findsOneWidget);
    expect(find.byType(ReportChart), findsOneWidget);
  });

  testWidgets('نوار دوره هر پنج نوع را دارد و قبلی و بعدی را صدا می‌زند',
      (tester) async {
    String? kind;
    var previous = 0;
    var next = 0;

    await tester.pumpWidget(MaterialApp(
      home: Directionality(
        textDirection: TextDirection.rtl,
        child: Scaffold(
          body: ReportPeriodBar(
            kind: 'quota',
            label: 'دورهٔ سهمیهٔ آبان ۱۴۰۵',
            compare: true,
            onCompare: (_) {},
            onKind: (k) => kind = k,
            onPrevious: () => previous++,
            onNext: () => next++,
          ),
        ),
      ),
    ));

    for (final label in reportKinds.values) {
      expect(find.text(label), findsOneWidget);
    }
    await tester.tap(find.text('هفته'));
    expect(kind, 'week');

    await tester.tap(find.byTooltip('دورهٔ قبل'));
    await tester.tap(find.byTooltip('دورهٔ بعد'));
    expect(previous, 1);
    expect(next, 1);
  });
}
