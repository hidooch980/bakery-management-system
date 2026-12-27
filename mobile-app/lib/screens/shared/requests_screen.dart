import 'package:flutter/material.dart';

import '../../services/api_client.dart';
import '../../services/bakery_api.dart';
import '../../theme/app_theme.dart';
import '../../utils/formatters.dart';
import '../../widgets/common.dart';

/// درخواست مرخصی کارمند؛ مدیر از خانه با یک لمس تأیید می‌کند.
/// آفلاین هم در صف می‌ماند و گم نمی‌شود.
class LeaveRequestScreen extends StatefulWidget {
  const LeaveRequestScreen({super.key, required this.api});

  final BakeryApi api;

  @override
  State<LeaveRequestScreen> createState() => _LeaveRequestScreenState();
}

class _LeaveRequestScreenState extends State<LeaveRequestScreen> {
  DateTime _from = DateTime.now().add(const Duration(days: 1));
  DateTime _to = DateTime.now().add(const Duration(days: 1));
  final _reason = TextEditingController();
  bool _saving = false;

  @override
  void dispose() {
    _reason.dispose();
    super.dispose();
  }

  Future<void> _pick(bool from) async {
    final picked = await showDatePicker(
      context: context,
      initialDate: from ? _from : _to,
      firstDate: DateTime.now().subtract(const Duration(days: 1)),
      lastDate: DateTime.now().add(const Duration(days: 365)),
    );
    if (picked == null || !mounted) return;
    setState(() {
      if (from) {
        _from = picked;
        if (_to.isBefore(_from)) _to = _from;
      } else {
        _to = picked;
      }
    });
  }

  Future<void> _submit() async {
    if (_saving) return;
    setState(() => _saving = true);
    try {
      final queued = await widget.api.requestLeave(
        fromJalali: JalaliFormat.date(_from),
        toJalali: JalaliFormat.date(_to),
        reason: _reason.text.trim(),
      );
      if (!mounted) return;
      showMessage(
          context,
          queued
              ? 'درخواست مرخصی ثبت شد و در صف ارسال است.'
              : 'درخواست مرخصی برای مدیر فرستاده شد.');
      Navigator.of(context).pop(true);
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message, isError: true);
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Scaffold(
      appBar: AppBar(title: const Text('درخواست مرخصی')),
      body: ListView(
        padding: const EdgeInsets.fromLTRB(20, 16, 20, 28),
        children: [
          Row(
            children: [
              Expanded(
                child: OutlinedButton.icon(
                  onPressed: () => _pick(true),
                  icon: const Icon(Icons.event_rounded),
                  label:
                      Text('از ${persianDigits(JalaliFormat.longDate(_from))}'),
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: OutlinedButton.icon(
                  onPressed: () => _pick(false),
                  icon: const Icon(Icons.event_available_rounded),
                  label:
                      Text('تا ${persianDigits(JalaliFormat.longDate(_to))}'),
                ),
              ),
            ],
          ),
          const SizedBox(height: 14),
          TextField(
            controller: _reason,
            maxLines: 3,
            decoration: const InputDecoration(labelText: 'دلیل مرخصی'),
          ),
          const SizedBox(height: 20),
          FilledButton(
            onPressed: _saving ? null : _submit,
            style: FilledButton.styleFrom(
              padding: const EdgeInsets.symmetric(vertical: 16),
              backgroundColor: AppColors.signalFor(theme.brightness),
              foregroundColor: AppColors.onSignal,
              textStyle: theme.textTheme.titleMedium
                  ?.copyWith(fontWeight: FontWeight.w800),
            ),
            child: Text(_saving ? 'در حال ارسال…' : 'فرستادن درخواست'),
          ),
        ],
      ),
    );
  }
}

/// سفارش تلفنی مشتری با ساعت مشخص و سهمیهٔ روزانهٔ مشتری ثابت.
/// پیامک آماده‌شدن سفارش هنوز قرارداد پیامک ندارد؛ وضعیتش صادقانه
/// «فعال نیست» نشان داده می‌شود و چیزی فرستاده نمی‌شود (fail-closed).
class PhoneOrderScreen extends StatefulWidget {
  const PhoneOrderScreen({super.key, required this.api});

