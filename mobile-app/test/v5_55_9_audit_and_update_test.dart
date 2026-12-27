import 'dart:async';
import 'dart:io';
import 'dart:typed_data';

import 'package:bakery_app/models/bank_account.dart';
import 'package:bakery_app/models/owner_home.dart';
import 'package:bakery_app/models/purchase.dart';
import 'package:bakery_app/screens/admin/bank_sms/bank_sms_screens.dart';
import 'package:bakery_app/screens/admin/financial_payment_sheet.dart';
import 'package:bakery_app/screens/admin/owner_home_tab.dart';
import 'package:bakery_app/screens/admin/supplier_debts_section.dart';
import 'package:bakery_app/services/api_client.dart';
import 'package:bakery_app/services/apk_download_manager.dart';
import 'package:bakery_app/services/bakery_api.dart';
import 'package:bakery_app/services/update_service.dart';
import 'package:bakery_app/utils/formatters.dart';
import 'package:crypto/crypto.dart';
import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:open_filex/open_filex.dart';

class _FakeApkDownloader implements ApkDownloader {
  _FakeApkDownloader({required this.dir, required this.apkBytes});

  final Directory dir;
  final List<int> apkBytes;
  int _queries = 0;
  int startCalls = 0;

  @override
  Future<String?> getDownloadDir() async => dir.path;

  @override
  Future<int> startOrAttach({
    required String url,
    required String fileName,
    required String title,
  }) async {
    startCalls++;
    return 99;
  }

  @override
  Future<ApkDownloadSnapshot> query(int downloadId) async {
    _queries++;
    final file = File('${dir.path}/bakery-5.55.9.apk');
    if (_queries == 1) {
      return ApkDownloadSnapshot(
        status: ApkDownloadStatus.running,
        bytesDownloaded: apkBytes.length ~/ 2,
        bytesTotal: apkBytes.length,
        filePath: file.path,
      );
    }
    if (_queries == 2) {
      // شبیه‌سازی مکث موقت هنگام قفل شدن صفحه یا تغییر شبکه
      return ApkDownloadSnapshot(
        status: ApkDownloadStatus.paused,
        bytesDownloaded: apkBytes.length ~/ 2,
        bytesTotal: apkBytes.length,
        filePath: file.path,
      );
    }
    await file.writeAsBytes(apkBytes);
    return ApkDownloadSnapshot(
      status: ApkDownloadStatus.successful,
      bytesDownloaded: apkBytes.length,
      bytesTotal: apkBytes.length,
      filePath: file.path,
    );
  }

  @override
  Future<void> cancel(int downloadId) async {}
}

class _ResumableAdapter implements HttpClientAdapter {
  _ResumableAdapter(this.payload);

  final Uint8List payload;
  final List<String?> receivedRanges = [];
  int _calls = 0;

  @override
  Future<ResponseBody> fetch(
    RequestOptions options,
    Stream<Uint8List>? requestStream,
    Future<void>? cancelFuture,
  ) async {
    _calls++;
    final range = options.headers['Range']?.toString();
    receivedRanges.add(range);

    if (_calls == 1) {
      // ارسال نیمهٔ اول و سپس قطع شدن اتصال
      final half = payload.length ~/ 2;
      final controller = StreamController<Uint8List>();
      controller.add(Uint8List.sublistView(payload, 0, half));
      controller.addError(
        DioException.connectionError(
          requestOptions: options,
          reason: 'screen locked socket drop',
        ),
      );
      unawaited(controller.close());
      return ResponseBody(
        controller.stream,
        200,
        headers: {
          Headers.contentLengthHeader: ['${payload.length}'],
        },
      );
    }

    // پاسخ 206 با باقی‌ماندهٔ فایل از بایت درخواست‌شده
    final match = RegExp(r'bytes=(\d+)-').firstMatch(range ?? '');
    final start = match != null ? int.parse(match.group(1)!) : 0;
    final rest = Uint8List.sublistView(payload, start);
    return ResponseBody.fromBytes(
      rest,
      206,
      headers: {
        Headers.contentLengthHeader: ['${rest.length}'],
      },
    );
  }

  @override
  void close({bool force = false}) {}
}

class _SupplierApi extends BakeryApi {
  _SupplierApi() : super(ApiClient());

  double? lastAmount;
  double? lastBankFee;

