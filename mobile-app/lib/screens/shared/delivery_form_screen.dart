import 'dart:io';

import 'package:flutter/material.dart';
import 'package:image_picker/image_picker.dart';
import 'package:flutter/services.dart';

import '../../models/delivery.dart';
import '../../services/api_client.dart';
import '../../services/bakery_api.dart';
import '../../theme/app_theme.dart';
import '../../utils/formatters.dart';
import '../../widgets/common.dart';
import 'deliveries_screen.dart';

/// «ثبت تحویل بار»: فروشنده دمِ در فقط مقدار را می‌نویسد.
///
/// کنار هر ردیف دفعهٔ قبل و موجودی می‌آید و برنامه مقدار را می‌سنجد:
/// غیرعادی بودن، تکرار امروز و دیروز، و حوالهٔ خالی گازوئیل. هیچ‌کدام جلوی
/// ثبت را نمی‌گیرد؛ قیمت را مدیر بعداً می‌زند.
class DeliveryFormScreen extends StatefulWidget {
  const DeliveryFormScreen({super.key, required this.api});

  final BakeryApi api;

  static Future<bool> open(BuildContext context, BakeryApi api) async {
    final saved = await Navigator.of(context).push<bool>(
        MaterialPageRoute(builder: (_) => DeliveryFormScreen(api: api)));
    return saved ?? false;
  }

  @override
  State<DeliveryFormScreen> createState() => _DeliveryFormScreenState();
}

IconData deliveryIcon(String key) => switch (key) {
      'flour' => Icons.grain_rounded,
      'diesel' => Icons.local_gas_station_rounded,
      'salt' => Icons.grain_outlined,
      _ => Icons.inventory_2_rounded,
    };

class _DeliveryFormScreenState extends State<DeliveryFormScreen> {
  late Future<DeliveryOptions> _options;
  final Map<String, TextEditingController> _qty = {};
  final _docket = TextEditingController();
  final Set<String> _acked = {};
  bool _saving = false;
  String? _photoPath;

  @override
  void initState() {
    super.initState();
    _options = widget.api.deliveryOptions();
  }

  @override
  void dispose() {
    for (final c in _qty.values) {
      c.dispose();
    }
    _docket.dispose();
    super.dispose();
  }

  TextEditingController _controller(String key) =>
      _qty.putIfAbsent(key, TextEditingController.new);

  double _value(String key) =>
      double.tryParse(latinDigits(_controller(key).text.trim())
          .replaceAll('٫', '.')
          .replaceAll(',', '')) ??
      0;

  List<DeliveryCheck> _checks(DeliveryGood g) =>
      deliveryChecks(g, _value(g.key), docket: g.isDiesel ? _docket.text : '');

