import 'dart:async';

import 'package:flutter/material.dart';

import '../models/power_outage.dart';
import '../services/api_client.dart';
import '../services/bakery_api.dart';
import '../utils/formatters.dart';

/// رنگ نارنجی ملایم هشدار خاموشی (متمایز از زرد دکمه‌های اصلی برنامه).
const _kOutageAmber = Color(0xFFF59E0B);

/// رنگ سبز وضعیت عادی برق.
const _kOutageGreen = Color(0xFF22C55E);

/// کارت جمع‌وجور وضعیت و ساعت خاموشی برق روی خانهٔ همهٔ نقش‌ها.
/// مدیر کامل است؛ بقیه با [PowerOutageCard.readOnly] فقط ساعت امروز و
/// فردا، شمارش معکوس و آخرین بررسی را می‌بینند.
///
/// زیر ردیف «امروز» و بالای «ثبت سریع» قرار می‌گیرد:
/// - وقتی خاموشی امروز هست: کارت هشدار با حاشیهٔ نارنجی ملایم، ساعت هر منطقه و شمارش معکوس زنده.
/// - وقتی همهٔ مناطق امروز عادی بررسی شده‌اند: نوار تک‌ردیفی ساده با نقطهٔ سبز.
/// - وقتی هنوز بررسی نشده: نوار تک‌ردیفی خنثی «بررسی نشده» بدون دادهٔ جعلی.
class PowerOutageCard extends StatefulWidget {
  const PowerOutageCard({
    super.key,
    this.api,
    this.initialData,
    this.nowOverride,
    this.onLoad,
    this.onUpdate,
    this.onRefresh,
    this.readOnly = false,
  });

  /// فقط‌نمایش برای فروشنده/شاطر/خمیرگیر/چانه‌گیر: بدون تازه‌سازی،
  /// قطع اتصال، ویرایش شناسه یا ثبت دستی؛ آن‌ها فقط کار مدیر است.
  final bool readOnly;
  final BakeryApi? api;
  final PowerOutageOverview? initialData;
  final DateTime? nowOverride;
  final Future<PowerOutageOverview> Function()? onLoad;
  final Future<PowerOutageOverview> Function({
    required String areaKey,
    required String status,
    String? startTime,
    String? endTime,
    String? reason,
  })? onUpdate;
  final Future<PowerOutageRefreshResult> Function()? onRefresh;

  @override
  State<PowerOutageCard> createState() => _PowerOutageCardState();
}

class _PowerOutageCardState extends State<PowerOutageCard> {
  PowerOutageOverview? _data;
  bool _failed = false;
  Timer? _ticker;

  @override
  void initState() {
    super.initState();
    _data = widget.initialData;
    if (_data == null) {
      _load();
    } else {
      _syncTicker();
      _autoRefreshIfStale();
    }
  }

  @override
  void didUpdateWidget(covariant PowerOutageCard oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (widget.initialData != null &&
        widget.initialData != oldWidget.initialData) {
      _data = widget.initialData;
      _failed = false;
      _syncTicker();
    }
  }

  @override
  void dispose() {
    _ticker?.cancel();
    super.dispose();
  }

  Future<void> _load() async {
    try {
      final loader = widget.onLoad ??
          widget.api?.getPowerOutages;
      if (loader == null) return;
      final fresh = await loader();
      if (!mounted) return;
      setState(() {
        _data = fresh;
        _failed = false;
      });
      _syncTicker();
      // به‌روزرسانی کاملاً خودکار: دادهٔ کهنه‌تر از یک ساعت با بازشدن
      // اپ خودش تازه می‌شود؛ مدیر دکمه‌ای نمی‌زند.
      _autoRefreshIfStale();
    } catch (_) {
      // خطا یا قطعی اینترنت هرگز نباید خانهٔ مدیر را مسدود یا خراب کند.
      if (!mounted) return;
      setState(() {
        _failed = true;
      });
    }
  }

  bool _autoRefreshStarted = false;

