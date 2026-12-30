import 'package:flutter/services.dart';
import 'package:intl/intl.dart';
import 'package:shamsi_date/shamsi_date.dart';

/// Persian and Arabic digits rewritten as Latin ones.
///
/// Anything that has to be compared, parsed, or sent has to go through
/// here first. A string that is half Persian and half Latin still parses —
/// the server is forgiving — but it will never compare equal to anything,
/// and comparing is most of what dates get used for.
String latinDigits(String value) {
  const persian = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];
  const arabic = ['٠', '١', '٢', '٣', '٤', '٥', '٦', '٧', '٨', '٩'];

  var result = value;

  for (var i = 0; i < persian.length; i++) {
    result = result.replaceAll(persian[i], '$i').replaceAll(arabic[i], '$i');
  }

  return result;
}

/// Every date shown in the app goes through here, so the UI is Jalali
/// end-to-end even though the API stores Gregorian timestamps.
/// آرد همه‌جا فقط به کیسه: «13 کیسه»، «46.5 کیسه» — بی‌صفر اضافه.
String flourBags(double bags) {
  if (bags == bags.roundToDouble()) return '${bags.toStringAsFixed(0)} کیسه';

  var text = bags.toStringAsFixed(2);
  while (text.endsWith('0')) {
    text = text.substring(0, text.length - 1);
  }

  return '$text کیسه';
}

/// Latin digits rewritten as Persian ones, for text that is only read.
String persianDigits(String value) {
  const persian = ['۰', '۱', '۲', '۳', '۴', '۵', '۶', '۷', '۸', '۹'];

  return value.replaceAllMapped(
      RegExp(r'[0-9]'), (m) => persian[int.parse(m.group(0)!)]);
}

/// عدد نمایشی فارسی با جداکنندهٔ هزارگان: «۳٬۱۴۲» و «۱٬۰۴۹٫۵».
String faNumber(num value, {int decimals = 0}) {
  final fixed = value.abs().toStringAsFixed(decimals);
  final parts = fixed.split('.');
  final digits = parts[0];
  final buf = StringBuffer();
  for (var i = 0; i < digits.length; i++) {
    if (i > 0 && (digits.length - i) % 3 == 0) buf.write('٬');
    buf.write(digits[i]);
  }
  final fraction = parts.length > 1 ? '٫${parts[1]}' : '';
  return persianDigits('${value < 0 ? '−' : ''}$buf$fraction');
}

/// «مدت کار»: «۸ ساعت و ۱۵ دقیقه»، «۸ ساعت»، «۴۵ دقیقه».
String workedDuration(int minutes) {
  final safe = minutes < 0 ? 0 : minutes;
  final hours = safe ~/ 60;
  final rest = safe % 60;
  final parts = <String>[
    if (hours > 0) '$hours ساعت',
    if (rest > 0 || hours == 0) '$rest دقیقه',
  ];

  return persianDigits(parts.join(' و '));
}

class JalaliFormat {
  const JalaliFormat._();

  static const _monthNames = [
    'فروردین',
    'اردیبهشت',
    'خرداد',
    'تیر',
    'مرداد',
    'شهریور',
    'مهر',
    'آبان',
    'آذر',
    'دی',
    'بهمن',
    'اسفند',
  ];

  static const _weekDayNames = [
    'شنبه',
    'یک‌شنبه',
    'دوشنبه',
    'سه‌شنبه',
    'چهارشنبه',
    'پنج‌شنبه',
    'جمعه',
  ];

  /// ۱۴۰۵/۰۵/۰۳
  static String date(DateTime? value) {
    if (value == null) return '—';

    final j = Jalali.fromDateTime(value.toLocal());

    return '${j.year}/${_two(j.month)}/${_two(j.day)}';
  }

  /// ۱۴۰۵/۰۵/۰۳ — ۰۸:۳۰
  static String dateTime(DateTime? value) {
    if (value == null) return '—';

    return '${date(value)} — ${time(value)}';
  }

