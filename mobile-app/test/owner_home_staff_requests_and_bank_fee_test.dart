import 'package:bakery_app/models/owner_home.dart';
import 'package:bakery_app/screens/admin/owner_home_tab.dart';
import 'package:bakery_app/services/api_client.dart';
import 'package:bakery_app/services/bakery_api.dart';
import 'package:bakery_app/utils/formatters.dart';
import 'package:bakery_app/widgets/bank_fee_field.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';

class _FakeApi extends BakeryApi {
  _FakeApi(this._home) : super(ApiClient());

  final OwnerHome _home;
  int? lastApprovedAdvanceId;
  double? lastApprovedBankFee;
  bool approveCalled = false;

  @override
  Future<OwnerHome> ownerHome() async => _home;

  @override
  Future<void> approveAdvanceRequest(int id,
      {int? bankAccountId, String? note, double? bankFee}) async {
    approveCalled = true;
    lastApprovedAdvanceId = id;
    lastApprovedBankFee = bankFee;
  }
}

OwnerHome _sampleHome(List<OwnerStaffRequest> requests) => OwnerHome(
      title: 'خانه مدیر',
      todayLabel: 'امروز',
      date: 'یکشنبه ۳۰ آذر',
      figures: const [
        OwnerFigure(key: 'profit', label: 'سود این ماه', amount: 3440000),
      ],
      path: const OwnerPath(
        hasData: false,
        sentence: [],
        steps: [],
      ),
      tasks: const [],
      emptyTasks: 'امروز کاری لازم نیست',
      currency: Currency.rial,
      staffRequests: OwnerStaffRequests(
        total: requests.length,
        items: requests,
      ),
    );

List<OwnerStaffRequest> _sixRequests() => [
      OwnerStaffRequest.fromJson({
        'type': 'advance',
        'type_label': 'مساعده',
        'id': 1,
        'title': 'رضا شاطر',
        'amount': 5000000,
        'amount_label': '5,000,000 ریال',
        'subtitle': '«برای خرید دارو» · امروز ۰۹:۱۵',
        'primary_action_label': 'تأیید',
      }),
      OwnerStaffRequest.fromJson({
        'type': 'settlement',
        'type_label': 'تسویه',
        'id': 2,
        'title': 'مریم فروشنده',
        'amount': 12400000,
        'amount_label': '12,400,000 ریال',
        'subtitle': 'تحویل نقدی · مانده بعد: ۰ ریال',
        'primary_action_label': 'تأیید',
      }),
      OwnerStaffRequest.fromJson({
        'type': 'salary_payment',
        'type_label': 'دستمزد',
        'id': 3,
        'title': 'علی کارگر',
        'amount_label': 'آذر ۱۴۰۵',
        'subtitle': 'درخواست پرداخت حقوق دوره',
        'primary_action_label': 'پرداخت حقوق',
      }),
      OwnerStaffRequest.fromJson({
        'type': 'penalty',
        'type_label': 'جریمه',
        'id': 4,
        'title': 'مریم ← حسن شاطر',
        'amount': 500000,
        'amount_label': '500,000 ریال',
        'subtitle': 'تأخیر در تحویل نان',
        'primary_action_label': 'تأیید',
      }),
      OwnerStaffRequest.fromJson({
        'type': 'advance',
        'type_label': 'مساعده',
        'id': 5,
        'title': 'سعید خمیرگیر',
        'amount': 2000000,
        'amount_label': '2,000,000 ریال',
        'subtitle': 'امروز ۱۱:۰۰',
        'primary_action_label': 'تأیید',
      }),
      OwnerStaffRequest.fromJson({
        'type': 'penalty',
        'type_label': 'اخطار',
        'id': 6,
        'title': 'مریم ← جواد کارگر',
        'amount_label': 'اخطار',
        'subtitle': 'عدم رعایت ساعت شیفت',
        'primary_action_label': 'تأیید',
      }),
    ];

Widget _wrap(Widget child) => MaterialApp(
      home: Directionality(
        textDirection: TextDirection.rtl,
        child: Scaffold(body: child),
      ),
    );

