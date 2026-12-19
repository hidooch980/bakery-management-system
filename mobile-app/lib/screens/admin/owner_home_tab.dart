import 'package:flutter/material.dart';

import '../../models/bakery.dart';
import 'admin_record_sheet.dart';
import 'complete_delivery_sheet.dart';
import 'diesel_tank_screen.dart';
import '../../services/api_client.dart';
import '../../models/owner_home.dart';
import '../../models/pos_device_report.dart';
import '../../services/bakery_api.dart';
import '../../theme/app_theme.dart';
import '../../utils/formatters.dart';
import '../../widgets/common.dart';
import '../../widgets/role_home_scaffold.dart';
import 'reports/report_doc_screen.dart';

/// خانهٔ مدیر (طرح ۴): سه عدد، «از آرد تا نان» برای روز قبل، و حداکثر سه
/// کار امروز که هر کدام دکمهٔ خودش را دارد.
///
/// عددها را سرور حساب می‌کند (همان آرایه‌ای که داشبورد پنل می‌کشد)؛ اینجا
/// فقط چیده می‌شوند تا اپ و پنل دو جواب متفاوت ندهند.
class OwnerHomeTab extends StatefulWidget {
  const OwnerHomeTab({super.key, required this.api, this.bakery});

  final BakeryApi api;
  final Bakery? bakery;

  @override
  State<OwnerHomeTab> createState() => _OwnerHomeTabState();
}

class _OwnerHomeTabState extends State<OwnerHomeTab> {
  late Future<OwnerHome> _home;

  @override
  void initState() {
    super.initState();
    _home = widget.api.ownerHome();
  }

  void _reload() => setState(() {
        _home = widget.api.ownerHome();
      });

  @override
  Widget build(BuildContext context) {
    return RefreshIndicator(
      onRefresh: () async => _reload(),
      child: FutureBuilder<OwnerHome>(
        future: _home,
        builder: (context, snapshot) {
          if (snapshot.connectionState == ConnectionState.waiting) {
            return const Center(child: CircularProgressIndicator());
          }
          if (snapshot.hasError) {
            return ListView(padding: const EdgeInsets.all(20), children: [
              ErrorBox(message: '${snapshot.error}', onRetry: _reload),
            ]);
          }
          return OwnerHomeView(
              home: snapshot.data!,
              onTask: (t) => _open(context, t),
              onConfirm: (s) => _confirm(context, s),
              onReject: (s) => _reject(context, s),
              onPosAlert: () => _openCardSystem(context),
              onQuickRecord: (k) => _openQuickRecord(context, k));
        },
      ),
    );
  }