  void _autoRefreshIfStale() {
    if (widget.readOnly) return;
    final data = _data;
    if (_autoRefreshStarted || data == null) return;
    if (!data.connected || !data.isStale) return;
    _autoRefreshStarted = true;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (mounted) _handleRefresh();
    });
  }

  void _syncTicker() {
    _ticker?.cancel();
    _ticker = null;
    if (_data?.hasOutageToday == true && widget.nowOverride == null) {
      _ticker = Timer.periodic(const Duration(seconds: 30), (_) {
        if (mounted) setState(() {});
      });
    }
  }

  Future<PowerOutageOverview> _handleUpdate({
    required String areaKey,
    required String status,
    String? startTime,
    String? endTime,
    String? reason,
  }) async {
    final updater = widget.onUpdate ??
        (widget.api != null
            ? ({
                required String areaKey,
                required String status,
                String? startTime,
                String? endTime,
                String? reason,
              }) =>
                widget.api!.updatePowerOutage(
                  areaKey: areaKey,
                  status: status,
                  startTime: startTime,
                  endTime: endTime,
                  reason: reason,
                )
            : null);
    if (updater == null) {
      return _data!;
    }
    final updated = await updater(
      areaKey: areaKey,
      status: status,
      startTime: startTime,
      endTime: endTime,
      reason: reason,
    );
    if (mounted) {
      setState(() {
        _data = updated;
        _failed = false;
      });
      _syncTicker();
    }
    return updated;
  }

  Future<PowerOutageRefreshResult> _handleRefresh() async {
    final refresher = widget.onRefresh ??
        widget.api?.refreshPowerOutages;
    if (refresher == null) {
      return PowerOutageRefreshResult(
        overview: _data!,
        refreshed: false,
        message: 'اتصال به سرور در دسترس نیست.',
      );
    }
    final result = await refresher();
    if (mounted) {
      setState(() {
        _data = result.overview;
        _failed = false;
      });
      _syncTicker();
    }
    return result;
  }

  Future<void> _openDetails() async {
    final current = _data;
    if (current == null) return;
    await showModalBottomSheet<void>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      builder: (_) => PowerOutageDetailsSheet(
        initialData: current,
        nowOverride: widget.nowOverride,
        onUpdate: _handleUpdate,
        onRefresh: _handleRefresh,
        api: widget.api,
        readOnly: widget.readOnly,
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final data = _data;
    if (data == null) {
      if (_failed) return const SizedBox.shrink();
      return const SizedBox.shrink();
    }

    if (data.hasOutageToday ||
        data.areas.any((a) => a.syncError != null) ||
        data.areas.any((a) => a.tomorrow.isNotEmpty)) {
      return _buildAlertCard(context, data);
    }
    if (data.allNormalToday) {
      return _buildNormalStrip(context, data);
    }
    return _buildUnknownStrip(context);
  }

  Widget _buildAlertCard(BuildContext context, PowerOutageOverview data) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final cardColor =
        theme.cardTheme.color ?? theme.colorScheme.surfaceContainerLow;
    final nowMinutes = data.currentTehranMinutesOfDay(widget.nowOverride);
    final checkedLabel = data.lastCheckedTimeLabel;

    return Material(
      color: cardColor,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(16),
        side: BorderSide(
          color: _kOutageAmber.withValues(alpha: 0.42),
          width: 1,
        ),
      ),
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: _openDetails,
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Row(
                children: [
                  Container(
                    width: 26,
                    height: 26,
                    decoration: BoxDecoration(
                      color: _kOutageAmber.withValues(alpha: 0.16),
                      shape: BoxShape.circle,
                    ),
                    alignment: Alignment.center,
                    child: const Icon(
                      Icons.bolt_rounded,
                      size: 16,
                      color: _kOutageAmber,
                    ),
                  ),
                  const SizedBox(width: 8),
                  Text(
                    data.hasOutageToday
                        ? 'خاموشی برق امروز'
                        : 'خاموشی برق فردا',
                    style: theme.textTheme.titleSmall?.copyWith(
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                  const Spacer(),
                  if (checkedLabel != null) ...[
                    Icon(Icons.refresh_rounded, size: 13, color: muted),
                    const SizedBox(width: 4),
                    Text(
                      'آخرین بررسی $checkedLabel',
                      style: theme.textTheme.labelSmall?.copyWith(color: muted),
                    ),
                  ],
                ],
              ),
              if (data.connected && data.nextCheckTimeLabel != null) ...[
                const SizedBox(height: 4),
                Text(
                  data.isStale
                      ? 'دادهٔ قبلی است و چک تازه انجام نشده؛ چک خودکار بعدی ساعت ${data.nextCheckTimeLabel}'
                      : 'چک خودکار هر ساعت؛ چک بعدی ساعت ${data.nextCheckTimeLabel}',
                  style: theme.textTheme.labelSmall?.copyWith(
                    color: data.isStale ? _kOutageAmber : muted,
                  ),
                ),
              ],
              const SizedBox(height: 10),
              for (var i = 0; i < data.areas.length; i++) ...[
                if (i > 0) const SizedBox(height: 8),
                _buildAreaRow(context, data.areas[i], nowMinutes),
              ],
            ],
          ),
        ),
      ),
    );
  }

  Widget _buildAreaRow(
    BuildContext context,
    PowerOutageArea area,
    int nowMinutes,
  ) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;

    if (area.isToday) {
      final countdown = area.countdownLabel(nowMinutes);
      final finished = area.isFinished(nowMinutes);
      final ongoing = area.isOngoing(nowMinutes);
      final badgeColor = finished
          ? muted
          : ongoing
              ? theme.colorScheme.error
              : _kOutageAmber;

      return Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
            Text(
              area.areaName,
              style: theme.textTheme.bodyMedium?.copyWith(color: muted),
            ),
            const SizedBox(width: 10),
            Expanded(
              child: Text(
                area.timeRangeLabel ?? '',
                style: theme.textTheme.bodyMedium?.copyWith(
                  fontWeight: FontWeight.w800,
                ),
                maxLines: 1,
                overflow: TextOverflow.ellipsis,
              ),
            ),
            if (countdown != null) ...[
              const SizedBox(width: 8),
              Container(
                padding: const EdgeInsets.symmetric(horizontal: 10, vertical: 4),
                decoration: BoxDecoration(
                  color: badgeColor.withValues(alpha: 0.16),
                  borderRadius: BorderRadius.circular(999),
                ),
                child: Text(
                  countdown,
                  style: theme.textTheme.labelSmall?.copyWith(
                    color: badgeColor,
                    fontWeight: FontWeight.w700,
                  ),
                ),
              ),
            ],
            ],
          ),
          if (area.tomorrow.isNotEmpty) _tomorrowLine(context, area),
        ],
      );
    }

    if (area.syncError != null) {
      return Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Text(
                area.areaName,
                style: theme.textTheme.bodyMedium?.copyWith(color: muted),
              ),
              const SizedBox(width: 10),
              const Expanded(
                child: Text(
                  'به‌روز نشد',
                  style: TextStyle(
                    color: _kOutageAmber,
                    fontWeight: FontWeight.w800,
                  ),
                ),
              ),
              Container(
                width: 8,
                height: 8,
                decoration: const BoxDecoration(
                  color: _kOutageAmber,
                  shape: BoxShape.circle,
                ),
              ),
            ],
          ),
          const SizedBox(height: 2),
          Text(
            persianDigits(area.syncError!),
            style: theme.textTheme.labelSmall?.copyWith(color: _kOutageAmber),
          ),
        ],
      );
    }

    if (area.status == 'normal') {
      return Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Text(
                area.areaName,
                style: theme.textTheme.bodyMedium?.copyWith(color: muted),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: Text(
                  'بدون خاموشی امروز',
                  style: theme.textTheme.bodyMedium?.copyWith(color: muted),
                ),
              ),
              Container(
                width: 8,
                height: 8,
                decoration: const BoxDecoration(
                  color: _kOutageGreen,
                  shape: BoxShape.circle,
                ),
              ),
            ],
          ),
          if (area.tomorrow.isNotEmpty) _tomorrowLine(context, area),
        ],
      );
    }

    return Row(
      children: [
        Text(
          area.areaName,
          style: theme.textTheme.bodyMedium?.copyWith(color: muted),
        ),
        const SizedBox(width: 10),
        Expanded(
          child: Text(
            'بررسی نشده',
            style: theme.textTheme.bodyMedium?.copyWith(color: muted),
          ),
        ),
        Container(
          width: 8,
          height: 8,
          decoration: BoxDecoration(
            color: muted.withValues(alpha: 0.5),
            shape: BoxShape.circle,
          ),
        ),
      ],
    );
  }

  Widget _tomorrowLine(BuildContext context, PowerOutageArea area) {
    return Padding(
      padding: const EdgeInsets.only(top: 2),
      child: Text(
        'فردا: ${area.tomorrow.map((w) => w.timeRangeLabel).join(' و ')}',
        style: Theme.of(context).textTheme.labelSmall?.copyWith(
              color: _kOutageAmber,
              fontWeight: FontWeight.w700,
            ),
      ),
    );
  }

  Widget _buildNormalStrip(BuildContext context, PowerOutageOverview data) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final cardColor =
        theme.cardTheme.color ?? theme.colorScheme.surfaceContainerLow;
    final checkedLabel = data.lastCheckedTimeLabel;

    return Material(
      color: cardColor,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(14),
        side: BorderSide(
          color: theme.colorScheme.outlineVariant.withValues(alpha: 0.35),
          width: 1,
        ),
      ),
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: _openDetails,
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
          child: Row(
            children: [
              Container(
                width: 9,
                height: 9,
                decoration: const BoxDecoration(
                  color: _kOutageGreen,
                  shape: BoxShape.circle,
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: Text(
                  'وضعیت برق: عادی — هیدوچ و سیب بدون خاموشی',
                  style: theme.textTheme.bodySmall?.copyWith(
                    fontWeight: FontWeight.w700,
                  ),
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                ),
              ),
              if (checkedLabel != null) ...[
                const SizedBox(width: 8),
                Text(
                  'بررسی $checkedLabel',
                  style: theme.textTheme.labelSmall?.copyWith(color: muted),
                ),
              ],
              const SizedBox(width: 4),
              Icon(Icons.chevron_left_rounded, size: 18, color: muted),
            ],
          ),
        ),
      ),
    );
  }

  Widget _buildUnknownStrip(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final cardColor =
        theme.cardTheme.color ?? theme.colorScheme.surfaceContainerLow;

    return Material(
      color: cardColor,
      shape: RoundedRectangleBorder(
        borderRadius: BorderRadius.circular(14),
        side: BorderSide(
          color: theme.colorScheme.outlineVariant.withValues(alpha: 0.35),
          width: 1,
        ),
      ),
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: _openDetails,
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 12),
          child: Row(
            children: [
              Icon(Icons.bolt_rounded, size: 18, color: muted),
              const SizedBox(width: 8),
              Expanded(
                child: Text(
                  'وضعیت برق: بررسی نشده',
                  style: theme.textTheme.bodySmall?.copyWith(
                    fontWeight: FontWeight.w700,
                  ),
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                ),
              ),
              if (!widget.readOnly) ...[
                const SizedBox(width: 8),
                Text(
                  'ثبت یا بررسی',
                  style: theme.textTheme.labelSmall?.copyWith(color: muted),
                ),
              ],
              const SizedBox(width: 4),
              Icon(Icons.chevron_left_rounded, size: 18, color: muted),
            ],
          ),
        ),
      ),
    );
  }
}

