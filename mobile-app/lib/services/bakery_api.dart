import '../models/bakery.dart';
import '../models/balance_sheet.dart';
import '../models/bank_account.dart';
import '../models/cash_count.dart';
import '../models/financial_series.dart';
import '../models/chane_board.dart';
import '../models/customer.dart';
import '../models/entries.dart';
import '../models/my_bakery.dart';
import '../models/payroll.dart';
import '../models/penalty_request.dart';
import '../models/delivery.dart';
import '../models/purchase.dart';
import '../models/staff_adjustment.dart';
import '../models/stock_count.dart';
import '../models/today_answer.dart';
import '../models/owner_home.dart';
import '../models/pos_device_report.dart';
import '../models/power_outage.dart';
import '../models/flour_sale.dart';
import '../models/ledger_entry.dart';
import '../models/seller_account.dart';
import '../models/smart_finance.dart';
import '../models/settlement_request.dart';
import '../models/user.dart';
import '../models/work_start.dart';
import 'api_client.dart';
import 'device_name.dart';
import 'offline_queue.dart';
import '../models/quota_and_advance.dart';
import '../models/signed_in_device.dart';
import '../utils/json.dart';

/// Typed wrapper over every endpoint the mobile app uses.
class BakeryApi {
  BakeryApi(this._client);

  final ApiClient _client;

  ApiClient get client => _client;

  // ------------------------------------------------------------- reports

  /// فهرست گزارش‌هایی که این کاربر می‌بیند و نوع‌های دوره.
  Future<Map<String, dynamic>> reportMenu() async =>
      (await _client.getCached('/reports/v2'))['data'] as Map<String, dynamic>;

  /// سند یک گزارش برای یک دوره؛ همان سندی که پنل و اکسل و PDF از آن ساخته می‌شوند.
  Future<Map<String, dynamic>> reportDoc(
          String key, Map<String, dynamic> query) async =>
      (await _client.getCached('/reports/v2/$key', query: query))['data']
          as Map<String, dynamic>;

  /// خروجی `xlsx` یا `pdf` همان گزارش.
  Future<List<int>> reportFile(
          String key, String format, Map<String, dynamic> query) =>
      _client.getBytes('/reports/v2/$key/export/$format', query: query);

  // ---------------------------------------------------------------- auth

  Future<({String token, AppUser user})> login(
      String login, String password) async {
    final body = await _client.post('/login', {
      'login': login,
      'password': password,
      // So the device list has something to call this handset. Read
      // defensively — a name is a nicety, signing in is not.
      'device_name': await DeviceName.read(),
    });

    final data = body['data'] as Map<String, dynamic>;
    final token = data['token'] as String;

    await _client.saveToken(token);

    return (
      token: token,
      user: AppUser.fromJson(data['user'] as Map<String, dynamic>),
    );
  }

  Future<AppUser> me() async {
    final body = await _client.get('/me');
    return AppUser.fromJson(body['data'] as Map<String, dynamic>);
  }

  /// مغازه‌هایی که این شخص می‌تواند ببیند، مالِ خودش اول.
  ///
  /// تقریباً همیشه یکی است. بدون کش: انتخاب مغازه تصمیمی است که فهرستِ
  /// به‌یادسپرده می‌تواند غلط از آب دربیاورد — مغازه‌ای که دیگر مال این
  /// شخص نیست همچنان در فهرست می‌ماند و زدنش هیچ اثری ندارد، که از
  /// نبودنش گیج‌کننده‌تر است.
  Future<List<MyBakery>> myBakeries() async {
    // کش‌شده: فهرست مغازه‌های یک نفر تقریباً هیچ‌وقت عوض نمی‌شود، و
    // انتخابی که وقتی آنتن می‌رود ناپدید شود بدتر از انتخابی است که یک
    // نام کهنه در آن باشد.
    final body = await _client.getCached('/bakeries/mine');

    // هر لایه با `is` خوانده می‌شود نه با cast: این فهرست فقط یک انتخابِ
    // اضافه است و شکلی که عوض شده باشد باید «انتخابی نیست» معنی بدهد، نه
    // اینکه صفحهٔ خانه بالا نیاید. سروری که این مسیر را ندارد هم دقیقاً
    // همین‌جا می‌افتد.
    final data = body['data'];
    final rows = data is Map<String, dynamic> ? data['bakeries'] : null;

    return [
      for (final row in rows is List ? rows : const [])
        if (row is Map<String, dynamic>) MyBakery.fromJson(row),
    ];
  }

  Future<void> logout() async {
    try {
      await _client.post('/logout');
    } finally {
      // Always drop the local token, even if the server call failed.
      await _client.clearToken();

      // Forgets the chosen shop as well as the cache. Without it the next
      // person to sign in on this phone would open inside whichever shop
      // the last one was looking at.
      await _client.actAsBakery(null);
    }
  }

  /// درخواست کد ۶ رقمی ورود بدون رمز در پیام‌رسان بله.
  Future<({String message, int resendAfterSeconds})> requestBaleOtp(
      String phone) async {
    final body = await _client.post('/auth/otp/request', {'phone': phone});
    final data = body['data'];
    final resend =
        data is Map<String, dynamic> && data['resend_after_seconds'] is num
            ? (data['resend_after_seconds'] as num).toInt()
            : 60;

    return (
      message: body['message'] as String? ?? 'کد ورود به بله ارسال شد.',
      resendAfterSeconds: resend,
    );
  }

  /// تأیید کد ۶ رقمی بله و ذخیرهٔ توکن نشست.
  Future<({String token, AppUser user})> verifyBaleOtp(
      String phone, String code) async {
    final body = await _client.post('/auth/otp/verify', {
      'phone': phone,
      'code': code,
      'device_name': await DeviceName.read(),
    });

    final data = body['data'] as Map<String, dynamic>;
    final token = data['token'] as String;

    await _client.saveToken(token);

    return (
      token: token,
      user: AppUser.fromJson(data['user'] as Map<String, dynamic>),
    );
  }

  /// Asks for a six-digit code by text.
  ///
  /// Answers the same way whether the number is registered or not — the
  /// server refuses to say, so that this cannot be used to find out who
  /// works at the shop. Nothing here should try to interpret it otherwise.
  Future<void> requestPasswordCode(String phone) =>
      _client.post('/forgot-password', {'phone': phone});

  /// The code, and a new password.
  Future<void> resetPasswordWithCode({
    required String phone,
    required String code,
    required String password,
  }) =>
      _client.post('/reset-password', {
        'phone': phone,
        'code': code,
        'password': password,
        'password_confirmation': password,
      });

  Future<String> changePassword({
    required String current,
    required String next,
  }) async {
    final body = await _client.post('/change-password', {
      'current_password': current,
      'new_password': next,
      'new_password_confirmation': next,
    });

    await _client.clearToken();
    await _client.actAsBakery(null);

    return body['message'] as String? ?? 'رمز عبور تغییر کرد.';
  }

  // ---------------------------------------------------------- attendance

  /// Queued for a later sync when there is no signal — a check-in with no
  /// server-assigned time yet still counts as "I was here", so it must
  /// never be blocked by connectivity.
  Future<({AttendanceRecord? record, bool queued})> checkIn() async {
    final body = await _client.postOrQueue(
      '/attendance/check-in',
      const {},
      label: 'حضور و غیاب',
    );

    if (body['queued'] == true) return (record: null, queued: true);

    return (
      record: AttendanceRecord.fromJson(body['data'] as Map<String, dynamic>),
      queued: false,
    );
  }

  /// The rest of the floor and whether each of them is in yet.
  Future<List<StaffAttendance>> attendanceRoster() async {
    final body = await _client.getCached('/attendance/roster');
    final data = body['data'] as Map<String, dynamic>;

    return ((data['staff'] as List?) ?? const [])
        .cast<Map<String, dynamic>>()
        .map(StaffAttendance.fromJson)
        .toList();
  }

  /// Records someone else's arrival, for the ones working with flour on
  /// their hands and a phone in a locker.
  ///
  /// Queued like your own check-in: no signal must not cost someone their
  /// day's attendance.
  Future<bool> checkInFor(int userId) async {
    final body = await _client.postOrQueue(
      '/attendance/check-in/$userId',
      const {},
      label: 'حضور و غیاب',
    );

    return body['queued'] == true;
  }

  Future<
      ({
        bool checkedIn,
        DateTime? at,
        DateTime? outAt,
        int? workedMinutes,
      })> attendanceToday() async {
    final body = await _client.getCached('/attendance/today');
    final data = body['data'] as Map<String, dynamic>;

    return (
      checkedIn: data['checked_in'] as bool? ?? false,
      at: DateTime.tryParse(data['checked_in_at'] as String? ?? ''),
      outAt: DateTime.tryParse(data['checked_out_at'] as String? ?? ''),
      workedMinutes: (data['worked_minutes'] as num?)?.toInt(),
    );
  }

  /// «ثبت خروج» for yourself. Queued like the check-in when there is no
  /// signal, so leaving is never lost to a dead radio.
  Future<({AttendanceRecord? record, bool queued})> checkOut() async {
    final body = await _client.postOrQueue(
      '/attendance/check-out',
      const {},
      label: 'ثبت خروج',
    );

    if (body['queued'] == true) return (record: null, queued: true);

    return (
      record: AttendanceRecord.fromJson(body['data'] as Map<String, dynamic>),
      queued: false,
    );
  }

  /// Records someone else leaving. Returns the worked minutes the server
  /// counted, or null when the request was queued for later.
  Future<({bool queued, String? at, int? workedMinutes})> checkOutFor(
      int userId) async {
    final body = await _client.postOrQueue(
      '/attendance/check-out/$userId',
      const {},
      label: 'ثبت خروج',
    );

    if (body['queued'] == true) {
      return (queued: true, at: null, workedMinutes: null);
    }

    final data = (body['data'] as Map?)?.cast<String, dynamic>() ?? const {};

    return (
      queued: false,
      at: data['checked_out_time'] as String?,
      workedMinutes: (data['worked_minutes'] as num?)?.toInt(),
    );
  }

  Future<List<AttendanceRecord>> attendanceHistory() async {
    final body = await _client.getCached('/attendance/my-history');
    return _paginated(body).map(AttendanceRecord.fromJson).toList();
  }

  // --------------------------------------------------------------- dough

  /// Records a batch. Returns true when it went into the offline queue
  /// rather than to the server.
  ///
  /// [force] repeats a batch the server refused as a double tap. It is set
  /// only after the person has been shown what they already recorded and
  /// said this is a second one — never automatically, which would put the
  /// guard back where it started.
  Future<bool> recordDough({
    required int bagCount,
    String? note,
    bool force = false,
  }) async {
    final body = await _client.postOrQueue(
      '/dough-entries',
      {
        'bag_count': bagCount,
        if (note != null && note.isNotEmpty) 'note': note,
        if (force) 'force': true,
      },
      label: 'خمیر — $bagCount کیسه',
    );

    return body['queued'] == true;
  }

  Future<List<DoughEntry>> myDoughHistory() async {
    final body = await _client.getCached('/dough-entries/my-history');
    return _paginated(body).map(DoughEntry.fromJson).toList();
  }

  Future<List<DoughEntry>> pendingDough() async {
    final body = await _client.getCached('/dough-entries/pending');
    return _paginated(body).map(DoughEntry.fromJson).toList();
  }

  // --------------------------------------------------------------- chane

  /// Records chane for a dough batch. Weights are derived server-side from
  /// the admin's dough formula, so only counts are sent.
  ///
  /// [weightKg] is null when the entry was queued offline: the formula
  /// lives on the server, so there is no weight to show until it syncs.
  /// Records a batch of chane. Pass [trays] when it was counted out tray by
  /// tray, which is how the shop floor works; the server adds them up
  /// itself so the total can never disagree with the trays behind it.
  Future<({double? weightKg, bool queued})> recordChane({
    required int doughEntryId,
    required int chaneCount,
    int naninoChaneCount = 0,
    required double sprayFlourKg,
    List<int>? trays,

    /// چانه‌گیری که این چانه را گرفت، اگر کسی جز ثبت‌کننده باشد.
    int? chaneGirId,

    /// Repeats a shaping the server refused because today's batch is
    /// already recorded. Set only after the person has been shown that
    /// and said this is genuinely a second one — the same shape
    /// [recordDough] uses.
    bool force = false,
  }) async {
    final body = await _client.postOrQueue(
      '/chane-entries',
      {
        'dough_entry_id': doughEntryId,
        'chane_count': chaneCount,
        'nanino_chane_count': naninoChaneCount,
        'spray_flour_kg': sprayFlourKg,
        if (force) 'force': true,
        if (trays != null && trays.isNotEmpty) 'trays': trays,
        if (chaneGirId != null) 'chane_gir_id': chaneGirId,
      },
      label: 'چانه — $chaneCount عدد',
    );

    if (body['queued'] == true) return (weightKg: null, queued: true);

    final data = body['data'] as Map<String, dynamic>;
    return (
      weightKg: double.tryParse('${data['total_weight_kg']}') ?? 0,
      queued: false,
    );
  }

  // ------------------------------------------------ reward and penalty