  @override
  Future<({List<SupplierBalance> suppliers, String totalOwedFormatted})>
      supplierBalances() async => (
            suppliers: const [
              SupplierBalance(
                id: 1,
                name: 'آسیاب نمونه',
                balance: 10000000,
                balanceFormatted: '۱۰٬۰۰۰٬۰۰۰ تومان',
                invoices: 2,
                unpaidInvoices: 1,
              ),
            ],
            totalOwedFormatted: '۱۰٬۰۰۰٬۰۰۰ تومان',
          );

  @override
  Future<void> paySupplier({
    required int supplierId,
    required double amount,
    int? purchaseId,
    int? bankAccountId,
    bool paidInCash = false,
    String? note,
    String? attemptKey,
    double? bankFee,
  }) async {
    lastAmount = amount;
    lastBankFee = bankFee;
  }
}

class _RejectHomeApi extends BakeryApi {
  _RejectHomeApi() : super(ApiClient());

  @override
  Future<OwnerHome> ownerHome() async => OwnerHome(
        title: 'خانه مدیر',
        todayLabel: 'امروز',
        date: 'یکشنبه ۳۰ آذر',
        figures: const [
          OwnerFigure(key: 'profit', label: 'سود این ماه', amount: 0),
        ],
        path: const OwnerPath(hasData: false, sentence: [], steps: []),
        tasks: const [],
        emptyTasks: 'امروز کاری لازم نیست',
        currency: Currency.rial,
        staffRequests: OwnerStaffRequests(
          total: 1,
          items: [
            OwnerStaffRequest.fromJson({
              'type': 'salary_payment',
              'type_label': 'دستمزد',
              'id': 42,
              'title': 'رضا شاطر',
              'amount_label': 'آذر ۱۴۰۵',
              'subtitle': 'درخواست پرداخت حقوق دوره',
              'primary_action_label': 'پرداخت حقوق',
            }),
          ],
        ),
      );
}