  Future<void> _openQuickRecord(
      BuildContext context, AdminRecordKind kind) async {
    final saved = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      builder: (_) =>
          AdminRecordSheet(api: widget.api, kind: kind, bakery: widget.bakery),
    );
    if (saved == true && mounted) _reload();
  }

  /// هشدار گزارش دستگاه: همان گزارش «کارتخوان و سامانه».
  Future<void> _openCardSystem(BuildContext context) async {
    await Navigator.of(context).push(MaterialPageRoute(
        builder: (_) => ReportDocScreen(
            api: widget.api,
            reportKey: 'card-system',
            title: 'کارتخوان و سامانه')));
    if (mounted) _reload();
  }

  /// مرحلهٔ تأیید (یک بار پرسیده می‌شود)؛ پول همان مسیر قبلی را می‌رود.
  Future<void> _confirm(BuildContext context, OwnerSettlement s) async {
    final ok = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      showDragHandle: true,
      builder: (_) => SettlementConfirmSheet(settlement: s),
    );
    if (ok != true || !context.mounted) return;
    try {
      await widget.api.confirmSettlement(s.id);
      if (!context.mounted) return;
      showMessage(context, 'تسویه تأیید شد.');
    } on ApiException catch (e) {
      if (context.mounted) showMessage(context, e.message, isError: true);
    }
    if (mounted) _reload();
  }

  /// رد فقط با دلیل؛ فروشنده دلیل را می‌بیند.
  Future<void> _reject(BuildContext context, OwnerSettlement s) async {
    final reason = await showDialog<String>(
      context: context,
      builder: (_) => SettlementRejectDialog(settlement: s),
    );
    if (reason == null || !context.mounted) return;
    try {
      await widget.api.rejectSettlement(s.id, reason);
      if (!context.mounted) return;
      showMessage(context, 'درخواست رد شد.');
    } on ApiException catch (e) {
      if (context.mounted) showMessage(context, e.message, isError: true);
    }
    if (mounted) _reload();
  }

  /// هر دکمه صفحهٔ موجودِ همان کار را باز می‌کند؛ گزارش تازه‌ای ساخته نمی‌شود.
  Future<void> _open(BuildContext context, OwnerTask task) async {
    // برآورد منفی باک: فرم ثبت سطح واقعی.
    if (task.target.type == 'tank') {
      await Navigator.of(context).push(MaterialPageRoute<bool>(
          builder: (_) => DieselTankScreen(api: widget.api)));
      if (mounted) _reload();
      return;
    }
    // تحویل باری که فروشنده بی‌قیمت ثبت کرده: همان برگهٔ تکمیل قیمت.
    if (task.target.type == 'deliveries') {
      if (await CompleteDeliverySheet.open(context, widget.api) && mounted) {
        _reload();
      }
      return;
    }
    if (task.target.type == 'report') {
      await Navigator.of(context).push(MaterialPageRoute(
          builder: (_) => ReportDocScreen(
              api: widget.api,
              reportKey: task.target.key,
              title: task.target.title)));
      if (mounted) _reload();
      return;
    }
    HomeTabs.of(context)?.goTo(task.target.key);
  }
}

/// نمای خانهٔ مدیر، جدا از بارگیری تا آزمون و پیش‌نمایش بتوانند بکشندش.
class OwnerHomeView extends StatelessWidget {
  const OwnerHomeView(
      {super.key,
      required this.home,
      required this.onTask,
      this.onConfirm,
      this.onReject,
      this.onPosAlert,
      this.onQuickRecord});

  final OwnerHome home;
  final void Function(OwnerTask task) onTask;
  final void Function(OwnerSettlement s)? onConfirm;
  final void Function(OwnerSettlement s)? onReject;
  final VoidCallback? onPosAlert;
  final void Function(AdminRecordKind kind)? onQuickRecord;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;

    return ListView(
      padding: const EdgeInsets.fromLTRB(16, 18, 16, 28),
      children: [
        Row(
            crossAxisAlignment: CrossAxisAlignment.baseline,
            textBaseline: TextBaseline.alphabetic,
            children: [
              Text(home.todayLabel,
                  style: theme.textTheme.headlineSmall
                      ?.copyWith(fontWeight: FontWeight.w900)),
              const Spacer(),
              Flexible(
                  child: Text(home.date,
                      textAlign: TextAlign.end,
                      style:
                          theme.textTheme.bodyMedium?.copyWith(color: muted))),
            ]),
        if (onQuickRecord != null) ...[
          const SizedBox(height: 12),
          _QuickRecordSection(onTap: onQuickRecord!),
        ],
        const SizedBox(height: 14),
        _Figures(home: home),
        const SizedBox(height: 14),
        _PathCard(
          path: home.path,
          attendance: home.attendance,
          queue: home.queue,
        ),
        const SizedBox(height: 22),
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 4),
          child: Text('کارهای امروز',
              style: theme.textTheme.titleMedium
                  ?.copyWith(fontWeight: FontWeight.w800)),
        ),
        const SizedBox(height: 10),
        if (home.settlement != null) ...[
          _SettlementCard(
              settlement: home.settlement!,
              onConfirm: () => onConfirm?.call(home.settlement!),
              onReject: () => onReject?.call(home.settlement!)),
          const SizedBox(height: 10),
        ],
        if (home.posDeviceAlert != null) ...[
          _PosAlertLine(alert: home.posDeviceAlert!, onTap: onPosAlert),
          const SizedBox(height: 10),
        ],
        if (home.tasks.isEmpty &&
            home.settlement == null &&
            home.posDeviceAlert == null)
          Card(
              child: Padding(
            padding: const EdgeInsets.all(18),
            child: Row(children: [
              Icon(Icons.check_circle_outline_rounded,
                  color: AppColors.success, size: IconSize.row),
              const SizedBox(width: 10),
              Text(home.emptyTasks,
                  style: theme.textTheme.bodyLarge?.copyWith(color: muted)),
            ]),
          ))
        else
          for (final task in home.tasks)
            _TaskRow(task: task, onTap: () => onTask(task)),

      ],
    );
  }
}

