import 'dart:typed_data';

import 'package:flutter/material.dart';

import '../models/pos_device_report.dart';
import '../services/bakery_api.dart';
import '../theme/app_theme.dart';
import '../utils/formatters.dart';

/// «گزارش روزانه دستگاه» داخل «کارتخوان و سامانه»: سه جمع و ردیف هر روز.
class PosDeviceReportSection extends StatefulWidget {
  const PosDeviceReportSection({super.key, required this.api});

  final BakeryApi api;

  @override
  State<PosDeviceReportSection> createState() => _PosDeviceReportSectionState();
}

class _PosDeviceReportSectionState extends State<PosDeviceReportSection> {
  late Future<PosDeviceOverview> _data = widget.api.posDeviceReports();

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<PosDeviceOverview>(
      future: _data,
      builder: (context, snap) {
        if (snap.hasError) {
          return Padding(
            padding: const EdgeInsets.symmetric(vertical: 8),
            child: TextButton.icon(
              onPressed: () =>
                  setState(() => _data = widget.api.posDeviceReports()),
              icon: const Icon(Icons.refresh_rounded),
              label: const Text('گزارش روزانهٔ دستگاه نیامد؛ دوباره'),
            ),
          );
        }
        if (!snap.hasData) {
          return const Padding(
            padding: EdgeInsets.all(16),
            child: Center(child: CircularProgressIndicator()),
          );
        }
        return PosDeviceReportView(
          data: snap.data!,
          onPhoto: (day) => showPosDevicePhoto(
              context, widget.api.posDevicePhoto(day.photoUrl!), day.date),
        );
      },
    );
  }
}

/// نمای بخش، جدا از بارگیری تا آزمون بکشدش.
class PosDeviceReportView extends StatelessWidget {
  const PosDeviceReportView(
      {super.key, required this.data, required this.onPhoto});

  final PosDeviceOverview data;
  final void Function(PosDeviceDay day) onPhoto;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    String money(num toman) =>
        MoneyFormat.format(toman, currency: data.currency);

    Widget kpi(String label, String value, Key key) => Expanded(
          child: Column(children: [
            Text(value,
                key: key,
                textAlign: TextAlign.center,
                style: theme.textTheme.titleSmall
                    ?.copyWith(fontWeight: FontWeight.w800)),
            const SizedBox(height: 2),
            Text(label,
                textAlign: TextAlign.center,
                style: theme.textTheme.bodySmall
                    ?.copyWith(color: scheme.onSurfaceVariant)),
          ]),
        );

    return Card(
      key: const Key('pos-device-section'),
      child: Padding(
        padding: const EdgeInsets.fromLTRB(14, 14, 14, 8),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Text('گزارش روزانه دستگاه',
                style: theme.textTheme.titleMedium
                    ?.copyWith(fontWeight: FontWeight.w800)),
            const SizedBox(height: 12),
            Row(children: [
              kpi('جمع نان دستگاه', persianDigits('${data.totalDeviceBread}'),
                  const Key('pos-kpi-bread')),
              kpi('جمع دریافتی نانوا', money(data.totalBakerPayout),
                  const Key('pos-kpi-payout')),
              kpi('خیرات ۵ روز اخیر', money(data.lastFiveDaysCharity),
                  const Key('pos-kpi-charity')),
            ]),
            const Divider(height: 22),
            if (data.days.isEmpty)
              Padding(
                padding: const EdgeInsets.symmetric(vertical: 10),
                child: Text('هنوز گزارشی از دستگاه نیامده.',
                    style: theme.textTheme.bodyMedium
                        ?.copyWith(color: scheme.onSurfaceVariant)),
              )
            else
              for (final day in data.days)
                _DayRow(day: day, money: money, onPhoto: onPhoto),
          ],
        ),
      ),
    );
  }
}

class _DayRow extends StatelessWidget {
  const _DayRow(
      {required this.day, required this.money, required this.onPhoto});

