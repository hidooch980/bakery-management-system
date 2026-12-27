import 'package:flutter/material.dart';

import '../../models/bakery.dart';
import 'admin_record_sheet.dart';
import 'complete_delivery_sheet.dart';
import 'diesel_tank_screen.dart';
import 'payroll_section.dart';
import '../../services/api_client.dart';
import '../../models/owner_home.dart';
import '../../models/pos_device_report.dart';
import '../../services/bakery_api.dart';
import '../../theme/app_theme.dart';
import '../../utils/formatters.dart';
import '../../widgets/bank_fee_field.dart';
import '../../widgets/common.dart';
import '../../widgets/pos_device_batch_sheet.dart';
import '../../widgets/pos_device_report_card.dart';
import '../../widgets/power_outage_card.dart';
import '../../widgets/role_home_scaffold.dart';
import '../../widgets/smart_overview_card.dart';
import '../shared/smart_finance_screen.dart';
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
  int _reloadSeq = 0;

  @override
  void initState() {
    super.initState();
    _home = widget.api.ownerHome();
  }

  void _reload() => setState(() {
        _reloadSeq++;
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
              onRequestApprove: (r) =>
                  _approveRequest(context, r, snapshot.data!.currency),
              onRequestReject: (r) => _rejectRequest(context, r),
              onPosAlert: () => _openCardSystem(context),
              powerOutageCard: PowerOutageCard(
                key: ValueKey('power-outage-$_reloadSeq'),
                api: widget.api,
              ),
              smartCard: SmartOverviewCard(
                api: widget.api,
                onOpenFinance: () => Navigator.of(context).push(
                    MaterialPageRoute(
                        builder: (_) => SmartFinanceScreen(
                            api: widget.api,
                            currency: widget.bakery?.currency))),
              ),
              onQuickRecord: (k) => _openQuickRecord(context, k),
              onPosRecord: () => _openPosRecord(batch: false),
              onPosBatch: () => _openPosRecord(batch: true));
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

  Future<void> _openPosRecord({required bool batch}) async {
    try {
      final status = await widget.api.posDeviceStatus();
      if (!mounted) return;
      if (batch) {
        final saved = await PosDeviceBatchSheet.open(
          context,
          status: status,
          onParsePhoto: widget.api.parsePosDevicePhoto,
          onSubmit: (s) => widget.api.submitPosDeviceReport(
            date: s.date,
            breadCount: s.breadCount,
            charityToman: s.charityToman,
            photoPath: s.photoPath,
          ),
        );
        if (saved != null && saved > 0 && mounted) {
          _reload();
          showMessageSafe(context, persianDigits('$saved گزارش دستگاه ثبت شد.'));
        }
      } else {
        final saved = await PosDeviceReportSheet.open(
          context,
          status: status,
          onParsePhoto: widget.api.parsePosDevicePhoto,
          onSubmit: (s) => widget.api.submitPosDeviceReport(
            date: s.date,
            breadCount: s.breadCount,
            charityToman: s.charityToman,
            photoPath: s.photoPath,
          ),
        );
        if (saved == true && mounted) {
          _reload();
          showMessageSafe(context, 'گزارش دستگاه ثبت شد.');
        }
      }
    } catch (_) {
      if (mounted) {
        showMessageSafe(context, 'فرم ثبت گزارش دستگاه باز نشد؛ دوباره امتحان کنید.');
      }
    }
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

  /// اقدام اصلی هر درخواست کارکنان از کارت «درخواست‌های کارکنان» در خانه.
  Future<void> _approveRequest(
      BuildContext context, OwnerStaffRequest req, Currency currency) async {
    if (req.type == 'settlement') {
      await _confirm(context, req.toSettlement());
      return;
    }
    if (req.type == 'salary_payment') {
      await Navigator.of(context).push(MaterialPageRoute<void>(
        builder: (_) => Scaffold(
          appBar: AppBar(title: const Text('حقوق و پرداخت کارکنان')),
          body: ListView(
            padding: const EdgeInsets.all(16),
            children: [PayrollSection(api: widget.api)],
          ),
        ),
      ));
      if (mounted) _reload();
      return;
    }
    if (req.type == 'advance') {
      final result = await showDialog<({bool confirmed, double? bankFee})>(
        context: context,
        builder: (_) => _AdvanceApproveDialog(request: req, currency: currency),
      );
      if (result == null || !result.confirmed || !context.mounted) return;
      try {
        await widget.api.approveAdvanceRequest(req.id, bankFee: result.bankFee);
        if (!context.mounted) return;
        showMessage(context, 'مساعده تأیید و ثبت شد.');
      } on ApiException catch (e) {
        if (context.mounted) showMessage(context, e.message, isError: true);
      }
      if (mounted) _reload();
      return;
    }
    if (req.type == 'leave') {
      try {
        await widget.api.approveLeaveRequest(req.id);
        if (!context.mounted) return;
        showMessage(context, 'مرخصی تأیید شد.');
      } on ApiException catch (e) {
        if (context.mounted) showMessage(context, e.message, isError: true);
      }
      if (mounted) _reload();
      return;
    }
    if (req.type == 'penalty') {
      final ok = await showDialog<bool>(
        context: context,
        builder: (dialogContext) => AlertDialog(
          title: Text(req.typeLabel == 'اخطار' ? 'تأیید اخطار' : 'تأیید جریمه'),
          content: Text(
            '${req.title}'
            '${req.amountLabel.isNotEmpty ? ' — ${req.amountLabel}' : ''}\n'
            '${req.subtitle}\n\n'
            'با تأیید، در پروندهٔ کارمند ثبت می‌شود.',
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(dialogContext, false),
              child: const Text('انصراف'),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(dialogContext, true),
              child: const Text('تأیید'),
            ),
          ],
        ),
      );
      if (ok != true || !context.mounted) return;
      try {
        await widget.api.approvePenaltyRequest(req.id);
        if (!context.mounted) return;
        showMessage(context, 'درخواست تأیید شد.');
      } on ApiException catch (e) {
        if (context.mounted) showMessage(context, e.message, isError: true);
      }
      if (mounted) _reload();
    }
  }

  /// رد درخواست کارکنان با دلیل کوتاه؛ کارمند یا فروشنده دلیل را می‌بیند.
  Future<void> _rejectRequest(
      BuildContext context, OwnerStaffRequest req) async {
    if (req.type == 'settlement') {
      await _reject(context, req.toSettlement());
      return;
    }
    final reason = await showDialog<String>(
      context: context,
      builder: (_) =>
          _RequestRejectDialog(title: 'رد ${req.typeLabel} ${req.title}'),
    );
    if (reason == null || !context.mounted) return;
    try {
      switch (req.type) {
        case 'advance':
          await widget.api.rejectAdvanceRequest(req.id, note: reason);
        case 'salary_payment':
          await widget.api.rejectSalaryRequest(req.id, note: reason);
        case 'penalty':
          await widget.api.rejectPenaltyRequest(req.id, note: reason);
        case 'leave':
          await widget.api.rejectLeaveRequest(req.id, note: reason);
      }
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
      this.onRequestApprove,
      this.onRequestReject,
      this.onPosAlert,
      this.powerOutageCard,
      this.smartCard,
      this.onQuickRecord,
      this.onPosRecord,
      this.onPosBatch});

  final OwnerHome home;
  final void Function(OwnerTask task) onTask;
  final void Function(OwnerSettlement s)? onConfirm;
  final void Function(OwnerSettlement s)? onReject;
  final void Function(OwnerStaffRequest r)? onRequestApprove;
  final void Function(OwnerStaffRequest r)? onRequestReject;
  final VoidCallback? onPosAlert;

  /// کارت وضعیت و ساعت خاموشی برق؛ زیر ردیف «امروز» و بالای «ثبت سریع».
  final Widget? powerOutageCard;

  /// کارت پیش‌بینی و هشدار هوشمند؛ زیر ارقام اصلی خانه می‌نشیند.
  final Widget? smartCard;
  final void Function(AdminRecordKind kind)? onQuickRecord;
  final VoidCallback? onPosRecord;
  final VoidCallback? onPosBatch;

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
        if (powerOutageCard != null) ...[
          const SizedBox(height: 10),
          powerOutageCard!,
        ],
        if (onQuickRecord != null) ...[
          const SizedBox(height: 12),
          _QuickRecordSection(
            onTap: onQuickRecord!,
            onPosRecord: onPosRecord,
            onPosBatch: onPosBatch,
          ),
        ],
        const SizedBox(height: 14),
        _Figures(home: home),
        if (smartCard != null) ...[
          const SizedBox(height: 14),
          smartCard!,
        ],
        const SizedBox(height: 14),
        _PathCard(
          path: home.path,
          attendance: home.attendance,
          queue: home.queue,
        ),
        if (_effectiveRequests(home).isNotEmpty) ...[
          const SizedBox(height: 14),
          _StaffRequestsCard(
            requests: _effectiveRequests(home),
            onApprove: (r) {
              if (onRequestApprove != null) {
                onRequestApprove!(r);
              } else if (r.type == 'settlement') {
                onConfirm?.call(r.toSettlement());
              }
            },
            onReject: (r) {
              if (onRequestReject != null) {
                onRequestReject!(r);
              } else if (r.type == 'settlement') {
                onReject?.call(r.toSettlement());
              }
            },
          ),
        ],
        const SizedBox(height: 22),
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 4),
          child: Text('کارهای امروز',
              style: theme.textTheme.titleMedium
                  ?.copyWith(fontWeight: FontWeight.w800)),
        ),
        const SizedBox(height: 10),
        if (home.posDeviceAlert != null) ...[
          _PosAlertLine(alert: home.posDeviceAlert!, onTap: onPosAlert),
          const SizedBox(height: 10),
        ],
        if (home.tasks.isEmpty && home.posDeviceAlert == null)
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
  const _QuickRecordSection({
    required this.onTap,
    this.onPosRecord,
    this.onPosBatch,
  });

  final void Function(AdminRecordKind kind) onTap;
  final VoidCallback? onPosRecord;
  final VoidCallback? onPosBatch;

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
                          Icon(kinds[i].icon, size: 20, color: kinds[i].color),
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
        if (onPosRecord != null) ...[
          const SizedBox(height: 8),
          Row(
            children: [
              Expanded(
                child: Material(
                  color: AppColors.info.withValues(alpha: 0.10),
                  borderRadius: BorderRadius.circular(Corner.control),
                  child: InkWell(
                    key: const Key('owner-quick-pos-report'),
                    onTap: onPosRecord,
                    borderRadius: BorderRadius.circular(Corner.control),
                    child: Container(
                      padding: const EdgeInsets.symmetric(
                          horizontal: 12, vertical: 10),
                      decoration: BoxDecoration(
                        borderRadius: BorderRadius.circular(Corner.control),
                        border: Border.all(
                            color: AppColors.info.withValues(alpha: 0.28)),
                      ),
                      child: Row(
                        mainAxisAlignment: MainAxisAlignment.center,
                        children: [
                          const Icon(Icons.photo_camera_rounded,
                              size: 18, color: AppColors.info),
                          const SizedBox(width: 6),
                          Flexible(
                            child: Text(
                              'ثبت عکس و گزارش کارتخوان',
                              maxLines: 1,
                              overflow: TextOverflow.ellipsis,
                              style: theme.textTheme.labelMedium?.copyWith(
                                fontWeight: FontWeight.w700,
                                color: AppColors.info,
                              ),
                            ),
                          ),
                        ],
                      ),
                    ),
                  ),
                ),
              ),
              if (onPosBatch != null) ...[
                const SizedBox(width: 6),
                Material(
                  color: theme.colorScheme.surfaceContainerHighest
                      .withValues(alpha: 0.55),
                  borderRadius: BorderRadius.circular(Corner.control),
                  child: InkWell(
                    key: const Key('owner-quick-pos-batch'),
                    onTap: onPosBatch,
                    borderRadius: BorderRadius.circular(Corner.control),
                    child: Container(
                      padding: const EdgeInsets.symmetric(
                          horizontal: 12, vertical: 10),
                      decoration: BoxDecoration(
                        borderRadius: BorderRadius.circular(Corner.control),
                        border: Border.all(
                            color: theme.colorScheme.outlineVariant),
                      ),
                      child: Text(
                        'چندتایی',
                        style: theme.textTheme.labelMedium?.copyWith(
                          fontWeight: FontWeight.w700,
                          color: theme.colorScheme.onSurfaceVariant,
                        ),
                      ),
                    ),
                  ),
                ),
              ],
            ],
          ),
        ],
      ],
    );
  }
}

