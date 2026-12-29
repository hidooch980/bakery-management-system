import 'package:flutter/material.dart';

import '../shared/deliveries_screen.dart';
import '../shared/delivery_form_screen.dart';
import '../../utils/formatters.dart';
import 'flour_day_screen.dart';

import 'package:provider/provider.dart';

import '../../models/bakery.dart';
import '../../models/chane_board.dart';
import '../../models/customer.dart';
import '../../models/entries.dart';
import '../../models/work_start.dart';
import '../../providers/auth_provider.dart';
import '../../services/api_client.dart';
import '../../services/bakery_api.dart';
import '../../widgets/attendance_card.dart';
import '../../widgets/pay_card.dart';
import '../../widgets/power_outage_card.dart';
import '../../widgets/pos_device_report_card.dart';
import '../../widgets/quick_sale_card.dart';
import '../shared/phone_orders_screen.dart';
import '../../widgets/seller_account_card.dart';
import '../../widgets/seller_ask.dart';
import '../../widgets/seller_collections_card.dart';
import '../../widgets/station_rail.dart';
import '../../widgets/role_home_scaffold.dart';
import '../../widgets/work_start_card.dart';
import '../../widgets/chane_comparison.dart';
import '../../widgets/common.dart';
import '../../models/flour_sale.dart';
import 'flour_sale_sheet.dart';
import 'seller_workbench.dart';
import '../../theme/app_theme.dart';

/// Home screen for the seller.
///
/// It used to be one scrolling page of everything: the greeting, attendance,
/// the workbench, chane waiting to be sold, flour, the account, the day's
/// sales. Reaching the sales meant scrolling past the lot. The same content
/// is now three pages — what the day looks like, the selling itself, and
/// what the seller is answerable for — laid out the way the admin's screen
/// already was.
class SellerHomeScreen extends StatefulWidget {
  const SellerHomeScreen({super.key, required this.api, this.initialTab = 0});

  final BakeryApi api;

  /// میانبر «فروش» صفحهٔ اصلی گوشی مستقیم روی تب فروش باز می‌کند.
  final int initialTab;

  @override
  State<SellerHomeScreen> createState() => _SellerHomeScreenState();
}

typedef _SellerData = ({
  List<ChaneEntry> pending,
  ({List<Sale> sales, int count, double total}) today,
  int readyBread,
  ChaneBoard? board,
  ({
    List<FlourSale> sales,
    int count,
    double totalBags,
    String totalFormatted,
  })? flour,
});

class _SellerHomeScreenState extends State<SellerHomeScreen> {
  late Future<_SellerData> _data;

  /// Bread price and currency, used to suggest a sale amount.
  Bakery? _bakery;

  @override
  void initState() {
    super.initState();
    _data = _load();
    _loadBakery();
  }

  Future<_SellerData> _load() async {
    // Together, not one after another. These four reads do not depend on
    // each other, and awaiting them in turn meant four timeouts in a row
    // whenever the phone was off the network: fifteen seconds each, so
    // the screen drew nothing for something close to a minute and then
    // drew it correctly. Everything worked. Nobody stands in a shop for a
    // minute to find out.
    //
    // Started before any is awaited, so the waiting overlaps. With signal
    // this is also simply faster.
    final pendingCall = widget.api.pendingChane();
    final todayCall = widget.api.todaySales();
    final readyCall = widget.api.readyStock().then<int?>(
          (r) => r,
          onError: (_) => null,
        );

    // The comparison is informational; the rest of the page still works
    // without it. Same for flour, which is a permission the seller may
    // not hold — a failure there hides the section rather than the page.
    final boardCall = widget.api.chaneBoard().then<ChaneBoard?>(
          (b) => b,
          onError: (_) => null,
        );

    final flourCall = widget.api.todayFlourSales().then<
        ({
          List<FlourSale> sales,
          int count,
          double totalBags,
          String totalFormatted,
        })?>((f) => f, onError: (_) => null);

    final (pending, today, ready, board, flour) = await (
      pendingCall,
      todayCall,
      readyCall,
      boardCall,
      flourCall,
    ).wait;

    return (
      pending: pending,
      today: today,
      readyBread: ready ?? pending.fold<int>(0, (sum, c) => sum + c.chaneCount),
      board: board,
      flour: flour,
    );
  }

  Future<void> _loadBakery() async {
    try {
      final bakery = await widget.api.bakery();
      if (mounted) setState(() => _bakery = bakery);
    } on ApiException {
      // The price is a convenience, not a requirement.
    }
  }

  /// Set while the one-button answer is in flight, so the button cannot be
  /// pressed twice into two sales.

  /// Counts the reloads, so sections that cannot see a sale being saved
  /// still hear that one happened. The quota card is the one that needs
  /// it: it moves with the card reader and is refreshed by nothing else.
  int _revision = 0;

  void _reload() => setState(() {
        _revision++;
        _data = _load();
      });

  Future<void> _openSaleSheet(ChaneEntry chane) async {
    final saved = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      builder: (_) =>
          RecordSaleSheet(api: widget.api, chane: chane, bakery: _bakery),
    );

