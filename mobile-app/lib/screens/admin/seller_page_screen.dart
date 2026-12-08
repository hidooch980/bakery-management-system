import 'package:flutter/material.dart';

import '../../services/api_client.dart';
import '../../services/bakery_api.dart';
import '../../theme/app_theme.dart';
import '../../utils/json.dart';
import '../../widgets/common.dart';
import '../shared/seller_ledger_screen.dart';
import 'owner_home_tab.dart';
import 'seller_daily_report_screen.dart';

/// «فروشنده» (طرح ۲): مانده، جمع‌بندی، یک کار، روزهای اخیر. عددها را
/// سرور می‌سازد (همان آرایهٔ صفحهٔ پنل)؛ اینجا فقط چیده می‌شوند.
class SellerPageScreen extends StatefulWidget {
  const SellerPageScreen({super.key, required this.api, this.sellerId});

  final BakeryApi api;
  final int? sellerId;

  @override
  State<SellerPageScreen> createState() => _SellerPageScreenState();
}

class _SellerPageScreenState extends State<SellerPageScreen> {
  late int? _sellerId = widget.sellerId;
  late Future<Map<String, dynamic>> _data =
      widget.api.sellerPage(sellerId: _sellerId);

  void _reload() => setState(() {
        _data = widget.api.sellerPage(sellerId: _sellerId);
      });

  /// «بررسی»: همان مرحلهٔ تأیید خانهٔ مدیر.
  Future<void> _review(int requestId) async {
    try {
      final home = await widget.api.ownerHome();
      if (!mounted) return;
      final s = home.settlement;
      if (s == null || s.id != requestId) {
        showMessage(context, 'این درخواست را از خانهٔ مدیر بررسی کنید.');
        return;
      }
      final ok = await showModalBottomSheet<bool>(
        context: context,
        isScrollControlled: true,
        showDragHandle: true,
        builder: (_) => SettlementConfirmSheet(settlement: s),
      );
      if (ok != true || !mounted) return;
      await widget.api.confirmSettlement(s.id);
      if (!mounted) return;
      showMessage(context, 'تسویه تأیید شد.');
      _reload();
    } on ApiException catch (e) {
      if (mounted) showMessage(context, e.message, isError: true);
    }
  }

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<Map<String, dynamic>>(
      future: _data,
      builder: (context, snap) {
        final sellers = [
          for (final s in rowList(snap.data?['sellers']))
            if (s['id'] is num)
              (id: (s['id'] as num).toInt(), name: '${s['name']}')
        ];
        return Scaffold(
          appBar: AppBar(
            title: const Text('فروشنده'),
            actions: [
              if (sellers.length > 1)
                PopupMenuButton<int>(
                  icon: const Icon(Icons.swap_horiz_rounded),
                  tooltip: 'فروشندهٔ دیگر',
                  onSelected: (id) {
                    _sellerId = id;
                    _reload();
                  },
                  itemBuilder: (_) => [
                    for (final s in sellers)
                      PopupMenuItem(value: s.id, child: Text(s.name)),
                  ],
                ),
            ],
          ),
          body: () {
            if (snap.hasError) {
              final e = snap.error;
              return ListView(padding: const EdgeInsets.all(20), children: [
                ErrorBox(
                    message: e is ApiException ? e.message : '$e',
                    onRetry: _reload),
              ]);
            }
            if (!snap.hasData) {
              return const Center(child: CircularProgressIndicator());
            }
            final p = keyedGroup(snap.data!['page']);
            if (p.isEmpty) {
              return const Center(
                  child: Text('فروشنده‌ای در این نانوایی ثبت نشده است.'));
            }
            final seller = keyedGroup(p['seller']);
            final id = (seller['id'] as num).toInt();
            final name = '${seller['name']}';
            return SellerPageView(
              page: p,
              onReview: _review,
              onLedger: () => Navigator.of(context).push(MaterialPageRoute<void>(
                  builder: (_) => SellerLedgerScreen(
                      load: () => widget.api.sellerLedger(id),
                      title: 'دفتر حساب $name'))),
              onDaily: () => Navigator.of(context).push(MaterialPageRoute<void>(
                  builder: (_) => SellerDailyReportScreen(
                      api: widget.api, sellerId: id, sellerName: name))),
            );
          }(),
        );
      },
    );
  }
}

/// نمای صفحه، جدا از بارگیری تا آزمون و پیش‌نمایش بکشندش.
class SellerPageView extends StatelessWidget {
  const SellerPageView({
    super.key,
    required this.page,
    required this.onReview,
    required this.onLedger,
    required this.onDaily,
  });

