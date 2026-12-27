import 'dart:async';
import 'dart:ui';
import 'package:flutter/material.dart';
import 'package:flutter/services.dart';
import 'services/error_log.dart';
import 'package:flutter_localizations/flutter_localizations.dart';
import 'package:provider/provider.dart';

import 'models/user.dart';
import 'providers/auth_provider.dart';
import 'providers/theme_provider.dart';
import 'screens/auth/login_screen.dart';
import 'screens/chane/chane_home_screen.dart';
import 'screens/dough/dough_home_screen.dart';
import 'screens/seller/seller_home_screen.dart';
import 'screens/admin/admin_home_screen.dart';
import 'screens/shater/shater_home_screen.dart';
import 'services/api_client.dart';
import 'services/app_version.dart';
import 'services/device_os.dart';
import 'services/bakery_api.dart';
import 'services/connection_status.dart';
import 'services/server_directory.dart';
import 'theme/app_theme.dart';
import 'widgets/update_prompt.dart';

void main() async {
  WidgetsFlutterBinding.ensureInitialized();

  // A widget that throws while building is drawn, in a release build, as a
  // plain grey rectangle: no message, no hint, and nothing in any log the
  // shop can reach. The owner sent a photograph of one half a screen tall
  // and it took a round of questions to find out which section it even
  // was — and it was one bad cast in one section, on a page whose other
  // figures were all correct.
  //
  // A failure that says nothing costs more than the failure. This one
  // names the section and stays small, so the page around it still reads
  // and whoever sees it can say what it said.
  // Everything that goes wrong, kept where a person can read it. Framework
  // errors still print to the console, which on a handset in a shop is
  // nobody; this is the copy the owner can actually reach.
  final previous = FlutterError.onError;

  FlutterError.onError = (details) {
    ErrorLog.record(details.exception,
        stack: details.stack, where: details.library);
    previous?.call(details);
  };

  // The other half. An error thrown outside a build — a future nobody
  // awaited, a callback — reached nothing at all before this.
  PlatformDispatcher.instance.onError = (error, stack) {
    ErrorLog.record(error, stack: stack, where: 'خارج از رسم صفحه');

    return true;
  };

  ErrorWidget.builder = (details) {
    ErrorLog.record(details.exception,
        stack: details.stack, where: 'هنگام رسم صفحه');

    return Padding(
      padding: const EdgeInsets.all(16),
      child: Text(
        'این بخش نمایش داده نشد.\n${details.exception}',
        textAlign: TextAlign.center,
        textDirection: TextDirection.rtl,
        // A colour, because this draws outside any theme: the widget
        // it replaces is the one that failed, so there is no inherited
        // style to fall back on and an uncoloured one can come out
        // invisible on the dark screen the shop actually uses.
        style: const TextStyle(fontSize: 12, color: Color(0xFFB00020)),
      ),
    );
  };

  // Off the request path, once, so the version header costs nothing per
  // call and a platform channel that does not answer cannot hold up a
  // request. Not awaited: sign-in must not wait on a diagnostic.
  unawaited(AppVersion.warmUp());
  unawaited(DeviceOs.warmUp());

  final client = ApiClient();

  // Where the backend lives is published in the repository rather than
  // baked into the build, so moving the server does not strand every
  // phone that already has the app. The lookup never throws and falls
  // back to the last address that worked.
  client.useBaseUrl(await ServerDirectory().resolve());

  runApp(BakeryApp(api: BakeryApi(client), client: client));
}

class BakeryApp extends StatelessWidget {
  const BakeryApp({super.key, required this.api, required this.client});

  final BakeryApi api;

  final ApiClient client;

  @override
  Widget build(BuildContext context) {
    return MultiProvider(
      providers: [
        Provider<BakeryApi>.value(value: api),
        ChangeNotifierProvider(create: (_) => AuthProvider(api)..bootstrap()),
        ChangeNotifierProvider(create: (_) => ThemeProvider()..load()),
        // Whether the backend answers — asked once at startup and then on
        // every change in the radio, so every screen reads one truth.
        //
        // Coming back online is also when the cache is refilled, so the
        // next outage has something to show. The two are wired together
        // here rather than inside either: connectivity does not know who
        // is signed in, and the session does not watch the radio.
        ChangeNotifierProxyProvider<AuthProvider, ConnectionStatus>(
          create: (_) => ConnectionStatus(client)..start(),
          update: (_, auth, connection) =>
              connection!..onOnline = auth.warmCache,
        ),
      ],
      child: Consumer<ThemeProvider>(
        builder: (context, theme, _) => MaterialApp(
          title: 'مدیریت نانوایی',
          debugShowCheckedModeBanner: false,
          themeMode: theme.mode,
          theme: AppTheme.light(),
          darkTheme: AppTheme.dark(),
          locale: const Locale('fa'),
          supportedLocales: const [Locale('fa'), Locale('en')],
          localizationsDelegates: const [
            GlobalMaterialLocalizations.delegate,
            GlobalWidgetsLocalizations.delegate,
            GlobalCupertinoLocalizations.delegate,
          ],
          // The whole UI is Persian, so force RTL regardless of device locale.
          builder: (context, child) => Directionality(
            textDirection: TextDirection.rtl,
            child: MediaQuery(
              data: MediaQuery.of(context).copyWith(
                textScaler: TextScaler.linear(theme.textScale),
              ),
              child: child ?? const SizedBox.shrink(),
            ),
          ),
          home: AppGate(api: api),
        ),
      ),
    );
  }
}