Color? _tone(String? tone, Brightness b) => switch (tone) {
      'good' =>
        b == Brightness.dark ? AppColors.successDark : AppColors.success,
      'warn' => AppColors.warning,
      'bad' => b == Brightness.dark ? AppColors.dangerDark : AppColors.danger,
      _ => null,
    };

/// یک خط هشدار گزارش دستگاه: نارنجی برای ارسال‌نشده، قرمز برای اختلاف.
class _PosAlertLine extends StatelessWidget {
  const _PosAlertLine({required this.alert, this.onTap});

  final PosDeviceAlert alert;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final color = alert.isMismatch
        ? (theme.brightness == Brightness.dark
            ? AppColors.dangerDark
            : AppColors.danger)
        : AppColors.warning;

    return Material(
      key: const Key('pos-device-alert'),
      color: color.withValues(alpha: 0.1),
      borderRadius: BorderRadius.circular(Corner.control),
      child: InkWell(
        borderRadius: BorderRadius.circular(Corner.control),
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
          child: Row(children: [
            Icon(
                alert.isMismatch
                    ? Icons.error_outline_rounded
                    : Icons.schedule_rounded,
                color: color,
                size: IconSize.row),
            const SizedBox(width: 10),
            Expanded(
              child: Text(alert.text,
                  style: theme.textTheme.bodyMedium
                      ?.copyWith(fontWeight: FontWeight.w600)),
            ),
            Icon(Icons.chevron_left_rounded, color: color),
          ]),
        ),
      ),
    );
  }
}

class _Figures extends StatelessWidget {
  const _Figures({required this.home});
  final OwnerHome home;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final unit = home.currency.label;
    return Card(
      child: Column(children: [
        for (var i = 0; i < home.figures.length; i++) ...[
          if (i > 0) const Divider(height: 1, indent: 18, endIndent: 18),
          Padding(
            key: ValueKey('figure-${home.figures[i].key}'),
            padding: const EdgeInsets.symmetric(horizontal: 18, vertical: 18),
            child: Row(children: [
              Expanded(
                  child: Text(home.figures[i].label,
                      style: theme.textTheme.bodyLarge)),
              Text(
                  persianDigits(MoneyFormat.plain(home.figures[i].amount,
                      currency: home.currency)),
                  style: theme.textTheme.titleLarge?.copyWith(
                      fontWeight: FontWeight.w900,
                      color: _tone(home.figures[i].tone, theme.brightness))),
              const SizedBox(width: 6),
              Text(unit,
                  style: theme.textTheme.bodySmall?.copyWith(color: muted)),
            ]),
          ),
        ],
      ]),
    );
  }
}

