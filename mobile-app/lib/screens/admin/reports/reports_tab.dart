import 'package:flutter/material.dart';

import '../../../services/api_client.dart';
import '../../../services/bakery_api.dart';
import '../../../utils/json.dart';
import '../../../widgets/common.dart';
import '../seller_page_screen.dart';
import 'report_doc_screen.dart';

/// تب «گزارش‌ها»: همان گزارش‌های پنل، هرکدام با دورهٔ مشترک و خروجی.
class ReportsTab extends StatefulWidget {
  const ReportsTab({super.key, required this.api});

  final BakeryApi api;

  @override
  State<ReportsTab> createState() => _ReportsTabState();
}

class _ReportsTabState extends State<ReportsTab> {
  late Future<Map<String, dynamic>> _menu = widget.api.reportMenu();

  static const _icons = {
    'summary': Icons.insights_rounded,
    'income': Icons.trending_up_rounded,
    'expenses': Icons.receipt_long_rounded,
    'yield': Icons.bakery_dining_rounded,
    'card-system': Icons.credit_card_rounded,
    'staff': Icons.people_alt_rounded,
    'warehouse': Icons.warehouse_rounded,
    'sellers': Icons.storefront_rounded,
    'partners': Icons.handshake_rounded,
    'cashflow': Icons.account_balance_rounded,
  };

  @override
  Widget build(BuildContext context) {
    return FutureBuilder<Map<String, dynamic>>(
      future: _menu,
      builder: (context, snap) {
        if (snap.hasError) {
          final error = snap.error;
          return ErrorBox(
            message: error is ApiException ? error.message : '$error',
            onRetry: () => setState(() => _menu = widget.api.reportMenu()),
          );
        }
        if (!snap.hasData) {
          return const Center(child: CircularProgressIndicator());
        }
        final reports = rowList(snap.data!['reports']);

        return ListView(
          padding: const EdgeInsets.all(12),
          children: [
            // گزارش فروشنده (طرح ۲): یک صفحه برای هر فروشنده.
            Card(
              key: const ValueKey('report-seller-page'),
              child: ListTile(
                leading: const Icon(Icons.person_pin_rounded),
                title: const Text('فروشنده'),
                subtitle: const Text('مانده، کسری و روزهای اخیر هر فروشنده'),
                trailing: const Icon(Icons.chevron_left_rounded),
                onTap: () => Navigator.push(
                  context,
                  MaterialPageRoute<void>(
                      builder: (_) => SellerPageScreen(api: widget.api)),
                ),
              ),
            ),
            for (final r in reports)
              Card(
                child: ListTile(
                  leading: Icon(_icons[r['key']] ?? Icons.bar_chart_rounded),
                  title: Text('${r['title']}'),
                  subtitle:
                      r['subtitle'] == null ? null : Text('${r['subtitle']}'),
                  trailing: const Icon(Icons.chevron_left_rounded),
                  onTap: () => Navigator.push(
                    context,
                    MaterialPageRoute<void>(
                      builder: (_) => ReportDocScreen(
                        api: widget.api,
                        reportKey: '${r['key']}',
                        title: '${r['title']}',
                        ignoresPeriod: r['ignores_period'] == true,
                      ),
                    ),
                  ),
                ),
              ),
          ],
        );
      },
    );
  }
}