/// اگر پاسخ قدیمی فقط settlement داشت و staff_requests خالی بود، همان تسویه را
/// داخل کارت یکپارچه می‌آورد تا هیچ‌وقت دو کارت جداگانه نشان داده نشود.
OwnerStaffRequests _effectiveRequests(OwnerHome home) {
  if (home.staffRequests.isNotEmpty) return home.staffRequests;
  final s = home.settlement;
  if (s == null) return const OwnerStaffRequests();
  final amountLabel = persianDigits('${s.value} ${s.unit}'.trim())
      .replaceAll(',', '٬')
      .replaceAll('،', '٬');
  final subtitle = [
    s.kindLabel,
    if (s.balanceAfter.isNotEmpty)
      'مانده بعد: ${persianDigits(s.balanceAfter).replaceAll(',', '٬').replaceAll('،', '٬')}',
    if (s.timeLabel.isNotEmpty) persianDigits(s.timeLabel),
  ].join(' · ');
  return OwnerStaffRequests(
    total: 1 + s.others,
    items: [
      OwnerStaffRequest(
        type: 'settlement',
        typeLabel: 'تسویه',
        id: s.id,
        title: s.seller,
        amountLabel: amountLabel,
        subtitle: subtitle,
        note: s.note,
        timeLabel: s.timeLabel,
        primaryActionLabel: 'تأیید',
        meta: {
          'kind_label': s.kindLabel,
          'value': s.value,
          'unit': s.unit,
          'paid_cash': s.paidCash,
          'paid_card': s.paidCard,
          'balance_after': s.balanceAfter,
          'confirm_text': s.confirmText,
        },
      ),
    ],
  );
}