/// برگهٔ جزئیات و به‌روزرسانی سریع وضعیت خاموشی برق مناطق.
class PowerOutageDetailsSheet extends StatefulWidget {
  const PowerOutageDetailsSheet({
    super.key,
    required this.initialData,
    required this.onUpdate,
    required this.onRefresh,
    this.nowOverride,
    this.api,
    this.readOnly = false,
  });

  final bool readOnly;
  final PowerOutageOverview initialData;
  final DateTime? nowOverride;
  final Future<PowerOutageOverview> Function({
    required String areaKey,
    required String status,
    String? startTime,
    String? endTime,
    String? reason,
  }) onUpdate;
  final Future<PowerOutageRefreshResult> Function() onRefresh;
  final BakeryApi? api;

  @override
  State<PowerOutageDetailsSheet> createState() =>
      _PowerOutageDetailsSheetState();
}

class _PowerOutageDetailsSheetState extends State<PowerOutageDetailsSheet> {
  late PowerOutageOverview _data;
  bool _refreshing = false;
  String? _busyAreaKey;
  String? _bannerMessage;
  bool _bannerIsError = false;

  @override
  void initState() {
    super.initState();
    _data = widget.initialData;
  }

  Future<void> _doRefresh() async {
    setState(() {
      _refreshing = true;
      _bannerMessage = null;
    });
    try {
      final result = await widget.onRefresh();
      if (!mounted) return;
      setState(() {
        _data = result.overview;
        _bannerMessage = result.message.isNotEmpty
            ? result.message
            : (result.refreshed
                ? 'وضعیت خاموشی به‌روزرسانی شد.'
                : 'امکان دریافت خودکار نبود.');
        _bannerIsError = !result.refreshed;
      });
    } on ApiException catch (e) {
      if (!mounted) return;
      setState(() {
        _bannerMessage = e.message;
        _bannerIsError = true;
      });
    } catch (_) {
      if (!mounted) return;
      setState(() {
        _bannerMessage = 'ارتباط با سرور برقرار نشد.';
        _bannerIsError = true;
      });
    } finally {
      if (mounted) {
        setState(() => _refreshing = false);
      }
    }
  }

