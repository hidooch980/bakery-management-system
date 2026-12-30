import 'package:bakery_app/models/quota_and_advance.dart';
import 'package:bakery_app/screens/admin/diesel_section.dart';
import 'package:bakery_app/screens/admin/flour_diesel_report_screen.dart';
import 'package:bakery_app/services/api_client.dart';
import 'package:bakery_app/services/bakery_api.dart';
import 'package:bakery_app/models/delivery.dart' show faNumber;
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

class _Api extends BakeryApi {
  _Api() : super(ApiClient(baseUrl: 'https://server.test/api/v1'));
  final queries = <Map<String, dynamic>>[];

  @override
  Future<({DieselQuota? quota, List<DieselDelivery> deliveries})>
      dieselQuota() async => (
            quota: const DieselQuota(
              monthLabel: 'دی ۱۴۰۵',
              totalLitres: 2415,
              deliveredLitres: 880,
              remainingLitres: 3142,
              usedPercent: 22,
              isOverdrawn: false,
              consumedLitres: 420,
              bagsBaked: 60,
              inTankLitres: 0,
              isTankEmpty: true,
              litresPerBag: 7,
              derivationLabel: '345 کیسه × 7 لیتر',
              openingQuotaLitres: 1607,
              openingTankLitres: 0,
              openingTankNeedsCalibration: true,
              tankNeedsCalibration: true,
              tankDaysLeft: 0,
              deliveryMonthCount: 6,
              deliveryMonthLitres: 1090,
              deliveryMonthAvgPrice: 3000,
            ),
            deliveries: const [
              DieselDelivery(
                id: 1,
                litres: 140,
                amountFormatted: '3,000 ریال',
                wasPaidFor: true,
                receivedOnLabel: '1405/10/08',
              ),
            ],
          );

  @override
  Future<Map<String, dynamic>> flourDieselReport(
      [Map<String, dynamic> query = const {'kind': 'month'}]) async {
    queries.add(query);
    return {
      'flour': {'stock_bags': 42, 'stock_kg': 1680, 'today_bags': 8, 'today_kg': 320, 'month_bags': 60, 'month_kg': 2400},
      'diesel': {
        'tank_litres': 0, 'tank_needs_calibration': true,
        'today_litres': 56, 'month_litres': 420,
        'quota_remaining_litres': 3142,
        'delivery_month_litres': 1090, 'delivery_month_count': 6,
        'delivery_month_avg_price': 3000,
      },
      'alerts': [
        {'text': 'ماندهٔ باک با ثبت‌ها نمی‌خواند؛ سطح واقعی باک را ثبت کنید.'}
      ],
      'series_7_days': <dynamic>[],
      'period': {
        'kind': query['kind'], 'label': 'دی ۱۴۰۵',
        'flour_bags': 60, 'flour_kg': 2400,
        'flour_in_bags': 20, 'flour_in_kg': 800,
        'bread': 51000, 'diesel_litres': 420,
        'diesel_delivered_litres': 1090, 'diesel_deliveries_count': 6,
        'diesel_avg_price_per_litre': 3000,
      },
    };
  }
}

void main() {
  test('عدد فارسی با جداکننده هزارگان', () {
    expect(faNumber(3142, decimals: 0), '۳،۱۴۲');
    expect(faNumber(1049.5, decimals: 1), '۱،۰۴۹٫۵');
  });

  testWidgets('سهمیه و باک جدا، باک منفی نیست و دکمه سهمیه آرد نیست',
      (tester) async {
    await tester.binding.setSurfaceSize(const Size(390, 2400));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    await tester.pumpWidget(MaterialApp(
        home: Scaffold(
            body: SingleChildScrollView(child: DieselSection(api: _Api())))));
    await tester.pumpAndSettle();

    expect(find.text('سهمیه — قابل دریافت از انبار سوخت'), findsOneWidget);
    expect(find.text('باک — سوخت داخل نانوایی'), findsOneWidget);
    expect(find.text('۳،۱۴۲ لیتر'), findsWidgets);
    expect(find.text('نامشخص — سطح واقعی ثبت شود'), findsOneWidget);
    expect(find.textContaining('1049'), findsNothing);
    expect(find.textContaining('۱۰۴۹'), findsNothing);
    expect(find.text('ثبت سهمیه آرد'), findsNothing);
    expect(find.textContaining('جمع تحویل ماه'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });

  testWidgets('گزارش دوره‌ای امروز و این ماه را از سرور می‌خواهد',
      (tester) async {
    await tester.binding.setSurfaceSize(const Size(390, 2400));
    addTearDown(() => tester.binding.setSurfaceSize(null));
    final api = _Api();
    await tester.pumpWidget(
        MaterialApp(home: FlourDieselReportScreen(api: api)));
    await tester.pumpAndSettle();
    expect(api.queries.last['kind'], 'month');
    expect(find.textContaining('دورهٔ انتخابی'), findsOneWidget);

    await tester.tap(find.text('امروز'));
    await tester.pumpAndSettle();
    expect(api.queries.last['kind'], 'day');
    expect(find.text('بازه انتخابی'), findsOneWidget);
    expect(tester.takeException(), isNull);
  });
}