  final PosDeviceDay day;
  final String Function(num toman) money;
  final void Function(PosDeviceDay day) onPhoto;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final dark = theme.brightness == Brightness.dark;
    final good = dark ? AppColors.successDark : AppColors.success;
    final bad = dark ? AppColors.dangerDark : AppColors.danger;
    final (badge, color) = switch (day.status) {
      'matched' => ('برابر', good),
      'mismatch' => (
          persianDigits('${(day.diff ?? 0) > 0 ? '+' : ''}${day.diff ?? 0}'),
          bad
        ),
      _ => ('ارسال نشده', AppColors.warning),
    };
    final small =
        theme.textTheme.bodySmall?.copyWith(color: scheme.onSurfaceVariant);

    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 6),
      child: Row(children: [
        Expanded(
          child:
              Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Row(children: [
              Text(JalaliFormat.shortDate(day.date),
                  style: theme.textTheme.bodyMedium
                      ?.copyWith(fontWeight: FontWeight.w700)),
              const SizedBox(width: 8),
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 1),
                decoration: BoxDecoration(
                  color: color.withValues(alpha: 0.12),
                  borderRadius: BorderRadius.circular(Corner.pill),
                ),
                child: Text(badge,
                    style: theme.textTheme.labelSmall
                        ?.copyWith(color: color, fontWeight: FontWeight.w700)),
              ),
            ]),
            const SizedBox(height: 2),
            Row(children: [
              Flexible(
                child: Text(
                  persianDigits(day.breadCount == null
                      ? 'ثبت ما ${day.cardBreadCount} · چانه ${day.chaneCount}'
                      : 'دستگاه ${day.breadCount} · ثبت ما ${day.cardBreadCount} · چانه ${day.chaneCount}'),
                  style: day.overChane
                      ? small?.copyWith(color: bad, fontWeight: FontWeight.w700)
                      : small,
                ),
              ),
              if (day.overChane) ...[
                const SizedBox(width: 4),
                Tooltip(
                  message: 'نان دستگاه بیشتر از کل چانهٔ ثبت‌شدهٔ روز است',
                  child: Icon(Icons.warning_amber_rounded,
                      key: const Key('pos-over-chane'), size: 14, color: bad),
                ),
              ],
            ]),
            if (day.bakerPayout != null)
              Text(
                'دریافتی نانوا ${money(day.bakerPayout!)}'
                '${(day.charityAmount ?? 0) > 0 ? ' · خیرات ${money(day.charityAmount!)}' : ''}',
                style: small,
              ),
          ]),
        ),
        if (day.photoUrl != null)
          IconButton(
            tooltip: 'عکس گزارش',
            onPressed: () => onPhoto(day),
            icon: const Icon(Icons.image_outlined),
          ),
      ]),
    );
  }
}

/// عکس تمام‌صفحه با بزرگ‌نمایی؛ بایت‌ها با توکن ورود گرفته می‌شوند.
Future<void> showPosDevicePhoto(
    BuildContext context, Future<List<int>> bytes, DateTime date) {
  return showDialog<void>(
    context: context,
    builder: (_) => Dialog.fullscreen(
      backgroundColor: Colors.black,
      child: Stack(children: [
        Positioned.fill(
          child: FutureBuilder<List<int>>(
            future: bytes,
            builder: (context, snap) {
              if (snap.hasError) {
                return const Center(
                    child: Text('عکس باز نشد.',
                        style: TextStyle(color: Colors.white)));
              }
              if (!snap.hasData) {
                return const Center(child: CircularProgressIndicator());
              }
              return InteractiveViewer(
                maxScale: 5,
                child:
                    Center(child: Image.memory(Uint8List.fromList(snap.data!))),
              );
            },
          ),
        ),
        PositionedDirectional(
          top: 8,
          end: 8,
          child: SafeArea(
            child: IconButton(
              color: Colors.white,
              tooltip: 'بستن',
              onPressed: () => Navigator.of(context).pop(),
              icon: const Icon(Icons.close_rounded),
            ),
          ),
        ),
        PositionedDirectional(
          top: 18,
          start: 16,
          child: SafeArea(
            child: Text(persianDigits(JalaliFormat.date(date)),
                style: const TextStyle(color: Colors.white)),
          ),
        ),
      ]),
    ),
  );
}
