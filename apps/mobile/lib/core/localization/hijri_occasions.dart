import '../content/library_defaults.dart';
import 'civil_hijri_date.dart';

/// The occasions the calendar shows. Their Hijri month and day are fixed;
/// the owner can hide one or give a year's date after moon sighting. They
/// have nothing to do with the look of the app or with reminders.
enum HijriOccasion {
  newYear('islamic-new-year', 1, 1, 'رأس السنة الهجرية', 'Islamic New Year'),
  ashura('ashura', 1, 10, 'يوم عاشوراء', 'Day of Ashura'),
  ramadan('ramadan-start', 9, 1, 'أول رمضان', 'First of Ramadan'),
  eidFitr('eid-al-fitr', 10, 1, 'عيد الفطر', 'Eid al-Fitr'),
  dhulHijjah(
    'dhul-hijjah-start',
    12,
    1,
    'أول ذي الحجة',
    'First of Dhu al-Hijjah',
  ),
  arafah('arafah', 12, 9, 'يوم عرفة', 'Day of Arafah'),
  eidAdha('eid-al-adha', 12, 10, 'عيد الأضحى', 'Eid al-Adha');

  const HijriOccasion(this.id, this.month, this.day, this.ar, this.en);
  final String id;
  final int month;
  final int day;
  final String ar;
  final String en;

  String name(String language) => language == 'ar' ? ar : en;
}

typedef OccasionDate = ({
  HijriOccasion occasion,
  int hijriYear,

  /// A UTC midnight.
  DateTime date,

  /// Given by the owner after sighting, not calculated.
  bool sighted,
});

/// The occasions from [today] on, for a little over a year, soonest first.
List<OccasionDate> upcomingOccasions(CalendarRules rules, DateTime today) {
  final from = DateTime.utc(today.year, today.month, today.day);
  final year = civilHijri(from)?.year;
  if (year == null) return const [];
  return [
      for (final occasion in HijriOccasion.values)
        if (!rules.hidden.contains(occasion.id))
          for (final y in [year, year + 1])
            (
              occasion: occasion,
              hijriYear: y,
              date:
                  rules.dates['${occasion.id}/$y'] ??
                  civilHijriDay(
                    y,
                    occasion.month,
                    occasion.day,
                  ).subtract(Duration(days: rules.adjust)),
              sighted: rules.dates.containsKey('${occasion.id}/$y'),
            ),
    ].where((row) {
      final days = row.date.difference(from).inDays;
      return days >= 0 && days <= 400;
    }).toList()
    ..sort((a, b) => a.date.compareTo(b.date));
}
