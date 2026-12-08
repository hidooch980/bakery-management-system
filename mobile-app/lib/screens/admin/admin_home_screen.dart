import 'records/records_screens.dart';
import 'package:flutter/material.dart';

import '../../models/bakery.dart';
import '../../services/api_client.dart';
import '../../services/bakery_api.dart';
import '../../utils/formatters.dart';
import '../../widgets/role_home_scaffold.dart';
import 'admin_finance_tab.dart';
import 'admin_today_tab.dart';
import 'owner_home_tab.dart';
import 'bank_sms/bank_sms_pages.dart';
import 'admin_overview_tab.dart';
import 'admin_staff_tab.dart';
import 'admin_warehouse_tab.dart';
import 'reports/reports_tab.dart';
import '../../theme/app_theme.dart';

/// The admin's own app: one answer, then today's numbers, money, stock and
/// staff — the same information as the web panel, laid out for a phone.
///
/// «امروز» leads, because four tabs of correct figures are what the owner
/// had on 1405/06/07 while 400 kg of flour was missing from the ledger.
/// Nothing was wrong with what he could see; what he needed was a screen
/// willing to say whether it added up.
class AdminHomeScreen extends StatefulWidget {
  const AdminHomeScreen({super.key, required this.api});

  final BakeryApi api;

  @override
  State<AdminHomeScreen> createState() => _AdminHomeScreenState();
}

class _AdminHomeScreenState extends State<AdminHomeScreen> {
  Bakery? _bakery;

  @override
  void initState() {
    super.initState();
    _loadBakery();
  }

  Future<void> _loadBakery() async {
    try {
      final bakery = await widget.api.bakery();
      if (mounted) setState(() => _bakery = bakery);
    } on ApiException {
      // The tabs degrade gracefully without shop settings.
    }
  }

  @override
  Widget build(BuildContext context) {
    return BankSmsGate(
      hub: BankSmsHub.of(widget.api),
      child: RoleHomeScaffold(
        api: widget.api,
        bakery: _bakery,
        // «ویرایش سوابق» از هر تب یک لمس فاصله دارد.
        actions: [
          // بررسی دفتر و کارهای حقوق و درخواست‌ها، که پیش‌تر تب «امروز» بود.
          IconButton(
            tooltip: 'وضعیت دفتر',
            icon: const Icon(Icons.fact_check_outlined),
            onPressed: () => Navigator.of(context).push(MaterialPageRoute(
                builder: (_) => Scaffold(
                    appBar: AppBar(title: const Text('وضعیت دفتر')),
                    body: AdminTodayTab(api: widget.api)))),
          ),
          IconButton(
            tooltip: 'ویرایش سوابق',
            icon: const Icon(Icons.edit_note_rounded),
            onPressed: () => Navigator.of(context).push(MaterialPageRoute(
                builder: (_) => RecordsHubScreen(api: widget.api))),
          ),
        ],
        tabs: [
          // خانهٔ مدیر (طرح ۴): سه عدد، از آرد تا نان، کارهای امروز.
          // پاسخ «دفتر سالم است؟» از دکمهٔ بالای صفحه باز می‌شود.
          HomeTab(
            label: 'خانه',
            title: 'خانه مدیر',
            icon: Icons.home_outlined,
            selectedIcon: Icons.home_rounded,
            builder: (_) => OwnerHomeTab(api: widget.api),
          ),
          HomeTab(
            label: 'خلاصه',
            destination: 'overview',
            title: 'خلاصه امروز',
            icon: Icons.dashboard_outlined,
            selectedIcon: Icons.dashboard_rounded,
            builder: (_) => AdminOverviewTab(api: widget.api, bakery: _bakery),
          ),
          HomeTab(
            label: 'مالی',
            destination: 'finance',
            title: 'مالی',
            icon: Icons.account_balance_wallet_outlined,
            selectedIcon: Icons.account_balance_wallet_rounded,
            builder: (_) => AdminFinanceTab(api: widget.api, bakery: _bakery),
          ),
          HomeTab(
            label: 'انبار',
            destination: 'warehouse',
            title: 'انبار',
            icon: Icons.warehouse_outlined,
            selectedIcon: Icons.warehouse_rounded,
            builder: (_) => AdminWarehouseTab(api: widget.api),
          ),
          HomeTab(
            label: 'کارکنان',
            destination: 'staff',
            title: 'کارکنان',
            icon: Icons.people_outline_rounded,
            selectedIcon: Icons.people_rounded,
            builder: (_) => AdminStaffTab(api: widget.api),
          ),
          // همهٔ گزارش‌های پنل، با همان دوره و همان خروجی اکسل و PDF.
          HomeTab(
            label: 'گزارش',
            destination: 'reports',
            title: 'گزارش‌ها',
            icon: Icons.bar_chart_outlined,
            selectedIcon: Icons.bar_chart_rounded,
            builder: (_) => ReportsTab(api: widget.api),
          ),
        ],
      ),
    );
  }
}