    if (saved == true) _reload();
  }

  Future<void> _openFlourSaleSheet() async {
    final saved = await showModalBottomSheet<bool>(
      context: context,
      isScrollControlled: true,
      builder: (_) => FlourSaleSheet(api: widget.api, bakery: _bakery),
    );

    if (saved == true) _reload();
  }

  @override
  Widget build(BuildContext context) {
    return RoleHomeScaffold(
      api: widget.api,
      bakery: _bakery,
      initialTab: widget.initialTab,
      tabs: [
        HomeTab(
          label: 'خلاصه',
          title: 'خلاصه امروز',
          icon: Icons.dashboard_outlined,
          selectedIcon: Icons.dashboard_rounded,
          builder: (_) => _withData(_overview),
        ),
        HomeTab(
          label: 'فروش',
          title: 'فروش',
          icon: Icons.point_of_sale_outlined,
          selectedIcon: Icons.point_of_sale_rounded,
          builder: (_) => _withData(_selling),
        ),
        HomeTab(
          label: 'حساب من',
          title: 'حساب من',
          icon: Icons.account_balance_wallet_outlined,
          selectedIcon: Icons.account_balance_wallet_rounded,
          builder: (_) => _withData(_account),
        ),
      ],
    );
  }

  /// Every page reads the same fetch and pulls to refresh the same way, so
  /// switching pages does not re-ask the server and the three cannot show
  /// figures from different moments.
  Widget _withData(List<Widget> Function(_SellerData data) children) {
    return RefreshIndicator(
      onRefresh: () async => _reload(),
      child: FutureBuilder<_SellerData>(
        future: _data,
        builder: (context, snapshot) {
          if (snapshot.connectionState == ConnectionState.waiting) {
            return const Center(child: CircularProgressIndicator());
          }

          if (snapshot.hasError) {
            return ListView(
              padding: const EdgeInsets.all(20),
              children: [
                ErrorBox(message: '${snapshot.error}', onRetry: _reload),
              ],
            );
          }

          return ListView(
            padding: const EdgeInsets.fromLTRB(20, 16, 20, 28),
            children: children(snapshot.data!),
          );
        },
      ),
    );
  }

  // ------------------------------------------------------------ خلاصه

  List<Widget> _overview(_SellerData data) {
    final user = context.watch<AuthProvider>().user;
    final scheme = Theme.of(context).colorScheme;
    final unit = _bakery?.currency ?? Currency.toman;
    final today = data.today;
    final pending = data.pending;

    return [
      Text(
        'سلام ${user?.name ?? ''}',
        style: Theme.of(context)
            .textTheme
            .titleLarge
            ?.copyWith(fontWeight: FontWeight.w800),
      ),
      const SizedBox(height: 14),
      // ساعت خاموشی امروز و فردا برای فروشنده هم؛ فقط نمایش.
      PowerOutageCard(api: widget.api, readOnly: true),
      const SizedBox(height: 14),
      StationRail(
        trailing: data.board == null
            ? null
            : '${data.board!.waitingChane} چانه در انتظار پخت',
        stations: [
          Station(
            label: 'خمیر',
            value: '${data.board?.doughBagsToday ?? 0}',
            state: StationState.done,
          ),
          Station(
            label: 'چانه',
            value: '${pending.fold<int>(0, (a, c) => a + c.chaneCount)}',
            state: pending.isEmpty ? StationState.done : StationState.active,
          ),
          Station(
            label: 'فروش',
            value: '${today.count}',
            state: today.count > 0 ? StationState.done : StationState.idle,
          ),
        ],
      ),
      const SizedBox(height: 14),
      // «ثبت تحویل بار»: فروشنده همان کسی است که دمِ ماشین ایستاده.
      if (user?.can('record-purchase') ?? false) ...[
        Row(children: [
          Expanded(
            child: FilledButton.icon(
              key: const ValueKey('seller-delivery-open'),
              onPressed: () async {
                if (await DeliveryFormScreen.open(context, widget.api)) {
                  _reload();
                }
              },
              icon: const Icon(Icons.local_shipping_rounded,
                  size: IconSize.button),
              label: const Text('ثبت تحویل بار'),
            ),
          ),
          const SizedBox(width: 10),
          Expanded(
            child: OutlinedButton.icon(
              onPressed: () => Navigator.of(context).push(MaterialPageRoute(
                  builder: (_) => DeliveriesScreen(api: widget.api))),
              icon: const Icon(Icons.history_rounded, size: IconSize.button),
              label: const Text('تحویل‌های بار'),
            ),
          ),
        ]),
        const SizedBox(height: 14),
      ],
      // The seller is the one on the floor holding a phone, so they mark
      // in the bakers who are not.
      AttendanceCard(api: widget.api, canRecordForOthers: true),
      const SizedBox(height: 14),
      PayCard(api: widget.api),
      const SizedBox(height: 14),
      WorkStartCard(
        api: widget.api,
        // Shaping start is the chane gir's tick — the seller only records
        // the start of baking.
        visibleTypes: const {WorkStartType.baking},
      ),
      const SizedBox(height: 16),
      Row(
        children: [
          Expanded(
            child: StatTile(
              label: 'فروش امروز',
              value: '${today.count}',
              icon: Icons.receipt_rounded,
              color: scheme.primary,
            ),
          ),
          const SizedBox(width: 12),
          Expanded(
            child: StatTile(
              label: 'مجموع (${unit.label})',
              value: MoneyFormat.plain(today.total, currency: unit),
              icon: Icons.payments_rounded,
              color: AppColors.moneyIn,
            ),
          ),
        ],
      ),
      if (data.board != null) ...[
        const SizedBox(height: 16),
        ChaneComparison(board: data.board!),
      ],
    ];
  }

  // ------------------------------------------------------------- فروش

  List<Widget> _selling(_SellerData data) {
    final unit = _bakery?.currency ?? Currency.toman;
    final pending = data.pending;
    final today = data.today;

    return [
      // فروش سریع پیشخوان، بالای همه: تعداد، مبلغ بزرگ، ثبت با دو لمس.
      QuickSaleCard(
        api: widget.api,
        bakery: _bakery,
        readyBread: data.readyBread,
        shiftBread: today.count,
        onChanged: _reload,
      ),
      const SizedBox(height: 10),
      Align(
        alignment: AlignmentDirectional.centerStart,
        child: TextButton.icon(
          onPressed: () => Navigator.of(context).push(MaterialPageRoute(
              builder: (_) => PhoneOrdersScreen(api: widget.api))),
          icon: const Icon(Icons.phone_in_talk_outlined, size: IconSize.button),
          label: const Text('سفارش‌های تلفنی'),
        ),
      ),
      const SizedBox(height: 10),
      // گزارش روز قبل دستگاه کارتخوان، یک ردیف مرتب بالای فروش.
      PosDeviceReportCard(api: widget.api, revision: _revision),
      // Kneading, shaping, flour and who is in today. Sections hide
      // themselves when the permission is not held, so a shop that keeps
      // the roles separate sees nothing new.
      SellerWorkbench(
        api: widget.api,
        bakery: _bakery,
        onChanged: _reload,
        revision: _revision,
      ),
      const SizedBox(height: 22),
      _SectionHeader(
        title: 'چانه‌های آماده فروش',
        count: pending.length,
        icon: Icons.storefront_rounded,
      ),
      const SizedBox(height: 10),
      if (pending.isEmpty)
        const _InlineEmpty(
          icon: Icons.done_all_rounded,
          text: 'همه چانه‌ها فروخته شده‌اند.',
        )
      // One batch is not a choice, so it is not offered as one: the screen
      // asks the question instead. Several batches is a real choice and
      // gets the list — the same rule the chane maker's screen follows.
      else if (pending.length == 1)
        SellerAsk(
          chane: pending.single,
          bakery: _bakery,
          onSplit: () => _openSaleSheet(pending.single),
        )
      else
        for (final entry in pending) ...[
          ActionCard(
            title: '${entry.chaneCount} چانه',
            subtitle: 'وزن: ${entry.weightKg.toStringAsFixed(2)} کیلوگرم'
                '${entry.userName != null ? '  •  ${entry.userName}' : ''}',
            icon: Icons.shopping_basket_rounded,
            color: AppColors.moneyNeutral,
            onTap: () => _openSaleSheet(entry),
            trailing: const Icon(Icons.point_of_sale_rounded),
          ),
          const SizedBox(height: 10),
        ],
      if (data.flour != null) ...[
        const SizedBox(height: 22),
        _SectionHeader(
          title: 'فروش آرد امروز',
          count: data.flour!.count,
          icon: Icons.inventory_2_rounded,
        ),
        const SizedBox(height: 10),
        ActionCard(
          title: 'فروش آرد (کیلویی یا کیسه‌ای)',
          subtitle: data.flour!.count == 0
              ? 'امروز آردی فروخته نشده است'
              : '${data.flour!.count} فروش  •  '
                  '${flourBags(data.flour!.totalBags)}  •  '
                  '${data.flour!.totalFormatted}',
          icon: Icons.local_shipping_rounded,
          color: AppColors.stock,
          onTap: _openFlourSaleSheet,
          trailing: const Icon(Icons.add_rounded),
        ),
        for (final sale in data.flour!.sales) ...[
          const SizedBox(height: 10),
          _FlourSaleTile(sale: sale),
        ],
      ],
      const SizedBox(height: 10),
      // «گردش روزانه آرد برای فروشنده»: فقط خواندنی، به کیسه.
      ActionCard(
        title: 'گردش روزانه آرد',
        subtitle: 'موجودی اول و آخر روز، ورودی و خروجی، به وزن و کیسه',
        icon: Icons.swap_vert_rounded,
        color: AppColors.stock,
        onTap: () => Navigator.of(context).push(
          MaterialPageRoute<void>(
            builder: (_) => FlourDayScreen(api: widget.api),
          ),
        ),
        trailing: const Icon(Icons.chevron_left_rounded),
      ),
      const SizedBox(height: 16),
      _SectionHeader(
        title: 'فروش‌های امروز',
        count: today.sales.length,
        icon: Icons.receipt_long_rounded,
      ),
      const SizedBox(height: 10),
      if (today.sales.isEmpty)
        const _InlineEmpty(
          icon: Icons.receipt_long_rounded,
          text: 'امروز هنوز فروشی ثبت نشده است.',
        )
      else
        for (final sale in today.sales) ...[
          _SaleTile(sale: sale, unit: unit),
          const SizedBox(height: 10),
        ],
    ];
  }

  // --------------------------------------------------------- حساب من

  List<Widget> _account(_SellerData data) {
    return [
      SellerAccountCard(api: widget.api),
      // Money the buyers who run an account still owe, and what they have
      // handed back.
      const SizedBox(height: 14),
      SellerCollectionsCard(api: widget.api),
    ];
  }
}