  /// ۰۸:۳۰
  static String time(DateTime? value) {
    if (value == null) return '—';

    final local = value.toLocal();

    return '${_two(local.hour)}:${_two(local.minute)}';
  }

  /// ۰۵/۰۳ — compact, for chart axes and list subtitles.
  static String shortDate(DateTime? value) {
    if (value == null) return '—';

    final j = Jalali.fromDateTime(value.toLocal());

    return '${_two(j.month)}/${_two(j.day)}';
  }

  /// شنبه ۳ مرداد ۱۴۰۵
  static String longDate(DateTime? value) {
    if (value == null) return '—';

    final j = Jalali.fromDateTime(value.toLocal());

    return '${_weekDayNames[j.weekDay - 1]} ${j.day} ${_monthNames[j.month - 1]} ${j.year}';
  }

  /// مرداد ۱۴۰۵
  static String monthLabel(DateTime? value) {
    if (value == null) return '—';

    final j = Jalali.fromDateTime(value.toLocal());

    return '${_monthNames[j.month - 1]} ${j.year}';
  }

  /// Turns "1405/05/03" into a DateTime, for sending dates back to the API.
  static DateTime? parse(String? jalaliDate) {
    if (jalaliDate == null || jalaliDate.trim().isEmpty) return null;

    final parts = _toLatinDigits(jalaliDate.trim())
        .replaceAll('-', '/')
        .replaceAll('.', '/')
        .split('/');

    if (parts.length != 3) return null;

    final year = int.tryParse(parts[0]);
    final month = int.tryParse(parts[1]);
    final day = int.tryParse(parts[2]);

    if (year == null || month == null || day == null) return null;
    if (month < 1 || month > 12 || day < 1 || day > 31) return null;

    try {
      return Jalali(year, month, day).toDateTime();
    } catch (_) {
      // Rejects impossible dates such as 1405/12/31 in a common year.
      return null;
    }
  }

  /// The API accepts Jalali strings for date filters and entry dates.
  static String toApi(DateTime value) => date(value);

  static String _two(int n) => n.toString().padLeft(2, '0');

  static String _toLatinDigits(String value) => latinDigits(value);
}

/// Currency unit the bakery displays amounts in. Amounts are always stored
/// and sent to the API in Toman.
enum Currency {
  toman('toman', 'تومان', 1),
  rial('rial', 'ریال', 10);

  const Currency(this.apiValue, this.label, this.multiplier);

  final String apiValue;
  final String label;

  /// How many display units one stored Toman is worth.
  final int multiplier;

  static Currency fromApi(String? value) => Currency.values.firstWhere(
        (c) => c.apiValue == value,
        orElse: () => Currency.toman,
      );

  /// تشخیص واحد پول از متن فارسی نمایش‌داده‌شده (مثلاً «ریال» یا «تومان»).
  static Currency fromLabel(String? text, {Currency fallback = Currency.rial}) {
    if (text == null || text.isEmpty) return fallback;
    if (text.contains('تومان')) return Currency.toman;
    if (text.contains('ریال')) return Currency.rial;
    return fallback;
  }
}

class MoneyFormat {
  const MoneyFormat._();

  static final _grouped = NumberFormat.decimalPattern('en');

  /// The shop writes money the way its ledgers do — 100/000/000, not
  /// 100,000,000. A comma reads as a decimal point to anyone used to those
  /// books, which is the wrong thing to be unsure about on a sum of money.
  /// Persian comma, matching Money::GROUP_SEPARATOR on the server. The
  /// phone and the panel must group a figure the same way or the same
  /// wage reads as two different numbers on two screens.
  static const groupSeparator = '،';

  static String _group(num value) =>
      _grouped.format(value).replaceAll(',', groupSeparator);

  /// "100،000،000 ریال" — grouped, with the configured unit appended.
  static String format(num? toman, {Currency currency = Currency.toman}) {
    final amount = (toman ?? 0) * currency.multiplier;

    return '${_group(amount)} ${currency.label}';
  }