class _PathCard extends StatelessWidget {
  const _PathCard({required this.path, this.attendance, this.queue});
  final OwnerPath path;
  final OwnerAttendance? attendance;
  final OwnerQueue? queue;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final base = theme.textTheme.titleMedium?.copyWith(height: 1.9);
    final metaParts = <String>[
      if (path.date != null) path.date!,
      if (attendance != null && attendance!.active > 0)
        persianDigits('حضور ${attendance!.present} از ${attendance!.active}'),
    ];
    final queueParts = <String>[
      if (queue != null && queue!.pendingDough > 0)
        persianDigits('${queue!.pendingDough} خمیر منتظر چانه'),
      if (queue != null && queue!.pendingChane > 0)
        persianDigits('${queue!.pendingChane} چانه منتظر فروش'),
    ];
    return Card(
      child: Padding(
        padding: const EdgeInsets.fromLTRB(16, 16, 16, 14),
        child:
            Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Row(children: [
            Expanded(
              child: Text('از آرد تا نان',
                  style: theme.textTheme.titleMedium
                      ?.copyWith(fontWeight: FontWeight.w800)),
            ),
            if (metaParts.isNotEmpty)
              Flexible(
                child: Text(metaParts.join(' · '),
                    textAlign: TextAlign.end,
                    style: theme.textTheme.bodySmall?.copyWith(color: muted)),
              ),
          ]),
          const SizedBox(height: 6),
          Text.rich(
            key: const ValueKey('owner-sentence'),
            TextSpan(style: base, children: [
              for (final part in path.sentence)
                TextSpan(
                    text: part.text,
                    style: part.tone == null
                        ? null
                        : TextStyle(
                            fontWeight: FontWeight.w800,
                            color: _tone(part.tone, theme.brightness))),
            ]),
          ),
          if (path.steps.isNotEmpty) ...[
            const SizedBox(height: 12),
            // راست به چپ: اولین گام سمت راست است، چون صفحه RTL است.
            IntrinsicHeight(
                child: Row(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                  for (var i = 0; i < path.steps.length; i++) ...[
                    if (i > 0)
                      Padding(
                        padding: const EdgeInsets.symmetric(horizontal: 2),
                        child: Center(
                            child: Text('‹',
                                style: theme.textTheme.titleLarge?.copyWith(
                                    color: AppColors.signalInk,
                                    fontWeight: FontWeight.w900))),
                      ),
                    Expanded(child: _StepBox(step: path.steps[i])),
                  ],
                ])),
          ],
          if (path.trendLines.isNotEmpty) ...[
            const SizedBox(height: 12),
            for (final line in path.trendLines)
              Padding(
                padding: const EdgeInsets.only(bottom: 2),
                child: Text(line,
                    textAlign: TextAlign.center,
                    style: theme.textTheme.bodySmall
                        ?.copyWith(color: muted, height: 1.8)),
              ),
          ] else if (path.trend != null) ...[
            const SizedBox(height: 12),
            Text(path.trend!,
                textAlign: TextAlign.center,
                style: theme.textTheme.bodySmall?.copyWith(color: muted)),
          ],
          if (queueParts.isNotEmpty) ...[
            const SizedBox(height: 10),
            const Divider(height: 1),
            const SizedBox(height: 8),
            Row(
              key: const Key('owner-home-queue'),
              children: [
                Icon(Icons.schedule_rounded,
                    size: IconSize.inline, color: AppColors.warning),
                const SizedBox(width: 6),
                Expanded(
                  child: Text('در صف: ${queueParts.join(' · ')}',
                      style: theme.textTheme.bodySmall?.copyWith(
                          color: muted, fontWeight: FontWeight.w600)),
                ),
              ],
            ),
          ],
        ]),
      ),
    );
  }
}

class _StepBox extends StatelessWidget {
  const _StepBox({required this.step});
  final PathStep step;

  static const _icons = {
    'flour': Icons.grain_rounded,
    'chane': Icons.blur_circular_rounded,
    'sold': Icons.bakery_dining_rounded,
    'shortage': Icons.priority_high_rounded,
  };

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final dark = theme.brightness == Brightness.dark;
    final colour = _tone(step.tone, theme.brightness);
    final ground = switch (step.tone) {
      'bad' => dark ? const Color(0x33F07C6E) : const Color(0xFFFDECEC),
      'warn' => dark ? const Color(0x33B37A0E) : const Color(0xFFFFF6D6),
      _ => theme.colorScheme.surfaceContainerHighest.withValues(alpha: 0.6),
    };
    return Container(
      key: ValueKey('step-${step.key}'),
      padding: const EdgeInsets.symmetric(vertical: 12, horizontal: 4),
      decoration:
          BoxDecoration(color: ground, borderRadius: BorderRadius.circular(14)),
      child: Column(mainAxisSize: MainAxisSize.min, children: [
        Icon(_icons[step.key] ?? Icons.circle_outlined,
            size: 20, color: colour ?? theme.colorScheme.onSurfaceVariant),
        const SizedBox(height: 6),
        Text.rich(
          TextSpan(children: [
            TextSpan(text: step.value),
            if (step.unit != null)
              TextSpan(
                  text: ' ${step.unit}',
                  style: theme.textTheme.bodySmall?.copyWith(color: colour)),
          ]),
          textAlign: TextAlign.center,
          style: theme.textTheme.titleMedium
              ?.copyWith(fontWeight: FontWeight.w900, color: colour),
        ),
        const SizedBox(height: 4),
        Text(step.note == null ? step.label : '${step.label}\n${step.note}',
            textAlign: TextAlign.center,
            style: theme.textTheme.bodySmall?.copyWith(
                color: theme.colorScheme.onSurfaceVariant, height: 1.5)),
      ]),
    );
  }
}

