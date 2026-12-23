import 'dart:math' as math;

import 'package:intl/intl.dart';

import 'numbers.dart';

const _englishMonths = [
  'Muharram',
  'Safar',
  'Rabi I',
  'Rabi II',
  'Jumada I',
  'Jumada II',
  'Rajab',
  'Shaban',
  'Ramadan',
  'Shawwal',
  'Dhu al-Qadah',
  'Dhu al-Hijjah',
];

const _arabicMonths = [
  'محرم',
  'صفر',
  'ربيع الأول',
  'ربيع الآخر',
  'جمادى الأولى',
  'جمادى الآخرة',
  'رجب',
  'شعبان',
  'رمضان',
  'شوال',
  'ذو القعدة',
  'ذو الحجة',
];

typedef CivilHijri = ({int year, int month, int day});

/// Month lengths of the Umm al-Qura calendar for 1300–1600 AH, as published
/// in ICU's `islamic-umalqura` data. Three hex digits per year; bit 0 is
/// Muharram, and a set bit is a month of 30 days.
/// `hosting/admin/hijri-calendar.php` holds the same table.
const _ummAlQura =
    '5552ab9372b657636cb55aaa95649e95d2ba5b53aab4ba9652e2ad56db5a'
    '752f25e8ad16a56ab56b4da9b92b2564ba9b35a6d95d4da5d4aa95536975'
    '2f46e96d46a953525d4bd9ba3b4b69b2aa554ada5d2da6d9eaae94d2ac56'
    '4aea6d56ad55d4aa9352ba5b53a6b5ea9d52d29a554ad56daea6e4ed1da2'
    'aaa95a2da5b9bb27646c95552ab4dbaba5b4da9d52aa592d26d8ed2daad5'
    'aa5a4b4979372b6975d69d52c9592b25b4db9d55d2da5d4aa9554daad3aa'
    'bd2bc4b89a9552d5adb6a6d4dc9d92aa69562ae56d36ab55aaa94d49d95d'
    '2ba5b55aad55a9a92e26e55dada6d46a5b27a4d4ad56db5a754f49e92d26'
    'a563566b5baab92b2568ba9b55aada5b4da9b52a9a536276575af26d46a9'
    '5552ad4bd9ba574b69b52a9552da5d4daad96b2e95e2ac9692eaad56ad65'
    'd4ad1562bc5b53a6b5db2d64d29a554ad96daea6e8ed1da4d4aa6a2da5b9'
    'b72b686d16554ab95b2ba5b5da9d52ca694e46e95d4daad5aaaa4d49b937'
    '4b6975d6ad52aa594b2ab55bad95d2dc5d92b25555ab55b4ba97a2745593'
    'aab4d69d65d2ba5b4aa954ad15d2dd9da5b45a952d25b8b717656db6aaca'
    'a9652b15b2bb5b6daab94d46a8d52da9d55a755749f13e4aa965566b5baa'
    'b94';

const _firstYear = 1300;
const _lastYear = _firstYear + _ummAlQura.length ~/ 3 - 1;

/// 1 Muharram 1300, the first day the table covers.
final _tableStart = DateTime.utc(1882, 11, 12);

/// Days from [_tableStart] to the first day of each tabulated month, and of
/// the month after the last one.
final List<int> _monthStarts = () {
  final starts = <int>[0];
  for (var year = 0; year < _ummAlQura.length ~/ 3; year++) {
    final bits = int.parse(
      _ummAlQura.substring(year * 3, year * 3 + 3),
      radix: 16,
    );
    for (var month = 0; month < 12; month++) {
      starts.add(starts.last + 29 + (bits >> month & 1));
    }
  }
  return starts;
}();

/// The Hijri date of a civil day in the Umm al-Qura calendar, or in the
/// tabular calendar (civil epoch, 30-year cycle) outside its table.
/// [adjust] moves the calendar by the days the owner set after sighting.
/// Dates determined by local moon sighting can differ from it.
CivilHijri? civilHijri(DateTime date, {int adjust = 0}) {
  final day = DateTime.utc(date.year, date.month, date.day + adjust);
  final since = day.difference(_tableStart).inDays;
  if (since >= 0 && since < _monthStarts.last) {
    var low = 0;
    var high = _monthStarts.length - 1;
    while (high - low > 1) {
      final middle = (low + high) ~/ 2;
      if (_monthStarts[middle] <= since) {
        low = middle;
      } else {
        high = middle;
      }
    }
    return (
      year: _firstYear + low ~/ 12,
      month: low % 12 + 1,
      day: since - _monthStarts[low] + 1,
    );
  }
  final elapsed = day.difference(DateTime.utc(622, 7, 19)).inDays;
  if (elapsed < 0) return null;
  final year = (30 * elapsed + 10646) ~/ 10631;
  final dayOfYear = elapsed - ((year - 1) * 354 + (3 + 11 * year) ~/ 30);
  final monthIndex = math.min(11, 2 * dayOfYear ~/ 59);
  final dayOfMonth = dayOfYear - (59 * monthIndex + 1) ~/ 2 + 1;
  return (year: year, month: monthIndex + 1, day: dayOfMonth);
}

/// The Gregorian day (UTC midnight) of a day of [civilHijri]'s calendar.
DateTime civilHijriDay(int year, int month, int day) =>
    year >= _firstYear && year <= _lastYear
    ? _tableStart.add(
        Duration(
          days: _monthStarts[(year - _firstYear) * 12 + month - 1] + day - 1,
        ),
      )
    : DateTime.utc(
        622,
        7,
        19 +
            (year - 1) * 354 +
            (3 + 11 * year) ~/ 30 +
            (59 * (month - 1) + 1) ~/ 2 +
            day -
            1,
      );

/// [adjust] moves the calendar by the days the owner set after sighting.
String? civilHijriDate(DateTime date, String language, {int adjust = 0}) {
  final hijri = civilHijri(date, adjust: adjust);
  if (hijri == null) return null;
  final (:year, :month, day: dayOfMonth) = hijri;
  final monthIndex = month - 1;
  final numbers = NumberFormat('0', numberLocale(language));
  final name = (language == 'ar' ? _arabicMonths : _englishMonths)[monthIndex];
  final era = language == 'ar' ? 'هـ' : 'AH';
  return '${numbers.format(dayOfMonth)} $name ${numbers.format(year)} $era';
}

/// The Hijri month and year of [date], such as «رجب ١٤٤٨ هـ».
String civilHijriMonth(DateTime date, String language, {int adjust = 0}) {
  final (:year, :month, day: _) = civilHijri(date, adjust: adjust)!;
  final number = NumberFormat('0', numberLocale(language)).format(year);
  return language == 'ar'
      ? '${_arabicMonths[month - 1]} $number هـ'
      : '${_englishMonths[month - 1]} $number AH';
}