  /// Grouped digits with no unit, for use inside text fields.
  static String plain(num? toman, {Currency currency = Currency.toman}) {
    return _group((toman ?? 0) * currency.multiplier);
  }

  /// Converts a figure the user typed in the display unit back to Toman.
  static double toToman(num amount, {Currency currency = Currency.toman}) {
    return amount / currency.multiplier;
  }

  /// Reads a figure out of a field that [GroupedAmountInputFormatter] has been
  /// grouping as the user typed.
  ///
  /// Separators and Persian digits both have to go: the phones run a Persian
  /// keyboard, so an amount can arrive as "۱٬۲۶۰٬۰۰۰" and `double.tryParse`
  /// would call that null and reject a perfectly good entry.
  static double? parseInput(String? typed) {
    if (typed == null) return null;

    // The current separator first, then every one this app has used
    // before it, so a figure typed from an older screenshot or pasted out
    // of an older build still reads. Written from the constant rather
    // than repeated as a literal: when the separator moved from '/' to
    // '،' this line was not updated, and the app could format a figure it
    // could not then read back.
    final bare = _toLatinDigits(typed)
        .replaceAll(groupSeparator, '')
        .replaceAll(RegExp(r'[/,٬\s]'), '');

    return bare.isEmpty ? null : double.tryParse(bare);
  }

  static String _toLatinDigits(String value) => latinDigits(value);
}

/// Groups an amount into threes while it is being typed.
///
/// In Rial the figures run an extra digit longer than the Toman ones the
/// shop is used to, and an unbroken "12600000" is read wrong often enough
/// that entries were being saved off by a factor of ten. Grouping as they
/// type gives the eye something to count.
///
/// The decimal tail is left alone — only the whole part is grouped — and the
/// caret is kept the same distance from the end of the text, so inserting a
/// separator does not throw the cursor back to the start.
class GroupedAmountInputFormatter extends TextInputFormatter {
  const GroupedAmountInputFormatter();

  @override
  TextEditingValue formatEditUpdate(
    TextEditingValue oldValue,
    TextEditingValue newValue,
  ) {
    final bare = MoneyFormat._toLatinDigits(newValue.text)
        .replaceAll(RegExp(r'[^0-9.]'), '');

    if (bare.isEmpty) return newValue.copyWith(text: '');

    final dot = bare.indexOf('.');
    final whole = dot == -1 ? bare : bare.substring(0, dot);
    // Everything after a second dot is dropped; "1.2.3" is not a number.
    final fraction =
        dot == -1 ? null : bare.substring(dot + 1).replaceAll('.', '');

    final digits = int.tryParse(whole);
    final text =
        StringBuffer(digits == null ? whole : MoneyFormat._group(digits));
    if (fraction != null) text.write('.$fraction');

    final formatted = text.toString();
    final fromEnd = newValue.text.length - newValue.selection.baseOffset;
    final offset = (formatted.length - fromEnd).clamp(0, formatted.length);

    return TextEditingValue(
      text: formatted,
      selection: TextSelection.collapsed(offset: offset),
    );
  }
}

/// Every character that is part of a number rather than part of its unit.
///
/// Two screens pull the shop's currency out of a formatted figure by
/// deleting the number from it, and both listed the separators they had
/// happened to see: ASCII digits, ASCII comma, the Persian thousands mark.
/// The Arabic comma «،» was not among them, so when the server grouped
/// with that one it survived the deletion and was shown as part of the
/// unit — «۴۲٬۱۹۴٬۵۰۰ ،ریال», with a comma leaning against the word, on
/// the owner's finance screen.
///
/// So the set is named once and covers the digits and separators actually
/// in use in Persian text, rather than the ones one sample happened to
/// contain: Latin, Persian and Arabic-Indic digits, all three thousands
/// marks, both decimal marks, and both minus signs.
const digitsAndSeparators = r'[\d۰-۹٠-٩,٬،.٫\-−\s]';
