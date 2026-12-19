import 'dart:async';

import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../providers/auth_provider.dart';
import '../../services/biometric_service.dart';
import '../../theme/app_theme.dart';
import '../../utils/formatters.dart';
import '../../widgets/common.dart';
import 'forgot_password_screen.dart';

enum _LoginMode { baleOtp, password }

class LoginScreen extends StatefulWidget {
  const LoginScreen({super.key});

  @override
  State<LoginScreen> createState() => _LoginScreenState();
}

class _LoginScreenState extends State<LoginScreen>
    with SingleTickerProviderStateMixin {
  final _passwordFormKey = GlobalKey<FormState>();
  final _otpFormKey = GlobalKey<FormState>();

  final _phoneController = TextEditingController();
  final _otpCodeController = TextEditingController();
  final _loginController = TextEditingController();
  final _passwordController = TextEditingController();

  _LoginMode _mode = _LoginMode.baleOtp;
  bool _obscure = true;
  bool _remember = false;

  // وضعیت مرحلهٔ کد یک‌بارمصرف بله
  bool _otpSent = false;
  String? _otpNotice;
  int _resendSeconds = 0;
  Timer? _resendTimer;

  // وضعیت بیومتریک
  BiometricAvailability? _availability;
  bool _biometricEnabled = false;
  String _biometricLabel = 'اثر انگشت';

  late final AnimationController _animation = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 550),
  )..forward();

  @override
  void initState() {
    super.initState();
    _prepareBiometrics();
  }

  Future<void> _prepareBiometrics() async {
    final biometrics = context.read<AuthProvider>().biometrics;

    final availability = await biometrics.availability();
    final enabled = await biometrics.isEnabled();
    final label = await biometrics.enrolledLabel();
    final savedLogin = await biometrics.savedLogin();

    if (!mounted) return;

    setState(() {
      _availability = availability;
      _biometricEnabled = enabled;
      _biometricLabel = label;
      if (savedLogin != null && savedLogin.isNotEmpty) {
        _loginController.text = savedLogin;
        _phoneController.text = savedLogin;
      }
    });

    if (enabled && availability == BiometricAvailability.ready) {
      await _unlock();
    }
  }

  Future<void> _unlock() async {
    final auth = context.read<AuthProvider>();
    final ok = await auth.loginWithBiometrics();

    if (!mounted || ok) return;

    final stillEnabled = await auth.biometrics.isEnabled();

    if (!mounted) return;
    setState(() => _biometricEnabled = stillEnabled);
  }

  void _switchMode(_LoginMode mode) {
    if (_mode == mode) return;

    // انتقال شماره بین دو تب تا کاربر دو بار تایپ نکند
    if (mode == _LoginMode.password &&
        _loginController.text.trim().isEmpty &&
        _phoneController.text.trim().isNotEmpty) {
      _loginController.text = _phoneController.text.trim();
    } else if (mode == _LoginMode.baleOtp &&
        _phoneController.text.trim().isEmpty &&
        _loginController.text.trim().isNotEmpty) {
      _phoneController.text = _loginController.text.trim();
    }

    context.read<AuthProvider>().clearError();
    setState(() => _mode = mode);
  }

  void _startResendCountdown(int seconds) {
    _resendTimer?.cancel();
    setState(() => _resendSeconds = seconds);

    if (seconds <= 0) return;

    _resendTimer = Timer.periodic(const Duration(seconds: 1), (timer) {
      if (!mounted) {
        timer.cancel();
        return;
      }
      if (_resendSeconds <= 1) {
        timer.cancel();
        setState(() => _resendSeconds = 0);
      } else {
        setState(() => _resendSeconds--);
      }
    });
  }

  Future<void> _requestBaleOtp() async {
    if (!_otpFormKey.currentState!.validate()) return;

    FocusScope.of(context).unfocus();

    final auth = context.read<AuthProvider>();
    final phone = latinDigits(_phoneController.text.trim());
    final res = await auth.requestBaleOtp(phone);

    if (!mounted) return;

    if (res.ok) {
      setState(() {
        _otpSent = true;
        _otpNotice = res.message;
        _otpCodeController.clear();
      });
      _startResendCountdown(res.resendAfterSeconds);
    }
  }

  Future<void> _verifyBaleOtp() async {
    if (!_otpFormKey.currentState!.validate()) return;

    FocusScope.of(context).unfocus();

    final auth = context.read<AuthProvider>();
    final phone = latinDigits(_phoneController.text.trim());
    final code = latinDigits(_otpCodeController.text.trim());

    await auth.loginWithBaleOtp(phone, code);
  }

  Future<void> _submitPassword() async {
    if (!_passwordFormKey.currentState!.validate()) return;

    FocusScope.of(context).unfocus();

    final auth = context.read<AuthProvider>();
    await auth.login(
      _loginController.text.trim(),
      _passwordController.text,
      rememberForBiometrics: _remember,
    );
  }

  Future<void> _forgotPassword() async {
    final carry = _loginController.text.trim().isNotEmpty
        ? _loginController.text.trim()
        : _phoneController.text.trim();

    final done = await Navigator.push<bool>(
      context,
      MaterialPageRoute(
        builder: (_) => ForgotPasswordScreen(
          api: context.read<AuthProvider>().api,
          phone: carry,
        ),
      ),
    );

    if (done == true && mounted) {
      _passwordController.clear();
      context.read<AuthProvider>().clearError();
    }
  }

  @override
  void dispose() {
    _resendTimer?.cancel();
    _phoneController.dispose();
    _otpCodeController.dispose();
    _loginController.dispose();
    _passwordController.dispose();
    _animation.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final isDark = theme.brightness == Brightness.dark;
    final auth = context.watch<AuthProvider>();
    final busy = auth.busy;
    final accent = AppColors.signalFor(theme.brightness);
    final showBiometricButton =
        _biometricEnabled && _availability == BiometricAvailability.ready;

    return Scaffold(
      body: Container(
        decoration: BoxDecoration(
          gradient: LinearGradient(
            begin: Alignment.topCenter,
            end: Alignment.bottomCenter,
            colors: [
              AppColors.signal.withValues(alpha: isDark ? 0.08 : 0.12),
              scheme.surface.withValues(alpha: 0.0),
            ],
            stops: const [0, 0.36],
          ),
        ),
        child: SafeArea(
          child: Stack(
            children: [
              const Positioned(
                top: 8,
                left: 8,
                child: ThemeToggleButton(),
              ),
              Center(
                child: SingleChildScrollView(
                  padding: const EdgeInsets.symmetric(
                    horizontal: 24,
                    vertical: 28,
                  ),
                  child: ConstrainedBox(
                    constraints: const BoxConstraints(maxWidth: 420),
                    child: FadeTransition(
                      opacity: _animation,
                      child: SlideTransition(
                        position: Tween(
                          begin: const Offset(0, 0.04),
                          end: Offset.zero,
                        ).animate(CurvedAnimation(
                          parent: _animation,
                          curve: Curves.easeOutCubic,
                        )),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.stretch,
                          children: [
                            const _Logo(),
                            const SizedBox(height: 18),
                            Text(
                              'خبازی ملازهی',
                              textAlign: TextAlign.center,
                              style: theme.textTheme.headlineSmall?.copyWith(
                                fontWeight: FontWeight.w900,
                                letterSpacing: -0.3,
                              ),
                            ),
                            const SizedBox(height: 4),
                            Text(
                              'ورود مدیر و کارکنان',
                              textAlign: TextAlign.center,
                              style: theme.textTheme.bodyMedium?.copyWith(
                                color: scheme.onSurfaceVariant,
                              ),
                            ),
                            const SizedBox(height: 22),

                            // سوییچ دوحالته: کد بله | رمز عبور
                            _ModeSwitcher(
                              mode: _mode,
                              onChanged: busy ? null : _switchMode,
                            ),
                            const SizedBox(height: 22),

                            if (_mode == _LoginMode.baleOtp)
                              _buildBaleOtpForm(
                                context,
                                auth: auth,
                                busy: busy,
                                accent: accent,
                              )
                            else
                              _buildPasswordForm(
                                context,
                                auth: auth,
                                busy: busy,
                                accent: accent,
                              ),

                            const SizedBox(height: 22),

                            if (showBiometricButton) ...[
                              SizedBox(
                                height: 52,
                                child: OutlinedButton.icon(
                                  onPressed: busy ? null : _unlock,
                                  style: OutlinedButton.styleFrom(
                                    foregroundColor: accent,
                                    side: BorderSide(
                                      color: AppColors.signal
                                          .withValues(alpha: isDark ? 0.85 : 0.9),
                                      width: 1.4,
                                    ),
                                    shape: RoundedRectangleBorder(
                                      borderRadius: BorderRadius.circular(14),
                                    ),
                                  ),
                                  icon: Icon(
                                    _biometricLabel == 'چهره'
                                        ? Icons.face_rounded
                                        : Icons.fingerprint_rounded,
                                    size: 22,
                                  ),
                                  label: Text(
                                    'ورود با $_biometricLabel',
                                    style: TextStyle(
                                      color: accent,
                                      fontWeight: FontWeight.w700,
                                      fontSize: 15,
                                    ),
                                  ),
                                ),
                              ),
                              const SizedBox(height: 14),
                            ],

                            // نکتهٔ امنیتی پایین صفحه
                            Row(
                              mainAxisAlignment: MainAxisAlignment.center,
                              children: [
                                Icon(
                                  Icons.lock_outline_rounded,
                                  size: 14,
                                  color: isDark
                                      ? AppColors.successDark
                                      : AppColors.success,
                                ),
                                const SizedBox(width: 6),
                                Flexible(
                                  child: Text(
                                    'هشدار ورود از دستگاه جدید در بله فعال است',
                                    textAlign: TextAlign.center,
                                    style: theme.textTheme.bodySmall?.copyWith(
                                      color: isDark
                                          ? AppColors.successDark
                                          : AppColors.success,
                                      fontWeight: FontWeight.w500,
                                    ),
                                  ),
                                ),
                              ],
                            ),
                          ],
                        ),
                      ),
                    ),
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }

  Widget _buildBaleOtpForm(
    BuildContext context, {
    required AuthProvider auth,
    required bool busy,
    required Color accent,
  }) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;

    return Form(
      key: _otpFormKey,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            'شماره موبایل',
            style: theme.textTheme.labelLarge?.copyWith(
              color: scheme.onSurfaceVariant,
            ),
          ),
          const SizedBox(height: 8),
          TextFormField(
            key: const Key('otp_phone_field'),
            controller: _phoneController,
            enabled: !busy && !_otpSent,
            keyboardType: TextInputType.phone,
            textDirection: TextDirection.ltr,
            textAlign: TextAlign.center,
            textInputAction:
                _otpSent ? TextInputAction.next : TextInputAction.done,
            onFieldSubmitted: (_) {
              if (!_otpSent) _requestBaleOtp();
            },
            decoration: InputDecoration(
              hintText: '0915 123 4567',
              prefixIcon: const Icon(Icons.smartphone_rounded),
              enabledBorder: OutlineInputBorder(
                borderRadius: BorderRadius.circular(14),
                borderSide: BorderSide(
                  color: AppColors.signal.withValues(alpha: 0.75),
                ),
              ),
              focusedBorder: OutlineInputBorder(
                borderRadius: BorderRadius.circular(14),
                borderSide: const BorderSide(
                  color: AppColors.signal,
                  width: 1.6,
                ),
              ),
            ),
            validator: (value) {
              final clean = latinDigits((value ?? '').trim());
              if (clean.length < 10) {
                return 'شماره موبایل را کامل وارد کنید';
              }
              return null;
            },
          ),
          if (!_otpSent) ...[
            if (auth.error != null) ...[
              const SizedBox(height: 14),
              _AuthErrorCard(
                message: auth.error!,
                subtitle: auth.errorSubtitle,
              ),
            ],
            const SizedBox(height: 16),
            SizedBox(
              height: 52,
              child: FilledButton(
                key: const Key('send_otp_button'),
                onPressed: busy ? null : _requestBaleOtp,
                style: FilledButton.styleFrom(
                  backgroundColor: AppColors.signal,
                  foregroundColor: AppColors.onSignal,
                  shape: RoundedRectangleBorder(
                    borderRadius: BorderRadius.circular(14),
                  ),
                ),
                child: busy
                    ? const SizedBox(
                        width: 22,
                        height: 22,
                        child: CircularProgressIndicator(
                          strokeWidth: 2.5,
                          color: AppColors.onSignal,
                        ),
                      )
                    : const Text(
                        'ارسال کد به بله',
                        style: TextStyle(
                          fontWeight: FontWeight.w800,
                          fontSize: 15,
                        ),
                      ),
              ),
            ),
            const SizedBox(height: 12),
            Text(
              'کد ۶ رقمی در پیام‌رسان بله برایتان می‌آید',
              textAlign: TextAlign.center,
              style: theme.textTheme.bodySmall?.copyWith(
                color: scheme.onSurfaceVariant,
              ),
            ),
          ] else ...[
            if (_otpNotice != null) ...[
              const SizedBox(height: 12),
              Container(
                padding:
                    const EdgeInsets.symmetric(horizontal: 14, vertical: 10),
                decoration: BoxDecoration(
                  color: AppColors.signal.withValues(alpha: 0.10),
                  borderRadius: BorderRadius.circular(12),
                  border: Border.all(
                    color: AppColors.signal.withValues(alpha: 0.35),
                  ),
                ),
                child: Text(
                  _otpNotice!,
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: scheme.onSurface,
                    height: 1.6,
                  ),
                ),
              ),
            ],
            const SizedBox(height: 14),
            Text(
              'کد ۶ رقمی بله',
              style: theme.textTheme.labelLarge?.copyWith(
                color: scheme.onSurfaceVariant,
              ),
            ),
            const SizedBox(height: 8),
            TextFormField(
              key: const Key('otp_code_field'),
              controller: _otpCodeController,
              enabled: !busy,
              autofocus: true,
              keyboardType: TextInputType.number,
              textDirection: TextDirection.ltr,
              textAlign: TextAlign.center,
              maxLength: 6,
              textInputAction: TextInputAction.done,
              onFieldSubmitted: (_) => _verifyBaleOtp(),
              style: theme.textTheme.titleLarge?.copyWith(
                letterSpacing: 6,
                fontWeight: FontWeight.w800,
              ),
              decoration: const InputDecoration(
                counterText: '',
                hintText: '• • • • • •',
              ),
              validator: (value) {
                final clean = latinDigits((value ?? '').trim());
                if (clean.length != 6) {
                  return 'کد ۶ رقمی را کامل وارد کنید';
                }
                return null;
              },
            ),
            if (auth.error != null) ...[
              const SizedBox(height: 12),
              _AuthErrorCard(
                message: auth.error!,
                subtitle: auth.errorSubtitle,
              ),
            ],
            const SizedBox(height: 16),
            SizedBox(
              height: 52,
              child: FilledButton(
                key: const Key('verify_otp_button'),
                onPressed: busy ? null : _verifyBaleOtp,
                style: FilledButton.styleFrom(
                  backgroundColor: AppColors.signal,
                  foregroundColor: AppColors.onSignal,
                  shape: RoundedRectangleBorder(
                    borderRadius: BorderRadius.circular(14),
                  ),
                ),
                child: busy
                    ? const SizedBox(
                        width: 22,
                        height: 22,
                        child: CircularProgressIndicator(
                          strokeWidth: 2.5,
                          color: AppColors.onSignal,
                        ),
                      )
                    : const Text(
                        'ورود',
                        style: TextStyle(
                          fontWeight: FontWeight.w800,
                          fontSize: 15,
                        ),
                      ),
              ),
            ),
            const SizedBox(height: 10),
            Wrap(
              alignment: WrapAlignment.spaceBetween,
              crossAxisAlignment: WrapCrossAlignment.center,
              spacing: 8,
              runSpacing: 4,
              children: [
                TextButton(
                  onPressed: busy
                      ? null
                      : () {
                          _resendTimer?.cancel();
                          auth.clearError();
                          setState(() {
                            _otpSent = false;
                            _otpNotice = null;
                            _resendSeconds = 0;
                            _otpCodeController.clear();
                          });
                        },
                  child: const Text('تغییر شماره'),
                ),
                TextButton(
                  onPressed:
                      (busy || _resendSeconds > 0) ? null : _requestBaleOtp,
                  child: Text(
                    _resendSeconds > 0
                        ? 'ارسال مجدد تا ${persianDigits(_resendSeconds.toString())} ثانیه'
                        : 'ارسال مجدد کد',
                    style: TextStyle(
                      color: _resendSeconds > 0
                          ? scheme.onSurfaceVariant
                          : accent,
                    ),
                  ),
                ),
              ],
            ),
          ],
        ],
      ),
    );
  }

  Widget _buildPasswordForm(
    BuildContext context, {
    required AuthProvider auth,
    required bool busy,
    required Color accent,
  }) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final hasError = auth.error != null;
    final isDark = theme.brightness == Brightness.dark;
    final errorBorderColor = isDark ? AppColors.dangerDark : AppColors.danger;

    return Form(
      key: _passwordFormKey,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            'نام کاربری یا موبایل',
            style: theme.textTheme.labelLarge?.copyWith(
              color: scheme.onSurfaceVariant,
            ),
          ),
          const SizedBox(height: 8),
          TextFormField(
            key: const Key('password_login_field'),
            controller: _loginController,
            textDirection: TextDirection.ltr,
            textAlign: TextAlign.left,
            textInputAction: TextInputAction.next,
            keyboardType: TextInputType.text,
            autocorrect: false,
            enableSuggestions: false,
            decoration: const InputDecoration(
              hintText: '0915 123 4567',
            ),
            validator: (value) => (value == null || value.trim().isEmpty)
                ? 'نام کاربری یا موبایل را وارد کنید'
                : null,
          ),
          const SizedBox(height: 16),
          Text(
            'رمز عبور',
            style: theme.textTheme.labelLarge?.copyWith(
              color: scheme.onSurfaceVariant,
            ),
          ),
          const SizedBox(height: 8),
          TextFormField(
            key: const Key('password_secret_field'),
            controller: _passwordController,
            obscureText: _obscure,
            textDirection: TextDirection.ltr,
            textInputAction: TextInputAction.done,
            onFieldSubmitted: (_) => _submitPassword(),
            decoration: InputDecoration(
              hintText: '••••••••',
              suffixIcon: IconButton(
                onPressed: () => setState(() => _obscure = !_obscure),
                icon: Icon(
                  _obscure
                      ? Icons.visibility_outlined
                      : Icons.visibility_off_outlined,
                ),
              ),
              enabledBorder: hasError
                  ? OutlineInputBorder(
                      borderRadius: BorderRadius.circular(14),
                      borderSide: BorderSide(color: errorBorderColor),
                    )
                  : null,
            ),
            validator: (value) =>
                (value == null || value.isEmpty) ? 'رمز عبور را وارد کنید' : null,
          ),
          if (hasError) ...[
            const SizedBox(height: 14),
            _AuthErrorCard(
              message: auth.error!,
              subtitle: auth.errorSubtitle,
            ),
          ],
          if (_availability == BiometricAvailability.ready &&
              !_biometricEnabled) ...[
            const SizedBox(height: 8),
            SwitchListTile(
              value: _remember,
              onChanged: busy ? null : (v) => setState(() => _remember = v),
              contentPadding: EdgeInsets.zero,
              title: Text(
                'ذخیره برای ورود با $_biometricLabel',
                style: theme.textTheme.bodyMedium,
              ),
            ),
          ],
          const SizedBox(height: 18),
          SizedBox(
            height: 52,
            child: FilledButton(
              key: const Key('password_submit_button'),
              onPressed: busy ? null : _submitPassword,
              style: FilledButton.styleFrom(
                backgroundColor: AppColors.signal,
                foregroundColor: AppColors.onSignal,
                shape: RoundedRectangleBorder(
                  borderRadius: BorderRadius.circular(14),
                ),
              ),
              child: busy
                  ? const SizedBox(
                      width: 22,
                      height: 22,
                      child: CircularProgressIndicator(
                        strokeWidth: 2.5,
                        color: AppColors.onSignal,
                      ),
                    )
                  : const Text(
                      'ورود',
                      style: TextStyle(
                        fontWeight: FontWeight.w800,
                        fontSize: 15,
                      ),
                    ),
            ),
          ),
          const SizedBox(height: 10),
          Center(
            child: TextButton(
              key: const Key('forgot_password_button'),
              onPressed: busy ? null : _forgotPassword,
              child: Text(
                'فراموشی رمز؟ (ارسال کد به بله)',
                style: TextStyle(
                  color: accent,
                  fontWeight: FontWeight.w600,
                ),
              ),
            ),
          ),
        ],
      ),
    );
  }
}