  final BakeryApi api;

  @override
  State<PhoneOrderScreen> createState() => _PhoneOrderScreenState();
}

class _PhoneOrderScreenState extends State<PhoneOrderScreen> {
  final _name = TextEditingController();
  final _phone = TextEditingController();
  final _count = TextEditingController();
  TimeOfDay _time = TimeOfDay.now();
  bool _fixedQuota = false;
  bool _saving = false;

  @override
  void dispose() {
    _name.dispose();
    _phone.dispose();
    _count.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    final count = int.tryParse(latinDigits(_count.text.trim()));
    if (_name.text.trim().isEmpty || count == null || count <= 0) {
      showMessage(context, 'نام مشتری و تعداد نان را وارد کنید.',
          isError: true);
      return;
    }
    if (_saving) return;
    setState(() => _saving = true);
    try {
      final now = DateTime.now();
      final readyAt =
          DateTime(now.year, now.month, now.day, _time.hour, _time.minute);
      final queued = await widget.api.phoneOrder(
        customerName: _name.text.trim(),
        phone: latinDigits(_phone.text.trim()),
        breadCount: count,
        scheduledAt: readyAt,
        fixedDailyQuota: _fixedQuota,
      );
      if (!mounted) return;
      showMessage(context,
          queued ? 'سفارش ثبت شد و در صف ارسال است.' : 'سفارش تلفنی ثبت شد.');
      Navigator.of(context).pop(true);
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message, isError: true);
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;

    return Scaffold(
      appBar: AppBar(title: const Text('سفارش تلفنی')),
      body: ListView(
        padding: const EdgeInsets.fromLTRB(20, 16, 20, 28),
        children: [
          TextField(
            controller: _name,
            decoration: const InputDecoration(labelText: 'نام مشتری'),
          ),
          const SizedBox(height: 12),
          TextField(
            controller: _phone,
            keyboardType: TextInputType.phone,
            decoration: const InputDecoration(labelText: 'موبایل'),
          ),
          const SizedBox(height: 12),
          TextField(
            controller: _count,
            keyboardType: TextInputType.number,
            decoration: const InputDecoration(labelText: 'تعداد نان'),
          ),
          const SizedBox(height: 12),
          OutlinedButton.icon(
            onPressed: () async {
              final picked =
                  await showTimePicker(context: context, initialTime: _time);
              if (picked != null && mounted) setState(() => _time = picked);
            },
            icon: const Icon(Icons.schedule_rounded),
            label:
                Text('ساعت آماده‌شدن: ${persianDigits(_time.format(context))}'),
          ),
          SwitchListTile(
            contentPadding: EdgeInsets.zero,
            title: const Text('سهمیهٔ روزانهٔ مشتری ثابت'),
            subtitle: const Text('هر روز خودکار در فهرست فروش می‌آید'),
            value: _fixedQuota,
            onChanged: (v) => setState(() => _fixedQuota = v),
          ),
          const SwitchListTile(
            contentPadding: EdgeInsets.zero,
            title: Text('پیامک آماده‌شدن سفارش'),
            subtitle: Text(
                'فعال نیست — قرارداد پیامک ثبت نشده؛ چیزی فرستاده نمی‌شود'),
            value: false,
            onChanged: null,
          ),
          Text(
            'یادآوری سفارش در ساعت مشخص روی همین صفحهٔ فروش دیده می‌شود.',
            style: theme.textTheme.bodySmall?.copyWith(color: muted),
          ),
          const SizedBox(height: 20),
          FilledButton(
            onPressed: _saving ? null : _submit,
            style: FilledButton.styleFrom(
              padding: const EdgeInsets.symmetric(vertical: 16),
              backgroundColor: AppColors.signalFor(theme.brightness),
              foregroundColor: AppColors.onSignal,
              textStyle: theme.textTheme.titleMedium
                  ?.copyWith(fontWeight: FontWeight.w800),
            ),
            child: Text(_saving ? 'در حال ثبت…' : 'ثبت سفارش'),
          ),
        ],
      ),
    );
  }
}
