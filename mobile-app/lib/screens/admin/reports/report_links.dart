import 'package:flutter/material.dart';

import '../../../services/bakery_api.dart';
import '../admin_home_screen.dart';
import 'report_doc_screen.dart';

/// یک گزارش برای نمایش در بخش مربوط به خودش (مالی، انبار یا کارکنان).
class ReportLinkItem {
  const ReportLinkItem({
    required this.title,
    required this.subtitle,
    required this.icon,
    this.reportKey,
    this.ignoresPeriod = false,
    this.pageBuilder,
    this.tileKey,
  }) : assert(reportKey != null || pageBuilder != null);

  final String title;
  final String subtitle;
  final IconData icon;
  final String? reportKey;
  final bool ignoresPeriod;
  final WidgetBuilder? pageBuilder;
  final Key? tileKey;
}

/// فهرست جمع‌وجور گزارش‌های مرتبط با هر تب، بدون تکرار و بدون تب جداگانه.
class ReportLinksSection extends StatelessWidget {
  const ReportLinksSection({
    super.key,
    required this.api,
    required this.title,
    required this.items,
    this.icon = Icons.assessment_outlined,
  });

  final BakeryApi api;
  final String title;
  final IconData icon;
  final List<ReportLinkItem> items;

  @override
  Widget build(BuildContext context) {
    return AdminSection(
      title: title,
      icon: icon,
      children: [
        for (var i = 0; i < items.length; i++) ...[
          if (i > 0) const Divider(height: 1),
          ListTile(
            key: items[i].tileKey,
            leading: Icon(items[i].icon),
            title: Text(items[i].title),
            subtitle: Text(items[i].subtitle),
            trailing: const Icon(Icons.chevron_left_rounded),
            onTap: () => Navigator.of(context).push(
              MaterialPageRoute<void>(
                builder: (ctx) => items[i].pageBuilder != null
                    ? items[i].pageBuilder!(ctx)
                    : ReportDocScreen(
                        api: api,
                        reportKey: items[i].reportKey!,
                        title: items[i].title,
                        ignoresPeriod: items[i].ignoresPeriod,
                      ),
              ),
            ),
          ),
        ],
      ],
    );
  }
}