class _ModeSwitcher extends StatelessWidget {
  const _ModeSwitcher({
    required this.mode,
    required this.onChanged,
  });

  final _LoginMode mode;
  final ValueChanged<_LoginMode>? onChanged;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final isDark = theme.brightness == Brightness.dark;

    return Container(
      padding: const EdgeInsets.all(4),
      decoration: BoxDecoration(
        color: isDark ? AppColors.ironCard : scheme.surfaceContainerHighest,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(
          color: isDark ? AppColors.ironLine : scheme.outlineVariant,
        ),
      ),
      child: Row(
        children: [
          Expanded(
            child: _SegmentItem(
              key: const Key('mode_bale_otp'),
              label: 'کد بله',
              active: mode == _LoginMode.baleOtp,
              onTap: onChanged == null
                  ? null
                  : () => onChanged!(_LoginMode.baleOtp),
            ),
          ),
          Expanded(
            child: _SegmentItem(
              key: const Key('mode_password'),
              label: 'رمز عبور',
              active: mode == _LoginMode.password,
              onTap: onChanged == null
                  ? null
                  : () => onChanged!(_LoginMode.password),
            ),
          ),
        ],
      ),
    );
  }
}

class _SegmentItem extends StatelessWidget {
  const _SegmentItem({
    super.key,
    required this.label,
    required this.active,
    required this.onTap,
  });

