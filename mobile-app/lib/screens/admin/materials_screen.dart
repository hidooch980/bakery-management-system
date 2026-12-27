import 'package:flutter/material.dart';

import '../../models/smart_finance.dart';
import '../../services/api_client.dart';
import '../../services/bakery_api.dart';
import '../../theme/app_theme.dart';
import '../../utils/formatters.dart';
import '../../widgets/common.dart';

/// صفحهٔ مواد اولیه و ثبت سریع ورود آرد به کیسه.
class MaterialsScreen extends StatefulWidget {
  const MaterialsScreen({super.key, required this.api});

  final BakeryApi api;

  @override
  State<MaterialsScreen> createState() => _MaterialsScreenState();
}

class _MaterialsScreenState extends State<MaterialsScreen> {
  late Future<MaterialsData> _data;

  @override
  void initState() {
    super.initState();
    _data = widget.api.inventoryMaterials();
  }

  void _reload() => setState(() {
        _data = widget.api.inventoryMaterials();
      });

  Future<void> _openFlourEntry() async {
    final saved = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      builder: (_) => _FlourEntrySheet(api: widget.api),
    );
    if (saved == true && mounted) _reload();
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;

    return Scaffold(
      appBar: AppBar(title: const Text('مواد اولیه و ورود آرد')),
      bottomNavigationBar: SafeArea(
        child: Padding(
          padding: const EdgeInsets.fromLTRB(20, 8, 20, 14),
          child: FilledButton.icon(
            key: const ValueKey('materials-flour-entry-open'),
            onPressed: _openFlourEntry,
            style: FilledButton.styleFrom(
              padding: const EdgeInsets.symmetric(vertical: 15),
              backgroundColor: AppColors.signalFor(theme.brightness),
              foregroundColor: AppColors.onSignal,
              textStyle: theme.textTheme.titleMedium
                  ?.copyWith(fontWeight: FontWeight.w800),
            ),
            icon: const Icon(Icons.add_box_rounded),
            label: const Text('ثبت ورود آرد (کیسه)'),
          ),
        ),
      ),
      body: RefreshIndicator(
        onRefresh: () async => _reload(),
        child: FutureBuilder<MaterialsData>(
          future: _data,
          builder: (context, snapshot) {
            if (snapshot.connectionState == ConnectionState.waiting) {
              return const Center(child: CircularProgressIndicator());
            }
            if (snapshot.hasError) {
              return ListView(
                padding: const EdgeInsets.all(20),
                children: [
                  ErrorBox(message: '${snapshot.error}', onRetry: _reload)
                ],
              );
            }
            final data = snapshot.data!;
            return ListView(
              padding: const EdgeInsets.fromLTRB(20, 16, 20, 24),
              children: [
                if (data.alerts.isNotEmpty) ...[
                  Card(
                    shape: RoundedRectangleBorder(
                      borderRadius: BorderRadius.circular(Corner.card),
                      side: const BorderSide(
                          color: AppColors.warning, width: 1.5),
                    ),
                    child: Padding(
                      padding: const EdgeInsets.all(14),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Row(
                            children: [
                              const Icon(Icons.warning_amber_rounded,
                                  color: AppColors.warning, size: 20),
                              const SizedBox(width: 8),
                              Text(
                                'هشدار کمبود مواد اولیه',
                                style: theme.textTheme.titleSmall?.copyWith(
                                  fontWeight: FontWeight.w800,
                                  color: AppColors.warning,
                                ),
                              ),
                            ],
                          ),
                          const SizedBox(height: 6),
                          for (final a in data.alerts)
                            Padding(
                              padding: const EdgeInsets.only(top: 4),
                              child: Text(persianDigits('• $a'),
                                  style: theme.textTheme.bodySmall),
                            ),
                        ],
                      ),
                    ),
                  ),
                  const SizedBox(height: 12),
                ],
                for (final item in data.items) ...[
                  Card(
                    margin: const EdgeInsets.only(bottom: 10),
                    child: Padding(
                      padding: const EdgeInsets.all(16),
                      child: Row(
                        children: [
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(
                                  item.name,
                                  style: theme.textTheme.titleSmall
                                      ?.copyWith(fontWeight: FontWeight.w800),
                                ),
                                const SizedBox(height: 4),
                                Text(
                                  persianDigits(
                                    '${item.balanceKg.toStringAsFixed(1)} کیلوگرم'
                                    '${item.bagWeightKg > 0 ? ' (${item.balanceBags.toStringAsFixed(1)} کیسه)' : ''}',
                                  ),
                                  style: theme.textTheme.bodyMedium
                                      ?.copyWith(color: muted),
                                ),
                                if (item.lowThresholdKg != null)
                                  Text(
                                    persianDigits(
                                        'حد هشدار: ${item.lowThresholdKg!.toStringAsFixed(0)} کیلوگرم'),
                                    style: theme.textTheme.bodySmall
                                        ?.copyWith(color: muted),
                                  ),
                              ],
                            ),
                          ),
                          if (item.isEmpty || item.isLow)
                            Container(
                              padding: const EdgeInsets.symmetric(
                                  horizontal: 10, vertical: 4),
                              decoration: BoxDecoration(
                                color: (item.isEmpty
                                        ? AppColors.moneyOut
                                        : AppColors.warning)
                                    .withValues(alpha: 0.16),
                                borderRadius: BorderRadius.circular(20),
                              ),
                              child: Text(
                                item.isEmpty ? 'تمام شده' : 'کمبود',
                                style: theme.textTheme.labelSmall?.copyWith(
                                  color: item.isEmpty
                                      ? AppColors.moneyOut
                                      : AppColors.warning,
                                  fontWeight: FontWeight.w800,
                                ),
                              ),
                            ),
                        ],
                      ),
                    ),
                  ),
                ],
              ],
            );
          },
        ),
      ),
    );
  }
}