/// Shared building block for the admin tabs: a titled group of rows.
class AdminSection extends StatelessWidget {
  const AdminSection({
    super.key,
    required this.title,
    required this.icon,
    required this.children,
    this.trailing,
  });

  final String title;
  final IconData icon;
  final List<Widget> children;
  final Widget? trailing;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(4, 0, 4, 10),
          child: Row(
            children: [
              Icon(icon, size: IconSize.row, color: scheme.primary),
              const SizedBox(width: 8),
              Expanded(
                  child: Text(
                title,
                style: Theme.of(context)
                    .textTheme
                    .titleSmall
                    ?.copyWith(fontWeight: FontWeight.w700),
              )),
              if (trailing != null) trailing!,
            ],
          ),
        ),
        Card(child: Column(children: children)),
      ],
    );
  }
}

/// A label/value row used throughout the admin tabs.
class AdminRow extends StatelessWidget {
  const AdminRow({
    super.key,
    required this.label,
    required this.value,
    this.icon,
    this.color,
    this.emphasise = false,
    this.onTap,
  });

  final String label;
  final String value;
  final IconData? icon;
  final Color? color;
  final bool emphasise;

  /// Given when the row leads somewhere — a balance to its statement. The
  /// row grows a chevron so it is visibly worth pressing.
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final accent = color ?? scheme.onSurface;

    final labelStyle = Theme.of(context).textTheme.bodyMedium?.copyWith(
          color: scheme.onSurface,
        );
    final valueStyle = (emphasise
            ? Theme.of(context).textTheme.titleMedium
            : Theme.of(context).textTheme.bodyLarge)
        ?.copyWith(fontWeight: FontWeight.w700, color: accent);
    final row = Padding(
      padding: const EdgeInsets.symmetric(horizontal: 18, vertical: 14),
      child: LayoutBuilder(builder: (context, constraints) {
        final measure = TextPainter(
            text: TextSpan(text: value, style: valueStyle),
            textDirection: Directionality.of(context),
            textScaler: MediaQuery.textScalerOf(context))
          ..layout();
        // مبلغ بلند نباید تمام عرض را بگیرد و نام کارمند را محو کند.
        final stacked = measure.width > constraints.maxWidth * 0.45;
        measure.dispose();
        return Row(children: [
          if (icon != null) ...[
            Icon(icon,
                size: IconSize.button, color: color ?? scheme.onSurfaceVariant),
            const SizedBox(width: 12),
          ],
          if (stacked)
            Expanded(
                child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                  Text(label, style: labelStyle),
                  const SizedBox(height: 4),
                  Text(value, style: valueStyle),
                ]))
          else ...[
            Expanded(child: Text(label, style: labelStyle)),
            const SizedBox(width: 8),
            Text(value, style: valueStyle),
          ],
          if (onTap != null) ...[
            const SizedBox(width: 6),
            Icon(Icons.chevron_left_rounded,
                size: IconSize.button, color: scheme.onSurfaceVariant),
          ],
        ]);
      }),
    );

    if (onTap == null) {
      return row;
    }

    return InkWell(onTap: onTap, child: row);
  }
}

/// Formats a stored Toman amount using the shop's configured unit.
String adminMoney(Bakery? bakery, num? toman) {
  return MoneyFormat.format(toman,
      currency: bakery?.currency ?? Currency.toman);
}