  final String label;
  final bool active;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;

    return Material(
      color: active ? AppColors.signal : Colors.transparent,
      borderRadius: BorderRadius.circular(10),
      child: InkWell(
        onTap: onTap,
        borderRadius: BorderRadius.circular(10),
        child: Padding(
          padding: const EdgeInsets.symmetric(vertical: 12),
          child: Text(
            label,
            textAlign: TextAlign.center,
            style: TextStyle(
              fontWeight: active ? FontWeight.w800 : FontWeight.w600,
              fontSize: 14,
              color: active ? AppColors.onSignal : scheme.onSurfaceVariant,
            ),
          ),
        ),
      ),
    );
  }
}

class _AuthErrorCard extends StatelessWidget {
  const _AuthErrorCard({
    required this.message,
    this.subtitle,
  });

  final String message;
  final String? subtitle;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final isDark = theme.brightness == Brightness.dark;
    final tone = isDark ? AppColors.dangerDark : AppColors.danger;

    return Container(
      key: const Key('auth_error_card'),
      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
      decoration: BoxDecoration(
        color: tone.withValues(alpha: isDark ? 0.14 : 0.08),
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: tone.withValues(alpha: 0.65)),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            message,
            style: theme.textTheme.bodyMedium?.copyWith(
              color: tone,
              fontWeight: FontWeight.w700,
            ),
          ),
          if (subtitle != null && subtitle!.isNotEmpty) ...[
            const SizedBox(height: 4),
            Text(
              subtitle!,
              style: theme.textTheme.bodySmall?.copyWith(
                color: tone.withValues(alpha: 0.9),
              ),
            ),
          ],
        ],
      ),
    );
  }
}