/// A small titled divider between the page's sections.
class _SectionHeader extends StatelessWidget {
  const _SectionHeader({
    required this.title,
    required this.count,
    required this.icon,
  });

  final String title;
  final int count;
  final IconData icon;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;

    return Row(
      children: [
        Icon(icon, size: IconSize.row, color: scheme.primary),
        const SizedBox(width: 8),
        Text(
          title,
          style: Theme.of(context)
              .textTheme
              .titleSmall
              ?.copyWith(fontWeight: FontWeight.w700),
        ),
        const SizedBox(width: 8),
        if (count > 0)
          Container(
            padding: const EdgeInsets.symmetric(horizontal: 8, vertical: 2),
            decoration: BoxDecoration(
              color: scheme.primary.withValues(alpha: 0.14),
              borderRadius: BorderRadius.circular(Corner.chip),
            ),
            child: Text(
              '$count',
              style: Theme.of(context).textTheme.bodySmall?.copyWith(
                    color: scheme.primary,
                    fontWeight: FontWeight.w700,
                  ),
            ),
          ),
      ],
    );
  }
}

/// Compact empty state for a section inside a longer page.
class _InlineEmpty extends StatelessWidget {
  const _InlineEmpty({required this.icon, required this.text});

  final IconData icon;
  final String text;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;

    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 20),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerHighest.withValues(alpha: 0.4),
        borderRadius: BorderRadius.circular(Corner.control),
      ),
      child: Row(
        children: [
          Icon(icon, color: scheme.onSurfaceVariant, size: IconSize.button),
          const SizedBox(width: 12),
          Expanded(
            child: Text(
              text,
              style: Theme.of(context)
                  .textTheme
                  .bodyMedium
                  ?.copyWith(color: scheme.onSurfaceVariant),
            ),
          ),
        ],
      ),
    );
  }
}

