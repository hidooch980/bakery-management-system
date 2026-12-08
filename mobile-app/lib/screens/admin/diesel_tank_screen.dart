import 'package:flutter/material.dart';

import '../../services/api_client.dart';
import '../../services/bakery_api.dart';
import '../../theme/app_theme.dart';
import '../../utils/formatters.dart';
import '../../utils/json.dart';
import '../../widgets/common.dart';

/// «باک گازوئیل»: سطح واقعی باک را ثبت می‌کند.
///
/// برآورد سیستم (تحویل منهای خمیر × لیتر هر کیسه) وقتی منفی شود سطح واقعی
/// نیست؛ فقط می‌گوید عدد سیستم با باک نمی‌خواند. سطح واقعی مبنای برآورد از
/// همین لحظه به بعد می‌شود و گذشته را بازنویسی نمی‌کند.
class DieselTankScreen extends StatefulWidget {
  const DieselTankScreen({super.key, required this.api});

  final BakeryApi api;

  @override
  State<DieselTankScreen> createState() => _DieselTankScreenState();
}

class _DieselTankScreenState extends State<DieselTankScreen> {
  late Future<Map<String, dynamic>> _state = widget.api.dieselTank();

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(title: const Text('باک گازوئیل')),
      body: FutureBuilder<Map<String, dynamic>>(
        future: _state,
        builder: (context, snap) {
          if (snap.hasError) {
            final e = snap.error;
            return ListView(padding: const EdgeInsets.all(20), children: [
              ErrorBox(
                  message: e is ApiException ? e.message : '$e',
                  onRetry: () => setState(() {
                        _state = widget.api.dieselTank();
                      })),
            ]);
          }
          if (!snap.hasData) {
            return const Center(child: CircularProgressIndicator());
          }
          return DieselTankView(
            state: snap.data!,
            onSave: (litres, note) async {
              await widget.api.recordTankReading(litres, note: note);
              if (!context.mounted) return;
              showMessage(context, 'سطح واقعی باک ثبت شد.');
              Navigator.of(context).pop(true);
            },
          );
        },
      ),
    );
  }
}

/// نمای فرم، جدا از بارگیری تا آزمون و پیش‌نمایش بکشندش.
class DieselTankView extends StatefulWidget {
  const DieselTankView({super.key, required this.state, required this.onSave});

  final Map<String, dynamic> state;
  final Future<void> Function(double litres, String? note) onSave;

  @override
  State<DieselTankView> createState() => _DieselTankViewState();
}

class _DieselTankViewState extends State<DieselTankView> {
  final _litres = TextEditingController();
  final _note = TextEditingController();
  bool _saving = false;
  String? _error;

  @override
  void dispose() {
    _litres.dispose();
    _note.dispose();
    super.dispose();
  }

  Future<void> _save() async {
    final value = double.tryParse(latinDigits(_litres.text.trim()));
    if (value == null || value < 0) {
      setState(() => _error = 'سطح باک را به لیتر وارد کنید.');
      return;
    }
    setState(() {
      _saving = true;
      _error = null;
    });
    try {
      await widget.onSave(
          value, _note.text.trim().isEmpty ? null : _note.text.trim());
    } on ApiException catch (e) {
      if (mounted) setState(() => _error = e.message);
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final s = widget.state;
    final negative = s['is_negative'] == true;
    final lastRow = keyedGroup(s['last_reading']);
    final last = lastRow.isEmpty ? null : lastRow;

    Widget row(String label, String value, {Color? color}) => Padding(
          padding: const EdgeInsets.symmetric(vertical: 10),
          child: Row(children: [
            Expanded(child: Text(label, style: theme.textTheme.bodyMedium)),
            Text(value,
                style: theme.textTheme.titleSmall
                    ?.copyWith(fontWeight: FontWeight.w800, color: color)),
          ]),
        );

    return ListView(
      padding: const EdgeInsets.fromLTRB(16, 18, 16, 28),
      children: [
        Text('سطح واقعی باک',
            style: theme.textTheme.bodySmall?.copyWith(color: muted)),
        const SizedBox(height: Gap.tight),
        TextField(
          key: const ValueKey('tank-litres'),
          controller: _litres,
          keyboardType: const TextInputType.numberWithOptions(decimal: true),
          textAlign: TextAlign.center,
          style: theme.textTheme.headlineSmall
              ?.copyWith(fontWeight: FontWeight.w800),
          decoration: InputDecoration(
            hintText: 'لیتر را وارد کنید',
            errorText: _error,
          ),
        ),
        const SizedBox(height: Gap.block),
        Card(
          margin: EdgeInsets.zero,
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 4),
            child: Column(children: [
              row('برآورد فعلی سیستم', '${s['estimate_display'] ?? '—'}',
                  color: negative ? AppColors.danger : null),
              if (s['negative_since'] != null) ...[
                const Divider(height: 1),
                row('از چه ماهی منفی است', '${s['negative_since']}'),
              ],
              if (last != null) ...[
                const Divider(height: 1),
                row('آخرین سطح ثبت‌شده',
                    '${last['litres_display']} · ${last['date']}'),
              ],
            ]),
          ),
        ),
        if (negative && s['note'] != null) ...[
          const SizedBox(height: Gap.block),
          Container(
            padding: const EdgeInsets.all(14),
            decoration: BoxDecoration(
              color: const Color(0xFFFFF6D6),
              borderRadius: BorderRadius.circular(Corner.control),
            ),
            child: Text('${s['note']}',
                style: theme.textTheme.bodySmall
                    ?.copyWith(color: const Color(0xFF7A4B00), height: 1.8)),
          ),
        ],
        const SizedBox(height: Gap.block),
        TextField(
          controller: _note,
          decoration: const InputDecoration(labelText: 'توضیح (اختیاری)'),
        ),
        const SizedBox(height: Gap.section),
        FilledButton(
          key: const ValueKey('tank-save'),
          onPressed: _saving ? null : _save,
          style: FilledButton.styleFrom(
              backgroundColor: AppColors.attention,
              minimumSize: const Size.fromHeight(52)),
          child: _saving
              ? const SizedBox(
                  width: 20,
                  height: 20,
                  child: CircularProgressIndicator(strokeWidth: 2))
              : const Text('ثبت سطح باک'),
        ),
      ],
    );
  }
}