class _FlourEntrySheet extends StatefulWidget {
  const _FlourEntrySheet({required this.api});

  final BakeryApi api;

  @override
  State<_FlourEntrySheet> createState() => _FlourEntrySheetState();
}

class _FlourEntrySheetState extends State<_FlourEntrySheet> {
  final _bags = TextEditingController();
  final _factory = TextEditingController();
  final _note = TextEditingController();
  bool _saving = false;

  @override
  void dispose() {
    _bags.dispose();
    _factory.dispose();
    _note.dispose();
    super.dispose();
  }

  Future<void> _submit() async {
    final bags = double.tryParse(latinDigits(_bags.text.trim()));
    if (bags == null || bags <= 0) {
      showMessage(context, 'تعداد کیسه آرد را وارد کنید.', isError: true);
      return;
    }
    setState(() => _saving = true);
    try {
      final res = await widget.api.recordFlourEntry(
        bags: bags,
        factoryName: _factory.text,
        note: _note.text,
      );
      if (!mounted) return;
      showMessage(context, res.message);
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
    return Padding(
      padding: EdgeInsets.fromLTRB(
        20,
        20,
        20,
        MediaQuery.of(context).viewInsets.bottom + 24,
      ),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text('ثبت ورود آرد (کیسه)',
              style: theme.textTheme.titleMedium
                  ?.copyWith(fontWeight: FontWeight.w800)),
          const SizedBox(height: 14),
          TextField(
            key: const ValueKey('flour-entry-bags'),
            controller: _bags,
            keyboardType: const TextInputType.numberWithOptions(decimal: true),
            decoration: const InputDecoration(labelText: 'تعداد کیسه'),
          ),
          const SizedBox(height: 10),
          TextField(
            controller: _factory,
            decoration: const InputDecoration(labelText: 'نام کارخانه (اختیاری)'),
          ),
          const SizedBox(height: 10),
          TextField(
            controller: _note,
            decoration: const InputDecoration(labelText: 'توضیح (اختیاری)'),
          ),
          const SizedBox(height: 16),
          FilledButton(
            key: const ValueKey('flour-entry-submit'),
            onPressed: _saving ? null : _submit,
            style: FilledButton.styleFrom(
              padding: const EdgeInsets.symmetric(vertical: 15),
              backgroundColor: AppColors.signalFor(theme.brightness),
              foregroundColor: AppColors.onSignal,
              textStyle: theme.textTheme.titleMedium
                  ?.copyWith(fontWeight: FontWeight.w800),
            ),
            child: Text(_saving ? 'در حال ثبت…' : 'ثبت ورود آرد'),
          ),
        ],
      ),
    );
  }
}
