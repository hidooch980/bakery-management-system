import 'dart:convert';
import 'dart:typed_data';

import 'package:dio/dio.dart';
import 'package:flutter/material.dart';
import 'package:flutter_secure_storage/flutter_secure_storage.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:provider/provider.dart';
import 'package:shared_preferences/shared_preferences.dart';

import 'package:bakery_app/providers/auth_provider.dart';
import 'package:bakery_app/providers/theme_provider.dart';
import 'package:bakery_app/screens/auth/login_screen.dart';
import 'package:bakery_app/services/api_client.dart';
import 'package:bakery_app/services/bakery_api.dart';
import 'package:bakery_app/services/biometric_service.dart';
import 'package:bakery_app/theme/app_theme.dart';

class _FakeBiometrics extends BiometricService {
  _FakeBiometrics({this.ready = false, this.enabled = false});

  final bool ready;
  final bool enabled;

  @override
  Future<BiometricAvailability> availability() async =>
      ready ? BiometricAvailability.ready : BiometricAvailability.unsupported;

  @override
  Future<bool> isEnabled() async => enabled;

  @override
  Future<String> enrolledLabel() async => 'اثر انگشت';

  @override
  Future<String?> savedLogin() async => null;

  @override
  Future<({String login, String password})?> authenticate({String reason = ''}) async => null;
}

class _StubAdapter implements HttpClientAdapter {
  _StubAdapter(this.handler);

  final ({int status, Map<String, dynamic> body}) Function(
      RequestOptions options) handler;

  @override
  Future<ResponseBody> fetch(
    RequestOptions options,
    Stream<Uint8List>? requestStream,
    Future<void>? cancelFuture,
  ) async {
    final res = handler(options);
    return ResponseBody.fromString(
      jsonEncode(res.body),
      res.status,
      headers: {
        Headers.contentTypeHeader: ['application/json'],
      },
    );
  }

  @override
  void close({bool force = false}) {}
}

void main() {
  setUp(() {
    SharedPreferences.setMockInitialValues({});
    FlutterSecureStorage.setMockInitialValues({});
  });

  Future<AuthProvider> pumpLogin(
    WidgetTester tester, {
    required _StubAdapter adapter,
    _FakeBiometrics? biometrics,
  }) async {
    final client = ApiClient(baseUrl: 'http://server.test/api/v1')
      ..transport = adapter;
    final auth = AuthProvider(
      BakeryApi(client),
      biometrics: biometrics ?? _FakeBiometrics(),
    );

    await tester.pumpWidget(
      MultiProvider(
        providers: [
          ChangeNotifierProvider<AuthProvider>.value(value: auth),
          ChangeNotifierProvider<ThemeProvider>(create: (_) => ThemeProvider()),
        ],
        child: MaterialApp(
          theme: AppTheme.dark(),
          builder: (context, child) => Directionality(
            textDirection: TextDirection.rtl,
            child: child!,
          ),
          home: const LoginScreen(),
        ),
      ),
    );
    await tester.pumpAndSettle();
    return auth;
  }

  testWidgets('صفحهٔ ورود دو تب کد بله و رمز عبور و هشدار دستگاه جدید را نشان می‌دهد',
      (tester) async {
    await pumpLogin(
      tester,
      adapter: _StubAdapter((_) => (status: 200, body: {'success': true})),
    );

    expect(find.text('خبازی ملازهی'), findsOneWidget);
    expect(find.text('ورود مدیر و کارکنان'), findsOneWidget);
    expect(find.text('کد بله'), findsOneWidget);
    expect(find.text('رمز عبور'), findsOneWidget);
    expect(find.text('ارسال کد به بله'), findsOneWidget);
    expect(find.text('هشدار ورود از دستگاه جدید در بله فعال است'), findsOneWidget);
  });

  testWidgets('درخواست و تأیید کد ۶ رقمی بله کاربر را وارد می‌کند',
      (tester) async {
    final auth = await pumpLogin(
      tester,
      adapter: _StubAdapter((options) {
        if (options.path.endsWith('/auth/otp/request')) {
          return (
            status: 200,
            body: {
              'success': true,
              'message': 'کد ۶ رقمی در بله ارسال شد.',
              'data': {'resend_after_seconds': 60},
            },
          );
        }
        return (
          status: 200,
          body: {
            'success': true,
            'message': 'ورود موفقیت‌آمیز بود.',
            'data': {
              'token': 'tok-123',
              'user': {
                'id': 1,
                'name': 'مدیر خبازی',
                'phone': '09151234567',
                'is_active': true,
                'roles': ['admin'],
                'permissions': [],
              },
            },
          },
        );
      }),
    );

    await tester.enterText(
      find.byKey(const Key('otp_phone_field')),
      '09151234567',
    );
    await tester.tap(find.byKey(const Key('send_otp_button')));
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('otp_code_field')), findsOneWidget);
    expect(find.text('کد ۶ رقمی در بله ارسال شد.'), findsOneWidget);

    await tester.enterText(find.byKey(const Key('otp_code_field')), '123456');
    await tester.tap(find.byKey(const Key('verify_otp_button')));
    await tester.pumpAndSettle();

    expect(auth.status, AuthStatus.authenticated);
    expect(auth.user?.name, 'مدیر خبازی');
  });

  testWidgets('رمز اشتباه کارت خطا با تعداد تلاش‌های باقی‌مانده را نمایش می‌دهد',
      (tester) async {
    await pumpLogin(
      tester,
      adapter: _StubAdapter((_) => (
            status: 422,
            body: {
              'success': false,
              'message': 'اطلاعات ورود نادرست است.',
              'remaining_attempts': 3,
              'remaining_attempts_message': '۳ تلاش باقی‌مانده تا قفل ۱۰ دقیقه‌ای',
            },
          )),
    );

    await tester.tap(find.byKey(const Key('mode_password')));
    await tester.pumpAndSettle();

    expect(find.text('فراموشی رمز؟ (ارسال کد به بله)'), findsOneWidget);

    await tester.enterText(
      find.byKey(const Key('password_login_field')),
      '09151234567',
    );
    await tester.enterText(
      find.byKey(const Key('password_secret_field')),
      'wrong-pass',
    );
    await tester.tap(find.byKey(const Key('password_submit_button')));
    await tester.pumpAndSettle();

    expect(find.byKey(const Key('auth_error_card')), findsOneWidget);
    expect(find.text('اطلاعات ورود نادرست است.'), findsOneWidget);
    expect(find.text('۳ تلاش باقی‌مانده تا قفل ۱۰ دقیقه‌ای'), findsOneWidget);
  });

  testWidgets('دکمهٔ ورود با اثر انگشت وقتی بیومتریک فعال باشد نمایش داده می‌شود',
      (tester) async {
    await pumpLogin(
      tester,
      adapter: _StubAdapter((_) => (status: 200, body: {'success': true})),
      biometrics: _FakeBiometrics(ready: true, enabled: true),
    );

    expect(find.text('ورود با اثر انگشت'), findsOneWidget);
  });
}
