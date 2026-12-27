import 'package:flutter/material.dart';
import 'package:provider/provider.dart';

import '../../models/user.dart';
import '../../providers/auth_provider.dart';

/// راهنمای داخل برنامه برای هر نقش: همان کارهای روزانه، قدم‌به‌قدم و
/// به زبان ساده. نقش خود کاربر اول می‌آید؛ بقیه یک لمس پایین‌ترند.
class RoleGuideScreen extends StatelessWidget {
  const RoleGuideScreen({super.key});

  static const _guides = <UserRole, (String, List<String>)>{
    UserRole.admin: (
      'مدیر',
      [
        'خانه: فروش امروز، خمیر، آرد، بدهی و حضور در یک صفحه است.',
        'پیش‌بینی فردا و هشدار سهمیهٔ آرد در کارت هوشمند خانه می‌آید.',
        'دکمهٔ «گزارش کامل امروز» سود و زیان، بهای هر نان و شبیه‌ساز قیمت را باز می‌کند.',
        'درخواست‌های کارکنان (مساعده، مرخصی، تسویه) از خانه با یک لمس تأیید یا با دلیل رد می‌شوند.',
        'پایان شیفت، مغایرت کارتخوان نانینو را از بخش مالی بررسی و شیفت را ببندید.',
      ],
    ),
    UserRole.seller: (
      'فروشنده',
      [
        'فروش سریع: تعداد نان (۱، ۲، ۴ یا ۱۰) را لمس کنید، نقد/کارتخوان/نسیه را انتخاب و «ثبت فروش» را بزنید؛ دو لمس.',
        'نسیه مشتری می‌خواهد؛ با چند حرف نام یا شمارهٔ موبایل پیدایش کنید.',
        'اشتباه شد؟ «برگشت آخرین فروش» زیر دکمهٔ ثبت است و دلیل می‌خواهد.',
        'بدون اینترنت هم فروش ثبت می‌شود و در صف می‌ماند؛ نشان سبز/قرمز بالای صفحه وضعیت ارسال را می‌گوید.',
        'پایان شیفت عکس گزارش دستگاه نانینو را بگیرید تا مبلغ و تعداد خودش خوانده شود.',
      ],
    ),
    UserRole.shater: (
      'شاطر',
      [
        'عدد بزرگ صفحه، چانهٔ منتظر تنور است.',
        'برای استراحت خمیر مدت را انتخاب کنید؛ پایانش صدا و لرزش دارد و با بستن برنامه گم نمی‌شود.',
        'هر بار پخت را با «ثبت بار تنور» و تعداد نانش ثبت کنید.',
        'کیفیت آرد، آب یا نمک را در «یادداشت شاطر» بنویسید تا مدیر ببیند.',
        'وزن چانه اگر از استاندارد بیرون باشد، همان صفحه می‌گوید.',
      ],
    ),
    UserRole.doughMaker: (
      'خمیرگیر',
      [
        'خمیر تازه را با تعداد کیسه ثبت کنید؛ بدون اینترنت هم در صف می‌ماند.',
        'اگر همان دسته را دوباره زدید، برنامه می‌پرسد دستهٔ تازه است یا اشتباه.',
        'حضور و خروج از کارت حضور در صفحهٔ خودتان است.',
      ],
    ),
    UserRole.chaneGir: (
      'چانه‌گیر',
      [
        'دستهٔ خمیر را انتخاب و تعداد چانه را ثبت کنید؛ سینی‌به‌سینی هم می‌شود.',
        'وزن از فرمول سرور حساب می‌شود و بعد از ثبت نشان داده می‌شود.',
        'بدون اینترنت ثبت در صف می‌ماند و با آمدن اینترنت خودش می‌رود.',
      ],
    ),
  };

  @override
  Widget build(BuildContext context) {
    final role = context.watch<AuthProvider>().user?.role;
    final ordered = [
      if (role != null && _guides.containsKey(role)) role,
      for (final r in _guides.keys)
        if (r != role) r,
    ];

    return Scaffold(
      appBar: AppBar(title: const Text('راهنمای کار با برنامه')),
      body: ListView(
        padding: const EdgeInsets.fromLTRB(20, 16, 20, 28),
        children: [
          for (final r in ordered) ...[
            Card(
              child: ExpansionTile(
                initiallyExpanded: r == role,
                title: Text(
                  'راهنمای ${_guides[r]!.$1}${r == role ? ' (نقش شما)' : ''}',
                  style: Theme.of(context).textTheme.titleMedium?.copyWith(fontWeight: FontWeight.w800),
                ),
                children: [
                  for (var i = 0; i < _guides[r]!.$2.length; i++)
                    ListTile(
                      leading: CircleAvatar(
                        radius: 14,
                        child: Text('${i + 1}',
                            style: Theme.of(context).textTheme.bodySmall),
                      ),
                      title: Text(_guides[r]!.$2[i]),
                    ),
                  const SizedBox(height: 8),
                ],
              ),
            ),
            const SizedBox(height: 12),
          ],
        ],
      ),
    );
  }
}