  Future<void> _openConnectDialog() async {
    final api = widget.api;
    if (api == null) {
      setState(() {
        _bannerMessage = 'اتصال به سرور در دسترس نیست.';
        _bannerIsError = true;
      });
      return;
    }
    final result = await showDialog<PowerOutageRefreshResult>(
      context: context,
      builder: (_) => _BarghemanConnectDialog(api: api),
    );
    if (result == null || !mounted) return;
    setState(() {
      _data = result.overview;
      _bannerMessage = result.message;
      _bannerIsError = !result.refreshed;
    });
  }

  Future<void> _disconnect() async {
    final api = widget.api;
    if (api == null) return;
    setState(() => _refreshing = true);
    try {
      final updated = await api.disconnectBargheman();
      if (!mounted) return;
      setState(() {
        _data = updated;
        _bannerMessage = 'اتصال «برق من» قطع شد.';
        _bannerIsError = false;
      });
    } catch (_) {
      if (!mounted) return;
      setState(() {
        _bannerMessage = 'قطع اتصال انجام نشد.';
        _bannerIsError = true;
      });
    } finally {
      if (mounted) setState(() => _refreshing = false);
    }
  }

  Future<void> _retryArea(PowerOutageArea area) async {
    final api = widget.api;
    if (api == null) return;
    setState(() {
      _busyAreaKey = area.areaKey;
      _bannerMessage = null;
    });
    try {
      final result = await api.refreshPowerOutageArea(area.areaKey);
      if (!mounted) return;
      setState(() {
        _data = result.overview;
        _bannerMessage = result.message;
        _bannerIsError = !result.refreshed;
      });
    } on ApiException catch (e) {
      if (!mounted) return;
      setState(() {
        _bannerMessage = e.message;
        _bannerIsError = true;
      });
    } catch (_) {
      if (!mounted) return;
      setState(() {
        _bannerMessage = 'ارتباط با سرور برقرار نشد.';
        _bannerIsError = true;
      });
    } finally {
      if (mounted) setState(() => _busyAreaKey = null);
    }
  }

