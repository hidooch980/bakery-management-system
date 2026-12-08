import 'package:bakery_app/screens/admin/records/record_edit_screen.dart';
import 'package:bakery_app/screens/admin/records/records_screens.dart';
import 'package:bakery_app/services/api_client.dart';
import 'package:bakery_app/services/bakery_api.dart';
import 'package:flutter/material.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';

/// «ویرایش سوابق»: دلیل الزامی، پیش‌نمایش پیش از ذخیره، تأیید جدای
/// ماه گذشته، و حذف فقط با دلیل و تیک تأیید.
class _Api extends BakeryApi {
  _Api() : super(ApiClient(baseUrl: 'https://server.test/api/v1'));

  final saves = <Map<String, dynamic>>[];
  final deletes = <Map<String, dynamic>>[];
  bool pastMonth = false;

  @override
  Future<Map<String, dynamic>> recordForm(String type, int id) async => {
        'type': {'key': 'expense', 'label': 'هزینه‌ها', 'dated': true},
        'record': {
          'id': id,
          'title': 'گازوئیل',
          'subtitle': 'سوخت',
          'edited': false,
          'past_month': pastMonth,
          'lock': null,
        },
        'fields': [
          {
            'key': 'title',
            'label': 'عنوان',
            'type': 'text',
            'value': 'گازوئیل',
            'display': 'گازوئیل',
          },
          {
            'key': 'amount',
            'label': 'مبلغ',
            'type': 'money',
            'value': 2000000,
            'display': '۲٬۰۰۰٬۰۰۰ ریال',
            'suffix': 'ریال',
          },
        ],
        'updated_at': '2026-12-08 10:00:00',
        'delete_warning': 'مبلغ به حساب برمی‌گردد.',
        'delete_block': null,
      };

  Map<String, dynamic> _result(Map<String, dynamic> body) => {
        'preview': body['preview'] == true,
        'reason': body['edit_reason'],
        'changes': [
          {
            'event': 'updated',
            'event_label': 'ویرایش',
            'section': 'هزینه‌ها',
            'subject': 'گازوئیل',
            'user_name': 'مدیر',
            'at': '۱۴۰۵/۰۹/۱۷',
            'reason': body['edit_reason'],
            'rows': [
              {'key': 'amount', 'label': 'مبلغ', 'before': '۲٬۰۰۰٬۰۰۰', 'after': '۱٬۵۰۰٬۰۰۰'}
            ],
          }
        ],
        'effects': ['۵۰۰٬۰۰۰ ریال به موجودی «حساب اصلی» اضافه می‌شود'],
        'past_months': pastMonth ? ['آبان ۱۴۰۵'] : [],
        'needs_past_confirmation': pastMonth,
      };

  @override
  Future<Map<String, dynamic>> saveRecord(
      String type, int id, Map<String, dynamic> body) async {
    saves.add(body);
    return _result(body);
  }

  @override
  Future<Map<String, dynamic>> deleteRecord(
      String type, int id, Map<String, dynamic> body) async {
    deletes.add(body);
    return _result(body);
  }

  @override
  Future<Map<String, dynamic>> recordList(String type,
          {String? month, int page = 1}) async =>
      {
        'type': {'key': type, 'label': 'فروش', 'dated': true},
        'items': [
          {
            'id': 7,
            'title': 'فروش نقدی ۱۰۰ نان',
            'subtitle': 'فروشنده',
            'amount': '۵۰۰٬۰۰۰ ریال',
            'date': '۱۴۰۵/۰۹/۱۷',
            'edited': true,
            'locked': true,
            'lock': {
              'message': 'این فروش در تسویهٔ فروشنده بسته شده است.',
              'action': {
                'kind': 'reverse',
                'type': 'seller-settlement',
                'id': 3,
                'label': 'ابطال تسویه'
              },
            },
            'editable': false,
            'deletable': false,
            'past_month': false,
          }
        ],
        'has_more': false,
      };
}

