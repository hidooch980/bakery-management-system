import 'package:flutter/material.dart';

import '../../../utils/formatters.dart';
import '../../../utils/json.dart';

/// متن سرور با رقم فارسی.
String fa(Object? value) => persianDigits('${value ?? ''}');

/// برچسب کوچک کنار ردیف: «ویرایش‌شده»، «قفل»، «ماه قبل».
class RecordChip extends StatelessWidget {
  const RecordChip(this.label, {super.key, required this.color, this.icon});

  final String label;
  final Color color;
  final IconData? icon;

  @override
  Widget build(BuildContext context) {
    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
      decoration: BoxDecoration(
        color: color.withValues(alpha: 0.12),
        borderRadius: BorderRadius.circular(20),
      ),
      child: Row(mainAxisSize: MainAxisSize.min, children: [
        if (icon != null) ...[
          Icon(icon, size: 13, color: color),
          const SizedBox(width: 3),
        ],
        Text(label,
            style: Theme.of(context)
                .textTheme
                .labelSmall
                ?.copyWith(color: color, fontWeight: FontWeight.w700)),
      ]),
    );
  }
}

/// یک ردیف قبل ← بعد. قبلی خط‌خورده است تا با یک نگاه دیده شود چه رفت.
class BeforeAfterRow extends StatelessWidget {
  const BeforeAfterRow(
      {super.key, required this.label, this.before, this.after});

  final String label;
  final String? before;
  final String? after;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;

    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 5),
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        SizedBox(
            width: 104,
            child: Text(fa(label),
                style: text.bodySmall
                    ?.copyWith(color: scheme.onSurfaceVariant))),
        Expanded(
          child: Wrap(
            spacing: 6,
            crossAxisAlignment: WrapCrossAlignment.center,
            children: [
              Text(
                before == null || before!.isEmpty ? '—' : fa(before),
                style: text.bodyMedium?.copyWith(
                    color: scheme.error,
                    decoration: TextDecoration.lineThrough),
              ),
              // در راست‌به‌چپ به چپ اشاره می‌کند: از قبلی به تازه.
              Icon(Icons.arrow_forward_rounded,
                  size: 14, color: scheme.onSurfaceVariant),
              Text(
                after == null || after!.isEmpty ? '—' : fa(after),
                style: text.bodyMedium?.copyWith(
                    color: Colors.green.shade700, fontWeight: FontWeight.w700),
              ),
            ],
          ),
        ),
      ]),
    );
  }
}

/// کارت «اثر مالی و انبار» در تأیید.
class EffectsCard extends StatelessWidget {
  const EffectsCard({super.key, required this.effects});

  final List<String> effects;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;

    return Container(
      padding: const EdgeInsets.all(12),
      decoration: BoxDecoration(
        color: scheme.secondaryContainer.withValues(alpha: 0.45),
        borderRadius: BorderRadius.circular(12),
      ),
      child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
        Text('اثر این تغییر',
            style: Theme.of(context)
                .textTheme
                .titleSmall
                ?.copyWith(fontWeight: FontWeight.w700)),
        const SizedBox(height: 6),
        if (effects.isEmpty)
          const Text('اثری روی حساب‌ها، انبار یا طلب‌ها ندارد.')
        else
          for (final line in effects)
            Padding(
              padding: const EdgeInsets.symmetric(vertical: 3),
              child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
                const Text('• '),
                Expanded(child: Text(fa(line))),
              ]),
            ),
      ]),
    );
  }
}

/// یک رد تاریخچه: چه کسی، کی، چرا، و چه چیزی از چه به چه.
class AuditEntryCard extends StatelessWidget {
  const AuditEntryCard({super.key, required this.entry, this.showSection = true});

  final Map<String, dynamic> entry;
  final bool showSection;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final text = Theme.of(context).textTheme;
    final event = '${entry['event']}';
    final color = switch (event) {
      'deleted' => scheme.error,
      'created' => Colors.green.shade700,
      _ => Colors.orange.shade800,
    };
    final rows = rowList(entry['rows']);
    final reason = entry['reason'] as String?;

    return Card(
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Row(children: [
            RecordChip(fa(entry['event_label']), color: color),
            const SizedBox(width: 8),
            Expanded(
                child: Text(
                    fa(showSection
                        ? '${entry['section'] ?? ''} · ${entry['subject'] ?? ''}'
                        : entry['subject']),
                    style: text.titleSmall
                        ?.copyWith(fontWeight: FontWeight.w700))),
          ]),
          const SizedBox(height: 4),
          Text(fa('${entry['user_name'] ?? 'سیستم'} · ${entry['at'] ?? ''}'),
              style: text.bodySmall?.copyWith(color: scheme.onSurfaceVariant)),
          if (reason != null && reason.isNotEmpty) ...[
            const SizedBox(height: 8),
            Container(
              padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 6),
              decoration: BoxDecoration(
                color: scheme.surfaceContainerHighest,
                borderRadius: BorderRadius.circular(8),
              ),
              child: Text('دلیل: ${fa(reason)}'),
            ),
          ],
          if (rows.isNotEmpty) ...[
            const Divider(height: 18),
            for (final r in rows)
              BeforeAfterRow(
                  label: '${r['label']}',
                  before: r['before'] as String?,
                  after: r['after'] as String?),
          ],
        ]),
      ),
    );
  }
}