class _SaleTile extends StatelessWidget {
  const _SaleTile({required this.sale, required this.unit});

  final Sale sale;
  final Currency unit;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;

    return Card(
      child: ListTile(
        contentPadding: const EdgeInsets.symmetric(horizontal: 16, vertical: 6),
        leading: CircleAvatar(
          backgroundColor: scheme.primary.withValues(alpha: 0.14),
          child: Icon(
            Icons.sell_rounded,
            color: scheme.primary,
            size: IconSize.button,
          ),
        ),
        title: Text(
          sale.amount != null
              ? MoneyFormat.format(sale.amount, currency: unit)
              : 'بدون مبلغ',
          style: Theme.of(context).textTheme.bodyMedium?.copyWith(
                fontWeight: FontWeight.w700,
                color: Theme.of(context).colorScheme.onSurface,
              ),
        ),
        subtitle: Text(JalaliFormat.time(sale.createdAt)),
        trailing: Chip(
          label: Text(sale.paymentType.label),
          visualDensity: VisualDensity.compact,
        ),
      ),
    );
  }
}

class RecordSaleSheet extends StatefulWidget {
  const RecordSaleSheet(
      {super.key, required this.api, required this.chane, this.bakery});

  final BakeryApi api;
  final ChaneEntry chane;
  final Bakery? bakery;

  @override
  State<RecordSaleSheet> createState() => _RecordSaleSheetState();
}

class _RecordSaleSheetState extends State<RecordSaleSheet> {
  final _note = TextEditingController();

  /// One field per payment type. A sale can run to hundreds of loaves,
  /// so the count is typed rather than stepped.
  final Map<PaymentType, TextEditingController> _fields = {
    for (final type in PaymentType.saleChoices) type: TextEditingController(),
  };

  /// Buyer per payment type, needed for نسیه and مدارس.
  final Map<PaymentType, int?> _customers = {};

  /// Who took the bread, for the «منزل» row. Left empty it behaves as it
  /// always has — bread owed by nobody — so an older habit still works.
  int? _consumedBy;

  // هر کارمند اضافه، تعداد مستقل و یک ردیف منزل جدا دارد.
  final List<_HomeBreadDraft> _extraHome = [];

  void _addHome() {
    final row = _HomeBreadDraft();
    row.count.addListener(() {
      if (mounted) setState(() {});
    });
    setState(() => _extraHome.add(row));
  }

  void _removeHome(_HomeBreadDraft row) {
    setState(() => _extraHome.remove(row));
    row.count.dispose();
  }

  List<Customer> _customerOptions = const [];
  List<StaffName> _staff = const [];
  bool _saving = false;
  bool _staffLoading = true;
  String? _staffProblem;

  @override
  void initState() {
    super.initState();

    // Nothing is pre-filled. Cash came off the sheet at the owner's word,
    // and it was the row that used to open holding the whole batch — so
    // the sheet now starts empty and every loaf has to be named.
    //
    // What nobody names stays on the seller's account. That is not new:
    // the server has always derived a shortfall from the batch less what
    // was accounted for. What is new is that it is the resting state
    // rather than the exception.

    // Every keystroke moves the running total and the banner above it.
    for (final field in _fields.values) {
      field.addListener(() => setState(() {}));
    }

    _loadCustomers();
    _loadStaff();
  }

  Future<void> _loadCustomers() async {
    try {
      final list = await widget.api.customers();
      if (mounted) setState(() => _customerOptions = list);
    } on ApiException {
      // Only نسیه and مدارس need it; the rest of the sheet still works.
    }
  }

  Future<void> _loadStaff() async {
    setState(() {
      _staffLoading = true;
      _staffProblem = null;
    });
    try {
      final list = await widget.api.saleStaff();
      if (!mounted) return;
      setState(() {
        _staff = list;
        if (list.isEmpty) {
          _staffProblem = 'کارمند فعالی در فهرست پیدا نشد.';
        }
      });
    } on ApiException catch (e) {
      if (mounted) {
        setState(
            () => _staffProblem = 'فهرست کارکنان دریافت نشد: ${e.message}');
      }
    } finally {
      if (mounted) setState(() => _staffLoading = false);
    }
  }