class _Logo extends StatelessWidget {
  const _Logo();

  @override
  Widget build(BuildContext context) {
    return Center(
      child: Container(
        width: 78,
        height: 78,
        decoration: BoxDecoration(
          gradient: const LinearGradient(
            colors: [AppColors.signal, AppColors.emberWarm],
            begin: Alignment.topLeft,
            end: Alignment.bottomRight,
          ),
          borderRadius: BorderRadius.circular(22),
          boxShadow: [
            BoxShadow(
              color: AppColors.signal.withValues(alpha: 0.25),
              blurRadius: 22,
              offset: const Offset(0, 8),
            ),
          ],
        ),
        child: const Padding(
          padding: EdgeInsets.all(20),
          child: CustomPaint(painter: _SangakPainter()),
        ),
      ),
    );
  }
}

class _SangakPainter extends CustomPainter {
  const _SangakPainter();

  @override
  void paint(Canvas canvas, Size size) {
    final w = size.width;
    final h = size.height;

    final loaf = Path()
      ..moveTo(w * 0.14, h * 0.50)
      ..cubicTo(w * 0.12, h * 0.20, w * 0.34, h * 0.06, w * 0.52, h * 0.10)
      ..cubicTo(w * 0.74, h * 0.14, w * 0.92, h * 0.28, w * 0.88, h * 0.52)
      ..cubicTo(w * 0.85, h * 0.78, w * 0.62, h * 0.94, w * 0.42, h * 0.90)
      ..cubicTo(w * 0.22, h * 0.86, w * 0.16, h * 0.72, w * 0.14, h * 0.50)
      ..close();

    canvas.drawPath(loaf, Paint()..color = AppColors.onSignal);

    final ridge = Paint()
      ..color = AppColors.signal.withValues(alpha: 0.55)
      ..strokeWidth = w * 0.06
      ..strokeCap = StrokeCap.round
      ..style = PaintingStyle.stroke;

    for (var i = 0; i < 3; i++) {
      final t = 0.34 + i * 0.18;
      canvas.drawLine(
        Offset(w * (t - 0.10), h * 0.30),
        Offset(w * (t + 0.02), h * 0.74),
        ridge,
      );
    }
  }

  @override
  bool shouldRepaint(covariant CustomPainter oldDelegate) => false;
}
