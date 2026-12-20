import 'package:flutter/material.dart';

import '../../models/ledger_entry.dart';
import '../../services/bakery_api.dart';
import '../../utils/formatters.dart';

/// نمایش هزینه‌های یک دسته با امکان تغییر سریع دسته (مثلاً «سایر» ← «برداشت مالک»).
///
/// اگر دسته‌ای تغییر کند، مقدار `true` برمی‌گرداند تا گزارش مالی و سود/زیان
/// بلافاصله به‌روزرسانی شود.
Future<bool?> showCategoryExpensesSheet(
  BuildContext context, {
  required BakeryApi api,
  required String category,
  required String categoryLabel,
  required String from,
  required String to,
}) {
  return showModalBottomSheet<bool>(
    context: context,
    isScrollControlled: true,
    useSafeArea: true,
    builder: (_) => _CategoryExpensesSheet(
      api: api,
      category: category,
      categoryLabel: categoryLabel,
      from: from,
      to: to,
    ),
  );
}

/// انتخابگر جمع‌وجور دستهٔ هزینه با برجسته‌سازی «برداشت مالک».
Future<LedgerCategory?> showExpenseCategoryPicker(
  BuildContext context, {
  required List<LedgerCategory> categories,
  required String currentCategory,
}) {
  final ordered = <LedgerCategory>[
    ...categories.where(
      (c) => c.key == 'owner_drawing' && c.key != currentCategory,
    ),
    ...categories.where(
      (c) => c.key != 'owner_drawing' && c.key != currentCategory,
    ),
  ];

  return showModalBottomSheet<LedgerCategory>(
    context: context,
    isScrollControlled: true,
    useSafeArea: true,
    builder: (ctx) => SafeArea(
      child: ConstrainedBox(
        constraints: BoxConstraints(
          maxHeight: MediaQuery.of(ctx).size.height * 0.7,
        ),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Padding(
              padding: const EdgeInsets.fromLTRB(20, 16, 20, 8),
              child: Text(
                'تغییر دستهٔ هزینه',
                style: Theme.of(ctx)
                    .textTheme
                    .titleMedium
                    ?.copyWith(fontWeight: FontWeight.w700),
              ),
            ),
            const Divider(height: 1),
            Flexible(
              child: ListView.separated(
                shrinkWrap: true,
                itemCount: ordered.length,
                separatorBuilder: (_, __) => const Divider(height: 1),
                itemBuilder: (_, index) {
                  final cat = ordered[index];
                  final isOwnerDrawing = cat.key == 'owner_drawing';
                  return ListTile(
                    key: Key('expense-cat-option-${cat.key}'),
                    leading: Icon(
                      isOwnerDrawing
                          ? Icons.person_outline_rounded
                          : Icons.label_outline_rounded,
                      color: isOwnerDrawing ? Theme.of(ctx).colorScheme.primary : null,
                    ),
                    title: Text(
                      cat.label,
                      style: isOwnerDrawing
                          ? TextStyle(
                              fontWeight: FontWeight.w700,
                              color: Theme.of(ctx).colorScheme.primary,
                            )
                          : null,
                    ),
                    subtitle: isOwnerDrawing
                        ? const Text('از سود عملیاتی نانوایی کم نمی‌شود')
                        : null,
                    onTap: () => Navigator.of(ctx).pop(cat),
                  );
                },
              ),
            ),
          ],
        ),
      ),
    ),
  );
}

class _CategoryExpensesSheet extends StatefulWidget {
  const _CategoryExpensesSheet({
    required this.api,
    required this.category,
    required this.categoryLabel,
    required this.from,
    required this.to,
  });

  final BakeryApi api;
  final String category;
  final String categoryLabel;
  final String from;
  final String to;

  @override
  State<_CategoryExpensesSheet> createState() => _CategoryExpensesSheetState();
}

class _CategoryExpensesSheetState extends State<_CategoryExpensesSheet> {
  List<Map<String, dynamic>>? _items;
  List<LedgerCategory> _categories = const [];
  String? _error;
  bool _changed = false;
  int? _updatingId;

  @override
  void initState() {
    super.initState();
    _load();
  }

  Future<void> _load() async {
    setState(() {
      _error = null;
    });
    try {
      final results = await Future.wait([
        widget.api.expenses(
          category: widget.category,
          from: widget.from,
          to: widget.to,
        ),
        widget.api.expenseCategories(),
      ]);
      if (!mounted) return;
      setState(() {
        _items = results[0] as List<Map<String, dynamic>>;
        _categories = results[1] as List<LedgerCategory>;
      });
    } catch (e) {
      if (!mounted) return;
      setState(() => _error = '$e');
    }
  }

