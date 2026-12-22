import 'package:timezone/timezone.dart' as tz;

import '../../../core/localization/civil_hijri_date.dart';
import 'prayer_schedule.dart';

/// The days (UTC midnights) of the Gregorian or Hijri month [offset] months
/// from the one [today] falls in. [hijriAdjust] is the owner's day
/// correction of the Hijri calendar.
List<DateTime> monthDays(
  DateTime today, {
  required bool hijri,
  int offset = 0,
  int hijriAdjust = 0,
}) {
  final DateTime first;
  final DateTime next;
  final date = hijri ? civilHijri(today, adjust: hijriAdjust) : null;
  if (date != null) {
    DateTime start(int offset) {
      final index = date.year * 12 + date.month - 1 + offset;
      return civilHijriDay(
        index ~/ 12,
        index % 12 + 1,
        1,
      ).subtract(Duration(days: hijriAdjust));
    }

    first = start(offset);
    next = start(offset + 1);
  } else {
    first = DateTime.utc(today.year, today.month + offset);
    next = DateTime.utc(today.year, today.month + offset + 1);
  }
  return [for (var day = first; day.isBefore(next); day = day.add(_day)) day];
}

const _day = Duration(days: 1);

/// The prayer times of each of [days] at [place].
List<PrayerSchedule> monthTimes(
  List<DateTime> days, {
  required PrayerPlace place,
  required bool hanafi,
}) {
  final zone = PrayerSchedule.zone(place.timeZone) ?? tz.UTC;
  return [
    for (final day in days)
      PrayerSchedule.calculate(
        place: place,
        // Noon at the place itself, so the day is right in every zone.
        now: tz.TZDateTime(zone, day.year, day.month, day.day, 12),
        hanafi: hanafi,
      ),
  ];
}