  final Map<String, dynamic> page;
  final void Function(int requestId) onReview;
  final VoidCallback onLedger;
  final VoidCallback onDaily;

  static Color? _tone(String? tone) => switch (tone) {
        'bad' => AppColors.danger,
        'warn' => AppColors.attention,
        _ => null,
      };

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final muted = theme.colorScheme.onSurfaceVariant;
    final unit = '${page['currency_label'] ?? ''}';
    final seller = keyedGroup(page['seller']);
    final balance = keyedGroup(page['balance']);
    final summaryRow = keyedGroup(page['summary']);
    final summary = summaryRow.isEmpty ? null : summaryRow;
    final tiles = rowList(page['tiles']);
    final taskRow = keyedGroup(page['task']);
    final task = taskRow.isEmpty ? null : taskRow;
    final recent = rowList(page['recent']);

    Widget tile(String label, String value, String? sub, {bool bad = false}) =>
        Expanded(
          child: Container(
            padding: const EdgeInsets.all(14),
            decoration: BoxDecoration(
              color: bad
                  ? const Color(0xFFFDECEC)
                  : theme.colorScheme.surfaceContainerHighest
                      .withValues(alpha: 0.6),
              borderRadius: BorderRadius.circular(Corner.control),
            ),
            child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  Text(label,
                      style: theme.textTheme.bodySmall?.copyWith(color: muted)),
                  const SizedBox(height: 8),
                  Text.rich(TextSpan(children: [
                    TextSpan(
                        text: value,
                        style: theme.textTheme.titleLarge?.copyWith(
                            fontWeight: FontWeight.w900,
                            color: bad ? AppColors.danger : null)),
                    if (sub != null)
                      TextSpan(
                          text: ' $sub',
                          style: theme.textTheme.bodySmall
                              ?.copyWith(color: muted)),
                  ])),
                ]),
          ),
        );

    final header = theme.textTheme.titleMedium
        ?.copyWith(fontWeight: FontWeight.w800);

    return ListView(
      padding: const EdgeInsets.fromLTRB(16, 16, 16, 28),
      children: [
        Row(crossAxisAlignment: CrossAxisAlignment.baseline,
            textBaseline: TextBaseline.alphabetic, children: [
          Expanded(
              child: Text('${seller['name']}',
                  style: theme.textTheme.headlineSmall
                      ?.copyWith(fontWeight: FontWeight.w900))),
          Text('${page['date'] ?? ''}',
              style: theme.textTheme.bodySmall?.copyWith(color: muted)),
        ]),
        const SizedBox(height: 14),
        Card(
          key: const ValueKey('seller-balance'),
          margin: EdgeInsets.zero,
          child: Padding(
            padding: const EdgeInsets.all(16),
            child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Text('ماندهٔ حساب',
                      style: theme.textTheme.bodySmall?.copyWith(color: muted)),
                  const SizedBox(height: 8),
                  Text.rich(TextSpan(children: [
                    TextSpan(
                        text: '${balance['value']}',
                        style: theme.textTheme.headlineMedium?.copyWith(
                            fontWeight: FontWeight.w900,
                            color: _tone(balance['tone'] as String?))),
                    TextSpan(
                        text: ' $unit',
                        style:
                            theme.textTheme.bodySmall?.copyWith(color: muted)),
                  ])),
                  const SizedBox(height: 14),
                  Row(children: [
                    tile('کسری باز', '${page['open_shortage_loaves']}', 'نان'),
                    const SizedBox(width: 10),
                    tile('پول نقد نزد فروشنده', '${page['cash_held']}', unit),
                  ]),
                ]),
          ),
        ),
        const SizedBox(height: 14),
        Card(
          key: const ValueKey('seller-summary'),
          margin: EdgeInsets.zero,
          child: Padding(
            padding: const EdgeInsets.all(16),
            child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Text('جمع‌بندی', style: header),
                  if (summary != null) ...[
                    const SizedBox(height: 8),
                    Text.rich(
                      TextSpan(
                          style: theme.textTheme.titleMedium
                              ?.copyWith(height: 1.9),
                          children: [
                            for (final part in rowList(summary['parts']))
                                TextSpan(
                                    text: '${part['text']}',
                                    style: part['tone'] == null
                                        ? null
                                        : TextStyle(
                                            fontWeight: FontWeight.w800,
                                            color: _tone(
                                                part['tone'] as String?))),
                          ]),
                    ),
                  ],
                  if (tiles.isNotEmpty) ...[
                    const SizedBox(height: 12),
                    Row(children: [
                      for (var i = 0; i < tiles.length; i++) ...[
                        if (i > 0) const SizedBox(width: 10),
                        tile('${tiles[i]['label']}، $unit',
                            '${tiles[i]['value']}', null,
                            bad: tiles[i]['tone'] == 'bad'),
                      ],
                    ]),
                  ],
                  if (page['trend'] != null) ...[
                    const SizedBox(height: 10),
                    Text('${page['trend']}',
                        textAlign: TextAlign.center,
                        style:
                            theme.textTheme.bodySmall?.copyWith(color: muted)),
                  ],
                ]),
          ),
        ),
        if (task != null) ...[
          const SizedBox(height: 20),
          Text('کار امروز', style: header),
          const SizedBox(height: 8),
          Card(
            key: const ValueKey('seller-task'),
            margin: EdgeInsets.zero,
            child: Padding(
              padding: const EdgeInsets.all(14),
              child: Row(children: [
                Container(
                    width: 9,
                    height: 9,
                    decoration: const BoxDecoration(
                        color: AppColors.danger, shape: BoxShape.circle)),
                const SizedBox(width: 12),
                Expanded(
                  child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text('${task['title']}',
                            style: theme.textTheme.titleSmall
                                ?.copyWith(fontWeight: FontWeight.w800)),
                        const SizedBox(height: 4),
                        Text('${task['detail']}',
                            style: theme.textTheme.bodySmall
                                ?.copyWith(color: muted)),
                      ]),
                ),
                const SizedBox(width: 10),
                FilledButton(
                  style: FilledButton.styleFrom(
                      backgroundColor: AppColors.attention,
                      foregroundColor: Colors.white,
                      minimumSize: const Size(72, 38),
                      padding: const EdgeInsets.symmetric(horizontal: 16),
                      shape: const StadiumBorder()),
                  onPressed: () => onReview((task['id'] as num).toInt()),
                  child: Text('${task['action']}'),
                ),
              ]),
            ),
          ),
        ],
        const SizedBox(height: 20),
        Text('روزهای اخیر', style: header),
        const SizedBox(height: 8),
        Card(
          key: const ValueKey('seller-recent'),
          margin: EdgeInsets.zero,
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 6),
            child: Column(children: [
              _RecentRow(
                  cells: const ['روز', 'کارتخوان', 'کسری', 'تسویه'],
                  header: true),
              if (recent.isEmpty)
                Padding(
                  padding: const EdgeInsets.all(14),
                  child: Text('در روزهای اخیر فروشی ثبت نشده است.',
                      style: theme.textTheme.bodySmall?.copyWith(color: muted)),
                ),
              for (final r in recent) ...[
                const Divider(height: 1),
                _RecentRow(
                    cells: [
                      '${r['day']}',
                      '${r['card']}',
                      '${r['short']}',
                      '${r['settled']}'
                    ],
                    shortTone: _tone(r['short_tone'] as String?)),
              ],
            ]),
          ),
        ),
        const SizedBox(height: 12),
        Row(mainAxisAlignment: MainAxisAlignment.center, children: [
          TextButton(onPressed: onLedger, child: const Text('دفتر حساب')),
          const SizedBox(width: 16),
          TextButton(onPressed: onDaily, child: const Text('ریز روزانه')),
        ]),
        if (page['school_credit'] != null)
          Text('${page['school_credit']}',
              textAlign: TextAlign.center,
              style: theme.textTheme.bodySmall?.copyWith(color: muted)),
      ],
    );
  }
}

class _RecentRow extends StatelessWidget {
  const _RecentRow({required this.cells, this.header = false, this.shortTone});

  final List<String> cells;
  final bool header;
  final Color? shortTone;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final style = header
        ? theme.textTheme.bodySmall
            ?.copyWith(color: theme.colorScheme.onSurfaceVariant)
        : theme.textTheme.bodyMedium;
    return Padding(
      padding: const EdgeInsets.symmetric(vertical: 12),
      child: Row(children: [
        for (var i = 0; i < cells.length; i++)
          Expanded(
            child: Text(cells[i],
                textAlign: i == 0 ? TextAlign.start : TextAlign.center,
                style: i == 2 && !header
                    ? style?.copyWith(
                        fontWeight: FontWeight.w800, color: shortTone)
                    : style),
          ),
      ]),
    );
  }
}