  Future<void> _markNormal(PowerOutageArea area) async {
    setState(() {
      _busyAreaKey = area.areaKey;
      _bannerMessage = null;
    });
    try {
      final updated = await widget.onUpdate(
        areaKey: area.areaKey,
        status: 'normal',
      );
      if (!mounted) return;
      setState(() {
        _data = updated;
        _bannerMessage = 'وضعیت ${area.areaName} بدون خاموشی ثبت شد.';
        _bannerIsError = false;
      });
    } on ApiException catch (e) {
      if (!mounted) return;
      setState(() {
        _bannerMessage = e.message;
        _bannerIsError = true;
      });
    } catch (_) {
      if (!mounted) return;
      setState(() {
        _bannerMessage = 'خطا در ذخیرهٔ وضعیت خاموشی.';
        _bannerIsError = true;
      });
    } finally {
      if (mounted) {
        setState(() => _busyAreaKey = null);
      }
    }
  }

  Future<void> _openScheduleDialog(PowerOutageArea area) async {
    final result = await showDialog<_OutageTimeInput>(
      context: context,
      builder: (_) => _OutageTimeDialog(
        areaName: area.areaName,
        initialStart: area.startTime ?? '14:00',
        initialEnd: area.endTime ?? '16:00',
        initialReason: area.reason ?? '',
      ),
    );
    if (result == null || !mounted) return;

    setState(() {
      _busyAreaKey = area.areaKey;
      _bannerMessage = null;
    });
    try {
      final updated = await widget.onUpdate(
        areaKey: area.areaKey,
        status: 'scheduled',
        startTime: result.startTime,
        endTime: result.endTime,
        reason: result.reason.isEmpty ? null : result.reason,
      );
      if (!mounted) return;
      setState(() {
        _data = updated;
        _bannerMessage = persianDigits(
            'خاموشی ${area.areaName} از ${result.startTime} تا ${result.endTime} ثبت شد.');
        _bannerIsError = false;
      });
    } on ApiException catch (e) {
      if (!mounted) return;
      setState(() {
        _bannerMessage = e.message;
        _bannerIsError = true;
      });
    } catch (_) {
      if (!mounted) return;
      setState(() {
        _bannerMessage = 'خطا در ثبت ساعت خاموشی.';
        _bannerIsError = true;
      });
    } finally {
      if (mounted) {
        setState(() => _busyAreaKey = null);
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final nowMinutes = _data.currentTehranMinutesOfDay(widget.nowOverride);
    final checkedLabel = _data.lastCheckedTimeLabel;

    return Padding(
      padding: EdgeInsets.fromLTRB(
        18,
        16,
        18,
        24 + MediaQuery.of(context).viewInsets.bottom,
      ),
      child: SingleChildScrollView(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Row(
              children: [
                const Icon(Icons.bolt_rounded, color: _kOutageAmber, size: 22),
                const SizedBox(width: 8),
                Expanded(
                  child: Text(
                    'وضعیت خاموشی برق',
                    style: theme.textTheme.titleMedium?.copyWith(
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                ),
                if (checkedLabel != null)
                  Text(
                    'بررسی $checkedLabel',
                    style: theme.textTheme.labelSmall?.copyWith(color: muted),
                  ),
                IconButton(
                  icon: const Icon(Icons.close_rounded),
                  onPressed: () => Navigator.of(context).pop(),
                ),
              ],
            ),
            if (_data.connected && _data.nextCheckTimeLabel != null) ...[
              const SizedBox(height: 4),
              Text(
                _data.isStale
                    ? 'دادهٔ قبلی در سامانه مانده و چک تازه انجام نشده است؛ چک خودکار بعدی ساعت ${_data.nextCheckTimeLabel}'
                    : 'ساعت‌ها در سامانه ذخیره می‌شوند و هر ساعت خودکار تازه می‌شوند؛ چک بعدی ساعت ${_data.nextCheckTimeLabel}',
                style: theme.textTheme.labelSmall?.copyWith(
                  color: _data.isStale ? _kOutageAmber : muted,
                ),
              ),
            ],
            if (!widget.readOnly) ...[
              const SizedBox(height: 10),
              OutlinedButton.icon(
                onPressed: _refreshing ? null : _doRefresh,
                icon: _refreshing
                    ? const SizedBox(
                        width: 16,
                        height: 16,
                        child: CircularProgressIndicator(strokeWidth: 2),
                      )
                    : const Icon(Icons.sync_rounded, size: 18),
                label: const Text('به‌روزرسانی از برق من'),
              ),
              const SizedBox(height: 8),
              if (_data.connected)
                OutlinedButton.icon(
                  onPressed: _refreshing ? null : _disconnect,
                  icon: const Icon(Icons.link_off_rounded, size: 18),
                  label: const Text('حساب برق من وصل است — قطع اتصال'),
                )
              else
                FilledButton.icon(
                  onPressed: _refreshing ? null : _openConnectDialog,
                  icon: const Icon(Icons.bolt_rounded, size: 18),
                  label: const Text('اتصال حساب برق من با کد پیامکی'),
                ),
            ],
            if (_data.planningHint != null &&
                _data.planningHint!.isNotEmpty) ...[
              const SizedBox(height: 10),
              Text(
                persianDigits(_data.planningHint!),
                style: theme.textTheme.bodySmall?.copyWith(
                  color: _kOutageAmber,
                  fontWeight: FontWeight.w700,
                ),
              ),
            ],
            if (_bannerMessage != null) ...[
              const SizedBox(height: 10),
              Container(
                padding:
                    const EdgeInsets.symmetric(horizontal: 12, vertical: 10),
                decoration: BoxDecoration(
                  color: (_bannerIsError ? _kOutageAmber : _kOutageGreen)
                      .withValues(alpha: 0.14),
                  borderRadius: BorderRadius.circular(12),
                ),
                child: Text(
                  _bannerMessage!,
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: _bannerIsError ? _kOutageAmber : _kOutageGreen,
                  ),
                ),
              ),
            ],
            const SizedBox(height: 14),
            for (final area in _data.areas) ...[
              _AreaDetailTile(
                area: area,
                nowMinutes: nowMinutes,
                busy: _busyAreaKey == area.areaKey,
                readOnly: widget.readOnly,
                onMarkNormal: () => _markNormal(area),
                onSchedule: () => _openScheduleDialog(area),
                onRetry: () => _retryArea(area),
              ),
              const SizedBox(height: 10),
            ],
          ],
        ),
      ),
    );
  }
}

class _AreaDetailTile extends StatelessWidget {
  const _AreaDetailTile({
    required this.area,
    required this.nowMinutes,
    required this.busy,
    required this.onMarkNormal,
    required this.onSchedule,
    required this.onRetry,
    this.readOnly = false,
  });