/// کارت یکپارچهٔ «درخواست‌های کارکنان» در صفحهٔ خانه مدیر.
///
/// چهار نوع درخواست (مساعده، تسویه، دستمزد و جریمه) را یکجا و با دکمه‌های
/// واقعی تأیید و رد نشان می‌دهد؛ حداکثر ۴ ردیف اول باز است و بقیه با
/// «مشاهده همه» نمایش داده می‌شوند.
class _StaffRequestsCard extends StatefulWidget {
  const _StaffRequestsCard({
    required this.requests,
    required this.onApprove,
    required this.onReject,
  });

  final OwnerStaffRequests requests;
  final void Function(OwnerStaffRequest request) onApprove;
  final void Function(OwnerStaffRequest request) onReject;

  @override
  State<_StaffRequestsCard> createState() => _StaffRequestsCardState();
}

class _StaffRequestsCardState extends State<_StaffRequestsCard> {
  static const _initialLimit = 4;
  bool _expanded = false;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final isDark = theme.brightness == Brightness.dark;
    final items = widget.requests.items;
    final hasMore = items.length > _initialLimit;
    final visible = _expanded ? items : items.take(_initialLimit).toList();

    return Card(
      key: const ValueKey('staff-requests-card'),
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(Corner.card),
        side: BorderSide(
          color: AppColors.warning.withValues(alpha: isDark ? 0.5 : 0.45),
          width: 1.2,
        ),
      ),
      child: Padding(
        padding: const EdgeInsets.fromLTRB(14, 14, 14, 12),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Row(
              children: [
                Expanded(
                  child: Text(
                    'درخواست‌های کارکنان',
                    style: theme.textTheme.titleMedium
                        ?.copyWith(fontWeight: FontWeight.w800),
                  ),
                ),
                Container(
                  key: const ValueKey('staff-requests-badge'),
                  padding:
                      const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                  decoration: BoxDecoration(
                    color: AppColors.warning,
                    borderRadius: BorderRadius.circular(999),
                  ),
                  child: Text(
                    persianDigits('${widget.requests.total} در انتظار'),
                    style: theme.textTheme.labelMedium?.copyWith(
                      color: Colors.black87,
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                ),
              ],
            ),
            const SizedBox(height: 12),
            for (var i = 0; i < visible.length; i++) ...[
              if (i > 0) const SizedBox(height: 10),
              _StaffRequestRow(
                request: visible[i],
                onApprove: () => widget.onApprove(visible[i]),
                onReject: () => widget.onReject(visible[i]),
              ),
            ],
            if (hasMore) ...[
              const SizedBox(height: 8),
              Center(
                child: TextButton(
                  key: const ValueKey('staff-requests-toggle'),
                  onPressed: () => setState(() => _expanded = !_expanded),
                  child: Text(
                    _expanded
                        ? 'نمایش کمتر'
                        : persianDigits(
                            'مشاهده همه (${widget.requests.total} مورد) ›'),
                    style: theme.textTheme.labelLarge?.copyWith(
                      color: AppColors.warning,
                      fontWeight: FontWeight.w700,
                    ),
                  ),
                ),
              ),
            ],
          ],
        ),
      ),
    );
  }
}