void main() {
  test('دسته‌های کارمزد بانکی و برداشت مالک در پیامک بانکی موجودند', () {
    expect(expenseCategories['bank_fee'], 'کارمزد بانکی');
    expect(expenseCategories['owner_drawing'], 'برداشت مالک');
  });

  test('تشخیص واحد پول و فیلد is_cash_box در BankAccount', () {
    expect(Currency.fromLabel('۱۰٬۰۰۰ تومان'), Currency.toman);
    expect(Currency.fromLabel('۱۰٬۰۰۰ ریال'), Currency.rial);
    final acc = BankAccount.fromJson({
      'id': 2,
      'title': 'صندوق نقد',
      'balance': 0,
      'balance_formatted': '۰ ریال',
      'is_cash_box': true,
    });
    expect(acc.isCashBox, isTrue);
  });

  testWidgets('کادر کارمزد بانکی هنگام انتخاب صندوق نقد مخفی می‌شود', (tester) async {
    final accounts = [
      const BankAccount(
        id: 1,
        title: 'حساب سپه',
        balance: 500000,
        balanceFormatted: '۵۰۰٬۰۰۰ تومان',
        isDefault: true,
        isCashBox: false,
      ),
      const BankAccount(
        id: 2,
        title: 'صندوق نقد',
        balance: 100000,
        balanceFormatted: '۱۰۰٬۰۰۰ تومان',
        isCashBox: true,
      ),
    ];

    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(
          body: FinancialPaymentSheet(
            api: BakeryApi(ApiClient()),
            title: 'پرداخت مساعده',
            accounts: accounts,
            employeeId: 5,
          ),
        ),
      ),
    );

    // ابتدا حساب بانکی انتخاب است -> فیلد کارمزد با واحد تومان دیده می‌شود
    expect(find.byKey(const Key('bank-fee-field')), findsOneWidget);
    expect(find.text('تومان'), findsOneWidget);

    // انتخاب صندوق نقد -> فیلد کارمزد پنهان می‌شود
    await tester.tap(find.byType(DropdownButtonFormField<int>));
    await tester.pumpAndSettle();
    await tester.tap(find.text('صندوق نقد').last);
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('bank-fee-field')), findsNothing);
  });

  testWidgets('فرم پرداخت تأمین‌کننده ارقام فارسی را می‌پذیرد و ارسال می‌کند', (tester) async {
    final api = _SupplierApi();
    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(body: SupplierDebtsSection(api: api)),
      ),
    );
    await tester.pumpAndSettle();

    await tester.tap(find.byIcon(Icons.payments_rounded));
    await tester.pumpAndSettle();

    final fields = find.byType(TextField);
    await tester.enterText(fields.at(0), '۵۰۰۰۰۰۰');
    await tester.enterText(find.byKey(const Key('bank-fee-field')), '۱۲۰۰۰');
    await tester.pump();

    await tester.tap(find.text('ثبت پرداخت').last);
    await tester.pumpAndSettle();

    expect(api.lastAmount, 5000000);
    expect(api.lastBankFee, 12000);
  });

  testWidgets('رد درخواست در خانه مدیر کمتر از ۳ حرف را غیرفعال نگه می‌دارد', (tester) async {
    final api = _RejectHomeApi();
    await tester.pumpWidget(
      MaterialApp(
        home: Scaffold(body: OwnerHomeTab(api: api)),
      ),
    );
    await tester.pumpAndSettle();

    await tester.ensureVisible(find.text('رد'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('رد'));
    await tester.pumpAndSettle();

    // ۲ حرف («نه») باید دکمه ثبت رد را غیرفعال نگه دارد
    await tester.enterText(find.byType(TextField), 'نه');
    await tester.pump();
    final btnShort = tester.widget<FilledButton>(
      find.widgetWithText(FilledButton, 'ثبت رد'),
    );
    expect(btnShort.onPressed, isNull);

    // ۳ حرف یا بیشتر فعال می‌شود
    await tester.enterText(find.byType(TextField), 'مورد تایید نیست');
    await tester.pump();
    final btnOk = tester.widget<FilledButton>(
      find.widgetWithText(FilledButton, 'ثبت رد'),
    );
    expect(btnOk.onPressed, isNotNull);
  });

  test('دانلود سیستمی اندروید (DownloadManager) از مکث قفل صفحه عبور می‌کند و نصب را باز می‌کند', () async {
    final dir = await Directory.systemTemp.createTemp('apk_dm_test_');
    addTearDown(() => dir.delete(recursive: true));

    final apkBytes = <int>[0x50, 0x4b, 3, 4, ...List<int>.filled(256, 7)];
    final digest = sha256.convert(apkBytes).toString();
    final fakeDm = _FakeApkDownloader(dir: dir, apkBytes: apkBytes);
    String? openedPath;
    final progresses = <double>[];

    final service = UpdateService(
      nativeDownloader: fakeDm,
      pollInterval: const Duration(milliseconds: 5),
      canInstallPackages: () async => true,
      openApk: (path) async {
        openedPath = path;
        return OpenResult(type: ResultType.done);
      },
    );

    await service.downloadAndInstall(
      AppUpdate(
        version: '5.55.9',
        downloadUrl: 'https://baker.molido.ir/download/bakery-app-v5.55.9.apk',
        sizeBytes: apkBytes.length,
        sha256: digest,
      ),
      onProgress: progresses.add,
    );

    expect(fakeDm.startCalls, 1);
    expect(openedPath, endsWith('bakery-5.55.9.apk'));
    expect(progresses.last, 1.0);
  });

  test('دانلود HTTP در صورت قطع شدن اتصال با Range از ادامهٔ فایل پی می‌گیرد', () async {
    final dir = await Directory.systemTemp.createTemp('apk_range_test_');
    addTearDown(() => dir.delete(recursive: true));

    final payload = Uint8List.fromList([0x50, 0x4b, 3, 4, ...List<int>.filled(200, 9)]);
    final digest = sha256.convert(payload).toString();
    final adapter = _ResumableAdapter(payload);
    final dio = Dio()..httpClientAdapter = adapter;
    String? openedPath;

    final service = UpdateService(
      dio: dio,
      temporaryDirectory: () async => dir,
      canInstallPackages: () async => true,
      openApk: (path) async {
        openedPath = path;
        return OpenResult(type: ResultType.done);
      },
    );

    await service.downloadAndInstall(
      AppUpdate(
        version: '5.55.9',
        downloadUrl: 'https://baker.molido.ir/download/bakery-app-v5.55.9.apk',
        sizeBytes: payload.length,
        sha256: digest,
      ),
    );

    expect(adapter.receivedRanges.length, 2);
    expect(adapter.receivedRanges[0], isNull);
    expect(adapter.receivedRanges[1], 'bytes=${payload.length ~/ 2}-');
    expect(openedPath, endsWith('bakery-5.55.9.apk'));
  });
}
