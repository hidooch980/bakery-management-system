import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';

import 'package:bakery_app/models/owner_home.dart';
import 'package:bakery_app/models/pos_device_report.dart';
import 'package:bakery_app/screens/admin/owner_home_tab.dart';
import 'package:bakery_app/utils/formatters.dart';
import 'package:bakery_app/services/api_client.dart';
import 'package:bakery_app/widgets/pos_device_batch_sheet.dart';
import 'package:bakery_app/widgets/pos_device_report_card.dart';
import 'package:bakery_app/widgets/pos_device_report_section.dart';

Widget _host(Widget child) => MaterialApp(
      home: Directionality(
        textDirection: TextDirection.rtl,
        child: Scaffold(body: child),
      ),
    );

PosDeviceStatus _status({Map<String, dynamic>? report}) =>
    PosDeviceStatus.fromJson({
      'target_date': '2026-12-07',
      'submitted': report != null,
      'report': report,
      'bread_price': 10000,
      'recent_charity': [
        {'report_date': '2026-12-05', 'charity_amount': 100000},
        {'report_date': '2026-12-01', 'charity_amount': 999999},
      ],
    });

void main() {
  group('حساب گزارش دستگاه', () {
    test('ریال صفحهٔ دستگاه به تومان برمی‌گردد', () {
      expect(rialToToman(2610000), 261000);
      expect(rialToToman(0), 0);
    });

    test('دریافتی نانوا کل منهای خیرات است و منفی نمی‌شود', () {
      expect(posBakerPayout(793, 10000, 261000), 7930000 - 261000);
      expect(posBakerPayout(1, 10000, 999999), 0);
    });

    test('خیرات ۵ روزه فقط چهار روز قبل و همین روز را جمع می‌زند', () {
      final s = _status();
      expect(s.charityFiveDays(DateTime(2026, 12, 7), 261000), 361000);
    });

    test('وضعیت فروشنده عدد ثبت ما را نمی‌خواند', () {
      final s = _status(report: {
        'id': 3,
        'report_date': '2026-12-07',
        'bread_count': 793,
        'charity_amount': 261000,
        'photo_url': 'https://x/api/v1/pos-device-reports/3/photo',
      });
      expect(s.submitted, isTrue);
      expect(s.report!.breadCount, 793);
    });
  });

  group('ردیف فروشنده', () {
    testWidgets('ارسال‌نشده دکمهٔ «عکس بگیر و ارسال» دارد', (tester) async {
      var opened = false;
      await tester.pumpWidget(_host(
          PosDeviceReportRow(status: _status(), onOpen: () => opened = true)));

      expect(find.textContaining('گزارش دستگاه دیروز'), findsOneWidget);
      await tester.tap(find.text('عکس بگیر و ارسال'));
      expect(opened, isTrue);
    });

    testWidgets('ثبت‌شده خط سبز و «ویرایش» دارد', (tester) async {
      await tester.pumpWidget(_host(PosDeviceReportRow(
          status: _status(report: {
            'id': 3,
            'report_date': '2026-12-07',
            'bread_count': 793,
            'charity_amount': 0,
            'photo_url': 'u',
          }),
          onOpen: () {})));

      expect(find.textContaining(persianDigits('793 نان')), findsOneWidget);
      expect(find.text('ویرایش'), findsOneWidget);
      expect(find.text('عکس بگیر و ارسال'), findsNothing);
    });
  });

  group('برگهٔ ارسال', () {
    testWidgets('بدون عکس فرستاده نمی‌شود و محاسبهٔ زنده درست است',
        (tester) async {
      PosDeviceSubmission? sent;
      await tester.pumpWidget(_host(PosDeviceReportSheet(
        status: _status(),
        onSubmit: (s) async => sent = s,
        picker: (_) async => '/tmp/none.jpg',
      )));

      await tester.enterText(find.byKey(const Key('pos-device-bread')), '793');
      await tester.enterText(
          find.byKey(const Key('pos-device-charity')), '2610000');
      await tester.pump();

      final payout =
          tester.widget<Text>(find.byKey(const Key('pos-device-payout')));
      expect(payout.data, MoneyFormat.format(7669000, currency: Currency.rial));
      final five =
          tester.widget<Text>(find.byKey(const Key('pos-device-charity5')));
      expect(five.data, MoneyFormat.format(361000, currency: Currency.rial));

      await tester.ensureVisible(find.byKey(const Key('pos-device-submit')));
      await tester.tap(find.byKey(const Key('pos-device-submit')));
      await tester.pump();
      expect(sent, isNull);
      expect(find.textContaining('عکس صفحهٔ'), findsOneWidget);

      await tester.ensureVisible(find.byKey(const Key('pos-device-camera')));
      await tester.tap(find.byKey(const Key('pos-device-camera')));
      await tester.pump();
      await tester.ensureVisible(find.byKey(const Key('pos-device-submit')));
      await tester.tap(find.byKey(const Key('pos-device-submit')));
      await tester.pump();

      expect(sent, isNotNull);
      expect(sent!.breadCount, 793);
      expect(sent!.charityToman, 261000);
      expect(sent!.photoPath, '/tmp/none.jpg');
      expect(ymd(sent!.date), '2026-12-07');
    });

    testWidgets('ویرایش همان روز بدون عکس تازه فرستاده می‌شود', (tester) async {
      PosDeviceSubmission? sent;
      await tester.pumpWidget(_host(PosDeviceReportSheet(
        status: _status(report: {
          'id': 3,
          'report_date': '2026-12-07',
          'bread_count': 793,
          'charity_amount': 261000,
          'photo_url': 'u',
        }),
        onSubmit: (s) async => sent = s,
        picker: (_) async => null,
      )));

      final charity =
          tester.widget<TextField>(find.byKey(const Key('pos-device-charity')));
      expect(charity.controller!.text, '2610000');
      await tester.ensureVisible(find.byKey(const Key('pos-device-submit')));
      await tester.tap(find.byKey(const Key('pos-device-submit')));
      await tester.pump();
      expect(sent, isNotNull);
      expect(sent!.photoPath, isNull);
    });
  });

  group('گزارش مدیر', () {
    testWidgets('جمع‌ها و ردیف روزها با نشان اختلاف', (tester) async {
      PosDeviceDay? opened;
      final data = PosDeviceOverview.fromJson({
        'currency': 'rial',
        'days': [
          {
            'report_date': '2026-12-07',
            'status': 'matched',
            'id': 1,
            'bread_count': 793,
            'card_bread_count': 793,
            'chane_count': 800,
            'over_chane': false,
            'diff': 0,
            'charity_amount': 261000,
            'baker_payout': 7669000,
            'photo_url': 'p1'
          },
          {
            'report_date': '2026-12-06',
            'status': 'mismatch',
            'id': 2,
            'bread_count': 863,
            'card_bread_count': 860,
            'chane_count': 856,
            'over_chane': true,
            'diff': 3,
            'charity_amount': 0,
            'baker_payout': 8630000,
            'photo_url': 'p2'
          },
          {
            'report_date': '2026-12-05',
            'status': 'missing',
            'card_bread_count': 500
          },
          // عکس بعد از ۳ ماه پاک شده: دکمهٔ عکس نمی‌آید.
          {
            'report_date': '2026-09-01',
            'status': 'matched',
            'id': 9,
            'bread_count': 700,
            'card_bread_count': 700,
            'chane_count': 700,
            'baker_payout': 7000000,
            'photo_url': null
          },
        ],
        'summary': {
          'total_device_bread': 1656,
          'total_baker_payout': 16299000,
          'total_charity_amount': 261000,
          'last_5_days_charity_amount': 261000,
          'missing_or_mismatch_days': 2
        },
      });
      await tester.pumpWidget(_host(SingleChildScrollView(
          child: PosDeviceReportView(data: data, onPhoto: (d) => opened = d))));

      expect(tester.widget<Text>(find.byKey(const Key('pos-kpi-bread'))).data,
          persianDigits('1656'));
      expect(tester.widget<Text>(find.byKey(const Key('pos-kpi-payout'))).data,
          MoneyFormat.format(16299000, currency: Currency.rial));
      expect(find.text('برابر'), findsNWidgets(2));
      expect(find.text(persianDigits('+3')), findsOneWidget);
      expect(find.text('ارسال نشده'), findsOneWidget);
      expect(find.byIcon(Icons.image_outlined), findsNWidgets(2));
      // ۸۶۳ نان دستگاه با ۸۵۶ چانه: فقط همان روز نشان هشدار دارد.
      expect(find.byKey(const Key('pos-over-chane')), findsOneWidget);
      expect(find.textContaining(persianDigits('چانه 856')), findsOneWidget);

      await tester.tap(find.byIcon(Icons.image_outlined).first);
      expect(opened?.id, 1);
    });
  });

  group('خانهٔ مدیر', () {
    OwnerHome home(Map<String, dynamic>? alert) => OwnerHome.fromJson({
          'title': 'خانه مدیر',
          'date': 'سه‌شنبه',
          'figures': [],
          'tasks': [],
          'currency': 'rial',
          'pos_device_alert': alert,
        });

    testWidgets('بدون هشدار خطی نمی‌آید', (tester) async {
      await tester
          .pumpWidget(_host(OwnerHomeView(home: home(null), onTask: (_) {})));
      expect(find.byKey(const Key('pos-device-alert')), findsNothing);
    });

    testWidgets('اختلاف یک خط می‌آید و لمسش کارتخوان و سامانه را باز می‌کند',
        (tester) async {
      var tapped = false;
      await tester.pumpWidget(_host(OwnerHomeView(
          home: home({
            'status': 'mismatch',
            'report_date': '2026-12-07',
            'device_bread_count': 790,
            'recorded_card_bread_count': 793,
            'diff': -3,
          }),
          onTask: (_) {},
          onPosAlert: () => tapped = true)));

      expect(find.byKey(const Key('pos-device-alert')), findsOneWidget);
      expect(find.textContaining('کمتر'), findsOneWidget);
      await tester.tap(find.byKey(const Key('pos-device-alert')));
      expect(tapped, isTrue);
    });

    testWidgets('ارسال‌نشده هم یک خط هشدار است', (tester) async {
      await tester.pumpWidget(_host(OwnerHomeView(
          home: home({
            'status': 'missing',
            'report_date': '2026-12-07',
            'recorded_card_bread_count': 793
          }),
          onTask: (_) {})));
      expect(find.textContaining('هنوز ارسال نشده'), findsOneWidget);
    });
  });

  group('ارسال چندتایی', () {
    final today = DateTime(2026, 12, 8);

    test('تاریخ و تعداد لازم، تاریخ تکراری و ثبت‌شده و امروز پذیرفته نیست', () {
      final errors = validatePosBatch([
        (date: null, breadCount: 10),
        (date: DateTime(2026, 12, 1), breadCount: null),
        (date: DateTime(2026, 12, 2), breadCount: 5),
        (date: DateTime(2026, 12, 2), breadCount: 6),
        (date: DateTime(2026, 12, 5), breadCount: 7),
        (date: DateTime(2026, 12, 8), breadCount: 8),
        (date: DateTime(2026, 12, 3), breadCount: 9),
      ], submittedDates: {
        '2026-12-05'
      }, today: today);

      expect(errors[0], contains('تاریخ'));
      expect(errors[1], contains('تعداد نان'));
      expect(errors.containsKey(2), isFalse);
      expect(errors[3], contains('ردیف'));
      expect(errors[4], contains('ثبت شده'));
      expect(errors[5], contains('پیش از امروز'));
      expect(errors.containsKey(6), isFalse);
    });

    test('وضعیت تاریخ‌های ثبت‌شده را می‌خواند', () {
      final s = PosDeviceStatus.fromJson({
        'target_date': '2026-12-07',
        'submitted_dates': ['2026-12-01', '2026-12-05'],
      });
      expect(s.submittedDates, {'2026-12-01', '2026-12-05'});
    });

    testWidgets('ردیف فروشنده دکمهٔ «ارسال چندتایی» دارد', (tester) async {
      var batch = false;
      await tester.pumpWidget(_host(PosDeviceReportRow(
          status: _status(), onOpen: () {}, onBatch: () => batch = true)));
      await tester.tap(find.text('ارسال چندتایی'));
      expect(batch, isTrue);
    });

    testWidgets('ردیف‌ها یکی‌یکی فرستاده می‌شوند و ردیف ردشده با پیامش می‌ماند',
        (tester) async {
      tester.view.physicalSize = const Size(1200, 2400);
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.reset);
      final sent = <PosDeviceSubmission>[];
      await tester.pumpWidget(_host(PosDeviceBatchSheet(
        status: _status(),
        today: today,
        picker: () async => ['/tmp/a.jpg', '/tmp/b.jpg'],
        onSubmit: (s) async {
          if (s.breadCount == 999) throw ApiException('عکس خراب است.');
          sent.add(s);
          return null;
        },
      )));

      await tester.tap(find.byKey(const Key('pos-batch-pick')));
      await tester.pump();
      expect(find.byKey(const Key('pos-batch-row-1')), findsOneWidget);

      // بدون تاریخ ثبت نمی‌شود.
      await tester.tap(find.byKey(const Key('pos-batch-submit')));
      await tester.pump();
      expect(sent, isEmpty);
      expect(find.text('تاریخ را انتخاب کنید.'), findsNWidgets(2));
    });

    testWidgets(
        'ثبت همه: ردیف پذیرفته‌شده می‌رود و ردیف ردشده با پیام سرور می‌ماند',
        (tester) async {
      tester.view.physicalSize = const Size(1200, 2400);
      tester.view.devicePixelRatio = 1;
      addTearDown(tester.view.reset);
      final sent = <PosDeviceSubmission>[];
      final ok = PosBatchEntry('/tmp/a.jpg')
        ..date = DateTime(2026, 12, 2)
        ..bread.text = '780'
        ..charity.text = '2610000';
      final bad = PosBatchEntry('/tmp/b.jpg')
        ..date = DateTime(2026, 12, 3)
        ..bread.text = '999';
      await tester.pumpWidget(_host(PosDeviceBatchSheet(
        status: _status(),
        today: today,
        initialEntries: [ok, bad],
        picker: () async => [],
        onSubmit: (s) async {
          if (s.breadCount == 999) throw ApiException('عکس خراب است.');
          sent.add(s);
          return null;
        },
      )));

      await tester.tap(find.byKey(const Key('pos-batch-submit')));
      await tester.pumpAndSettle();

      expect(sent, hasLength(1));
      expect(ymd(sent.single.date), '2026-12-02');
      expect(sent.single.breadCount, 780);
      expect(sent.single.charityToman, 261000);
      expect(sent.single.photoPath, '/tmp/a.jpg');
      expect(find.text('عکس خراب است.'), findsOneWidget);
      expect(find.byKey(const Key('pos-batch-row-1')), findsNothing);
      expect(find.byKey(const Key('pos-batch-notice')), findsOneWidget);
    });

    test('پیام خطای دوربین و گالری برای کدهای مختلف روشن است', () {
      expect(
        posPhotoPickErrorMessage(
          PlatformException(code: 'camera_access_denied'),
          isCamera: true,
        ),
        contains('دسترسی به دوربین بسته است'),
      );
      expect(
        posPhotoPickErrorMessage(
          PlatformException(code: 'no_available_camera'),
          isCamera: true,
        ),
        contains('دوربین روی این گوشی در دسترس نیست'),
      );
      expect(
        posPhotoPickErrorMessage(
          PlatformException(code: 'photo_access_denied'),
          isCamera: false,
        ),
        contains('دسترسی به گالری بسته است'),
      );
      expect(
        posPhotoPickErrorMessage(
          PlatformException(code: 'already_active'),
          isCamera: true,
        ),
        contains('همین الان باز است'),
      );
      expect(
        posPhotoPickErrorMessage(Exception('boom'), isCamera: true),
        contains('دوربین باز نشد'),
      );
    });

    testWidgets('خطای باز نشدن دوربین همان زیر دکمهٔ دوربین نشان داده می‌شود',
        (tester) async {
      var attempt = 0;
      await tester.pumpWidget(_host(PosDeviceReportSheet(
        status: _status(),
        onSubmit: (_) async => null,
        picker: (_) async {
          attempt++;
          if (attempt == 1) {
            throw PlatformException(code: 'camera_access_denied');
          }
          return '/tmp/ok.jpg';
        },
      )));

      await tester.tap(find.byKey(const Key('pos-device-camera')));
      await tester.pump();
      expect(find.byKey(const Key('pos-device-photo-error')), findsOneWidget);
      expect(find.textContaining('دسترسی به دوربین بسته است'), findsOneWidget);

      await tester.tap(find.byKey(const Key('pos-device-gallery')));
      await tester.pump();
      expect(find.byKey(const Key('pos-device-photo-error')), findsNothing);
    });

    testWidgets('خطای گالری در ارسال چندتایی پیام روشن نشان می‌دهد',
        (tester) async {
      await tester.pumpWidget(_host(PosDeviceBatchSheet(
        status: _status(),
        today: today,
        picker: () async =>
            throw PlatformException(code: 'photo_access_denied'),
        onSubmit: (_) async => null,
      )));

      await tester.tap(find.byKey(const Key('pos-batch-pick')));
      await tester.pump();
      expect(find.byKey(const Key('pos-batch-notice')), findsOneWidget);
      expect(find.textContaining('دسترسی به گالری بسته است'), findsOneWidget);
    });
  });

  testWidgets('خواندن خودکار عکس، تاریخ و تعداد نان و خیرات را پر و تأیید ریاضی می‌کند',
      (tester) async {
    PosDeviceSubmission? sent;
    await tester.pumpWidget(_host(PosDeviceReportSheet(
      status: _status(),
      picker: (_) async => '/tmp/azar06.jpg',
      onParsePhoto: (_) async => PosPhotoParseResult(
        reportDate: DateTime(2026, 11, 27),
        breadCount: 793,
        charityRial: 2610000,
        charityToman: 261000,
        totalPaidRial: 79300000,
        bakerPayoutRial: 76690000,
        mathVerified: true,
      ),
      onSubmit: (s) async {
        sent = s;
        return null;
      },
    )));

    await tester.tap(find.byKey(const Key('pos-device-camera')));
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('pos-ocr-verified')), findsOneWidget);
    expect(find.text('تأیید ریاضی شد ✓'), findsOneWidget);
    expect(find.text('793'), findsOneWidget);
    expect(find.text('2610000'), findsOneWidget);

    await tester.ensureVisible(find.byKey(const Key('pos-device-submit')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('pos-device-submit')));
    await tester.pumpAndSettle();

    expect(sent, isNotNull);
    expect(sent!.date, DateTime(2026, 11, 27));
    expect(sent!.breadCount, 793);
    expect(sent!.charityToman, 261000);
  });

  testWidgets('در خطا یا اختلاف ریاضی OCR هشدار نشان می‌دهد و ثبت دستی همچنان باز است',
      (tester) async {
    await tester.pumpWidget(_host(PosDeviceReportSheet(
      status: _status(),
      picker: (_) async => '/tmp/mismatch.jpg',
      onParsePhoto: (_) async => const PosPhotoParseResult(
        breadCount: 793,
        mathVerified: false,
        warning: 'تعداد نان با مبلغ کل همخوانی ندارد؛ عددها را بررسی کنید.',
      ),
      onSubmit: (_) async => null,
    )));

    await tester.tap(find.byKey(const Key('pos-device-gallery')));
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('pos-ocr-warning')), findsOneWidget);
    expect(find.byKey(const Key('pos-ocr-verified')), findsNothing);
    expect(
        find.text('تعداد نان با مبلغ کل همخوانی ندارد؛ عددها را بررسی کنید.'),
        findsOneWidget);

    // خطای شبکه در OCR: پیام راهنما بدون از کار افتادن فرم.
    await tester.pumpWidget(_host(PosDeviceReportSheet(
      status: _status(),
      picker: (_) async => '/tmp/err.jpg',
      onParsePhoto: (_) async => throw Exception('timeout'),
      onSubmit: (_) async => null,
    )));

    await tester.tap(find.byKey(const Key('pos-device-camera')));
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('pos-ocr-warning')), findsOneWidget);
    expect(
        find.text('خواندن خودکار عکس انجام نشد؛ عددها را دستی وارد کنید.'),
        findsOneWidget);
  });

  testWidgets('در ارسال چندتایی هم عکس‌ها خودکار خوانده و پر می‌شوند',
      (tester) async {
    await tester.pumpWidget(_host(PosDeviceBatchSheet(
      status: _status(),
      today: DateTime(2026, 12, 10),
      picker: () async => ['/tmp/azar18.jpg'],
      onParsePhoto: (_) async => PosPhotoParseResult(
        reportDate: DateTime(2026, 12, 9),
        breadCount: 863,
        charityRial: 0,
        charityToman: 0,
        totalPaidRial: 86300000,
        bakerPayoutRial: 86300000,
        mathVerified: true,
      ),
      onSubmit: (_) async => null,
    )));

    await tester.tap(find.byKey(const Key('pos-batch-pick')));
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('pos-batch-ocr-verified-0')), findsOneWidget);
    expect(find.text('863'), findsOneWidget);
  });

  testWidgets('مدیر دکمهٔ ثبت گزارش دستگاه و چندتایی را می‌بیند و اجرا می‌کند',
      (tester) async {
    var singleTapped = false;
    var batchTapped = false;
    final overview = PosDeviceOverview(
      days: [
        PosDeviceDay(
          date: DateTime(2026, 12, 7),
          status: 'missing',
          cardBreadCount: 793,
        ),
      ],
      currency: Currency.rial,
      totalDeviceBread: 0,
      totalBakerPayout: 0,
      lastFiveDaysCharity: 0,
      badDays: 1,
    );

    await tester.pumpWidget(_host(PosDeviceReportView(
      data: overview,
      onPhoto: (_) {},
      onSubmitReport: () => singleTapped = true,
      onSubmitBatch: () => batchTapped = true,
    )));

    expect(find.byKey(const Key('pos-owner-submit')), findsOneWidget);
    expect(find.byKey(const Key('pos-owner-batch')), findsOneWidget);

    await tester.tap(find.byKey(const Key('pos-owner-submit')));
    await tester.tap(find.byKey(const Key('pos-owner-batch')));
    await tester.pump();

    expect(singleTapped, isTrue);
    expect(batchTapped, isTrue);
  });
}
