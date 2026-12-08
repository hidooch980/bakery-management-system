import 'package:flutter/material.dart';

import 'complete_delivery_sheet.dart';
import '../../models/owner_home.dart';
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
  const OwnerHomeTab({super.key, required this.api});

  final BakeryApi api;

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

  void _reload() => setState(() => _home = widget.api.ownerHome());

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
              home: snapshot.data!, onTask: (t) => _open(context, t));
        },
      ),
    );
  }

  /// هر دکمه صفحهٔ موجودِ همان کار را باز می‌کند؛ گزارش تازه‌ای ساخته نمی‌شود.
  Future<void> _open(BuildContext context, OwnerTask task) async {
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
  const OwnerHomeView({super.key, required this.home, required this.onTask});

  final OwnerHome home;
  final void Function(OwnerTask task) onTask;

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
        const SizedBox(height: 14),
        _Figures(home: home),
        const SizedBox(height: 14),
        _PathCard(path: home.path),
        const SizedBox(height: 22),
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 4),
          child: Text('کارهای امروز',
              style: theme.textTheme.titleMedium
                  ?.copyWith(fontWeight: FontWeight.w800)),
        ),
        const SizedBox(height: 10),
        if (home.tasks.isEmpty)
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
  const _PathCard({required this.path});
  final OwnerPath path;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final base = theme.textTheme.titleMedium?.copyWith(height: 1.9);
    return Card(
      child: Padding(
        padding: const EdgeInsets.fromLTRB(16, 16, 16, 14),
        child:
            Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Text('از آرد تا نان',
              style: theme.textTheme.titleMedium
                  ?.copyWith(fontWeight: FontWeight.w800)),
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
          if (path.trend != null) ...[
            const SizedBox(height: 12),
            Text(path.trend!,
                textAlign: TextAlign.center,
                style: theme.textTheme.bodySmall?.copyWith(color: muted)),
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