class _StaffRequestRow extends StatelessWidget {
  const _StaffRequestRow({
    required this.request,
    required this.onApprove,
    required this.onReject,
  });

  final OwnerStaffRequest request;
  final VoidCallback onApprove;
  final VoidCallback onReject;

  Color _pillColor(Brightness b) => switch (request.type) {
        'advance' => AppColors.warning,
        'settlement' =>
          b == Brightness.dark ? AppColors.successDark : AppColors.success,
        'salary_payment' => const Color(0xFF4F8FF7),
        'penalty' =>
          b == Brightness.dark ? AppColors.dangerDark : AppColors.danger,
        _ => AppColors.warning,
      };

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final isDark = theme.brightness == Brightness.dark;
    final muted = theme.colorScheme.onSurfaceVariant;
    final pill = _pillColor(theme.brightness);
    final isSalary = request.type == 'salary_payment';
    final primaryBg = isSalary
        ? AppColors.warning
        : (isDark ? AppColors.successDark : AppColors.success);
    final primaryFg = isSalary ? Colors.black87 : Colors.white;
    final rejectColor = isDark ? AppColors.dangerDark : AppColors.danger;

    return Container(
      key: ValueKey('staff-request-${request.type}-${request.id}'),
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: theme.colorScheme.surfaceContainerHighest
            .withValues(alpha: isDark ? 0.35 : 0.45),
        borderRadius: BorderRadius.circular(Corner.control),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 3),
                decoration: BoxDecoration(
                  color: pill.withValues(alpha: 0.18),
                  borderRadius: BorderRadius.circular(8),
                ),
                child: Text(
                  request.typeLabel,
                  style: theme.textTheme.labelSmall?.copyWith(
                    color: pill,
                    fontWeight: FontWeight.w800,
                  ),
                ),
              ),
              const SizedBox(width: 8),
              Expanded(
                child: Text(
                  request.title,
                  style: theme.textTheme.titleSmall
                      ?.copyWith(fontWeight: FontWeight.w800),
                  overflow: TextOverflow.ellipsis,
                ),
              ),
              if (request.amountLabel.isNotEmpty) ...[
                const SizedBox(width: 8),
                Text(
                  request.amountLabel,
                  style: theme.textTheme.titleSmall
                      ?.copyWith(fontWeight: FontWeight.w800),
                ),
              ],
            ],
          ),
          if (request.subtitle.isNotEmpty) ...[
            const SizedBox(height: 6),
            Text(
              request.subtitle,
              style: theme.textTheme.bodySmall?.copyWith(color: muted),
            ),
          ],
          const SizedBox(height: 10),
          Row(
            children: [
              Expanded(
                child: FilledButton(
                  key: ValueKey(
                      'staff-request-approve-${request.type}-${request.id}'),
                  style: FilledButton.styleFrom(
                    backgroundColor: primaryBg,
                    foregroundColor: primaryFg,
                    padding: const EdgeInsets.symmetric(vertical: 10),
                  ),
                  onPressed: onApprove,
                  child: Text(request.primaryActionLabel),
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: OutlinedButton(
                  key: ValueKey(
                      'staff-request-reject-${request.type}-${request.id}'),
                  style: OutlinedButton.styleFrom(
                    foregroundColor: rejectColor,
                    side: BorderSide(color: rejectColor.withValues(alpha: 0.6)),
                    padding: const EdgeInsets.symmetric(vertical: 10),
                  ),
                  onPressed: onReject,
                  child: const Text('رد'),
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }
}

/// گفت‌وگوی جمع‌وجور تأیید مساعده با کادر اختیاری «کارمزد بانکی».
class _AdvanceApproveDialog extends StatefulWidget {
  const _AdvanceApproveDialog({
    required this.request,
    required this.currency,
  });

  final OwnerStaffRequest request;
  final Currency currency;

  @override
  State<_AdvanceApproveDialog> createState() => _AdvanceApproveDialogState();
}

class _AdvanceApproveDialogState extends State<_AdvanceApproveDialog> {
  final _form = GlobalKey<FormState>();
  final _fee = TextEditingController();

  @override
  void dispose() {
    _fee.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      title: const Text('تأیید مساعده'),
      content: SingleChildScrollView(
        child: Form(
          key: _form,
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(
                '${widget.request.title} — ${widget.request.amountLabel}\n'
                'فقط اصل مبلغ به پای نیرو ثبت می‌شود و از حقوق بعدی کسر خواهد شد.',
              ),
              const SizedBox(height: 14),
              BankFeeField(controller: _fee, currency: widget.currency),
            ],
          ),
        ),
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(context),
          child: const Text('انصراف'),
        ),
        FilledButton(
          key: const ValueKey('advance-approve-submit'),
          onPressed: () {
            if (!_form.currentState!.validate()) return;
            Navigator.pop(context, (
              confirmed: true,
              bankFee: BankFeeField.parse(_fee.text),
            ));
          },
          child: const Text('تأیید و پرداخت'),
        ),
      ],
    );
  }
}

/// گفت‌وگوی کوتاه وارد کردن دلیل رد درخواست.
class _RequestRejectDialog extends StatefulWidget {
  const _RequestRejectDialog({required this.title});
  final String title;

  @override
  State<_RequestRejectDialog> createState() => _RequestRejectDialogState();
}

class _RequestRejectDialogState extends State<_RequestRejectDialog> {
  final _note = TextEditingController();

  @override
  void dispose() {
    _note.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      title: Text(widget.title),
      content: TextField(
        controller: _note,
        autofocus: true,
        maxLength: 300,
        decoration: const InputDecoration(
          labelText: 'دلیل رد',
          hintText: 'یک جمله کوتاه برای کارمند (حداقل ۳ حرف)',
          helperText: 'حداقل ۳ حرف وارد کنید',
        ),
        onChanged: (_) => setState(() {}),
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(context),
          child: const Text('انصراف'),
        ),
        FilledButton(
          onPressed: _note.text.trim().length < 3
              ? null
              : () => Navigator.pop(context, _note.text.trim()),
          child: const Text('ثبت رد'),
        ),
      ],
    );
  }
}