  final bool readOnly;
  final PowerOutageArea area;
  final int nowMinutes;
  final bool busy;
  final VoidCallback onMarkNormal;
  final VoidCallback onSchedule;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final countdown = area.countdownLabel(nowMinutes);

    final statusText = area.syncError != null
        ? 'به‌روز نشد'
        : area.isToday
        ? '${area.timeRangeLabel ?? ''}${countdown != null ? ' • $countdown' : ''}'
        : area.status == 'normal'
            ? 'بدون خاموشی امروز'
            : 'هنوز بررسی نشده';

    final statusColor = area.syncError != null
        ? _kOutageAmber
        : area.isToday
            ? _kOutageAmber
        : area.status == 'normal'
            ? _kOutageGreen
            : muted;

    return Card(
      margin: EdgeInsets.zero,
      child: Padding(
        padding: const EdgeInsets.all(14),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Row(
              children: [
                Expanded(
                  child: Text(
                    area.areaName,
                    style: theme.textTheme.titleSmall?.copyWith(
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                ),
                if (!readOnly && area.billId != null && area.billId!.isNotEmpty)
                  Text(
                    persianDigits('شناسه قبض: ${area.billId}'),
                    style: theme.textTheme.labelSmall?.copyWith(color: muted),
                  ),
              ],
            ),
            const SizedBox(height: 6),
            Text(
              statusText,
              style: theme.textTheme.bodyMedium?.copyWith(
                color: statusColor,
                fontWeight: FontWeight.w700,
              ),
            ),
            if (area.syncError != null) ...[
              const SizedBox(height: 4),
              Text(
                persianDigits(area.syncError!),
                style: theme.textTheme.bodySmall?.copyWith(
                  color: _kOutageAmber,
                  fontWeight: FontWeight.w700,
                ),
              ),
              if (!readOnly) ...[
                const SizedBox(height: 8),
                OutlinedButton.icon(
                  onPressed: busy ? null : onRetry,
                  icon: const Icon(Icons.refresh_rounded, size: 18),
                  label: const Text('تلاش دوبارهٔ همین منطقه'),
                ),
              ],
            ],
            if (area.tomorrow.isNotEmpty) ...[
              const SizedBox(height: 4),
              Text(
                'فردا: ${area.tomorrow.map((w) => w.timeRangeLabel).join(' و ')}',
                style: theme.textTheme.bodySmall?.copyWith(
                  color: _kOutageAmber,
                  fontWeight: FontWeight.w700,
                ),
              ),
            ],
            if (area.isToday &&
                area.reason != null &&
                area.reason!.isNotEmpty) ...[
              const SizedBox(height: 4),
              Text(
                area.reason!,
                style: theme.textTheme.bodySmall?.copyWith(color: muted),
              ),
            ],
            if (!readOnly) ...[
              const SizedBox(height: 10),
              Row(
                children: [
                  Expanded(
                    child: OutlinedButton(
                      onPressed: busy ? null : onSchedule,
                      child: const Text('خاموشی امروز'),
                    ),
                  ),
                  const SizedBox(width: 8),
                  Expanded(
                    child: OutlinedButton(
                      onPressed: busy ? null : onMarkNormal,
                      child: const Text('بدون خاموشی امروز'),
                    ),
                  ),
                ],
              ),
            ],
          ],
        ),
      ),
    );
  }
}