void main() {
  setUp(() => FlutterSecureStorage.setMockInitialValues({}));

  Future<void> openEdit(WidgetTester tester, _Api api) async {
    tester.view.physicalSize = const Size(1080, 2400);
    tester.view.devicePixelRatio = 2.5;
    addTearDown(tester.view.reset);
    await tester.pumpWidget(MaterialApp(
        home: Directionality(
            textDirection: TextDirection.rtl,
            child: RecordEditScreen(api: api, type: 'expense', id: 5))));
    await tester.pumpAndSettle();
  }

  testWidgets('بدون دلیل چیزی به سرور نمی‌رود', (tester) async {
    final api = _Api();
    await openEdit(tester, api);

    await tester.enterText(find.byType(TextFormField).at(1), '1500000');
    await tester.pumpAndSettle();
    expect(find.textContaining('قبلاً:'), findsOneWidget);

    await tester.tap(find.textContaining('تغییر و ذخیره'));
    await tester.pumpAndSettle();

    expect(find.textContaining('دلیل را بنویسید'), findsOneWidget);
    expect(api.saves, isEmpty);
  });

  testWidgets('اول پیش‌نمایش و اثر، بعد ذخیرهٔ همان تغییر', (tester) async {
    final api = _Api();
    await openEdit(tester, api);

    await tester.enterText(find.byType(TextFormField).at(1), '1500000');
    await tester.enterText(find.byType(TextFormField).last, 'رقم فاکتور اشتباه بود');
    await tester.pumpAndSettle();
    await tester.tap(find.textContaining('تغییر و ذخیره'));
    await tester.pumpAndSettle();

    expect(api.saves, hasLength(1));
    expect(api.saves.first['preview'], isTrue);
    expect(api.saves.first['values'], {'amount': 1500000});
    expect(api.saves.first['edit_reason'], 'رقم فاکتور اشتباه بود');
    expect(api.saves.first['expected_updated_at'], '2026-12-08 10:00:00');
    expect(find.textContaining('حساب اصلی'), findsOneWidget);

    await tester.tap(find.text('تأیید و ذخیره'));
    await tester.pumpAndSettle();

    expect(api.saves, hasLength(2));
    expect(api.saves.last.containsKey('preview'), isFalse);
    expect(api.saves.last['values'], {'amount': 1500000});
  });

  testWidgets('ماه گذشته تا تیک جدا نخورد ذخیره نمی‌شود', (tester) async {
    final api = _Api()..pastMonth = true;
    await openEdit(tester, api);

    await tester.enterText(find.byType(TextFormField).at(1), '1500000');
    await tester.enterText(find.byType(TextFormField).last, 'اصلاح ماه قبل');
    await tester.pumpAndSettle();
    await tester.tap(find.textContaining('تغییر و ذخیره'));
    await tester.pumpAndSettle();

    final confirm = find.widgetWithText(FilledButton, 'تأیید و ذخیره');
    expect(tester.widget<FilledButton>(confirm).onPressed, isNull);

    await tester.tap(find.text('می‌دانم ماه گذشته عوض می‌شود.'));
    await tester.pumpAndSettle();
    await tester.tap(confirm);
    await tester.pumpAndSettle();

    expect(api.saves.last['confirm_past'], isTrue);
  });

  testWidgets('حذف فقط با دلیل و تیک، و پس از دیدن اثر', (tester) async {
    final api = _Api();
    await tester.pumpWidget(MaterialApp(
        home: Scaffold(
            body: Builder(
                builder: (context) => TextButton(
                    onPressed: () => deleteRecordFlow(context, api,
                        type: 'expense', id: 5, title: 'گازوئیل', label: 'حذف'),
                    child: const Text('باز کردن'))))));
    await tester.tap(find.text('باز کردن'));
    await tester.pumpAndSettle();

    expect(find.textContaining('مبلغ به حساب برمی‌گردد'), findsOneWidget);
    final review = find.widgetWithText(FilledButton, 'بررسی اثر');
    expect(tester.widget<FilledButton>(review).onPressed, isNull);

    await tester.enterText(find.byType(TextField), 'دو بار ثبت شده بود');
    await tester.pumpAndSettle();
    expect(tester.widget<FilledButton>(review).onPressed, isNull);

    await tester.tap(find.byType(CheckboxListTile));
    await tester.pumpAndSettle();
    await tester.tap(review);
    await tester.pumpAndSettle();

    expect(api.deletes.single['preview'], isTrue);
    await tester.tap(find.text('تأیید و حذف'));
    await tester.pumpAndSettle();

    expect(api.deletes, hasLength(2));
    expect(api.deletes.last['edit_reason'], 'دو بار ثبت شده بود');
  });

  testWidgets('فروش تسویه‌شده قفل است و راه ابطال تسویه را نشان می‌دهد',
      (tester) async {
    final api = _Api();
    await tester.pumpWidget(MaterialApp(
        home: RecordListScreen(api: api, type: 'sale', title: 'فروش')));
    await tester.pumpAndSettle();

    expect(find.text('ویرایش‌شده'), findsOneWidget);
    expect(find.text('قفل'), findsOneWidget);
    expect(find.byIcon(Icons.edit_outlined), findsNothing);

    await tester.tap(find.text('فروش نقدی ۱۰۰ نان'));
    await tester.pumpAndSettle();

    expect(find.textContaining('تسویهٔ فروشنده بسته شده'), findsOneWidget);
    expect(find.widgetWithText(FilledButton, 'ابطال تسویه'), findsOneWidget);
  });
}