  @override
  void dispose() {
    for (final field in _fields.values) {
      field.dispose();
    }
    for (final row in _extraHome) {
      row.count.dispose();
    }
    _note.dispose();
    super.dispose();
  }

  double get _unitPrice => widget.bakery?.breadPrice ?? 0;

  Currency get _unit => widget.bakery?.currency ?? Currency.toman;

  int get _totalCount =>
      PaymentType.saleChoices.fold(0, (sum, type) => sum + _countFor(type));

  /// In Toman, the unit everything is stored in. MoneyFormat converts
  /// to the shop's display unit when it renders — doing it here too
  /// showed every figure ten times over on a Rial shop.
  double get _totalAmount => _usedTypes
      .where((type) => !type.expectsNoAmount)
      .fold(0.0, (sum, type) => sum + _countFor(type) * _unitPrice);

  /// Loaves of the batch not yet placed on any payment row. Recorded as a
  /// temporary debt against the seller, so it is worth showing plainly.
  int get _unassigned => widget.chane.chaneCount - _totalCount;

  int _readCount(TextEditingController field) =>
      int.tryParse(latinDigits(field.text.trim())) ?? 0;

  int _countFor(PaymentType type) =>
      _readCount(_fields[type]!) +
      (type == PaymentType.home
          ? _extraHome.fold<int>(0, (sum, row) => sum + _readCount(row.count))
          : 0);

  /// Puts every loaf still unassigned onto this row — the usual gesture
  /// when one payment type covers the rest of the batch.
  void _fill(PaymentType type) {
    if (_unassigned <= 0) return;

    _fields[type]!.text = '${_readCount(_fields[type]!) + _unassigned}';
  }

  /// Payment types actually used, so the summary names only what was paid.
  Iterable<PaymentType> get _usedTypes =>
      PaymentType.saleChoices.where((type) => _countFor(type) > 0);

  String? _blockingProblem() {
    for (final field in [
      ..._fields.values,
      ..._extraHome.map((r) => r.count),
    ]) {
      final text = latinDigits(field.text.trim());
      if (text.isNotEmpty &&
          (int.tryParse(text) == null || int.parse(text) < 0)) {
        return 'تعداد نان باید عدد صحیح و نامنفی باشد.';
      }
    }
    final selected = <int>{};
    if (_readCount(_fields[PaymentType.home]!) > 0 && _consumedBy != null) {
      selected.add(_consumedBy!);
    }
    for (final row in _extraHome) {
      if (_readCount(row.count) == 0) continue;
      if (row.userId == null) {
        return 'برای ردیف نان کارکنان، کارمند را انتخاب کنید.';
      }
      if (!selected.add(row.userId!)) {
        return 'هر کارمند را فقط در یک ردیف انتخاب کنید.';
      }
    }
    // An empty sheet used to be refused, and it had to be: cash was a row
    // here, so a seller with nothing to enter had simply not started.
    //
    // Cash now lives only on the settlement — «فقط در تسویه حساب فروشنده
    // باشد» — so an empty sheet is the commonest day there is: the whole
    // batch went over the counter and the seller is holding the notes.
    // Refusing it would leave that batch open for ever and the shop
    // unable to record its ordinary day.
    //
    // It is confirmed rather than waved through: the whole batch landing
    // on somebody's own account is not a thing to do by brushing a
    // button.
    if (_totalCount > widget.chane.chaneCount) {
      return 'مجموع تعداد نان از ${widget.chane.chaneCount} عدد این چانه بیشتر است.';
    }

    for (final type in _usedTypes) {
      if (type.needsCustomer && _customers[type] == null) {
        return 'برای «${type.label}» مشتری را انتخاب کنید.';
      }
    }

    return null;
  }