  Future<void> _save(DeliveryOptions options) async {
    final filled = options.goods.where((g) => _value(g.key) > 0).toList();
    if (filled.isEmpty) {
      showMessage(context, 'دست‌کم مقدار یکی از بارها را بنویسید.',
          isError: true);
      return;
    }

    final open = [
      for (final g in filled)
        for (final c in _checks(g))
          if (c.tone == CheckTone.warn &&
              !_acked.contains('${g.key}:${c.kind}'))
            '${g.name}: ${c.text}'
    ];
    if (open.isNotEmpty) {
      final go = await showDialog<bool>(
        context: context,
        builder: (context) => AlertDialog(
          title: const Text('با این نکته‌ها ثبت شود؟'),
          content: Text(open.join('\n\n')),
          actions: [
            TextButton(
                onPressed: () => Navigator.pop(context, false),
                child: const Text('اصلاح')),
            FilledButton(
                onPressed: () => Navigator.pop(context, true),
                child: const Text('بله، درست است')),
          ],
        ),
      );
      if (go != true) return;
    }

    setState(() => _saving = true);
    try {
      final bags = {
        for (final g in filled.where((g) => !g.isDiesel)) g.key: _value(g.key)
      };
      final result = _photoPath != null
          ? await widget.api.recordDeliveryWithPhoto(
              bags: bags,
              litres: _value('diesel'),
              docketNumber: _docket.text,
              photoPath: _photoPath!,
            )
          : await widget.api.recordDelivery(
              bags: bags,
              litres: _value('diesel'),
              docketNumber: _docket.text,
            );
      if (!mounted) return;
      showMessage(
          context,
          (result.queued
                  ? 'بدون اینترنت ذخیره شد — با وصل‌شدن ارسال می‌شود.'
                  : 'تحویل ثبت شد. قیمت را مدیر کامل می‌کند.'));
      Navigator.of(context).pop(true);
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message, isError: true);
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: const Text('ثبت تحویل بار'),
        actions: [
          IconButton(
            tooltip: 'تحویل‌های بار',
            icon: const Icon(Icons.history_rounded),
            onPressed: () => Navigator.of(context).push(MaterialPageRoute(
                builder: (_) => DeliveriesScreen(api: widget.api))),
          ),
        ],
      ),
      body: FutureBuilder<DeliveryOptions>(
        future: _options,
        builder: (context, snapshot) {
          if (snapshot.connectionState == ConnectionState.waiting) {
            return const Center(child: CircularProgressIndicator());
          }
          if (snapshot.hasError) {
            return ListView(padding: const EdgeInsets.all(20), children: [
              ErrorBox(
                  message: '${snapshot.error}',
                  onRetry: () =>
                      setState(() => _options = widget.api.deliveryOptions())),
            ]);
          }
          return _form(context, snapshot.data!);
        },
      ),
    );
  }

  Widget _form(BuildContext context, DeliveryOptions options) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final filled = options.goods.where((g) => _value(g.key) > 0).toList();
    final warnCount = [
      for (final g in filled)
        for (final c in _checks(g))
          if (c.tone == CheckTone.warn) c
    ].length;

    return ListView(
      padding: const EdgeInsets.fromLTRB(16, 12, 16, 28),
      children: [
        Card(
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 6),
            child: Column(children: [
              _meta(theme, 'تاریخ', options.dateDisplay),
              const Divider(height: 1),
              _meta(theme, 'تحویل‌گیرنده', options.receiverName, tag: 'شما'),
            ]),
          ),
        ),
        const SizedBox(height: 4),
        for (final g in options.goods) _item(context, g),
        const SizedBox(height: 6),
        Row(children: [
          Expanded(
            child: Text(
              filled.isEmpty
                  ? 'آنچه نرسیده را خالی بگذارید.'
                  : persianDigits(
                      '${filled.length} مورد${warnCount > 0 ? ' · $warnCount نکته برای تأیید' : ''}'),
              style: theme.textTheme.bodySmall?.copyWith(color: muted),
            ),
          ),
          Text('قیمت را مدیر می‌زند',
              style: theme.textTheme.bodySmall?.copyWith(
                  color: AppColors.attention, fontWeight: FontWeight.w700)),
        ]),
        const SizedBox(height: 10),
        if (_photoPath != null) ...[
          ClipRRect(
            borderRadius: BorderRadius.circular(Corner.card),
            child: Image.file(File(_photoPath!),
                height: 140, width: double.infinity, fit: BoxFit.cover),
          ),
          const SizedBox(height: 8),
        ],
        OutlinedButton.icon(
          onPressed: () async {
            final picked = await ImagePicker().pickImage(
              source: ImageSource.camera,
              maxWidth: 1280,
              imageQuality: 80,
            );
            if (picked != null && mounted) {
              setState(() => _photoPath = picked.path);
            }
          },
          icon: const Icon(Icons.photo_camera_outlined),
          label: Text(_photoPath == null ? 'عکس رسید تحویل' : 'عکس تازه بگیر'),
        ),
        const SizedBox(height: 10),
        FilledButton(
          key: const ValueKey('delivery-save'),
          onPressed: _saving ? null : () => _save(options),
          child: _saving
              ? const SizedBox(
                  width: 20,
                  height: 20,
                  child: CircularProgressIndicator(strokeWidth: 2))
              : const Text('ثبت تحویل'),
        ),
      ],
    );
  }

  Widget _meta(ThemeData theme, String label, String value, {String? tag}) =>
      Padding(
        padding: const EdgeInsets.symmetric(vertical: 9),
        child: Row(children: [
          Text(label,
              style: theme.textTheme.bodyMedium
                  ?.copyWith(color: theme.colorScheme.onSurfaceVariant)),
          const Spacer(),
          Flexible(
            child: Text(value,
                textAlign: TextAlign.end,
                style: theme.textTheme.bodyMedium
                    ?.copyWith(fontWeight: FontWeight.w800)),
          ),
          if (tag != null) ...[
            const SizedBox(width: 6),
            Text(tag,
                style: theme.textTheme.labelSmall
                    ?.copyWith(color: theme.colorScheme.onSurfaceVariant)),
          ],
        ]),
      );

  Widget _item(BuildContext context, DeliveryGood g) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final controller = _controller(g.key);
    final checks = _checks(g);
    final standing = g.standing;

    return Card(
      key: ValueKey('delivery-${g.key}'),
      child: Padding(
        padding: const EdgeInsets.fromLTRB(14, 12, 14, 12),
        child:
            Column(crossAxisAlignment: CrossAxisAlignment.stretch, children: [
          Row(children: [
            Container(
              width: 40,
              height: 40,
              decoration: BoxDecoration(
                color: AppColors.signal.withValues(alpha: 0.18),
                borderRadius: BorderRadius.circular(Corner.control),
              ),
              child: Icon(deliveryIcon(g.key), color: AppColors.signalInk),
            ),
            const SizedBox(width: 10),
            Expanded(
              child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(g.name,
                        style: theme.textTheme.titleMedium
                            ?.copyWith(fontWeight: FontWeight.w800)),
                    Text(g.subtitle,
                        style:
                            theme.textTheme.bodySmall?.copyWith(color: muted)),
                  ]),
            ),
            SizedBox(
              width: 128,
              child: TextField(
                key: ValueKey('qty-${g.key}'),
                controller: controller,
                keyboardType:
                    const TextInputType.numberWithOptions(decimal: true),
                inputFormatters: [
                  FilteringTextInputFormatter.allow(RegExp(r'[0-9۰-۹.٫]'))
                ],
                textAlign: TextAlign.center,
                style: theme.textTheme.titleMedium
                    ?.copyWith(fontWeight: FontWeight.w800),
                onChanged: (_) => setState(() {}),
                decoration: InputDecoration(
                  hintText: 'نرسیده',
                  suffixText: g.unit,
                  isDense: true,
                ),
              ),
            ),
          ]),
          const SizedBox(height: 8),
          Row(children: [
            if (standing != null)
              Expanded(
                child: Text(standing,
                    style: theme.textTheme.bodySmall?.copyWith(color: muted)),
              )
            else
              const Spacer(),
            if (g.last != null) ...[
              Text('دفعهٔ قبل ',
                  style: theme.textTheme.bodySmall?.copyWith(color: muted)),
              ActionChip(
                key: ValueKey('last-${g.key}'),
                visualDensity: VisualDensity.compact,
                label: Text(faNumber(g.last!.quantity)),
                tooltip:
                    '${g.last!.dayLabel}، ${faNumber(g.last!.quantity)} ${g.unit}',
                onPressed: () => setState(() =>
                    controller.text = persianDigits(_plain(g.last!.quantity))),
              ),
            ],
          ]),
          if (g.isDiesel && _value(g.key) > 0) ...[
            const SizedBox(height: 6),
            TextField(
              controller: _docket,
              onChanged: (_) => setState(() {}),
              decoration: const InputDecoration(
                labelText: 'شماره حواله (اختیاری)',
                isDense: true,
              ),
            ),
          ],
          for (final c in checks) _check(context, g, c),
        ]),
      ),
    );
  }

  static String _plain(double v) =>
      v == v.roundToDouble() ? v.toStringAsFixed(0) : v.toString();

  Widget _check(BuildContext context, DeliveryGood g, DeliveryCheck c) {
    final theme = Theme.of(context);
    final key = '${g.key}:${c.kind}';
    final acked = _acked.contains(key);
    final (bg, fg, mark) = switch (c.tone) {
      CheckTone.ok => (
          AppColors.success.withValues(alpha: 0.10),
          AppColors.success,
          '✓'
        ),
      CheckTone.warn => (
          AppColors.warning.withValues(alpha: 0.12),
          AppColors.warning,
          '!'
        ),
      CheckTone.note => (
          theme.colorScheme.surfaceContainerHighest,
          theme.colorScheme.onSurfaceVariant,
          '○'
        ),
    };

    return Container(
      key: ValueKey('check-$key'),
      margin: const EdgeInsets.only(top: 8),
      padding: const EdgeInsets.symmetric(horizontal: 11, vertical: 8),
      decoration: BoxDecoration(
        color: bg,
        borderRadius: BorderRadius.circular(Corner.control),
      ),
      child: Row(crossAxisAlignment: CrossAxisAlignment.start, children: [
        Text(acked ? '✓' : mark,
            style: theme.textTheme.bodySmall
                ?.copyWith(color: fg, fontWeight: FontWeight.w900)),
        const SizedBox(width: 8),
        Expanded(
          child:
              Column(crossAxisAlignment: CrossAxisAlignment.start, children: [
            Text(c.text,
                style: theme.textTheme.bodySmall
                    ?.copyWith(color: fg, height: 1.7)),
            if (c.tone == CheckTone.warn && !acked)
              Padding(
                padding: const EdgeInsets.only(top: 4),
                child: Wrap(spacing: 8, children: [
                  FilledButton.tonal(
                    style: FilledButton.styleFrom(
                        visualDensity: VisualDensity.compact),
                    onPressed: () => setState(() => _acked.add(key)),
                    child: Text(c.kind == 'duplicate'
                        ? 'بله، بار تازه'
                        : 'بله، درست است'),
                  ),
                  TextButton(
                    style: TextButton.styleFrom(
                        visualDensity: VisualDensity.compact),
                    onPressed: () => setState(() => _controller(g.key).clear()),
                    child:
                        Text(c.kind == 'duplicate' ? 'نه، همان است' : 'اصلاح'),
                  ),
                ]),
              ),
          ]),
        ),
      ]),
    );
  }
}