/// Sends the signed-in user to the screen that matches their role, and
/// everyone else to the login screen.
class AppGate extends StatefulWidget {
  const AppGate({super.key, required this.api});

  final BakeryApi api;

  @override
  State<AppGate> createState() => _AppGateState();
}

class _AppGateState extends State<AppGate> {
  static const _shortcutChannel = MethodChannel('bakery/shortcut');
  String? _shortcut;

  @override
  void initState() {
    super.initState();
    // میانبر صفحهٔ اصلی (فروش/چانه): هنگام باز شدن اولیه و هنگام onNewIntent.
    _shortcutChannel.setMethodCallHandler((call) async {
      if (call.method == 'onShortcut' && call.arguments is String) {
        final next = call.arguments as String;
        if (mounted && next.isNotEmpty) {
          setState(() => _shortcut = next);
        }
      }
    });
    _shortcutChannel.invokeMethod<String>('getShortcut').then((value) {
      if (mounted && value != null) setState(() => _shortcut = value);
    }).catchError((_) => null);
  }

  @override
  void dispose() {
    _shortcutChannel.setMethodCallHandler(null);
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final api = widget.api;
    final auth = context.watch<AuthProvider>();

    return AnimatedSwitcher(
      duration: const Duration(milliseconds: 350),
      child: switch (auth.status) {
        AuthStatus.unknown => const _SplashScreen(),
        AuthStatus.unauthenticated => const LoginScreen(),
        // Signed in and on their own screen is the one moment the user is
        // certain to reach, so it is where a waiting update is mentioned.
        AuthStatus.authenticated => UpdatePrompt(
            child: switch (auth.user?.role) {
              UserRole.admin => AdminHomeScreen(
                  api: api, initialTab: _shortcut == 'chane' ? 1 : 0),
              UserRole.doughMaker => DoughHomeScreen(api: api),
              UserRole.chaneGir => ChaneHomeScreen(api: api),
              UserRole.shater => ShaterHomeScreen(api: api),
              UserRole.seller => SellerHomeScreen(
                  api: api, initialTab: _shortcut == 'sale' ? 1 : 0),
              _ => const _UnknownRoleScreen(),
            },
          ),
      },
    );
  }
}

class _SplashScreen extends StatelessWidget {
  const _SplashScreen();

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;

    return Scaffold(
      body: Center(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            Container(
              width: 92,
              height: 92,
              decoration: BoxDecoration(
                gradient: const LinearGradient(
                  colors: [AppColors.emberHot, AppColors.emberWarm],
                  begin: Alignment.topLeft,
                  end: Alignment.bottomRight,
                ),
                borderRadius: BorderRadius.circular(Corner.sheet),
              ),
              child: const Icon(Icons.bakery_dining_rounded,
                  size: IconSize.emptyLarge, color: AppColors.onSignal),
            ),
            const SizedBox(height: 28),
            Text(
              'سیستم مدیریت نانوایی',
              style: Theme.of(context)
                  .textTheme
                  .titleLarge
                  ?.copyWith(fontWeight: FontWeight.w800),
            ),
            const SizedBox(height: 24),
            SizedBox(
              width: 28,
              height: 28,
              child: CircularProgressIndicator(
                  strokeWidth: 3, color: scheme.primary),
            ),
          ],
        ),
      ),
    );
  }
}

/// Shown when the account has no recognised role — the admin must fix it.
class _UnknownRoleScreen extends StatelessWidget {
  const _UnknownRoleScreen();

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      body: SafeArea(
        child: Padding(
          padding: const EdgeInsets.all(32),
          child: Column(
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              Icon(Icons.help_outline_rounded,
                  size: IconSize.hero,
                  color: Theme.of(context).colorScheme.error),
              const SizedBox(height: 20),
              Text(
                'نقشی برای حساب شما تعریف نشده است',
                textAlign: TextAlign.center,
                style: Theme.of(context)
                    .textTheme
                    .titleMedium
                    ?.copyWith(fontWeight: FontWeight.w700),
              ),
              const SizedBox(height: 10),
              const Text(
                'لطفاً با مدیر سیستم تماس بگیرید.',
                textAlign: TextAlign.center,
              ),
              const SizedBox(height: 28),
              OutlinedButton.icon(
                onPressed: () => context.read<AuthProvider>().logout(),
                icon: const Icon(Icons.logout_rounded),
                label: const Text('خروج از حساب'),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