class _OutageTimeInput {
  const _OutageTimeInput({
    required this.startTime,
    required this.endTime,
    required this.reason,
  });

  final String startTime;
  final String endTime;
  final String reason;
}

class _OutageTimeDialog extends StatefulWidget {
  const _OutageTimeDialog({
    required this.areaName,
    required this.initialStart,
    required this.initialEnd,
    required this.initialReason,
  });

  final String areaName;
  final String initialStart;
  final String initialEnd;
  final String initialReason;

  @override
  State<_OutageTimeDialog> createState() => _OutageTimeDialogState();
}

class _OutageTimeDialogState extends State<_OutageTimeDialog> {
  late final TextEditingController _startCtrl;
  late final TextEditingController _endCtrl;
  late final TextEditingController _reasonCtrl;
  String? _error;

  @override
  void initState() {
    super.initState();
    _startCtrl = TextEditingController(text: widget.initialStart);
    _endCtrl = TextEditingController(text: widget.initialEnd);
    _reasonCtrl = TextEditingController(text: widget.initialReason);
  }

  @override
  void dispose() {
    _startCtrl.dispose();
    _endCtrl.dispose();
    _reasonCtrl.dispose();
    super.dispose();
  }

  String? _normalizeHhMm(String raw) {
    final latin = latinDigits(raw).trim();
    final m = RegExp(r'^([01]?\d|2[0-3]):([0-5]\d)$').firstMatch(latin);
    if (m == null) return null;
    final h = int.parse(m.group(1)!).toString().padLeft(2, '0');
    final min = int.parse(m.group(2)!).toString().padLeft(2, '0');
    return '$h:$min';
  }

  void _submit() {
    final start = _normalizeHhMm(_startCtrl.text);
    final end = _normalizeHhMm(_endCtrl.text);
    if (start == null || end == null) {
      setState(() => _error = 'ساعت را با قالب ۱۴:۰۰ وارد کنید.');
      return;
    }
    if (end.compareTo(start) <= 0) {
      setState(() => _error = 'ساعت پایان باید بعد از ساعت شروع باشد.');
      return;
    }
    Navigator.of(context).pop(_OutageTimeInput(
      startTime: start,
      endTime: end,
      reason: _reasonCtrl.text.trim(),
    ));
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      title: Text('ثبت خاموشی ${widget.areaName}'),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          TextField(
            controller: _startCtrl,
            decoration: const InputDecoration(
              labelText: 'ساعت شروع (مثلاً 14:00)',
            ),
            textDirection: TextDirection.ltr,
          ),
          const SizedBox(height: 10),
          TextField(
            controller: _endCtrl,
            decoration: const InputDecoration(
              labelText: 'ساعت پایان (مثلاً 16:00)',
            ),
            textDirection: TextDirection.ltr,
          ),
          const SizedBox(height: 10),
          TextField(
            controller: _reasonCtrl,
            decoration: const InputDecoration(
              labelText: 'توضیح یا علت (اختیاری)',
            ),
          ),
          if (_error != null) ...[
            const SizedBox(height: 8),
            Text(
              _error!,
              style: TextStyle(color: Theme.of(context).colorScheme.error),
            ),
          ],
        ],
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.of(context).pop(),
          child: const Text('انصراف'),
        ),
        FilledButton(
          onPressed: _submit,
          child: const Text('ذخیره'),
        ),
      ],
    );
  }
}