  /// Says out loud what the seller is taking on, when anything is.
  ///
  /// Every loaf not named here stays on his own account until he settles
  /// — that is the whole shape of the day now. It is his money either
  /// way, but he should read the figure before it becomes his to answer
  /// for, not find it on the accounts page a week later.
  Future<bool> _confirmedWhatStaysOnHisAccount() async {
    if (_unassigned <= 0) return true;

    final worth = _unassigned * _unitPrice;

    final ok = await showDialog<bool>(
      context: context,
      builder: (_) => AlertDialog(
        title: const Text('تأیید ثبت'),
        content: Text(
          '$_unassigned نان نام برده نشده.'
          '${worth > 0 ? '\n${MoneyFormat.format(worth, currency: _unit)}' : ''}'
          '\n\nتا تسویه روی حساب شما می‌ماند.',
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context, false),
            child: const Text('برگرد'),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(context, true),
            child: const Text('ثبت کن'),
          ),
        ],
      ),
    );

    return ok == true;
  }

  Future<void> _save() async {
    final problem = _blockingProblem();

    if (problem != null) {
      showMessage(context, problem, isError: true);
      return;
    }

    if (!await _confirmedWhatStaysOnHisAccount()) return;

    setState(() => _saving = true);

    try {
      // Everything the seller did not name is his until he settles, and
      // it is said out loud rather than left for the server to infer.
      //
      // It has to be said: a sheet with no lines at all is refused, and
      // with cash off the sheet an ordinary day has nothing else on it.
      // That batch would have stayed open for ever.
      final payments = [
        ..._usedTypes.where((type) => type != PaymentType.home).map(
              (type) => SalePaymentLine(
                paymentType: type,
                breadCount: _countFor(type),
                // The API always stores Toman, whatever the shop displays,
                // and the bread price is already in it. Bread given away
                // is sent with no amount rather than a zero, which would
                // read as money that went missing.
                amount:
                    type.expectsNoAmount ? null : _countFor(type) * _unitPrice,
                customerId: _customers[type],
                // Only «منزل» carries a person. Charity is a gift and is
                // owed by nobody, so naming one there would charge
                // somebody for bread they gave away.
                consumedByUserId: type == PaymentType.home ? _consumedBy : null,
              ),
            ),
        if (_readCount(_fields[PaymentType.home]!) > 0)
          SalePaymentLine(
            paymentType: PaymentType.home,
            breadCount: _readCount(_fields[PaymentType.home]!),
            consumedByUserId: _consumedBy,
          ),
        for (final row in _extraHome)
          if (_readCount(row.count) > 0)
            SalePaymentLine(
              paymentType: PaymentType.home,
              breadCount: _readCount(row.count),
              consumedByUserId: row.userId,
            ),
        if (_unassigned > 0)
          SalePaymentLine(
            paymentType: PaymentType.shortfall,
            breadCount: _unassigned,
          ),
      ];

      final queued = await widget.api.recordSplitSale(
        chaneEntryId: widget.chane.id,
        payments: payments,
        note: _note.text.trim(),
      );

      if (!mounted) return;
      Navigator.pop(context, true);
      final warning = queued ? null : widget.api.lastSaleWarning;
      showMessage(
        context,
        queued
            ? 'اینترنت وصل نیست؛ فروش ذخیره شد و با اتصال بعدی ارسال می‌شود.'
            : warning == null
                ? 'فروش ثبت شد.'
                : 'فروش ثبت شد. $warning',
        isError: warning != null,
      );
    } on ApiException catch (e) {
      if (!mounted) return;
      showMessage(context, e.message, isError: true);
    } finally {
      if (mounted) setState(() => _saving = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;

    return Padding(
      padding: EdgeInsets.only(
        bottom: MediaQuery.of(context).viewInsets.bottom,
      ),
      child: SafeArea(
        child: SingleChildScrollView(
          padding: const EdgeInsets.all(24),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Center(
                child: Container(
                  width: 44,
                  height: 4,
                  decoration: BoxDecoration(
                    color: scheme.outlineVariant,
                    borderRadius: BorderRadius.circular(Corner.hair),
                  ),
                ),
              ),
              const SizedBox(height: 22),
              Text(
                'ثبت فروش',
                style: Theme.of(context)
                    .textTheme
                    .titleLarge
                    ?.copyWith(fontWeight: FontWeight.w800),
              ),
              const SizedBox(height: 6),
              Text(
                'چانه #${widget.chane.id} — ${widget.chane.chaneCount} عدد',
                style: Theme.of(context)
                    .textTheme
                    .bodyMedium
                    ?.copyWith(color: scheme.onSurfaceVariant),
              ),
              const SizedBox(height: 18),
              _RemainingBanner(
                unassigned: _unassigned,
                batchCount: widget.chane.chaneCount,
              ),
              const SizedBox(height: 18),
              Text(
                'تعداد نان به تفکیک نوع پرداخت',
                style: Theme.of(context)
                    .textTheme
                    .titleSmall
                    ?.copyWith(fontWeight: FontWeight.w700),
              ),
              const SizedBox(height: 10),
              for (final type in PaymentType.saleChoices) ...[
                _PaymentRow(
                  key: ValueKey(type),
                  type: type,
                  controller: _fields[type]!,
                  count: _readCount(_fields[type]!),
                  unitPrice: _unitPrice,
                  unit: _unit,
                  customers: _customerOptions,
                  selectedCustomer: _customers[type],
                  canFill: _unassigned > 0,
                  onFill: () => _fill(type),
                  onCustomerChanged: (id) =>
                      setState(() => _customers[type] = id),
                  staff: _staff,
                  selectedConsumer: _consumedBy,
                  onConsumerChanged: (id) => setState(() => _consumedBy = id),
                ),
                if (type == PaymentType.home) ...[
                  if (_staffLoading)
                    const Padding(
                      padding: EdgeInsets.all(8),
                      child: Text('در حال دریافت نام کارکنان…'),
                    ),
                  if (_staffProblem != null) ...[
                    Text(_staffProblem!),
                    TextButton.icon(
                      onPressed: _saving || _staffLoading ? null : _loadStaff,
                      icon: const Icon(Icons.refresh),
                      label: const Text('دریافت دوباره نام کارکنان'),
                    ),
                  ],
                  for (final row in _extraHome)
                    Column(
                      key: ObjectKey(row),
                      children: [
                        _PaymentRow(
                          type: PaymentType.home,
                          controller: row.count,
                          count: _readCount(row.count),
                          unitPrice: _unitPrice,
                          unit: _unit,
                          customers: const [],
                          selectedCustomer: null,
                          canFill: _unassigned > 0,
                          onFill: () {
                            row.count.text =
                                '${_readCount(row.count) + _unassigned}';
                          },
                          onCustomerChanged: (_) {},
                          staff: _staff,
                          selectedConsumer: row.userId,
                          onConsumerChanged: (id) =>
                              setState(() => row.userId = id),
                        ),
                        TextButton.icon(
                          onPressed: _saving ? null : () => _removeHome(row),
                          icon: const Icon(Icons.remove_circle_outline),
                          label: const Text('حذف ردیف کارمند'),
                        ),
                      ],
                    ),
                  OutlinedButton.icon(
                    onPressed: _saving ? null : _addHome,
                    icon: const Icon(Icons.person_add_alt_1),
                    label: const Text('افزودن کارمند برای نان منزل'),
                  ),
                ],
              ],
              const SizedBox(height: 16),
              _TotalRow(
                count: _totalCount,
                amount: _totalAmount,
                unit: _unit,
                hasPrice: _unitPrice > 0,
              ),
              const SizedBox(height: 16),
              TextFormField(
                controller: _note,
                maxLines: 2,
                decoration: const InputDecoration(
                  labelText: 'توضیحات (اختیاری)',
                  prefixIcon: Icon(Icons.notes_rounded),
                ),
              ),
              const SizedBox(height: 20),
              FilledButton.icon(
                onPressed: _saving ? null : _save,
                icon: _saving
                    ? SizedBox(
                        width: 20,
                        height: 20,
                        child: CircularProgressIndicator(
                          strokeWidth: 2,
                          color: Theme.of(context).colorScheme.onPrimary,
                        ),
                      )
                    : const Icon(Icons.check_rounded),
                label: Text(_saving ? 'در حال ثبت…' : 'ثبت فروش'),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// How much of the batch is still unaccounted for, stated plainly because
/// anything left over is recorded as a debt against the seller.
class _RemainingBanner extends StatelessWidget {
  const _RemainingBanner({required this.unassigned, required this.batchCount});

  final int unassigned;
  final int batchCount;

  @override
  Widget build(BuildContext context) {
    final (color, icon, text) = switch (unassigned) {
      0 => (
          AppColors.moneyIn,
          Icons.check_circle_rounded,
          'همه $batchCount نان این چانه ثبت شد.',
        ),
      < 0 => (
          AppColors.moneyOut,
          Icons.error_rounded,
          '${-unassigned} نان بیشتر از این چانه وارد شده است.',
        ),
      _ => (
          AppColors.attention,
          Icons.info_rounded,
          '$unassigned نان باقی مانده — اگر ثبت نشود، بدهی موقت فروشنده می‌شود.',
        ),
    };

    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
      decoration: BoxDecoration(
        color: color.withValues(alpha: 0.12),
        borderRadius: BorderRadius.circular(Corner.chip),
        border: Border.all(color: color.withValues(alpha: 0.35)),
      ),
      child: Row(
        children: [
          Icon(icon, size: IconSize.button, color: color),
          const SizedBox(width: 10),
          Expanded(
            child: Text(
              text,
              style: Theme.of(context)
                  .textTheme
                  .bodySmall
                  ?.copyWith(color: color, fontWeight: FontWeight.w700),
            ),
          ),
        ],
      ),
    );
  }
}

/// One payment type with its loaf count, a stepper either side, and the
/// money it comes to. Tapping the row's + button sweeps up whatever is
/// left of the batch, which is the usual case.
/// One payment type with its loaf count typed in, and the money it comes
/// to. A sale can run to hundreds of loaves, so the count is entered
/// rather than stepped; the button beside it sweeps up whatever is left of
/// the batch, which is the usual case.
class _HomeBreadDraft {
  final count = TextEditingController();
  int? userId;
}

class _PaymentRow extends StatelessWidget {
  const _PaymentRow({
    super.key,
    required this.type,
    required this.controller,
    required this.count,
    required this.unitPrice,
    required this.unit,
    required this.customers,
    required this.selectedCustomer,
    required this.canFill,
    required this.onFill,
    required this.onCustomerChanged,
    required this.staff,
    required this.selectedConsumer,
    required this.onConsumerChanged,
  });

  final PaymentType type;
  final TextEditingController controller;
  final int count;
  final double unitPrice;
  final Currency unit;
  final List<Customer> customers;
  final int? selectedCustomer;
  final bool canFill;
  final VoidCallback onFill;
  final ValueChanged<int?> onCustomerChanged;
  final List<StaffName> staff;
  final int? selectedConsumer;
  final ValueChanged<int?> onConsumerChanged;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final active = count > 0;

    // Toman, the unit everything is stored in. MoneyFormat converts to the
    // shop's display unit when it renders.
    final amount = type.expectsNoAmount ? 0.0 : count * unitPrice;

    return Container(
      margin: const EdgeInsets.only(bottom: 8),
      padding: const EdgeInsets.symmetric(horizontal: 12, vertical: 8),
      decoration: BoxDecoration(
        color: active
            ? scheme.primary.withValues(alpha: 0.08)
            : scheme.surfaceContainerHighest.withValues(alpha: 0.35),
        borderRadius: BorderRadius.circular(Corner.control),
        border: Border.all(
          color: active
              ? scheme.primary.withValues(alpha: 0.4)
              : Colors.transparent,
        ),
      ),
      child: Column(
        children: [
          Row(
            crossAxisAlignment: CrossAxisAlignment.center,
            children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      type.label,
                      style: Theme.of(context)
                          .textTheme
                          .bodyMedium
                          ?.copyWith(fontWeight: FontWeight.w700),
                    ),
                    if (active && type.expectsNoAmount)
                      Text(
                        'بدون دریافت وجه',
                        style: Theme.of(context)
                            .textTheme
                            .bodySmall
                            ?.copyWith(color: scheme.onSurfaceVariant),
                      )
                    else if (active && unitPrice > 0)
                      Text(
                        MoneyFormat.format(amount, currency: unit),
                        style: Theme.of(context)
                            .textTheme
                            .bodySmall
                            ?.copyWith(color: scheme.onSurfaceVariant),
                      ),
                  ],
                ),
              ),
              SizedBox(
                width: 92,
                child: TextFormField(
                  controller: controller,
                  keyboardType: TextInputType.number,
                  textAlign: TextAlign.center,
                  decoration: const InputDecoration(
                    isDense: true,
                    hintText: '۰',
                    suffixText: 'نان',
                  ),
                  validator: (value) {
                    final text = value?.trim() ?? '';
                    if (text.isEmpty) return null;

                    final parsed = int.tryParse(latinDigits(text));
                    if (parsed == null || parsed < 0) return 'عدد';
                    return null;
                  },
                ),
              ),
              IconButton(
                onPressed: canFill ? onFill : null,
                icon: const Icon(Icons.playlist_add_rounded),
                visualDensity: VisualDensity.compact,
                tooltip: 'باقی‌مانده را اینجا بگذار',
              ),
            ],
          ),

          // Only نسیه and مدارس need a named buyer, and only once used.
          if (active && type.needsCustomer)
            Padding(
              padding: const EdgeInsets.only(top: 4, bottom: 4),
              child: DropdownButtonFormField<int>(
                initialValue: selectedCustomer,
                isExpanded: true,
                decoration: const InputDecoration(
                  labelText: 'مشتری',
                  isDense: true,
                  prefixIcon: Icon(
                    Icons.account_balance_rounded,
                    size: IconSize.button,
                  ),
                ),
                items: [
                  for (final customer in customers)
                    DropdownMenuItem(
                      value: customer.id,
                      child: Text(customer.name),
                    ),
                ],
                onChanged: onCustomerChanged,
              ),
            ),

          // «منزل» only, and only once used. Optional on purpose: leaving
          // it empty records what the shop has always recorded — bread
          // owed by nobody. Naming somebody charges their payslip.
          if (type == PaymentType.home && staff.isNotEmpty)
            Padding(
              padding: const EdgeInsets.only(top: 4, bottom: 4),
              child: DropdownButtonFormField<int>(
                initialValue: selectedConsumer,
                isExpanded: true,
                decoration: const InputDecoration(
                  labelText: 'چه کسی برد (اختیاری)',
                  helperText: 'اگر انتخاب کنید، آخر ماه از حقوقش کسر می‌شود',
                  isDense: true,
                  prefixIcon: Icon(Icons.person_rounded, size: IconSize.button),
                ),
                items: [
                  const DropdownMenuItem(value: null, child: Text('—')),
                  for (final person in staff)
                    DropdownMenuItem(
                      value: person.id,
                      child: Text(person.displayName),
                    ),
                ],
                onChanged: onConsumerChanged,
              ),
            ),
        ],
      ),
    );
  }
}