class _TaskRow extends StatelessWidget {
  const _TaskRow({required this.task, required this.onTap});
  final OwnerTask task;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final dot = task.tone == 'bad' ? AppColors.danger : AppColors.warning;
    final solid = task.key == 'nanino';
    return Card(
      key: ValueKey('task-${task.key}'),
      margin: const EdgeInsets.only(bottom: 10),
      child: Padding(
        padding: const EdgeInsets.fromLTRB(14, 14, 14, 14),
        child: Row(children: [
          Container(
              width: 9,
              height: 9,
              decoration: BoxDecoration(color: dot, shape: BoxShape.circle)),
          const SizedBox(width: 12),
          Expanded(
            child:
                Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(task.title,
                  style: theme.textTheme.titleSmall
                      ?.copyWith(fontWeight: FontWeight.w800)),
              if (task.detail != null && task.detail!.isNotEmpty) ...[
                const SizedBox(height: 4),
                Text(task.detail!,
                    style: theme.textTheme.bodySmall
                        ?.copyWith(color: theme.colorScheme.onSurfaceVariant)),
              ],
            ]),
          ),
          const SizedBox(width: 10),
          solid
              ? FilledButton(
                  style: FilledButton.styleFrom(
                      backgroundColor: AppColors.attention,
                      foregroundColor: Colors.white,
                      // دکمهٔ پیش‌فرض برنامه تمام عرض است؛ اینجا کوچک کنار کار.
                      minimumSize: const Size(72, 38),
                      padding: const EdgeInsets.symmetric(horizontal: 16),
                      shape: const StadiumBorder()),
                  onPressed: onTap,
                  child: Text(task.action))
              : OutlinedButton(
                  style: OutlinedButton.styleFrom(
                      foregroundColor: AppColors.signalInk,
                      side: const BorderSide(color: AppColors.signal),
                      // دکمهٔ پیش‌فرض برنامه تمام عرض است؛ اینجا کوچک کنار کار.
                      minimumSize: const Size(72, 38),
                      padding: const EdgeInsets.symmetric(horizontal: 16),
                      shape: const StadiumBorder()),
                  onPressed: onTap,
                  child: Text(task.action)),
        ]),
      ),
    );
  }
}

const _settleGreen = Color(0xFF1E7F43);

/// کارت درخواست تسویه، بالای خانه. مبلغ فقط همین‌جا می‌آید.
class _SettlementCard extends StatelessWidget {
  const _SettlementCard(
      {required this.settlement,
      required this.onConfirm,
      required this.onReject});