/// اتصال حساب «برق من» مدیر با کد پیامکی؛ کد فقط به سرور خودمان
/// می‌رود و هیچ‌جا ذخیره نمی‌شود.
class _BarghemanConnectDialog extends StatefulWidget {
  const _BarghemanConnectDialog({required this.api});

  final BakeryApi api;

  @override
  State<_BarghemanConnectDialog> createState() =>
      _BarghemanConnectDialogState();
}

class _BarghemanConnectDialogState extends State<_BarghemanConnectDialog> {
  final _mobileCtrl = TextEditingController();
  final _codeCtrl = TextEditingController();
  bool _codeSent = false;
  bool _busy = false;
  String? _error;

  @override
  void dispose() {
    _mobileCtrl.dispose();
    _codeCtrl.dispose();
    super.dispose();
  }

  String get _mobile {
    var digits = latinDigits(_mobileCtrl.text).replaceAll(RegExp(r'[\s\-()]'), '');
    if (digits.startsWith('+98')) digits = '0${digits.substring(3)}';
    if (digits.startsWith('0098')) digits = '0${digits.substring(4)}';
    if (digits.startsWith('98') && digits.length == 12) {
      digits = '0${digits.substring(2)}';
    }
    return digits;
  }

  Future<void> _sendCode() async {
    if (!RegExp(r'^09\d{9}$').hasMatch(_mobile)) {
      setState(() => _error = 'شمارهٔ موبایل مدیر را درست وارد کنید.');
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      await widget.api.sendBarghemanOtp(_mobile);
      if (!mounted) return;
      setState(() => _codeSent = true);
    } on ApiException catch (e) {
      if (!mounted) return;
      setState(() => _error = e.message);
    } catch (_) {
      if (!mounted) return;
      setState(() => _error = 'فرستادن کد پیامکی انجام نشد.');
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _verify() async {
    final code = latinDigits(_codeCtrl.text).replaceAll(RegExp(r'[\s\-]'), '');
    if (!RegExp(r'^\d{4,8}$').hasMatch(code)) {
      setState(() => _error = 'کد پیامکی را درست وارد کنید.');
      return;
    }
    setState(() {
      _busy = true;
      _error = null;
    });
    try {
      final result =
          await widget.api.verifyBarghemanOtp(mobile: _mobile, code: code);
      if (!mounted) return;
      Navigator.of(context).pop(result);
    } on ApiException catch (e) {
      if (!mounted) return;
      setState(() => _error = e.message);
    } catch (_) {
      if (!mounted) return;
      setState(() => _error = 'اتصال حساب «برق من» انجام نشد.');
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return AlertDialog(
      title: const Text('اتصال حساب برق من'),
      content: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          const Text(
            'شمارهٔ موبایل حساب «برق من» مدیر را وارد کنید؛ کد پیامکی می‌آید و بعد از تأیید، ساعت خاموشی امروز و فردا خودکار گرفته می‌شود.',
          ),
          const SizedBox(height: 12),
          TextField(
            controller: _mobileCtrl,
            enabled: !_codeSent && !_busy,
            keyboardType: TextInputType.phone,
            decoration: const InputDecoration(
              labelText: 'شمارهٔ موبایل مدیر',
              hintText: '09xxxxxxxxx',
            ),
            textDirection: TextDirection.ltr,
          ),
          if (_codeSent) ...[
            const SizedBox(height: 10),
            TextField(
              controller: _codeCtrl,
              enabled: !_busy,
              keyboardType: TextInputType.number,
              decoration: const InputDecoration(
                labelText: 'کد پیامکی',
              ),
              textDirection: TextDirection.ltr,
            ),
          ],
          if (_error != null) ...[
            const SizedBox(height: 8),
            Text(
              _error!,
              style: TextStyle(color: Theme.of(context).colorScheme.error),
            ),
          ],
        ],
      ),
      actions: [
        TextButton(
          onPressed: _busy ? null : () => Navigator.of(context).pop(),
          child: const Text('انصراف'),
        ),
        FilledButton(
          onPressed: _busy ? null : (_codeSent ? _verify : _sendCode),
          child: Text(_codeSent ? 'تأیید و اتصال' : 'فرستادن کد پیامکی'),
        ),
      ],
    );
  }
}