  /// Writes down one reward or one penalty on the day it happened.
  ///
  /// [basis] is 'amount', 'days' or 'note'. A reason is required by the
  /// server and refused if missing: a deduction nobody can explain a month
  /// later is one the person it was taken from will dispute.
  ///
  /// [attemptKey] نام همین یک نوشتن، ثابت در هر تلاش دوباره. یک timeout
  /// یعنی درخواست احتمالاً اجرا شده و فقط جوابش گم شده؛ بدون نام، تلاش
  /// دوم یک نوشتن تازه دیده می‌شود و پول دو بار جابه‌جا می‌شود.
  Future<StaffAdjustment> recordAdjustment({
    required int userId,
    required String kind,
    required String basis,
    required String reason,
    double? amount,
    double? days,
    String? occurredOn,
    String? attemptKey,
  }) async {
    final body = await _client.post(
        '/staff-adjustments',
        {
          'user_id': userId,
          'kind': kind,
          'basis': basis,
          'reason': reason,
          if (amount != null) 'amount': amount,
          if (days != null) 'days': days,
          if (occurredOn != null) 'occurred_on': occurredOn,
        },
        attemptKey);

    return StaffAdjustment.fromJson(body['data'] as Map<String, dynamic>);
  }

  /// One person's month: the two totals and the entries behind them.
  Future<AdjustmentPeriod> adjustmentsFor(int userId) async {
    final body = await _client.getCached('/staff-adjustments/period', query: {
      'user_id': '$userId',
    });

    return AdjustmentPeriod.fromJson(body['data'] as Map<String, dynamic>);
  }

  Future<void> deleteAdjustment(int id) =>
      _client.delete('/staff-adjustments/$id');

  // --------------------------------------------------------------- payroll

  /// Everyone on the payroll, with what the shop has agreed to pay them.
  Future<List<Employee>> payrollEmployees() async {
    final body = await _client.getCached('/salaries/employees');

    return ((body['data'] as List?) ?? const [])
        .cast<Map<String, dynamic>>()
        .map(Employee.fromJson)
        .toList();
  }

  /// The payslips already written, newest period first.
  Future<List<Payslip>> payslips({String? status}) async {
    final body = await _client.getCached(
      '/salaries${status == null ? '' : '?status=$status'}',
    );

    return _paginated(body).map(Payslip.fromJson).toList();
  }

  /// Writes a payslip for one person for one period.
  ///
  /// Amounts go up in the unit the shop is set to and the server converts;
  /// sending Toman from a Rial shop is how every payslip once got saved ten
  /// times over. The net is the server's arithmetic, not ours.
  ///
  /// [paidOn] set means the money has actually been handed over. Left null
  /// the slip is written and owed, which is the honest state for a payroll
  /// prepared before payday.
  ///
  /// [attemptKey] نام همین یک نوشتن، ثابت در هر تلاش دوباره. یک timeout
  /// یعنی درخواست احتمالاً اجرا شده و فقط جوابش گم شده؛ بدون نام، تلاش
  /// دوم یک نوشتن تازه دیده می‌شود و پول دو بار جابه‌جا می‌شود.
  // پرونده از سرور تازه خوانده می‌شود تا اصلاح‌ها فوراً دیده شوند.
  Future<Map<String, dynamic>> staffAccount(int id) async {
    final body = await _client.get('/staff-accounts/$id');
    return body['data'] as Map<String, dynamic>;
  }

  // ------------------------------------------------- ویرایش سوابق (مدیر)
  //
  // ویرایش و حذف هیچ‌وقت در صف آفلاین نمی‌رود، چون پیش‌نمایش و قفل‌ها
  // باید از وضع همین لحظهٔ سرور بیایند. فهرست‌ها بی‌آنتن هم دیده می‌شوند؛
  // فرم ویرایش همیشه از سرور خوانده می‌شود.

  Future<Map<String, dynamic>> recordsHub() async =>
      keyedGroup((await _client.getCached('/records'))['data']);

  Future<Map<String, dynamic>> recordList(String type,
          {String? month, int page = 1}) async =>
      (await _client.getCached('/records/$type', query: {
        if (month != null) 'month': month,
        'page': page,
      }))['data'] as Map<String, dynamic>;

  Future<Map<String, dynamic>> recordForm(String type, int id) async =>
      (await _client.get('/records/$type/$id'))['data'] as Map<String, dynamic>;

  Future<Map<String, dynamic>> saveRecord(
      String type, int id, Map<String, dynamic> body) async {
    final result = (await _client.put('/records/$type/$id', body))['data']
        as Map<String, dynamic>;
    if (result['preview'] != true) await _client.clearCache();
    return result;
  }

  /// با POST، چون بدنهٔ DELETE (دلیل) در برخی شبکه‌ها می‌افتد.
  Future<Map<String, dynamic>> deleteRecord(
      String type, int id, Map<String, dynamic> body) async {
    final result = (await _client.post(
        '/records/$type/$id/delete', body))['data'] as Map<String, dynamic>;
    if (result['preview'] != true) await _client.clearCache();
    return result;
  }

  Future<Map<String, dynamic>> auditLogs(
          {String? type, int? id, int page = 1}) async =>
      (await _client.getCached('/audit-logs', query: {
        if (type != null) 'type': type,
        if (id != null) 'id': id,
        'page': page,
      }))['data'] as Map<String, dynamic>;

  Future<void> updateStaffEntry(
          String kind, int id, Map<String, dynamic> data) =>
      _client.patch('/staff-account-entries/$kind/$id', data);

  Future<void> updatePayslip(int id, Map<String, dynamic> data) =>
      _client.patch('/salaries/$id', data);

  Future<Payslip> recordSalary({
    required int userId,
    required String periodStart,
    required double baseAmount,
    double bonus = 0,
    double deduction = 0,
    String? paidOn,
    int? bankAccountId,
    String? note,
    String? attemptKey,
    bool recoverAdvances = true,
    bool recoverBread = true,
    bool recoverSellerDebt = false,
    double? bankFee,
  }) async {
    final body = await _client.post(
        '/salaries',
        {
          'user_id': userId,
          'period_start': periodStart,
          'base_amount': baseAmount,
          'bonus': bonus,
          'deduction': deduction,
          'recover_advances': recoverAdvances,
          'recover_bread': recoverBread,
          // پیش‌فرض خاموش؛ فقط وقتی مدیر برای فروشنده روشنش کند.
          if (recoverSellerDebt) 'recover_seller_debt': true,
          if (paidOn != null) 'paid_on': paidOn,
          // Null when it came out of the till, which is a real answer. Sent
          // either way: without it the payslip records the cost and moves no
          // account, so the wage is paid and the balance never falls.
          'bank_account_id': bankAccountId,
          if (note != null && note.isNotEmpty) 'note': note,
          if (bankFee != null && bankFee > 0) 'bank_fee': bankFee,
        },
        attemptKey);

    return Payslip.fromJson(body['data'] as Map<String, dynamic>);
  }

  /// Marks a slip already written as handed over.
  ///
  /// The key is always sent, null included. The server keeps the slip's
  /// existing account when the key is *absent* — and a slip prepared in
  /// the panel defaults to the shop's main account — so leaving it out to
  /// mean «از صندوق» debits the bank for cash that came out of the till.
  /// Absent and null are two different answers here, and only one of them
  /// is «صندوق».
  Future<void> markSalaryPaid(int id,
      {int? bankAccountId, double? bankFee}) async {
    await _client.patch('/salaries/$id/mark-paid', {
      'bank_account_id': bankAccountId,
      if (bankFee != null && bankFee > 0) 'bank_fee': bankFee,
    });
  }

  Future<List<ChaneEntry>> myChaneHistory() async {
    final body = await _client.getCached('/chane-entries/my-history');
    return _paginated(body).map(ChaneEntry.fromJson).toList();
  }

  Future<List<ChaneEntry>> pendingChane() async {
    final body = await _client.getCached('/chane-entries/pending');
    return _paginated(body).map(ChaneEntry.fromJson).toList();
  }

  // --------------------------------------------------------------- sales

  /// Records one batch paid for in several ways at once — part cash, part
  /// card — as a single request, so the batch is closed once and any
  /// shortfall is counted once rather than per line.
  Future<bool> recordSplitSale({
    required int chaneEntryId,
    required List<SalePaymentLine> payments,
    String? note,
  }) async {
    final body = await _client.postOrQueue(
      '/sales',
      {
        'chane_entry_id': chaneEntryId,
        'payments': payments.map((line) => line.toJson()).toList(),
        if (note != null && note.isNotEmpty) 'note': note,
      },
      label: 'فروش — چانه #$chaneEntryId',
    );

    // A customer past their credit limit: the sale stands, but the seller
    // should know before they hand over more bread on credit.
    final data = body['data'];
    lastSaleWarning = data is Map && data['credit_warning'] is String
        ? data['credit_warning'] as String
        : null;

    return body['queued'] == true;
  }

  /// The credit-limit warning from the last sale recorded, if any.
  String? lastSaleWarning;

  /// Schools and offices the admin has defined, for attributing a sale.
  /// The customer list.
  ///
  /// [partnersOnly] narrows it to partner bakeries — the ones flour is lent
  /// to and borrowed from. The server has answered this filter since the
  /// consignment endpoints were written («the consignment screen wants
  /// partners», says the comment beside it) and nothing ever asked for it,
  /// so the consignment form made you type a partner's name from memory
  /// every time, with no way to tell «عبدالرئوف» from «عبد الرئوف».
  Future<List<Customer>> customers({
    bool partnersOnly = false,
    bool buyersOnly = false,
  }) async {
    final body = await _client.getCached('/customers', query: {
      if (partnersOnly) 'partners_only': true,
      if (buyersOnly) 'buyers_only': true,
    });

    return (body['data'] as List)
        .cast<Map<String, dynamic>>()
        .map(Customer.fromJson)
        .toList();
  }

  /// Who the seller can name as having taken bread home.
  ///
  /// Cached like the other lists a sale sheet opens on: it changes when
  /// somebody is hired, not between sales, and the sheet must open with
  /// no signal.
  Future<List<StaffName>> saleStaff() async {
    final body = await _client.getCached('/sales/staff');

    return (body['data'] as List)
        .cast<Map<String, dynamic>>()
        .map(StaffName.fromJson)
        .toList();
  }

  /// The seller's own temporary account — what they still answer for.
  /// A person's own lateness this month, and what the next late day costs.
  ///
  /// The manager's version of this has always existed and sits behind a
  /// permission, so the person it is about could not see it. An escalating
  /// tariff only works as a rule if the next step can be seen coming.
  Future<Map<String, dynamic>> myLateness() async {
    final body = await _client.getCached('/work-starts/mine');

    return body['data'] as Map<String, dynamic>;
  }

  Future<SellerAccount> myAccount() async {
    final body = await _client.getCached('/sales/my-account');

    return SellerAccount.fromJson(body['data'] as Map<String, dynamic>);
  }

  /// «دفتر حساب من»: every debt and handover with the balance after each.
  Future<Map<String, dynamic>> myLedger() async {
    final body = await _client.getCached('/sales/my-account/ledger');

    return keyedGroup(body['data']);
  }

  /// The same ledger for any seller, for the manager.
  Future<Map<String, dynamic>> sellerLedger(int sellerId) async {
    final body = await _client.getCached('/seller-accounts/$sellerId/ledger');

    return keyedGroup(body['data']);
  }

  /// «سود روزانه»: sales − flour − a day's wages − expenses, last [days].
  Future<Map<String, dynamic>> dailyProfit({int days = 7}) async {
    final body = await _client.getCached('/reports/daily-profit', query: {
      'days': '$days',
    });

    return keyedGroup(body['data']);
  }

  // ------------------------------- seller: schools, offices, dormitories