void main() {
  testWidgets('کارت درخواست‌های کارکنان هر ۴ نوع، حداکثر ۴ مورد و جداکننده فارسی دارد',
      (tester) async {
    tester.view.physicalSize = const Size(500, 1800);
    tester.view.devicePixelRatio = 1.0;
    addTearDown(tester.view.resetPhysicalSize);

    final home = _sampleHome(_sixRequests());
    await tester.pumpWidget(_wrap(OwnerHomeView(home: home, onTask: (_) {})));

    expect(find.byKey(const ValueKey('staff-requests-card')), findsOneWidget);
    // کارت قدیمی تسویه جداگانه نمایش داده نمی‌شود
    expect(find.byKey(const ValueKey('settlement-card')), findsNothing);
    expect(find.text('۶ در انتظار'), findsOneWidget);

    // ۴ نوع اول دیده می‌شوند و رقم فارسی با جداکننده «٬» دارند (نه کامای لاتین)
    expect(find.text('مساعده'), findsOneWidget);
    expect(find.text('تسویه'), findsOneWidget);
    expect(find.text('دستمزد'), findsOneWidget);
    expect(find.text('جریمه'), findsOneWidget);
    expect(find.text('۵٬۰۰۰٬۰۰۰ ریال'), findsOneWidget);
    expect(find.text('۱۲٬۴۰۰٬۰۰۰ ریال'), findsOneWidget);
    expect(find.text('سعید خمیرگیر'), findsNothing);

    // با زدن «مشاهده همه» موارد ۵ و ۶ هم نمایش داده می‌شوند
    await tester.tap(find.byKey(const ValueKey('staff-requests-toggle')));
    await tester.pumpAndSettle();
    expect(find.text('سعید خمیرگیر'), findsOneWidget);
    expect(find.text('مریم ← جواد کارگر'), findsOneWidget);
    expect(find.text('نمایش کمتر'), findsOneWidget);
  });

  testWidgets('تأیید مساعده از خانه با کارمزد بانکی اختیاری مبلغ کارمزد را دقیق می‌فرستد',
      (tester) async {
    tester.view.physicalSize = const Size(500, 1600);
    tester.view.devicePixelRatio = 1.0;
    addTearDown(tester.view.resetPhysicalSize);

    final api = _FakeApi(_sampleHome([_sixRequests().first]));
    await tester.pumpWidget(_wrap(OwnerHomeTab(api: api)));
    await tester.pumpAndSettle();

    // حالت ۱: با وارد کردن کارمزد ۱۰۰٬۰۰۰ ریال
    await tester.tap(find.byKey(const ValueKey('staff-request-approve-advance-1')));
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('bank-fee-field')), findsOneWidget);
    await tester.enterText(find.byKey(const Key('bank-fee-field')), '100000');
    await tester.tap(find.byKey(const ValueKey('advance-approve-submit')));
    await tester.pumpAndSettle();

    expect(api.approveCalled, isTrue);
    expect(api.lastApprovedAdvanceId, 1);
    expect(api.lastApprovedBankFee, 100000);

    // حالت ۲: بدون کارمزد (خالی) => null ارسال می‌شود
    api.approveCalled = false;
    api.lastApprovedBankFee = -1;
    await tester.tap(find.byKey(const ValueKey('staff-request-approve-advance-1')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('advance-approve-submit')));
    await tester.pumpAndSettle();

    expect(api.approveCalled, isTrue);
    expect(api.lastApprovedBankFee, isNull);
  });

  test('تجزیه کارمزد بانکی ارقام فارسی، جداکننده و مقدار خالی/صفر را درست می‌خواند', () {
    expect(BankFeeField.parse(''), isNull);
    expect(BankFeeField.parse('۰'), isNull);
    expect(BankFeeField.parse('0'), isNull);
    expect(BankFeeField.parse('۱۰۰٬۰۰۰'), 100000);
    expect(BankFeeField.parse('50،000'), 50000);
  });
}