class _TotalRow extends StatelessWidget {
  const _TotalRow({
    required this.count,
    required this.amount,
    required this.unit,
    required this.hasPrice,
  });

  final int count;
  final double amount;
  final Currency unit;
  final bool hasPrice;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;

    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 14),
      decoration: BoxDecoration(
        color: scheme.primary.withValues(alpha: 0.12),
        borderRadius: BorderRadius.circular(Corner.control),
      ),
      child: Row(
        children: [
          Icon(Icons.payments_rounded, color: scheme.primary),
          const SizedBox(width: 10),
          Expanded(
            child: Text(
              'جمع کل — $count نان',
              style: Theme.of(context)
                  .textTheme
                  .titleSmall
                  ?.copyWith(fontWeight: FontWeight.w700),
            ),
          ),
          Text(
            hasPrice
                ? MoneyFormat.format(amount, currency: unit)
                : 'قیمت نان ثبت نشده',
            style: Theme.of(context)
                .textTheme
                .titleMedium
                ?.copyWith(fontWeight: FontWeight.w800, color: scheme.primary),
          ),
        ],
      ),
    );
  }
}

/// One flour sale in the day's list.
class _FlourSaleTile extends StatelessWidget {
  const _FlourSaleTile({required this.sale});

  final FlourSale sale;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;

    return Container(
      padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 12),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerHighest.withValues(alpha: 0.4),
        borderRadius: BorderRadius.circular(Corner.chip),
      ),
      child: Row(
        children: [
          Icon(
            sale.unit == FlourUnit.bag
                ? Icons.shopping_bag_rounded
                : Icons.scale_rounded,
            size: IconSize.button,
            color: AppColors.stock,
          ),
          const SizedBox(width: 10),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  sale.quantityLabel,
                  style: Theme.of(context)
                      .textTheme
                      .bodyMedium
                      ?.copyWith(fontWeight: FontWeight.w700),
                ),
                Text(
                  [
                    sale.paymentType.label,
                    if (sale.customerName != null) sale.customerName!,
                  ].join('  •  '),
                  style: Theme.of(context)
                      .textTheme
                      .bodySmall
                      ?.copyWith(color: scheme.onSurfaceVariant),
                ),
              ],
            ),
          ),
          Text(
            sale.amountFormatted,
            style: Theme.of(context)
                .textTheme
                .bodyMedium
                ?.copyWith(fontWeight: FontWeight.w700),
          ),
        ],
      ),
    );
  }
}