  /// What the buyers who run an account owe this seller.
  Future<({List<Map<String, dynamic>> customers, String totalFormatted})>
      myCollections() async {
    final body = await _client.getCached('/my-collections');
    final data = body['data'] as Map<String, dynamic>;

    return (
      customers: ((data['customers'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => e.map((k, v) => MapEntry('$k', v)))
          .toList(),
      totalFormatted: '${data['total_formatted'] ?? ''}',
    );
  }

  /// Records money a buyer handed back, oldest invoice first.
  ///
  /// [method] is how it arrived: 'cash' stays in the till, 'card' is banked,
  /// because that money really did reach the account.
  /// Queued when offline: the seller is standing at the customer's door
  /// with the money in their hand, and asking them to remember it until
  /// there is signal is how a collection goes unrecorded.
  Future<bool> collectFromCustomer(
    int customerId,
    double amount, {
    String method = 'cash',
  }) async {
    final body = await _client.postOrQueue(
      '/my-collections/$customerId/collect',
      {'amount': amount, 'method': method},
      label: 'وصولی از مشتری',
    );

    return body['queued'] == true;
  }

  /// Asks the admin to confirm the seller has handed their account over.
  /// The account only clears once the admin agrees, so this returns the
  /// request rather than a settled balance.
  Future<SettlementRequest> requestSettlement({
    String? note,
    double? paidCash,
    double? paidCard,
    Map<PaymentType, double>? payments,
    List<int>? saleIds,
    double? amount,
  }) async {
    final body = await _client.post('/settlement-requests', {
      if (note != null && note.isNotEmpty) 'note': note,
      if (paidCash != null) 'paid_cash': paidCash,
      if (paidCard != null) 'paid_card': paidCard,
      // Naming the debts settles only those. Sending none means the whole
      // account, which is what the app did before this existed.
      if (saleIds != null && saleIds.isNotEmpty) 'sale_ids': saleIds,
      // An amount pays the running account down oldest debt first, so
      // it does not have to line up with any particular sale.
      if (amount != null) 'amount': amount,
      // An amount per payment type, so the admin counts what the seller
      // counted out rather than one lump sum.
      if (payments != null && payments.isNotEmpty)
        'payments': [
          for (final entry in payments.entries)
            if (entry.value > 0)
              {'payment_type': entry.key.apiValue, 'amount': entry.value},
        ],
    });

    return SettlementRequest.fromJson(body['data'] as Map<String, dynamic>);
  }

  /// The seller's own settlement requests: the one awaiting an answer, if
  /// any, and what happened to the ones before it.
  Future<({SettlementRequest? pending, List<SettlementRequest> history})>
      settlementRequests() async {
    final body = await _client.getCached('/settlement-requests');
    final data = body['data'] as Map<String, dynamic>;

    return (
      pending: data['pending'] == null
          ? null
          : SettlementRequest.fromJson(data['pending'] as Map<String, dynamic>),
      history: ((data['history'] as List?) ?? const [])
          .cast<Map<String, dynamic>>()
          .map(SettlementRequest.fromJson)
          .toList(),
    );
  }

  /// The seller's running account: one figure to pay against.
  Future<SellerRunningAccount> sellerAccount() async {
    final body = await _client.getCached('/settlement-requests/account');

    return SellerRunningAccount.fromJson(body['data'] as Map<String, dynamic>);
  }

  /// The open debts the seller may hand over, one line each, so they can
  /// settle part of the account instead of all of it.
  Future<({List<SettleableLine> lines, String totalFormatted})>
      settleableLines() async {
    final body = await _client.getCached('/settlement-requests/settleable');
    final data = body['data'] as Map<String, dynamic>;

    return (
      lines: ((data['lines'] as List?) ?? const [])
          .cast<Map<String, dynamic>>()
          .map(SettleableLine.fromJson)
          .toList(),
      totalFormatted: '${data['total_formatted'] ?? ''}',
    );
  }

  /// The seller's open shortages, one row per day, newest first. Empty
  /// when there are none — or when the server predates the list.
  Future<List<DailyShortage>> dailyShortages() async {
    final body = await _client.getCached('/settlement-requests/settleable');
    final data = body['data'] as Map<String, dynamic>;

    return ((data['shortage_days'] as List?) ?? const [])
        .whereType<Map>()
        .map((e) => DailyShortage.fromJson(e.map((k, v) => MapEntry('$k', v))))
        .toList();
  }

  // ------------------------------------------ admin: seller accounts

  /// What every seller still owes, and who has asked to settle.
  // ------------------------------------------------- دنگ: partner shares

  /// How the period's profit divides between the partners.
  ///
  /// The server does the dividing. Each cut is rounded to the currency and
  /// the residual goes to the largest holder so the parts add back up to
  /// the profit exactly — arithmetic the phone must not repeat, because
  /// two answers to «سهم من چقدر است» is worse than none.
  Future<Map<String, dynamic>> profitSplit({
    required String from,
    required String to,
  }) async {
    final body = await _client.getCached('/shares/split', query: {
      'from': from,
      'to': to,
    });

    return keyedGroup(body['data']);
  }

  /// Pays one partner their cut for a period.
  ///
  /// The amount is left out unless it is being overridden: the server
  /// snapshots what it worked out, so a later correction to the books does
  /// not quietly rewrite what somebody was handed.
  Future<void> settleShare(
    int shareId, {
    required String from,
    required String to,
    double? amount,
    int? bankAccountId,
    String? note,
    double? bankFee,
  }) =>
      _client.post('/shares/$shareId/settle', {
        'from': from,
        'to': to,
        if (amount != null) 'amount': amount,
        if (bankAccountId != null) 'bank_account_id': bankAccountId,
        if (note != null && note.isNotEmpty) 'note': note,
        if (bankFee != null && bankFee > 0) 'bank_fee': bankFee,
      });

  /// Every دنگ payout on record, newest period first.
  ///
  /// The split above only ever shows one period. What a partner actually
  /// argues about is the year: «پارسال چقدر گرفتم». That answer lives
  /// here and nowhere else on the phone.
  Future<List<Map<String, dynamic>>> shareSettlements({int? shareId}) async {
    final body = await _client.getCached('/shares/settlements', query: {
      if (shareId != null) 'share_id': '$shareId',
    });

    return rowList(body['data']);
  }

  /// The individual entries behind a day's figure — «ریز مصرف».
  ///
  /// Quantity, reason, note and whose name is on each one. A total nobody
  /// is named against cannot be asked about, and «کجا رفت» eventually
  /// becomes «کی نوشتش».
  Future<List<Map<String, dynamic>>> inventoryMovements({
    String? itemKey,
    String? from,
    String? to,
  }) async {
    final body = await _client.getCached('/inventory/movements', query: {
      if (itemKey != null) 'item': itemKey,
      if (from != null) 'from': from,
      if (to != null) 'to': to,
    });

    return rowList(keyedGroup(body['data'])['data']);
  }

  /// What is in the shop's bank accounts, and what they come to together.
  ///
  /// Cached like the other admin reads, so the figure is still there when
  /// the phone cannot reach the server — with the sync card above it
  /// saying plainly that it is not live.
  Future<BankBalances> bankBalances() async {
    final body = await _client.getCached('/bank-accounts');

    return BankBalances.fromJson(body['data'] as Map<String, dynamic>);
  }

  /// انتقال وجه بین دو حساب بانکی/صندوق فعال، همراه با کارمزد بانکی اختیاری.
  Future<void> transferBetweenBankAccounts({
    required int fromAccountId,
    required int toAccountId,
    required double amount,
    double? bankFee,
    String? note,
    String? occurredOn,
  }) async {
    await _client.post('/bank-accounts/transfer', {
      'from_account_id': fromAccountId,
      'to_account_id': toAccountId,
      'amount': amount,
      if (bankFee != null && bankFee > 0) 'bank_fee': bankFee,
      if (note != null && note.trim().isNotEmpty) 'note': note.trim(),
      if (occurredOn != null && occurredOn.isNotEmpty)
        'occurred_on': occurredOn,
    });
    await _client.clearCache();
  }

  /// What the books say is in the drawer, and every count made against it.
  ///
  /// Not cached: the figure somebody is about to count against has to be
  /// the live one. A remembered balance would have them counting against
  /// yesterday and finding a gap that is only the cache.
  ///
  /// [accountId] کدام حساب. بدون آن، صندوق — همان رفتاری که همیشه بوده.
  Future<CashCountBook> cashCounts({int? accountId}) async {
    final body = await _client.get(
      '/cash-counts',
      query: accountId == null ? null : {'account_id': '$accountId'},
    );

    return CashCountBook.fromJson(body['data'] as Map<String, dynamic>);
  }

  /// Records what was actually in the drawer.
  ///
  /// [adjust] brings the books into line with the count. Off by default
  /// and always the owner's decision: correcting quietly would hide the
  /// very thing somebody counted to find.
  ///
  /// Never queued. A count is a statement about a moment, and one sent
  /// tomorrow morning would be compared against tomorrow's ledger — a
  /// gap invented by the delay.
  ///
  /// [attemptKey] نام همین یک نوشتن است و باید در هر تلاش دوباره **همان**
  /// بماند. دو شکستِ ممکن — timeout فرستادن و timeout گرفتن — یعنی
  /// درخواست به سرور رسیده و به احتمال زیاد اجرا هم شده و فقط جوابش گم
  /// شده. بدون نام، سرور آن تکرار را از یک شمارش تازه تشخیص نمی‌دهد و هر
  /// دو را ثبت می‌کند — و اگر کلید «اصلاح» روشن باشد، دو بار هم پول
  /// جابه‌جا می‌کند.
  ///
  /// همین استدلال در [ApiClient.postOrQueue] نوشته شده بود و به این مسیر
  /// که صف نمی‌شود نرسیده بود.
  /// [accountId] کدام حساب شمرده شد. بدون آن، صندوق.
  Future<CashCount> recordCashCount({
    required double countedAmount,
    bool adjust = false,
    String? note,
    String? attemptKey,
    int? accountId,
  }) async {
    final body = await _client.post(
        '/cash-counts',
        {
          'counted_amount': countedAmount,
          if (adjust) 'adjust': true,
          if (note != null && note.isNotEmpty) 'note': note,
          if (accountId != null) 'account_id': accountId,
        },
        attemptKey);

    return CashCount.fromJson(body['data'] as Map<String, dynamic>);
  }

  // ------------------------------------------------------- شمارش انبار

  /// آنچه دفتر دربارهٔ انبار می‌گوید، به‌علاوهٔ شمارش‌های پیشین.
  ///
  /// بدون کش، به همان دلیل شمارش صندوق: موجودیِ به‌یادسپرده یعنی کسی در
  /// برابر عدد دیروز بشمارد و کسری‌ای پیدا کند که فقط کش است.
  Future<StockCountBook> stockCounts({String item = 'flour'}) async {
    final body = await _client.get('/stock-counts', query: {'item': item});

    return StockCountBook.fromJson(body['data'] as Map<String, dynamic>);
  }

  /// ثبت آنچه واقعاً روی قفسه بود.
  ///
  /// [counted] به همان واحدی که صفحه نشان می‌دهد — کیسه برای آرد.
  ///
  /// [adjust] دفتر را با قفسه یکی می‌کند. پیش‌فرض خاموش و همیشه تصمیم
  /// مالک: اصلاحِ بی‌صدا دقیقاً همان چیزی را پنهان می‌کند که کسی برای
  /// پیدا کردنش شمرده. سرور هم این را فقط از مدیر می‌پذیرد.
  ///
  /// هیچ‌وقت صف نمی‌شود. شمارش حرفی دربارهٔ یک لحظه است، و شمارشی که فردا
  /// صبح فرستاده شود با دفتر فردا مقایسه می‌شود — اختلافی که خودِ تأخیر
  /// ساخته است.
  ///
  /// [attemptKey] مثل شمارش صندوق: نام همین یک نوشتن، ثابت در هر تلاش
  /// دوباره، تا جوابِ گم‌شده به دو شمارش و دو اصلاح تبدیل نشود.
  Future<StockCount> recordStockCount({
    required double counted,
    String item = 'flour',
    bool adjust = false,
    String? note,
    String? attemptKey,
  }) async {
    final body = await _client.post(
        '/stock-counts',
        {
          'item': item,
          'counted': counted,
          if (adjust) 'adjust': true,
          if (note != null && note.isNotEmpty) 'note': note,
        },
        attemptKey);

    return StockCount.fromJson(body['data'] as Map<String, dynamic>);
  }

  /// How the shop was staffed over a stretch: working days, who was
  /// expected and who actually turned up.
  Future<Map<String, dynamic>> attendanceSummary(
      {String? from, String? to}) async {
    final body = await _client.getCached('/reports/attendance-summary', query: {
      if (from != null) 'from': from,
      if (to != null) 'to': to,
    });

    return body['data'] as Map<String, dynamic>;
  }

  /// What each person is owed for a stretch, and what has been paid.
  Future<Map<String, dynamic>> payrollReport({String? from, String? to}) async {
    final body = await _client.getCached('/reports/payroll', query: {
      if (from != null) 'from': from,
      if (to != null) 'to': to,
    });

    return body['data'] as Map<String, dynamic>;
  }

  /// What each seller sold over a period, busiest first.
  ///
  /// Distinct from [sellerAccounts], which answers "who owes money" and
  /// hides anybody at zero. This one answers "who is carrying the shop",
  /// so a seller who settles the same evening is present rather than
  /// absent.
  Future<Map<String, dynamic>> sellerPerformance(
      {String? from, String? to}) async {
    final body = await _client.getCached('/reports/sellers', query: {
      if (from != null) 'from': from,
      if (to != null) 'to': to,
    });

    return body['data'] as Map<String, dynamic>;
  }

  /// One seller, sale by sale, grouped by day.
  Future<Map<String, dynamic>> sellerDetail(int sellerId,
      {String? from, String? to}) async {
    final body = await _client.getCached('/reports/sellers/$sellerId', query: {
      if (from != null) 'from': from,
      if (to != null) 'to': to,
    });

    return body['data'] as Map<String, dynamic>;
  }

  /// What the shop owns against what it owes, as of now.
  ///
  /// Cached like the other admin reads, so a phone that cannot reach the
  /// server still shows the last sheet — with the card above it saying
  /// plainly that it is not live.
  Future<BalanceSheet> balanceSheet() async {
    final body = await _client.getCached('/reports/balance-sheet');

    return BalanceSheet.fromJson(body['data'] as Map<String, dynamic>);
  }

  /// The statement: what came in, what went out, and what is left.
  ///
  /// Returned as a map rather than a model. Every figure arrives already
  /// formatted by the server, which is where the shop's currency lives —
  /// the phone does not know whether the shop counts in rial or toman and
  /// must not be the second place that decides.
  Future<Map<String, dynamic>> profitAndLoss({
    required String from,
    required String to,
  }) async {
    final body = await _client.getCached('/reports/profit-and-loss', query: {
      'from': from,
      'to': to,
    });

    return keyedGroup(body['data']);
  }

  /// Money in against money out, cut into days, weeks or months.
  ///
  /// [granularity] is 'day', 'week' or 'month'; anything else the server
  /// reads as a day.
  Future<FinancialSeries> financialSeries({
    required String from,
    required String to,
    String granularity = 'day',
  }) async {
    final body = await _client.getCached('/reports/financial-series', query: {
      'from': from,
      'to': to,
      'granularity': granularity,
    });

    return FinancialSeries.fromJson(body['data'] as Map<String, dynamic>);
  }

  /// What has moved through one account, most recent first.
  ///
  /// Not cached: a statement is read to answer a question about a
  /// particular moment, and a stale one would answer it wrongly.
  Future<BankStatement> bankStatement(int accountId,
      {String? from, String? until}) async {
    final body = await _client
        .getCached('/bank-accounts/$accountId/transactions', query: {
      if (from != null) 'from': from,
      if (until != null) 'until': until,
    });

    return BankStatement.fromJson(body['data'] as Map<String, dynamic>);
  }

  /// ریز حساب و گزارش سهمیه، تولید و کارتخوان فروشنده در بازهٔ انتخابی.
  Future<Map<String, dynamic>> sellerDailyReport(int sellerId,
      {String? from, String? until}) async {
    final body = await _client
        .getCached('/seller-accounts/$sellerId/daily-report', query: {
      if (from != null) 'from': from,
      if (until != null) 'to': until,
    });
    return body['data'] as Map<String, dynamic>;
  }

  Future<List<Map<String, dynamic>>> sellerAccounts() async {
    final body = await _client.getCached('/seller-accounts');
    final data = body['data'] as Map<String, dynamic>;

    return ((data['sellers'] as List?) ?? const [])
        .whereType<Map>()
        .map((e) => e.map((k, v) => MapEntry('$k', v)))
        .toList();
  }

  Future<void> confirmSettlement(int requestId, {int? bankAccountId}) =>
      _client.post('/settlement-requests/$requestId/confirm', {
        if (bankAccountId != null) 'bank_account_id': bankAccountId,
      });

  Future<void> rejectSettlement(int requestId, String reason) =>
      _client.post('/settlement-requests/$requestId/reject', {
        'reason': reason,
      });

  /// Settles a seller who handed the money over in person, without having
  /// sent a request from their own app.
  Future<void> settleSeller(int sellerId) =>
      _client.post('/seller-accounts/$sellerId/settle', const {});

  // -------------------------------------- admin: school and office debts

  /// What each school or office still owes, longest-waiting first.
  Future<
      ({
        List<Map<String, dynamic>> customers,
        String totalFormatted,
        int overdueCount
      })> customerDebts() async {
    final body = await _client.getCached('/customer-debts');
    final data = body['data'] as Map<String, dynamic>;

    return (
      customers: ((data['customers'] as List?) ?? const [])
          .whereType<Map>()
          .map((e) => e.map((k, v) => MapEntry('$k', v)))
          .toList(),
      totalFormatted: '${data['total_formatted'] ?? ''}',
      overdueCount: (data['overdue_count'] as num?)?.toInt() ?? 0,
    );
  }

  /// Today's call list: follow-ups that have come due, oldest first.
  Future<List<Map<String, dynamic>>> dueFollowUps() async {
    final body = await _client.getCached('/follow-ups');
    final data = body['data'] as Map<String, dynamic>;

    return ((data['follow_ups'] as List?) ?? const [])
        .whereType<Map>()
        .map((e) => e.map((k, v) => MapEntry('$k', v)))
        .toList();
  }

  Future<bool> recordInteraction(
    int customerId, {
    required String type,
    required String summary,
    String? followUpOn,
  }) async {
    final body = await _client.postOrQueue(
      '/customers/$customerId/interactions',
      {
        'type': type,
        'summary': summary,
        if (followUpOn != null && followUpOn.isNotEmpty)
          'follow_up_on': followUpOn,
      },
      label: 'ثبت تماس با مشتری',
    );

    return body['queued'] == true;
  }

  Future<bool> completeFollowUp(int interactionId) async {
    final body = await _client.postOrQueue(
      '/interactions/$interactionId/complete',
      const {},
      label: 'تکمیل پیگیری',
    );

    return body['queued'] == true;
  }

  /// [attemptKey] نام همین یک وصول، ثابت در هر تلاش دوباره.
  Future<void> settleCustomerDebt(int customerId, {String? attemptKey}) =>
      _client.post('/customer-debts/$customerId/settle', const {}, attemptKey);

  Future<({List<Sale> sales, int count, double total})> todaySales() async {
    final body = await _client.getCached('/sales/today');
    final data = body['data'] as Map<String, dynamic>;
    final summary = data['summary'] as Map<String, dynamic>;

    return (
      sales: (data['sales'] as List)
          .cast<Map<String, dynamic>>()
          .map(Sale.fromJson)
          .toList(),
      count: (summary['count'] as num).toInt(),
      total: double.tryParse('${summary['total_amount']}') ?? 0,
    );
  }

  // --------------------------------------------------------- flour sales

  /// The going rates and what is left in the warehouse.
  Future<FlourSaleOptions> flourSaleOptions() async {
    final body = await _client.getCached('/flour-sales/options');

    return FlourSaleOptions.fromJson(body['data'] as Map<String, dynamic>);
  }

  /// Sells flour by the kilo or by the sack. The weight and the total are
  /// worked out server-side, so only the quantity and rate go up.
  /// [sale] is null when queued offline — the warehouse balance check that
  /// guards this endpoint runs on the server, so a queued sale is only
  /// checked against stock once it actually syncs.
  Future<({FlourSale? sale, bool queued})> recordFlourSale({
    required FlourUnit unit,
    required double quantity,
    required PaymentType paymentType,
    double? unitPrice,
    int? customerId,
    String? note,
  }) async {
    final body = await _client.postOrQueue(
      '/flour-sales',
      {
        'unit': unit.apiValue,
        'quantity': quantity,
        'payment_type': paymentType.apiValue,
        if (unitPrice != null) 'unit_price': unitPrice,
        if (customerId != null) 'customer_id': customerId,
        if (note != null && note.isNotEmpty) 'note': note,
      },
      label: 'فروش آرد — ${unit.label}',
    );

    if (body['queued'] == true) return (sale: null, queued: true);

    return (
      sale: FlourSale.fromJson(body['data'] as Map<String, dynamic>),
      queued: false,
    );
  }

  Future<
      ({
        List<FlourSale> sales,
        int count,
        double totalBags,
        String totalFormatted,
      })> todayFlourSales() async {
    final body = await _client.getCached('/flour-sales/today');

    // خوانده‌شده با همان کمک‌تابع‌های بردبار بقیهٔ فایل.
    //
    // پیش از این هر سه سطح مستقیم cast می‌شدند، و پاسخی که `summary`
    // نداشت — سروری کمی قدیمی‌تر از اپ، یا یک روز خالی که شکلش فرق کند —
    // خطای نوع می‌داد. آن خطا `ApiException` نیست، پس تب انبار که برای
    // همین فراخوانی محافظ گذاشته بود هم آن را نمی‌گرفت و کل صفحه، از
    // جمله موجودی انبار، خالی می‌شد.
    final data = keyedGroup(body['data']);
    final summary = keyedGroup(data['summary']);

    return (
      sales: rowList(data['sales']).map(FlourSale.fromJson).toList(),
      count: (summary['count'] as num?)?.toInt() ?? 0,
      // آرد فقط به کیسه دیده می‌شود.
      totalBags: double.tryParse('${summary['total_bags']}') ?? 0,
      totalFormatted: summary['total_amount_formatted'] as String? ?? '',
    );
  }

  // ---------------------------------------------------------- work start

  /// Today's start board for shaping and baking.
  Future<WorkStartBoard> workStartBoard() async {
    final body = await _client.getCached('/work-starts/today');

    return WorkStartBoard.fromJson(body['data'] as Map<String, dynamic>);
  }

  /// Ticks the start of an activity. Lateness is decided server-side against
  /// the configured deadline, never by the phone's clock — so when this is
  /// queued offline, whether it was late is only known once it syncs.
  Future<({WorkStartBoard? board, bool isLate, String? warning, bool queued})>
      recordWorkStart(WorkStartType type) async {
    final body = await _client.postOrQueue(
      '/work-starts',
      {'type': type.apiValue},
      label: type.label,
    );

    if (body['queued'] == true) {
      return (board: null, isLate: false, warning: null, queued: true);
    }

    final data = body['data'] as Map<String, dynamic>;

    return (
      board: WorkStartBoard.fromJson(data['board'] as Map<String, dynamic>),
      isLate: data['is_late'] == true,
      warning: data['warning'] as String?,
      queued: false,
    );
  }

  /// Late starts over a period, for payroll.
  /// Forgives one late deduction — the tariff stops rewriting it and the
  /// month stops counting it. The amount stays on the row.
  Future<void> waiveAdjustment(int id) =>
      _client.patch('/staff-adjustments/$id/waive', const {});

  /// Takes the waiver back; the figure is recomputed from the days.
  Future<void> restoreAdjustment(int id) =>
      _client.patch('/staff-adjustments/$id/restore', const {});

  Future<Map<String, dynamic>> workStartLateReport(
      {String? from, String? to}) async {
    final body = await _client.getCached('/work-starts/late-report', query: {
      if (from != null) 'from': from,
      if (to != null) 'until': to,
    });

    return body['data'] as Map<String, dynamic>;
  }

  // --------------------------------------------------------------- board

  Future<ChaneBoard> chaneBoard() async {
    final body = await _client.getCached('/chane-board');

    return ChaneBoard.fromJson(body['data'] as Map<String, dynamic>);
  }

  // --------------------------------------------------------------- admin

  /// The shop's answer for today, in the same words the panel opens with.
  ///
  /// Not cached: the whole point of the screen is that the figure on it is
  /// current, and a stale «سالم» is exactly the failure it exists to stop.
  /// The owner's first screen.
  ///
  /// Served from the saved copy without signal, like every other read —
  /// it was the one that was not, and with the radio off the owner's home
  /// tab was a red error box while the screens behind it all worked. The
  /// page exists to say *when* it looked, so [todayCheckedAt] carries the
  /// copy's time for the tab to print instead of «همین حالا».
  Future<TodayAnswer> today() async {
    final body = await _client.getCached('/today');

    return TodayAnswer.fromJson(body['data'] as Map<String, dynamic>);
  }

  /// خانهٔ مدیر (طرح ۴): سه عدد، مسیر آرد تا نان، کارهای امروز.
  // ------------------------------------ گزارش روز قبل دستگاه کارتخوان

  /// روز هدف و اینکه گزارشش آمده یا نه (فروشنده و مدیر).
  Future<PosDeviceStatus> posDeviceStatus() async {
    final body = await _client.getCached('/pos-device-reports/status');

    return PosDeviceStatus.fromJson(body['data'] as Map<String, dynamic>);
  }

  /// خواندن خودکار تاریخ، تعداد نان و خیرات از روی عکس صفحهٔ دستگاه.
  Future<PosPhotoParseResult> parsePosDevicePhoto(String photoPath) async {
    final body = await _client.postMultipart(
      '/pos-device-reports/parse-photo',
      const {},
      filePath: photoPath,
    );

    return PosPhotoParseResult.fromJson(
        (body['data'] as Map?)?.cast<String, dynamic>() ?? const {});
  }

  /// ثبت یا ویرایش گزارش یک روز. [charityToman] به تومان است.
  Future<PosDeviceReport> submitPosDeviceReport({
    required DateTime date,
    required int breadCount,
    required int charityToman,
    double? deviceAmountToman,
    int? transactionCount,
    int? sellerId,
    String? photoPath,
    String? note,
  }) async {
    final body = await _client.postMultipart(
      '/pos-device-reports',
      {
        'report_date': ymd(date),
        'bread_count': breadCount,
        'charity_amount': charityToman,
        if (deviceAmountToman != null) 'device_amount': deviceAmountToman,
        if (transactionCount != null) 'transaction_count': transactionCount,
        if (sellerId != null) 'seller_id': sellerId,
        if (note != null && note.trim().isNotEmpty) 'note': note.trim(),
      },
      filePath: photoPath,
    );

    return PosDeviceReport.fromJson(body['data'] as Map<String, dynamic>);
  }

  /// جمع فروش کارتخوان ثبت‌شده در سیستم برای یک روز (کل نانوایی یا یک فروشنده).
  Future<({double amount, int breadCount, int transactions})>
      posDeviceCardSummary({
    required DateTime date,
    int? sellerId,
  }) async {
    final d = ymd(date);
    final body = await _client.getCached('/pos-device-reports', query: {
      'from': d,
      'to': d,
      if (sellerId != null) 'seller_id': '$sellerId',
    });
    final data = (body['data'] as Map?)?.cast<String, dynamic>() ?? const {};
    final summary =
        (data['recorded_card_summary'] as Map?)?.cast<String, dynamic>() ??
            const {};
    return (
      amount: (summary['amount'] as num?)?.toDouble() ?? 0,
      breadCount: (summary['bread_count'] as num?)?.toInt() ?? 0,
      transactions: (summary['transactions'] as num?)?.toInt() ?? 0,
    );
  }

  /// مقایسهٔ روزانهٔ دستگاه با نان کارتخوانِ ثبت ما (فقط مدیر).
  Future<PosDeviceOverview> posDeviceReports(
      {DateTime? from, DateTime? to}) async {
    final body = await _client.getCached('/pos-device-reports', query: {
      if (from != null) 'from': ymd(from),
      if (to != null) 'to': ymd(to),
    });

    return PosDeviceOverview.fromJson(body['data'] as Map<String, dynamic>);
  }

  /// بایت‌های عکس؛ با همان توکن ورود فرستاده می‌شود.
  Future<List<int>> posDevicePhoto(String url) => _client.getBytes(url);

  Future<OwnerHome> ownerHome() async {
    final body = await _client.getCached('/owner-home');

    return OwnerHome.fromJson(body['data'] as Map<String, dynamic>);
  }

  /// When the answer on screen was actually fetched, or null when it is live.
  DateTime? todayCheckedAt() => _client.servedFrom('/today');

  /// Admin dashboard counters for today.
  Future<Map<String, dynamic>> dashboard() async {
    final body = await _client.getCached('/reports/dashboard');

    return body['data'] as Map<String, dynamic>;
  }

  // ----------------------------------------------- admin: money and stock

  /// Categories an expense can be filed under, as the shop defines them.
  /// Cached: the expense form refuses to save without a category rather
  /// than guess one, so without the list there was no recording a cost
  /// offline at all.
  Future<List<LedgerCategory>> expenseCategories() async {
    final body = await _client.getCached('/expenses/categories');

    return (body['data'] as List)
        .cast<Map<String, dynamic>>()
        .map(LedgerCategory.fromJson)
        .toList();
  }

  Future<List<LedgerCategory>> incomeCategories() async {
    final body = await _client.getCached('/incomes/categories');

    return (body['data'] as List)
        .cast<Map<String, dynamic>>()
        .map(LedgerCategory.fromJson)
        .toList();
  }

  /// Records money paid out. Queued when offline, like every other entry,
  /// so the admin can record a purchase standing at the supplier.
  Future<bool> recordExpense({
    required String category,
    required String title,
    required double amount,
    String? spentOn,
    String? coveredMonth,
    int? bankAccountId,
    String? note,
    bool force = false,
    double? bankFee,
  }) async {
    final body = await _client.postOrQueue(
      '/expenses',
      {
        'category': category,
        'title': title,
        'amount': amount,
        if (spentOn != null && spentOn.isNotEmpty) 'spent_on': spentOn,
        if (coveredMonth != null && coveredMonth.isNotEmpty)
          'covered_month': coveredMonth,
        if (bankAccountId != null) 'bank_account_id': bankAccountId,
        // «بله، واقعاً دو بار پرداختیم.» The server refuses a cost already
        // filed today in the same category for the same money with a 409;
        // this is the second attempt saying it was read.
        if (force) 'force': true,
        if (note != null && note.isNotEmpty) 'note': note,
        if (bankFee != null && bankFee > 0) 'bank_fee': bankFee,
      },
      label: 'هزینه — $title',
    );

    return body['queued'] == true;
  }

  Future<Map<String, dynamic>> insuranceSummary() async {
    final body = await _client.getCached('/expenses/insurance-summary');
    return (body['data'] as Map?)?.cast<String, dynamic>() ??
        const <String, dynamic>{};
  }

  /// فهرست هزینه‌های ثبت‌شده با فیلتر اختیاری دسته و بازهٔ تاریخ.
  Future<List<Map<String, dynamic>>> expenses({
    String? category,
    String? from,
    String? to,
    int page = 1,
  }) async {
    final body = await _client.getCached(
      '/expenses',
      query: {
        if (category != null && category.isNotEmpty) 'category': category,
        if (from != null && from.isNotEmpty) 'from': from,
        if (to != null && to.isNotEmpty) 'to': to,
        'page': '$page',
      },
    );
    final data = body['data'];
    final items = data is Map ? (data['data'] as List?) : (data as List?);
    return (items ?? const [])
        .whereType<Map>()
        .map((e) => e.cast<String, dynamic>())
        .toList();
  }

  Future<void> updateExpense(
    int id, {
    String? category,
    String? title,
    double? amount,
    String? spentOn,
    String? coveredMonth,
    int? bankAccountId,
    String? note,
  }) async {
    await _client.put('/expenses/$id', {
      if (category != null && category.isNotEmpty) 'category': category,
      if (title != null) 'title': title,
      if (amount != null) 'amount': amount,
      if (spentOn != null && spentOn.isNotEmpty) 'spent_on': spentOn,
      if (coveredMonth != null && coveredMonth.isNotEmpty)
        'covered_month': coveredMonth,
      if (bankAccountId != null) 'bank_account_id': bankAccountId,
      if (note != null) 'note': note,
    });
    await _client.clearCache();
  }

  /// Money in.
  ///
  /// [byCard] is how «این کارتخوانی بود» is said from a phone that has no
  /// account picker: the server sends card takings to the bank and
  /// everything else to the drawer, which is the rule the owner set.
  Future<bool> recordIncome({
    required String category,
    required String title,
    required double amount,
    String? note,
    bool byCard = false,
    bool force = false,
  }) async {
    final body = await _client.postOrQueue(
      '/incomes',
      {
        'category': category,
        'title': title,
        'amount': amount,
        if (byCard) 'by_card': true,
        // «بله، واقعاً دو بار گرفتیم.» The server refuses money already
        // recorded today of the same kind for the same amount with a 409;
        // this is the second attempt saying it was read.
        if (force) 'force': true,
        if (note != null && note.isNotEmpty) 'note': note,
      },
      label: 'درآمد — $title',
    );

    return body['queued'] == true;
  }

  /// Stock bought into the warehouse.
  ///
  /// Flour is counted in sacks because that is how it arrives; salt and
  /// yeast are weighed, and the server refuses a sack count for them
  /// rather than converting at a figure nobody measures. So the caller
  /// says which it has and this sends that field alone.
  Future<bool> recordStockIntake({
    required String item,
    required double quantity,
    required bool inSacks,
    String? note,
  }) async {
    final body = await _client.postOrQueue(
      '/inventory/movements',
      {
        'item': item,
        'direction': 'in',
        if (inSacks) 'bags': quantity else 'quantity': quantity,
        'reason': 'purchase',
        if (note != null && note.isNotEmpty) 'note': note,
      },
      label: 'ورودی انبار — $quantity ${inSacks ? 'کیسه' : 'کیلو'}',
    );

    return body['queued'] == true;
  }

  /// Flour lent to or borrowed from another bakery.
  /// Flour lent to or borrowed from a neighbouring bakery, counted in
  /// sacks — the weight follows from the sack size on the server.
  /// Records flour lent to or borrowed from a partner bakery.
  ///
  /// [customerId] names a partner already on file; [partnerName] is the
  /// one-off for a bakery that has never been recorded. The server takes
  /// either, and prefers the id — a defined partner keeps its history
  /// together instead of scattering it across spellings of a name.
  Future<bool> recordConsignmentFlour({
    required String partnerName,
    int? customerId,
    required String direction,
    required double bags,
    String? note,
  }) async {
    final body = await _client.postOrQueue(
      '/consignment-flour',
      {
        if (customerId != null) 'customer_id': customerId,
        if (customerId == null) 'partner_name': partnerName,
        'direction': direction,
        'bags': bags,
        if (note != null && note.isNotEmpty) 'note': note,
      },
      label: 'آرد امانی — $partnerName',
    );

    return body['queued'] == true;
  }

  /// Flour still out with partners, or still owed to them.
  ///
  /// [outstandingOnly] is the view that matters day to day — settled rows
  /// are history. The server has answered both this and `/balance` since
  /// the consignment endpoints were written; the app recorded into them
  /// and never once read back, so the only way to see who was holding the
  /// shop's flour was to open the panel.
  Future<List<Map<String, dynamic>>> consignmentFlour({
    bool outstandingOnly = false,
  }) async {
    final body = await _client.getCached('/consignment-flour', query: {
      if (outstandingOnly) 'outstanding_only': true,
    });

    return _paginated(body);
  }

  /// Whether the shop's data is being kept.
  ///
  /// Status only. The files are not downloadable and should not be: the
  /// whole shop in one file over the API is not a convenience worth the
  /// risk, and a .sql.gz is no use on a phone.
  Future<Map<String, dynamic>> backupStatus() async {
    final body = await _client.getCached('/backups');

    return (body['data'] as Map).cast<String, dynamic>();
  }

  /// Takes one now. Runs the same command the nightly schedule runs.
  Future<void> takeBackup() async {
    await _client.post('/backups', const {});
  }

  /// Who is holding the shop's flour, how much, and for how long.
  ///
  /// The list answers «what happened»; this answers the question asked in
  /// the store. Outstanding only — a partner whose account is square is
  /// not a line worth reading past every time.
  Future<List<Map<String, dynamic>>> consignmentPartners() async {
    final body = await _client.getCached('/consignment-flour/partners');

    return ((body['data'] as List?) ?? const []).cast<Map<String, dynamic>>();
  }

  /// The net position: sacks lent out, sacks borrowed, and the difference.
  Future<Map<String, dynamic>> consignmentBalance() async {
    final body = await _client.getCached('/consignment-flour/balance');

    return (body['data'] as Map).cast<String, dynamic>();
  }

  /// «گردش روزانه آرد»: موجودی اول روز، ورودی‌ها، خروجی‌ها، موجودی آخر
  /// روز و ریز حرکت‌های همان روز — همه به کیسه. [day] خالی یعنی امروز.
  Future<Map<String, dynamic>> flourDay({DateTime? day}) async {
    final body = await _client.getCached('/inventory/flour/day', query: {
      if (day != null)
        'date': '${day.year.toString().padLeft(4, '0')}-'
            '${day.month.toString().padLeft(2, '0')}-'
            '${day.day.toString().padLeft(2, '0')}',
    });

    return (body['data'] as Map).cast<String, dynamic>();
  }

  /// پروندهٔ یک همکار: گردش ریز به کیسه، با ماندهٔ بعد از هر ردیف.
  ///
  /// «from» و «to» تاریخ شمسی‌اند (مثل 1405/05/01) و هر دو اختیاری.
  Future<Map<String, dynamic>> partnerStatement(
    int partnerId, {
    String? from,
    String? to,
  }) async {
    final body = await _client.getCached(
      '/consignment-flour/partners/$partnerId/statement',
      query: {
        if (from != null && from.isNotEmpty) 'from': from,
        if (to != null && to.isNotEmpty) 'to': to,
      },
    );

    return (body['data'] as Map).cast<String, dynamic>();
  }

  /// What «ارسال» would send a partner: the message and a masked number.
  Future<Map<String, dynamic>> partnerReportPreview(int partnerId) async {
    final body = await _client
        .getCached('/consignment-flour/partners/$partnerId/report');

    return keyedGroup(body['data']);
  }

  /// Sends the account just previewed; returns the channel it went by.
  Future<String> sendPartnerReport(int partnerId, String fingerprint) async {
    final body = await _client.post(
      '/consignment-flour/partners/$partnerId/report',
      {'fingerprint': fingerprint},
    );

    return '${keyedGroup(body['data'])['channel'] ?? ''}';
  }

  /// Income against expenses, with profit, for a date range.
  Future<Map<String, dynamic>> financialReport(
      {String? from, String? to}) async {
    final body = await _client.getCached('/reports/financial', query: {
      if (from != null) 'from': from,
      if (to != null) 'to': to,
    });

    return body['data'] as Map<String, dynamic>;
  }

  Future<Map<String, dynamic>> productionReport(
      {String? from, String? to}) async {
    final body = await _client.getCached('/reports/production', query: {
      if (from != null) 'from': from,
      if (to != null) 'to': to,
    });

    return body['data'] as Map<String, dynamic>;
  }

  /// What was sold in a range, split by how it was paid for and by whom.
  ///
  /// The endpoint has been there since the reports were written and the
  /// phone never asked: the owner could see what the shop took, and not
  /// how much of it is cash he is holding against credit he is owed.
  Future<Map<String, dynamic>> salesReport({String? from, String? to}) async {
    final body = await _client.getCached('/reports/sales', query: {
      if (from != null) 'from': from,
      if (to != null) 'to': to,
    });

    return body['data'] as Map<String, dynamic>;
  }

  /// What each bench got out of a sack, against the formula.
  ///
  /// Cached like the other reports, so it opens without signal.
  Future<Map<String, dynamic>> staffYield({
    required String from,
    required String to,
  }) async {
    final body = await _client.getCached('/reports/staff-yield', query: {
      'from': from,
      'to': to,
    });

    return body['data'] as Map<String, dynamic>;
  }

  /// What the shop consumed over a range, bucketed: flour kneaded against
  /// flour sold on, and the salt and yeast behind it.
  Future<Map<String, dynamic>> consumptionSeries({
    required String from,
    required String to,
    String granularity = 'day',
  }) async {
    final body = await _client.getCached('/reports/consumption-series', query: {
      'from': from,
      'to': to,
      'granularity': granularity,
    });

    return body['data'] as Map<String, dynamic>;
  }

  /// Current stock levels for flour, salt and dough.
  Future<List<Map<String, dynamic>>> inventory() async {
    final body = await _client.getCached('/inventory');

    return (body['data'] as List).cast<Map<String, dynamic>>();
  }

  /// The flour quota for today's delivery period, or null if none is set.
  Future<Map<String, dynamic>?> currentFlourAllocation() async {
    final body = await _client.getCached('/flour-allocations/current');

    return body['data'] as Map<String, dynamic>?;
  }

  /// Who checked in today, with their times.
  Future<List<Map<String, dynamic>>> adminAttendanceToday() async {
    final body = await _client.getCached('/reports/attendance');

    return _paginated(body);
  }

  // -------------------------------------------------------------- bakery

  Future<Bakery?> bakery() async {
    final body = await _client.getCached('/bakery');
    final data = body['data'] as Map<String, dynamic>?;

    return data == null ? null : Bakery.fromJson(data);
  }

  // -------------------------------------------------------- offline sync

  /// Entries recorded with no signal, waiting to be sent.
  Future<List<QueuedRequest>> pendingSync() => _client.queue.all();

  Future<int> pendingSyncCount() => _client.queue.count();

  /// Writes the server refused outright. They are not retried — it would
  /// refuse them again — but they are not thrown away either, because
  /// what was refused is something a person typed and is entitled to see.
  Future<List<RejectedRequest>> rejectedWrites() => _client.queue.rejected();

  Future<void> dismissRejectedWrite(String id) =>
      _client.queue.dismissRejected(id);

  /// Resends everything queued. Safe to call whenever — with nothing
  /// queued it is a no-op, and mid-sync it just picks up where it left off.
  Future<({int sent, int failed, int remaining})> syncPending() =>
      _client.syncQueue();

  // ------------------------------------------- هوشمند، مالی و فروش سریع

  /// پیش‌بینی فردا، هشدارها، پیشنهاد شیفت و خلاصهٔ مدیر.
  Future<SmartOverview> smartOverview() async {
    final body = await _client.getCached('/smart/overview');
    return SmartOverview.fromJson(
        (body['data'] as Map?)?.cast<String, dynamic>() ?? const {});
  }

  /// سود و زیان دوره: day | week | month.
  Future<FinancePnl> financePnl(String period) async {
    final body =
        await _client.getCached('/finance/pnl', query: {'period': period});
    return FinancePnl.fromJson(
        (body['data'] as Map?)?.cast<String, dynamic>() ?? const {},
        period: period);
  }

  /// شبیه‌ساز: اگر قیمت نان/کیسه آرد این شود، سود چه می‌شود؟
  Future<FinanceSimulation> financeSimulate({
    required double breadPrice,
    required double flourBagPrice,
  }) async {
    final body = await _client.post('/finance/simulate', {
      'bread_price': breadPrice,
      'flour_bag_price': flourBagPrice,
    });
    return FinanceSimulation.fromJson(
        (body['data'] as Map?)?.cast<String, dynamic>() ?? const {});
  }

  /// عملکرد و رتبهٔ فروشنده‌ها در بازه (تاریخ‌ها yyyy-mm-dd).
  Future<List<SellerPerformanceEntry>> sellersPerformance({
    String? from,
    String? to,
  }) async {
    final body = await _client.getCached('/sellers/performance', query: {
      if (from != null) 'from': from,
      if (to != null) 'to': to,
    });
    final data = body['data'];
    final rows = switch (data) {
      List() => data,
      Map() => data['sellers'] ?? data['items'] ?? const [],
      _ => const [],
    };
    return SellerPerformanceEntry.ranked([
      for (final r in (rows as List))
        if (r is Map)
          SellerPerformanceEntry.fromJson(r.cast<String, dynamic>()),
    ]);
  }

  /// یک مورد قرارداد همگام‌سازی (فروش/چانه/خمیر)؛ آفلاین در صف می‌نشیند.
  Future<({bool queued, String uuid})> syncItem(
    String type,
    Map<String, dynamic> payload, {
    required String label,
  }) =>
      _client.postSyncItem(type, payload, label: label);

  /// تعداد واقعی نان آمادهٔ امروز (چانهٔ امروز منهای فروش امروز).
  Future<int?> readyStock() async {
    final body = await _client.getCached('/sales/ready-stock');
    final raw = body['data'];
    if (raw is! Map) return null;
    final data = raw.cast<String, dynamic>();
    return (data['ready_bread'] as num?)?.toInt();
  }

  /// فروش سریع پیشخوان: تعداد، نقد/کارتخوان/نسیه، دو لمس. مبلغ را
  /// سرور از قیمت نان حساب می‌کند؛ آفلاین در صف ماندگار می‌نشیند.
  Future<bool> quickSale({
    required int breadCount,
    required String paymentType,
    int? customerId,
  }) async {
    final result = await quickSaleWithId(
      breadCount: breadCount,
      paymentType: paymentType,
      customerId: customerId,
    );
    return result.queued;
  }

  /// فروش سریع با برگرداندن شناسهٔ ثبت‌شده (در حالت آنلاین) برای برگشت امن.
  Future<({bool queued, int? saleId})> quickSaleWithId({
    required int breadCount,
    required String paymentType,
    int? customerId,
  }) async {
    final body = await _client.postOrQueue(
      '/sales/quick',
      {
        'bread_count': breadCount,
        'payment_type': paymentType,
        if (customerId != null) 'customer_id': customerId,
      },
      label: 'فروش سریع — $breadCount نان',
    );
    final queued = body['queued'] == true;
    final data = (body['data'] as Map?)?.cast<String, dynamic>();
    final sale = (data?['sale'] as Map?)?.cast<String, dynamic>();
    return (queued: queued, saleId: (sale?['id'] as num?)?.toInt());
  }

  /// برگشت آخرین فروش امروز با دلیل؛ فقط آنلاین اجرا می‌شود تا هرگز
  /// با تأخیر آفلاین، فروش اشتباهی را باطل نکند.
  Future<void> undoLastSale({required String reason, int? saleId}) async {
    await _client.post(
      '/sales/undo-last',
      {
        'reason': reason,
        if (saleId != null) 'sale_id': saleId,
      },
    );
  }

  /// ثبت بار تنور (تعداد نان و ساعت خروج)؛ آفلاین در صف می‌ماند.
  Future<bool> recordOvenBatch({required int breadCount}) async {
    final body = await _client.postOrQueue(
      '/oven-batches',
      {
        'bread_count': breadCount,
        'exited_at': DateTime.now().toIso8601String(),
      },
      label: 'بار تنور — $breadCount نان',
    );
    return body['queued'] == true;
  }

  /// یادداشت سریع شاطر (کیفیت آرد/آب/نمک)؛ آفلاین در صف می‌ماند.
  Future<bool> shaterNote(String note) async {
    final body = await _client.postOrQueue(
      '/production-notes',
      {'note': note, 'context': 'shater'},
      label: 'یادداشت شاطر',
    );
    return body['queued'] == true;
  }

  /// درخواست مرخصی کارمند؛ مدیر از خانه با یک لمس تأیید می‌کند.
  Future<bool> requestLeave({
    required String fromJalali,
    required String toJalali,
    String? reason,
  }) async {
    final body = await _client.postOrQueue(
      '/leave-requests',
      {
        'from_date': fromJalali,
        'to_date': toJalali,
        if (reason != null && reason.isNotEmpty) 'reason': reason,
      },
      label: 'درخواست مرخصی',
    );
    return body['queued'] == true;
  }

  /// سفارش تلفنی با ساعت مشخص؛ سهمیهٔ ثابت در یادداشت سفارش می‌نشیند.
  Future<bool> phoneOrder({
    required String customerName,
    String? phone,
    required int breadCount,
    required DateTime scheduledAt,
    bool fixedDailyQuota = false,
  }) async {
    final body = await _client.postOrQueue(
      '/phone-orders',
      {
        'customer_name': customerName,
        if (phone != null && phone.isNotEmpty) 'phone': phone,
        'bread_count': breadCount,
        'scheduled_at': scheduledAt.toIso8601String(),
        if (fixedDailyQuota) 'note': 'سهمیهٔ روزانهٔ مشتری ثابت',
      },
      label: 'سفارش تلفنی $customerName — $breadCount نان',
    );
    return body['queued'] == true;
  }

  /// تأیید مدیر و بستن شیفت مغایرت‌دار نانینو.
  Future<void> approvePosDeviceReport(int reportId) =>
      _client.post('/pos-device-reports/$reportId/approve', const {});

  /// تأیید/رد درخواست مرخصی از خانهٔ مدیر (یک لمس).
  Future<void> approveLeaveRequest(int id) =>
      _client.patch('/leave-requests/$id', {'status': 'approved'});

  Future<void> rejectLeaveRequest(int id, {required String note}) =>
      _client.patch('/leave-requests/$id', {
        'status': 'rejected',
        if (note.trim().isNotEmpty) 'note': note.trim(),
      });

  // ------------------------------------------------- diesel quota

  /// This month's diesel quota and the tankers drawn against it.
  ///
  /// The allocation is null when no quota has been registered — the shop
  /// is told so rather than shown a guessed figure.
  Future<({DieselQuota? quota, List<DieselDelivery> deliveries})>
      dieselQuota() async {
    final body = await _client.getCached('/diesel/quota');
    final data = body['data'] as Map<String, dynamic>;
    final allocation = data['allocation'] as Map<String, dynamic>?;

    return (
      quota: allocation == null ? null : DieselQuota.fromJson(allocation),
      deliveries: ((data['deliveries'] as List?) ?? const [])
          .cast<Map<String, dynamic>>()
          .map(DieselDelivery.fromJson)
          .toList(),
    );
  }

  /// گردش ماهانهٔ گازوئیل و ماندهٔ منتقل‌شده از ماه‌های قبل.
  Future<Map<String, dynamic>> dieselLedger({String? month}) async {
    final body = await _client.getCached('/diesel/ledger',
        query: {if (month != null) 'month': month});
    return body['data'] as Map<String, dynamic>;
  }

  /// Records a tanker. The warning comes back set when it took the month
  /// past its quota, so it can be said while the driver is still there.
  ///
  /// Queued when there is no signal, like the warehouse intake it is: the
  /// tanker is at the gate, the docket is in hand, and the yard is the one
  /// corner of this shop where the phone reliably has nothing. What the
  /// queue cannot carry is the warning — whether this load took the month
  /// past its quota is the server's arithmetic over every other delivery,
  /// so offline it comes back null and is only known once it syncs.
  Future<({DieselQuota? quota, String? warning, bool queued})>
      recordDieselDelivery({
    required double litres,
    double? amount,
    String? docketNumber,
    String? note,
  }) async {
    final body = await _client.postOrQueue(
      '/diesel/deliveries',
      {
        'litres': litres,
        if (amount != null) 'amount': amount,
        if (docketNumber != null && docketNumber.isNotEmpty)
          'docket_number': docketNumber,
        if (note != null && note.isNotEmpty) 'note': note,
      },
      label: 'تحویل گازوئیل — $litres لیتر',
    );

    if (body['queued'] == true) {
      return (quota: null, warning: null, queued: true);
    }

    final data = body['data'] as Map<String, dynamic>;
    final allocation = data['allocation'] as Map<String, dynamic>?;

    return (
      quota: allocation == null ? null : DieselQuota.fromJson(allocation),
      warning: data['warning'] as String?,
      queued: false,
    );
  }

  Future<void> removeDieselDelivery(int id) =>
      _client.delete('/diesel/deliveries/$id');

  /// باک گازوئیل: برآورد فعلی، از کدام ماه منفی است و آخرین سطح واقعی.
  /// گزارش کامل آرد و گازوئیل مدیر.
  Future<Map<String, dynamic>> flourDieselReport(
      [Map<String, dynamic> query = const {'kind': 'month'}]) async {
    final body = await _client.getCached('/reports/flour-diesel', query: query);
    return body['data'] as Map<String, dynamic>;
  }

  Future<Map<String, dynamic>> dieselTank() async {
    final body = await _client.getCached('/diesel/tank');

    return body['data'] as Map<String, dynamic>;
  }

  /// سطح واقعی باک؛ برآورد از این لحظه به بعد از همین عدد حساب می‌شود.
  /// صف نمی‌شود: اندازه‌ای که دیر برسد، دربارهٔ لحظهٔ دیگری است.
  Future<Map<String, dynamic>> recordTankReading(double litres,
      {String? note}) async {
    final body = await _client.post('/diesel/tank-readings', {
      'litres': litres,
      if (note != null && note.isNotEmpty) 'note': note,
    });

    return body['data'] as Map<String, dynamic>;
  }

  /// چانه‌گیرهای فعال همین نانوایی، برای انتخاب هنگام ثبت چانه.
  Future<Map<String, dynamic>> chaneShapers() async {
    final body = await _client.getCached('/chane-entries/shapers');

    return body['data'] as Map<String, dynamic>;
  }

  /// گزارش فروشنده (طرح ۲)؛ بی‌[sellerId] اولین فروشندهٔ فعال.
  Future<Map<String, dynamic>> sellerPage({int? sellerId}) async {
    final body = await _client.getCached('/seller-page',
        query: {if (sellerId != null) 'seller': '$sellerId'});

    return body['data'] as Map<String, dynamic>;
  }

  /// Changes what a sack earns this month, and with it the default the
  /// next month starts from.
  Future<DieselQuota?> setDieselRate({
    double? litresPerBag,
    double? totalLitres,
  }) async {
    final body = await _client.patch('/diesel/quota', {
      if (litresPerBag != null) 'litres_per_bag': litresPerBag,
      if (totalLitres != null) 'total_litres': totalLitres,
    });

    final allocation = (body['data'] as Map<String, dynamic>)['allocation']
        as Map<String, dynamic>?;

    return allocation == null ? null : DieselQuota.fromJson(allocation);
  }

  /// ماه انتخاب‌شده همراه سهمیه فرستاده می‌شود؛ سهمیه گازوئیل از آن ساخته می‌شود.
  Future<void> setFlourQuota({
    required String monthStart,
    required double totalBags,
    double? carryoverBags,
    String? note,
  }) =>
      _client.post('/flour-allocations', {
        'month_start': monthStart,
        'total_bags': totalBags,
        if (carryoverBags != null) 'carryover_bags': carryoverBags,
        if (note != null && note.isNotEmpty) 'note': note,
      });

  /// پرداخت مستقیم مدیر با نام تلاش ثابت برای جلوگیری از پرداخت دوباره.
  Future<void> recordStaffAdvance(
      Map<String, dynamic> data, String attemptKey) async {
    await _client.post('/staff-advances', data, attemptKey);
  }

  Future<List<Map<String, dynamic>>> bankLoans() async {
    final body = await _client.getCached('/loans');
    return rowList(body['data']);
  }

  Future<void> payBankLoan(
      int id, Map<String, dynamic> data, String attemptKey) async {
    await _client.post('/loans/$id/payments', data, attemptKey);
  }

  // --------------------------------------------- advances on pay

  /// What this person has drawn against their pay, and what next month
  /// will be short by.
  Future<({List<StaffAdvance> advances, String summary, double outstanding})>
      myAdvances() async {
    final body = await _client.getCached('/staff-advances/mine');
    final data = body['data'] as Map<String, dynamic>;

    return (
      advances: ((data['advances'] as List?) ?? const [])
          .cast<Map<String, dynamic>>()
          .map(StaffAdvance.fromJson)
          .toList(),
      summary: data['summary'] as String? ?? '',
      outstanding: switch (data['outstanding']) {
        final num n => n.toDouble(),
        _ => 0.0,
      },
    );
  }

  /// What this person is owed, in one call, for the card on their home
  /// screen — their pay was visible to everyone but them.
  Future<PaySummary> myPaySummary() async {
    final body = await _client.getCached('/salaries/my-summary');

    return PaySummary.fromJson(body['data'] as Map<String, dynamic>);
  }

  Future<({List<AdvanceRequest> requests, bool hasPending})>
      myAdvanceRequests() async {
    final body = await _client.getCached('/advance-requests/mine');
    final data = body['data'] as Map<String, dynamic>;

    return (
      requests: ((data['requests'] as List?) ?? const [])
          .cast<Map<String, dynamic>>()
          .map(AdvanceRequest.fromJson)
          .toList(),
      hasPending: data['has_pending'] as bool? ?? false,
    );
  }

  // ------------------------------------------- asking to be paid

  /// Asks to be paid for the month. No amount is sent: the wage is what
  /// was agreed, and what this says is «I have not had it».
  Future<SalaryRequest> requestSalary({String? note}) async {
    final body = await _client.post('/salary-requests', {
      if (note != null && note.isNotEmpty) 'note': note,
    });

    return SalaryRequest.fromJson(body['data'] as Map<String, dynamic>);
  }

  Future<List<SalaryRequest>> mySalaryRequests() async {
    final body = await _client.getCached('/salary-requests/mine');

    return ((body['data'] as List?) ?? const [])
        .cast<Map<String, dynamic>>()
        .map(SalaryRequest.fromJson)
        .toList();
  }

  Future<void> withdrawSalaryRequest(int id) =>
      _client.delete('/salary-requests/$id');

  /// Everything waiting, for whoever pays the wages. There is no approve
  /// call to go with the reject: paying the person through the pay sheet
  /// is what approval means, and that is where the figures are on screen.
  Future<List<SalaryRequest>> pendingSalaryRequests() async {
    final body = await _client.getCached('/salary-requests?status=pending');

    return _paginated(body).map(SalaryRequest.fromJson).toList();
  }

  Future<void> rejectSalaryRequest(int id, {required String note}) =>
      _client.patch('/salary-requests/$id/reject', {'decision_note': note});

  Future<AdvanceRequest> requestAdvance({
    required double amount,
    String? reason,
  }) async {
    final body = await _client.post('/advance-requests', {
      'amount': amount,
      if (reason != null && reason.isNotEmpty) 'reason': reason,
    });

    return AdvanceRequest.fromJson(body['data'] as Map<String, dynamic>);
  }

  Future<void> withdrawAdvanceRequest(int id) =>
      _client.delete('/advance-requests/$id');

  /// The requests waiting on an answer, for whoever gives it.
  Future<List<AdvanceRequest>> pendingAdvanceRequests() async {
    final body = await _client.getCached('/advance-requests');

    return _paginated(body).map(AdvanceRequest.fromJson).toList();
  }

  Future<void> approveAdvanceRequest(int id,
          {int? bankAccountId, String? note, double? bankFee}) =>
      _client.patch('/advance-requests/$id/approve', {
        if (bankAccountId != null) 'bank_account_id': bankAccountId,
        if (note != null && note.isNotEmpty) 'note': note,
        if (bankFee != null && bankFee > 0) 'bank_fee': bankFee,
      });

  /// Turning one down needs a reason: a bare "no" to someone asking for
  /// money early is worse than no answer at all.
  Future<void> rejectAdvanceRequest(int id, {required String note}) =>
      _client.patch('/advance-requests/$id/reject', {'note': note});

  // ------------------------------------------- penalty requests

  Future<PenaltyOptions> penaltyOptions() async {
    final body = await _client.getCached('/penalty-requests/options');
    return PenaltyOptions.fromJson(body['data'] as Map<String, dynamic>);
  }

  Future<List<PenaltyRequest>> myPenaltyRequests() async {
    final body = await _client.getCached('/penalty-requests/mine');
    final data = body['data'] as Map<String, dynamic>;
    return ((data['requests'] as List?) ?? const [])
        .cast<Map<String, dynamic>>()
        .map(PenaltyRequest.fromJson)
        .toList();
  }

  Future<PenaltyRequest> requestPenalty({
    required int userId,
    required String type,
    required String reason,
    double? amount,
    String? note,
  }) async {
    final body = await _client.post('/penalty-requests', {
      'user_id': userId,
      'type': type,
      'reason': reason,
      if (type == 'fine') 'amount': amount,
      if (note != null && note.isNotEmpty) 'note': note,
    });
    return PenaltyRequest.fromJson(body['data'] as Map<String, dynamic>);
  }

  Future<void> withdrawPenaltyRequest(int id) =>
      _client.delete('/penalty-requests/$id');

  Future<List<PenaltyRequest>> pendingPenaltyRequests() async {
    final body = await _client.getCached('/penalty-requests');
    return _paginated(body).map(PenaltyRequest.fromJson).toList();
  }

  Future<void> approvePenaltyRequest(int id, {double? amount, String? note}) =>
      _client.patch('/penalty-requests/$id/approve', {
        if (amount != null) 'amount': amount,
        if (note != null && note.isNotEmpty) 'note': note,
      });

  Future<void> rejectPenaltyRequest(int id, {required String note}) =>
      _client.patch('/penalty-requests/$id/reject', {'note': note});

  /// The shop's seller-warning rules. Each active one files a pending
  /// warning into the penalty requests above; the manager decides.
  Future<List<Map<String, dynamic>>> sellerWarningRules() async {
    final body = await _client.getCached('/seller-warning-rules');
    return rowList(keyedGroup(body['data'])['rules']);
  }

  /// Switch a rule on or off, or set its threshold (in the shop's
  /// currency for money rules) and its wording.
  Future<Map<String, dynamic>> updateSellerWarningRule(
      int id, Map<String, dynamic> changes) async {
    final body = await _client.patch('/seller-warning-rules/$id', changes);
    return keyedGroup(body['data']);
  }

  /// Laravel paginators nest the rows under `data.data`; plain lists don't.
  // ------------------------------------------------------------ buying

  /// Everything the delivery form needs, in one call.
  ///
  /// Three calls would be three chances to fail on the forecourt, and a
  /// form that draws itself half-way is worse than one that says it could
  /// not load.
  Future<PurchaseOptions> purchaseOptions() async {
    final body = await _client.getCached('/purchases/options');

    return PurchaseOptions.fromJson(body['data'] as Map<String, dynamic>);
  }

  /// Writes down a delivery: who brought it, what came off the lorry, and
  /// what was handed over at the door.
  ///
  /// [supplierName] opens an account under that name when the mill is not
  /// in the list yet — standing at a lorry is not the moment to be sent to
  /// another screen first.
  ///
  /// Queued when there is no signal. This is the screen somebody stands at
  /// a lorry to fill in, and «ثبت نشد، دوباره امتحان کنید» there means a
  /// paper docket and a promise to type it in later — which is how a
  /// delivery ends up in nobody's records. The sacks are counted at the
  /// door either way, so the write waits rather than being refused.
  Future<({Purchase? purchase, bool queued})> recordPurchase({
    required List<PurchaseLineDraft> lines,
    int? supplierId,
    String? supplierName,
    String? invoiceNo,
    String? purchasedOn,
    double? paidAmount,
    int? bankAccountId,
    bool paidInCash = false,
    String? note,
    bool force = false,
    int? receivedBy,
    double? bankFee,
  }) async {
    final body = await _client.postOrQueue(
      '/purchases',
      {
        // «بله، واقعاً دو بار خریدیم.» The server refuses an invoice that
        // matches one filed today with a 409; this is the second attempt
        // saying it was read.
        if (force) 'force': true,
        if (supplierId != null) 'supplier_id': supplierId,
        if (supplierId == null && supplierName != null)
          'supplier_name': supplierName,
        if (invoiceNo != null && invoiceNo.isNotEmpty) 'invoice_no': invoiceNo,
        if (purchasedOn != null && purchasedOn.isNotEmpty)
          'purchased_on': purchasedOn,
        if (paidAmount != null) 'paid_amount': paidAmount,
        if (bankAccountId != null) 'bank_account_id': bankAccountId,
        if (paidInCash) 'paid_in_cash': true,
        if (note != null && note.isNotEmpty) 'note': note,
        if (receivedBy != null) 'received_by': receivedBy,
        if (bankFee != null && bankFee > 0) 'bank_fee': bankFee,
        'items': lines.map((line) => line.toJson()).toList(),
      },
      label: 'فاکتور خرید — ${_purchaseLabel(supplierName, invoiceNo)}',
    );

    if (body['queued'] == true) {
      return (purchase: null, queued: true);
    }

    return (
      purchase: Purchase.fromJson(body['data'] as Map<String, dynamic>),
      queued: false,
    );
  }

  /// Names a queued invoice by the mill, or by its number when the mill is
  /// one already on file and only its id was sent.
  static String _purchaseLabel(String? supplierName, String? invoiceNo) {
    final name = supplierName?.trim() ?? '';

    if (name.isNotEmpty) return name;

    final number = invoiceNo?.trim() ?? '';

    return number.isEmpty ? 'بدون نام' : 'فاکتور $number';
  }

  // ------------------------------------------------- «ثبت تحویل بار»

  /// موجودی، دفعهٔ قبل، معمول و سهمیه، برای هشدارهای کنار هر ردیف.
  Future<DeliveryOptions> deliveryOptions() async {
    final body = await _client.getCached('/deliveries/options');
    return DeliveryOptions.fromJson(body['data'] as Map<String, dynamic>);
  }

  /// آنچه دمِ در رسید، بی‌قیمت. بی‌اینترنت در صف می‌ماند، مثل «ثبت محموله».
  Future<({int pendingCount, bool queued})> recordDelivery({
    required Map<String, double> bags,
    double litres = 0,
    String? docketNumber,
  }) =>
      _recordDelivery(
          bags: bags, litres: litres, docketNumber: docketNumber);

  /// همان تحویل، با عکس رسید روی سند ورود. فایل صف آفلاین ندارد، پس
  /// این یکی فقط آنلاین می‌رود و خطایش صادقانه به کاربر می‌رسد.
  Future<({int pendingCount, bool queued})> recordDeliveryWithPhoto({
    required Map<String, double> bags,
    double litres = 0,
    String? docketNumber,
    required String photoPath,
  }) =>
      _recordDelivery(
          bags: bags,
          litres: litres,
          docketNumber: docketNumber,
          photoPath: photoPath);

  Future<({int pendingCount, bool queued})> _recordDelivery({
    required Map<String, double> bags,
    double litres = 0,
    String? docketNumber,
    String? photoPath,
  }) async {
    final fields = <String, dynamic>{
      for (final e in bags.entries)
        if (e.value > 0) e.key: e.value,
      if (litres > 0) 'diesel': litres,
      if (docketNumber != null && docketNumber.trim().isNotEmpty)
        'docket_number': docketNumber.trim(),
    };
    final body = photoPath != null
        ? await _client.postMultipart('/deliveries', fields,
            filePath: photoPath, fileField: 'receipt_photo')
        : await _client.postOrQueue('/deliveries', fields, label: 'تحویل بار');
    if (body['queued'] == true) return (pendingCount: 0, queued: true);
    final data = body['data'] as Map<String, dynamic>? ?? const {};
    return (
      pendingCount: (data['pending_count'] as num?)?.toInt() ?? 0,
      queued: false
    );
  }

  /// «تحویل‌های بار»: تازه‌ترین اول؛ مبلغ فقط برای مدیر می‌آید.
  Future<DeliveryHistory> deliveries({String? item}) async {
    final body = await _client
        .getCached('/deliveries', query: {if (item != null) 'item': item});
    return DeliveryHistory.fromJson(body['data'] as Map<String, dynamic>);
  }

  Future<PendingDeliveries> pendingDeliveries() async {
    final body = await _client.getCached('/deliveries/pending');
    return PendingDeliveries.fromJson(body['data'] as Map<String, dynamic>);
  }

  /// نرخ هر کیسه به واحد نمایش (ریال) فرستاده می‌شود.
  Future<int> completeDeliveries({
    required List<Map<String, dynamic>> purchases,
    required List<Map<String, dynamic>> diesel,
  }) async {
    final body = await _client.post('/deliveries/complete', {
      'purchases': purchases,
      'diesel': diesel,
    });
    final data = body['data'] as Map<String, dynamic>? ?? const {};
    return (data['pending_count'] as num?)?.toInt() ?? 0;
  }

  /// What this person has written down. Their own, not the shop's.
  Future<List<Purchase>> myPurchases() async {
    final body = await _client.getCached('/purchases/mine');

    return _paginated(body).map(Purchase.fromJson).toList();
  }

  /// Every supplier the shop is not square with, and the total owed.
  Future<({List<SupplierBalance> suppliers, String totalOwedFormatted})>
      supplierBalances() async {
    final body = await _client.getCached('/suppliers/balances');
    final data = body['data'] as Map<String, dynamic>;

    return (
      suppliers: ((data['suppliers'] as List?) ?? const [])
          .cast<Map<String, dynamic>>()
          .map(SupplierBalance.fromJson)
          .toList(),
      totalOwedFormatted: data['total_owed_formatted'] as String? ?? '',
    );
  }

  /// Money paid to a mill on account, after the delivery.
  ///
  /// [attemptKey] نام همین یک پرداخت، ثابت در هر تلاش دوباره. یک timeout
  /// یعنی پرداخت احتمالاً ثبت شده و فقط جوابش گم شده؛ بدون نام، تلاش دوم
  /// پرداخت دومی به کارخانه است و از حساب دو بار کم می‌شود.
  Future<void> paySupplier({
    required int supplierId,
    required double amount,
    int? purchaseId,
    int? bankAccountId,
    bool paidInCash = false,
    String? note,
    String? attemptKey,
    double? bankFee,
  }) =>
      _client.post(
          '/supplier-payments',
          {
            'supplier_id': supplierId,
            'amount': amount,
            if (purchaseId != null) 'purchase_id': purchaseId,
            if (bankAccountId != null) 'bank_account_id': bankAccountId,
            if (paidInCash) 'paid_in_cash': true,
            if (note != null && note.isNotEmpty) 'note': note,
            if (bankFee != null && bankFee > 0) 'bank_fee': bankFee,
          },
          attemptKey);

  List<Map<String, dynamic>> _paginated(Map<String, dynamic> body) {
    final data = body['data'];

    if (data is Map<String, dynamic> && data['data'] is List) {
      return (data['data'] as List).cast<Map<String, dynamic>>();
    }

    if (data is List) return data.cast<Map<String, dynamic>>();

    return const [];
  }

  // ------------------------------------------------------------- devices

  /// The handsets holding a session for whoever is signed in here.
  ///
  /// Not cached. The point of opening this screen is usually that
  /// something has just changed, and a list read from this morning is the
  /// one answer worse than no list.
  Future<List<SignedInDevice>> devices() async {
    final body = await _client.get('/devices');
    final data = body['data'] as Map<String, dynamic>;

    return ((data['devices'] as List?) ?? const [])
        .cast<Map<String, dynamic>>()
        .map(SignedInDevice.fromJson)
        .toList();
  }

  /// Signs one handset out. True when it was this one.
  Future<bool> signOutDevice(int id) async {
    final body = await _client.delete('/devices/$id');

    return (body['data'] as Map<String, dynamic>?)?['signed_self_out'] == true;
  }

  /// Signs out everything except the phone in your hand, and says how many.
  Future<int> signOutOtherDevices() async {
    final body = await _client.delete('/devices/others');

    return ((body['data'] as Map<String, dynamic>?)?['closed'] as num?)
            ?.toInt() ??
        0;
  }

  // --------------------------------------------------- وضعیت خاموشی برق

  /// دریافت وضعیت و ساعت خاموشی برق مناطق (هیدوچ و سیب).
  Future<PowerOutageOverview> getPowerOutages() async {
    final body = await _client.getCached('/power-outages');
    final data = (body['data'] as Map?)?.cast<String, dynamic>() ?? const {};
    return PowerOutageOverview.fromJson(data);
  }

  /// ثبت یا به‌روزرسانی دستی وضعیت خاموشی برق یک منطقه.
  Future<PowerOutageOverview> updatePowerOutage({
    required String areaKey,
    required String status,
    String? outageDate,
    String? startTime,
    String? endTime,
    String? reason,
  }) async {
    final body = await _client.put('/power-outages/$areaKey', {
      'status': status,
      if (outageDate != null && outageDate.isNotEmpty)
        'outage_date': outageDate,
      if (startTime != null && startTime.isNotEmpty) 'start_time': startTime,
      if (endTime != null && endTime.isNotEmpty) 'end_time': endTime,
      if (reason != null && reason.isNotEmpty) 'reason': reason,
    });
    final data = (body['data'] as Map?)?.cast<String, dynamic>() ?? const {};
    return PowerOutageOverview.fromJson(data);
  }

  /// درخواست استعلام زندهٔ خاموشی برق از سامانه «برق من».
  Future<PowerOutageRefreshResult> refreshPowerOutages() async {
    final body = await _client.post('/power-outages/refresh');
    return PowerOutageRefreshResult.fromJson(body);
  }

  /// تلاش دوبارهٔ استعلام فقط یک منطقه (مثلاً شهر سیب).
  Future<PowerOutageRefreshResult> refreshPowerOutageArea(String areaKey) async {
    final body = await _client.post('/power-outages/$areaKey/refresh');
    return PowerOutageRefreshResult.fromJson(body);
  }

  /// فرستادن کد پیامکی «برق من» به شمارهٔ مدیر برای اتصال حساب خودش.
  Future<String> sendBarghemanOtp(String mobile) async {
    final body = await _client.post('/power-outages/connect/send-otp', {
      'mobile': mobile,
    });
    return (body['message'] ?? '').toString();
  }

  /// تأیید کد پیامکی و اتصال حساب «برق من»؛ ساعت‌ها همان لحظه می‌آیند.
  Future<PowerOutageRefreshResult> verifyBarghemanOtp({
    required String mobile,
    required String code,
  }) async {
    final body = await _client.post('/power-outages/connect/verify-otp', {
      'mobile': mobile,
      'code': code,
    });
    return PowerOutageRefreshResult.fromJson(body);
  }

  /// قطع اتصال حساب «برق من».
  Future<PowerOutageOverview> disconnectBargheman() async {
    final body = await _client.post('/power-outages/disconnect');
    final data = (body['data'] as Map?)?.cast<String, dynamic>() ?? const {};
    return PowerOutageOverview.fromJson(data);
  }

  // --------------------------------------------------- بودجه، جستجو و ابزارهای مالی ۵٫۵۶

  /// دریافت وضعیت بودجهٔ ماه جاری (کل ماه و دسته‌بندی‌ها).
  Future<MonthlyBudgetStatus> financeBudget() async {
    final body = await _client.getCached('/finance/budget');
    final data = (body['data'] as Map?)?.cast<String, dynamic>() ?? const {};
    return MonthlyBudgetStatus.fromJson(data);
  }

  /// ثبت یا به‌روزرسانی بودجهٔ ماهانه (مبلغ در واحد نمایشی مغازه ارسال می‌شود).
  Future<MonthlyBudgetStatus> saveFinanceBudget({
    required double amount,
    String? category,
    String? monthStart,
  }) async {
    final body = await _client.post('/finance/budget', {
      'amount': amount,
      if (category != null && category.isNotEmpty) 'category': category,
      if (monthStart != null && monthStart.isNotEmpty)
        'month_start': monthStart,
    });
    final data = (body['data'] as Map?)?.cast<String, dynamic>() ?? const {};
    final status =
        (data['status'] as Map?)?.cast<String, dynamic>() ?? const {};
    return MonthlyBudgetStatus.fromJson(status);
  }

  /// جستجو در هزینه‌ها، درآمدها و فروش‌ها.
  Future<List<FinanceSearchRow>> financeSearch({
    String? query,
    String? type,
    double? minAmount,
    double? maxAmount,
    String? from,
    String? to,
  }) async {
    final body = await _client.getCached('/finance/search', query: {
      if (query != null && query.trim().isNotEmpty) 'q': query.trim(),
      if (type != null && type.isNotEmpty) 'type': type,
      if (minAmount != null) 'min_amount': minAmount,
      if (maxAmount != null) 'max_amount': maxAmount,
      if (from != null && from.isNotEmpty) 'from': from,
      if (to != null && to.isNotEmpty) 'to': to,
    });
    final data = (body['data'] as Map?)?.cast<String, dynamic>() ?? const {};
    final raw = (data['rows'] as List?) ?? const [];
    return [
      for (final row in raw)
        if (row is Map)
          FinanceSearchRow.fromJson(row.cast<String, dynamic>()),
    ];
  }

  /// مقایسهٔ ۶ ماه اخیر و شیفت صبح در برابر عصر.
  Future<FinanceCompareData> financeCompare() async {
    final body = await _client.getCached('/finance/compare');
    final data = (body['data'] as Map?)?.cast<String, dynamic>() ?? const {};
    return FinanceCompareData.fromJson(data);
  }

  /// دریافت خروجی CSV مالی به صورت بایت UTF-8 (همراه با BOM فارسی).
  Future<List<int>> financeExportCsv({String? from, String? to}) =>
      _client.getBytes('/finance/export.csv', query: {
        if (from != null && from.isNotEmpty) 'from': from,
        if (to != null && to.isNotEmpty) 'to': to,
      });

  /// وضعیت کلید کارت‌به‌کارت (ثبت خودکار پیامک بانکی).
  Future<({bool enabled, String note})> cardToCardStatus() async {
    final body = await _client.getCached('/finance/card-to-card');
    final data = (body['data'] as Map?)?.cast<String, dynamic>() ?? const {};
    return (
      enabled: data['enabled'] == true,
      note: (data['note'] ?? '').toString(),
    );
  }

  /// روشن یا خاموش کردن کارت‌به‌کارت.
  Future<({bool enabled, String message})> setCardToCard(bool enabled) async {
    final body = await _client.put('/finance/card-to-card', {
      'enabled': enabled,
    });
    final data = (body['data'] as Map?)?.cast<String, dynamic>() ?? const {};
    return (
      enabled: data['enabled'] == true,
      message: (body['message'] ?? '').toString(),
    );
  }

  /// تست بازیابی تازه‌ترین پشتیبان بدون دست‌زدن به پایگاه زنده.
  Future<BackupRestoreTestResult> restoreTestBackup() async {
    final body = await _client.post('/backups/restore-test', const {});
    final data = (body['data'] as Map?)?.cast<String, dynamic>() ?? const {};
    return BackupRestoreTestResult.fromJson(data);
  }

  // --------------------------------------------------- سفارش‌های تلفنی

  /// فهرست سفارش‌های تلفنی و یادآورهای یک ساعت آینده.
  Future<PhoneOrdersData> phoneOrders({String? status}) async {
    final body = await _client.getCached('/phone-orders', query: {
      if (status != null && status.isNotEmpty) 'status': status,
    });
    final data = (body['data'] as Map?)?.cast<String, dynamic>() ?? const {};
    return PhoneOrdersData.fromJson(data);
  }

  /// اعلام آماده‌شدن سفارش تلفنی (و ارسال پیامک در صورت فعال بودن).
  Future<({PhoneOrderItem order, String message})> markPhoneOrderReady(
      int id) async {
    final body = await _client.post('/phone-orders/$id/ready', const {});
    final data = (body['data'] as Map?)?.cast<String, dynamic>() ?? const {};
    return (
      order: PhoneOrderItem.fromJson(data),
      message: (body['message'] ?? 'سفارش آماده شد.').toString(),
    );
  }

  /// تغییر وضعیت سفارش تلفنی (pending | ready | done | cancelled).
  Future<PhoneOrderItem> updatePhoneOrderStatus(int id, String status) async {
    final body = await _client.patch('/phone-orders/$id', {'status': status});
    final data = (body['data'] as Map?)?.cast<String, dynamic>() ?? const {};
    return PhoneOrderItem.fromJson(data);
  }

  // --------------------------------------------------- مواد اولیه و ورود آرد

  /// فهرست موجودی مواد اولیه و هشدار کمبود.
  Future<MaterialsData> inventoryMaterials() async {
    final body = await _client.getCached('/inventory/materials');
    final data = (body['data'] as Map?)?.cast<String, dynamic>() ?? const {};
    return MaterialsData.fromJson(data);
  }

  /// ثبت سریع ورود آرد به کیسه.
  Future<({double balanceKg, double balanceBags, String message})>
      recordFlourEntry({
    required double bags,
    String? factoryName,
    String? receivedOn,
    String? note,
  }) async {
    final body = await _client.post('/inventory/flour-entry', {
      'bags': bags,
      if (factoryName != null && factoryName.trim().isNotEmpty)
        'factory_name': factoryName.trim(),
      if (receivedOn != null && receivedOn.trim().isNotEmpty)
        'received_on': receivedOn.trim(),
      if (note != null && note.trim().isNotEmpty) 'note': note.trim(),
    });
    final data = (body['data'] as Map?)?.cast<String, dynamic>() ?? const {};
    return (
      balanceKg: (data['balance_kg'] as num?)?.toDouble() ?? 0,
      balanceBags: (data['balance_bags'] as num?)?.toDouble() ?? 0,
      message: (body['message'] ?? 'ورود آرد ثبت شد.').toString(),
    );
  }
}