  Future<void> _changeCategory(Map<String, dynamic> item) async {
    final id = (item['id'] as num?)?.toInt();
    if (id == null || _updatingId != null) return;
    if (item['is_linked_bank_fee'] == true) return;

    final currentCategory = '${item['category'] ?? widget.category}';
    final picked = await showExpenseCategoryPicker(
      context,
      categories: _categories,
      currentCategory: currentCategory,
    );
    if (picked == null || picked.key == currentCategory || !mounted) return;

    setState(() => _updatingId = id);
    try {
      await widget.api.updateExpense(id, category: picked.key);
      if (!mounted) return;
      setState(() {
        _changed = true;
        _items = _items?.where((e) => (e['id'] as num?)?.toInt() != id).toList();
      });
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text('دسته به «${picked.label}» تغییر یافت.')),
      );
    } catch (e) {
      if (!mounted) return;
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(content: Text('خطا در تغییر دسته: $e')),
      );
    } finally {
      if (mounted) setState(() => _updatingId = null);
    }
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final items = _items;

    return PopScope(
      canPop: false,
      onPopInvokedWithResult: (didPop, _) {
        if (!didPop) {
          Navigator.of(context).pop(_changed);
        }
      },
      child: SafeArea(
        child: ConstrainedBox(
          constraints: BoxConstraints(
            maxHeight: MediaQuery.of(context).size.height * 0.82,
          ),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Padding(
                padding: const EdgeInsets.fromLTRB(16, 16, 20, 8),
                child: Row(
                  children: [
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            'هزینه‌های «${widget.categoryLabel}»',
                            style: theme.textTheme.titleMedium
                                ?.copyWith(fontWeight: FontWeight.w700),
                          ),
                          const SizedBox(height: 2),
                          Text(
                            'برای تغییر سریع دسته، روی برچسب هر ردیف بزنید',
                            style: theme.textTheme.bodySmall?.copyWith(
                              color: theme.colorScheme.onSurfaceVariant,
                            ),
                          ),
                        ],
                      ),
                    ),
                    IconButton(
                      onPressed: () => Navigator.of(context).pop(_changed),
                      icon: const Icon(Icons.close_rounded),
                      tooltip: 'بستن',
                    ),
                  ],
                ),
              ),
              const Divider(height: 1),
              if (_error != null)
                Padding(
                  padding: const EdgeInsets.all(24),
                  child: Column(
                    children: [
                      Text(_error!, textAlign: TextAlign.center),
                      const SizedBox(height: 12),
                      OutlinedButton(
                        onPressed: _load,
                        child: const Text('تلاش دوباره'),
                      ),
                    ],
                  ),
                )
              else if (items == null)
                const Padding(
                  padding: EdgeInsets.symmetric(vertical: 40),
                  child: Center(child: CircularProgressIndicator()),
                )
              else if (items.isEmpty)
                Padding(
                  padding: const EdgeInsets.symmetric(vertical: 36, horizontal: 20),
                  child: Text(
                    'هزینه‌ای در این دسته باقی نمانده است.',
                    textAlign: TextAlign.center,
                    style: theme.textTheme.bodyMedium?.copyWith(
                      color: theme.colorScheme.onSurfaceVariant,
                    ),
                  ),
                )
              else
                Flexible(
                  child: ListView.separated(
                    shrinkWrap: true,
                    itemCount: items.length,
                    separatorBuilder: (_, __) => const Divider(height: 1),
                    itemBuilder: (_, index) {
                      final item = items[index];
                      final id = (item['id'] as num?)?.toInt();
                      final isLinkedFee = item['is_linked_bank_fee'] == true;
                      final isBusy = _updatingId == id;
                      final title = '${item['title'] ?? '—'}';
                      final date = persianDigits('${item['spent_on_jalali'] ?? ''}');
                      final amount = '${item['amount_formatted'] ?? '—'}';
                      final catLabel = '${item['category_label'] ?? widget.categoryLabel}';

                      return ListTile(
                        key: Key('expense-row-${id ?? index}'),
                        title: Text(title, maxLines: 1, overflow: TextOverflow.ellipsis),
                        subtitle: Text(
                          date.isEmpty ? amount : '$date  •  $amount',
                          style: theme.textTheme.bodySmall,
                        ),
                        trailing: isBusy
                            ? const SizedBox(
                                width: 20,
                                height: 20,
                                child: CircularProgressIndicator(strokeWidth: 2),
                              )
                            : isLinkedFee
                                ? Chip(
                                    label: const Text('کارمزد متصل'),
                                    visualDensity: VisualDensity.compact,
                                    side: BorderSide.none,
                                    backgroundColor:
                                        theme.colorScheme.surfaceContainerHighest,
                                  )
                                : ActionChip(
                                    key: Key('expense-category-chip-${id ?? index}'),
                                    avatar: const Icon(
                                      Icons.swap_horiz_rounded,
                                      size: 16,
                                    ),
                                    label: Text(catLabel),
                                    visualDensity: VisualDensity.compact,
                                    onPressed: () => _changeCategory(item),
                                  ),
                        onTap: isLinkedFee ? null : () => _changeCategory(item),
                      );
                    },
                  ),
                ),
            ],
          ),
        ),
      ),
    );
  }
}