  final OwnerSettlement settlement;
  final VoidCallback onConfirm;
  final VoidCallback onReject;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final dark = theme.brightness == Brightness.dark;
    final s = settlement;
    return Container(
      key: const ValueKey('settlement-card'),
      padding: const EdgeInsets.fromLTRB(14, 14, 14, 14),
      decoration: BoxDecoration(
        color: dark ? const Color(0x22F5C518) : const Color(0xFFFFFBEA),
        borderRadius: BorderRadius.circular(Corner.card),
        border: Border.all(color: const Color(0xFFF2D27A)),
      ),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Row(children: [
          Container(
              width: 8,
              height: 8,
              decoration: const BoxDecoration(
                  color: AppColors.warning, shape: BoxShape.circle)),
          const SizedBox(width: 6),
          Expanded(
              child: Text(
                  s.others > 0
                      ? 'درخواست تسویهٔ فروشنده (${persianDigits('${s.others}')} درخواست دیگر)'
                      : 'درخواست تسویهٔ فروشنده',
                  style: theme.textTheme.bodySmall?.copyWith(
                      color: AppColors.attention,
                      fontWeight: FontWeight.w800))),
          Text(s.timeLabel,
              style: theme.textTheme.bodySmall?.copyWith(color: muted)),
        ]),
        const SizedBox(height: 10),
        Row(crossAxisAlignment: CrossAxisAlignment.end, children: [
          Expanded(
            child:
                Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
              Text(s.seller,
                  style: theme.textTheme.titleMedium
                      ?.copyWith(fontWeight: FontWeight.w800)),
              const SizedBox(height: 2),
              Text(s.kindLabel,
                  style: theme.textTheme.bodySmall?.copyWith(color: muted)),
            ]),
          ),
          Text(s.value,
              style: theme.textTheme.titleLarge
                  ?.copyWith(fontWeight: FontWeight.w900)),
          const SizedBox(width: 6),
          Text(s.unit,
              style: theme.textTheme.bodySmall?.copyWith(color: muted)),
        ]),
        const SizedBox(height: 12),
        Row(children: [
          Expanded(
            flex: 3,
            child: FilledButton(
              key: const ValueKey('settlement-confirm'),
              style: FilledButton.styleFrom(
                  backgroundColor: _settleGreen,
                  foregroundColor: Colors.white,
                  minimumSize: const Size.fromHeight(46)),
              onPressed: onConfirm,
              child: const Text('تأیید تسویه'),
            ),
          ),
          const SizedBox(width: 10),
          Expanded(
            child: OutlinedButton(
              key: const ValueKey('settlement-reject'),
              style: OutlinedButton.styleFrom(
                  foregroundColor: AppColors.danger,
                  side: const BorderSide(color: Color(0xFFF1C4BF)),
                  minimumSize: const Size.fromHeight(46)),
              onPressed: onReject,
              child: const Text('رد'),
            ),
          ),
        ]),
      ]),
    );
  }
}

/// «تأیید تسویهٔ …»: مبلغ دریافتی، نقد و کارتخوان، بدهی بعد از تأیید.
class SettlementConfirmSheet extends StatelessWidget {
  const SettlementConfirmSheet({super.key, required this.settlement});

  final OwnerSettlement settlement;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final s = settlement;
    Widget row(String label, String value, {bool big = false}) => Padding(
          padding: const EdgeInsets.symmetric(vertical: 10),
          child: Row(children: [
            Expanded(
                child: Text(label,
                    style: theme.textTheme.bodyMedium
                        ?.copyWith(color: theme.colorScheme.onSurfaceVariant))),
            Text(value,
                style: (big
                        ? theme.textTheme.titleLarge
                        : theme.textTheme.titleSmall)
                    ?.copyWith(fontWeight: FontWeight.w800)),
          ]),
        );
    return SafeArea(
      child: Padding(
        padding: const EdgeInsets.fromLTRB(20, 0, 20, 16),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text('تأیید تسویهٔ ${s.seller}',
                style: theme.textTheme.titleMedium
                    ?.copyWith(fontWeight: FontWeight.w800)),
            const SizedBox(height: 8),
            row('مبلغ دریافتی', '${s.value} ${s.unit}', big: true),
            const Divider(height: 1),
            row('تحویل نقدی', s.paidCash ?? '—'),
            const Divider(height: 1),
            row('کارتخوان', s.paidCard ?? '—'),
            const Divider(height: 1),
            row('بدهی فروشنده بعد از تأیید', s.balanceAfter),
            if (s.note != null && s.note!.isNotEmpty) ...[
              const Divider(height: 1),
              row('توضیح فروشنده', s.note!),
            ],
            const SizedBox(height: 10),
            Container(
              padding: const EdgeInsets.all(14),
              decoration: BoxDecoration(
                color: const Color(0xFFEFF8F1),
                borderRadius: BorderRadius.circular(Corner.control),
              ),
              child: Text(s.confirmText,
                  style: theme.textTheme.bodySmall
                      ?.copyWith(color: const Color(0xFF1E5A35), height: 1.8)),
            ),
            const SizedBox(height: 14),
            Row(children: [
              Expanded(
                flex: 3,
                child: FilledButton(
                  key: const ValueKey('settlement-sheet-confirm'),
                  style: FilledButton.styleFrom(
                      backgroundColor: _settleGreen,
                      foregroundColor: Colors.white,
                      minimumSize: const Size.fromHeight(48)),
                  onPressed: () => Navigator.pop(context, true),
                  child: const Text('تأیید تسویه'),
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: TextButton(
                  style: TextButton.styleFrom(
                      minimumSize: const Size.fromHeight(48),
                      backgroundColor:
                          theme.colorScheme.surfaceContainerHighest),
                  onPressed: () => Navigator.pop(context, false),
                  child: const Text('انصراف'),
                ),
              ),
            ]),
          ],
        ),
      ),
    );
  }
}

/// رد درخواست تسویه؛ بدون دلیل دکمهٔ رد خاموش است.
class SettlementRejectDialog extends StatefulWidget {
  const SettlementRejectDialog({super.key, required this.settlement});

  final OwnerSettlement settlement;

  @override
  State<SettlementRejectDialog> createState() => _SettlementRejectDialogState();
}

class _SettlementRejectDialogState extends State<SettlementRejectDialog> {
  final _reason = TextEditingController();

  @override
  void dispose() {
    _reason.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final s = widget.settlement;
    final ready = _reason.text.trim().isNotEmpty;
    return AlertDialog(
      title: Text('رد تسویهٔ ${s.seller}'),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text('${s.value} ${s.unit} — ${s.kindLabel}'),
          const SizedBox(height: 12),
          TextField(
            key: const ValueKey('settlement-reason'),
            controller: _reason,
            autofocus: true,
            maxLines: 2,
            onChanged: (_) => setState(() {}),
            decoration: const InputDecoration(
              labelText: 'دلیل رد',
              helperText: 'فروشنده این دلیل را می‌بیند.',
            ),
          ),
        ],
      ),
      actions: [
        TextButton(
            onPressed: () => Navigator.pop(context),
            child: const Text('انصراف')),
        FilledButton(
          key: const ValueKey('settlement-reject-send'),
          style: FilledButton.styleFrom(backgroundColor: AppColors.danger),
          onPressed:
              ready ? () => Navigator.pop(context, _reason.text.trim()) : null,
          child: const Text('رد درخواست'),
        ),
      ],
    );
  }
}

/// ردیف فشردهٔ ثبت سریع درست زیر عنوان صفحهٔ خانهٔ مدیر.
class _QuickRecordSection extends StatelessWidget {
  const _QuickRecordSection({required this.onTap});

  final void Function(AdminRecordKind kind) onTap;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final kinds = AdminRecordKind.values;

    return Column(
      key: const Key('owner-home-quick-record'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Padding(
          padding: const EdgeInsets.only(right: 4, bottom: 8),
          child: Text('ثبت سریع',
              style: theme.textTheme.labelLarge
                  ?.copyWith(color: muted, fontWeight: FontWeight.w700)),
        ),
        Row(
          children: [
            for (var i = 0; i < kinds.length; i++) ...[
              Expanded(
                child: Material(
                  color: kinds[i].color.withValues(alpha: 0.10),
                  borderRadius: BorderRadius.circular(Corner.control),
                  child: InkWell(
                    onTap: () => onTap(kinds[i]),
                    borderRadius: BorderRadius.circular(Corner.control),
                    child: Container(
                      padding: const EdgeInsets.symmetric(
                          horizontal: 4, vertical: 10),
                      decoration: BoxDecoration(
                        borderRadius: BorderRadius.circular(Corner.control),
                        border: Border.all(
                            color: kinds[i].color.withValues(alpha: 0.28)),
                      ),
                      child: Column(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          Icon(kinds[i].icon,
                              size: 20, color: kinds[i].color),
                          const SizedBox(height: 5),
                          Text(
                            kinds[i].label,
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            textAlign: TextAlign.center,
                            style: theme.textTheme.labelSmall?.copyWith(
                              fontWeight: FontWeight.w700,
                              color: kinds[i].color,
                            ),
                          ),
                        ],
                      ),
                    ),
                  ),
                ),
              ),
              if (i != kinds.length - 1) const SizedBox(width: 6),
            ],
          ],
        ),
      ],
    );
  }
}
