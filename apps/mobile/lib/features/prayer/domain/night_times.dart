/// The middle and the last third of a night, and the short spans in which
/// voluntary prayer is not offered. All of it is arithmetic on the day's
/// calculated prayer times.
library;

import 'package:timezone/timezone.dart' as tz;

import 'prayer_schedule.dart';

/// The night from [maghrib] to the next [fajr].
class NightTimes {
  const NightTimes({required this.maghrib, required this.fajr});

  /// The night that begins at [evening]'s Maghrib and ends at [morning]'s
  /// Fajr, the schedule of the following day.
  NightTimes.between(PrayerSchedule evening, PrayerSchedule morning)
    : maghrib = timeOf(evening, PrayerSlot.maghrib),
      fajr = timeOf(morning, PrayerSlot.fajr);

  final tz.TZDateTime maghrib;
  final tz.TZDateTime fajr;

  tz.TZDateTime get middle => maghrib.add(fajr.difference(maghrib) ~/ 2);

  /// Two thirds of the way through the night.
  tz.TZDateTime get lastThird => maghrib.add(fajr.difference(maghrib) * 2 ~/ 3);
}

tz.TZDateTime timeOf(PrayerSchedule schedule, PrayerSlot slot) =>
    schedule.today.firstWhere((event) => event.slot == slot).time;

enum DisapprovedTime { afterSunrise, midday, beforeSunset }

/// How long the sun takes to rise by a spear's length: about twelve minutes,
/// a quarter of an hour to be safe (islamqa.info 48998, from Ibn Uthaymin).
const afterSunriseSpan = Duration(minutes: 15);

/// The sources give no minutes for these two; they are the app's own
/// estimates and the card says so.
const middaySpan = Duration(minutes: 10);
const beforeSunsetSpan = Duration(minutes: 15);

typedef DisapprovedSpan = ({
  DisapprovedTime kind,
  tz.TZDateTime from,
  tz.TZDateTime until,
});

/// The three times of Muslim 831: while the sun rises, while it stands at
/// midday, and while it sets.
List<DisapprovedSpan> disapprovedTimes(PrayerSchedule day) {
  final sunrise = timeOf(day, PrayerSlot.sunrise);
  final dhuhr = timeOf(day, PrayerSlot.dhuhr);
  final maghrib = timeOf(day, PrayerSlot.maghrib);
  return [
    (
      kind: DisapprovedTime.afterSunrise,
      from: sunrise,
      until: sunrise.add(afterSunriseSpan),
    ),
    (
      kind: DisapprovedTime.midday,
      from: dhuhr.subtract(middaySpan),
      until: dhuhr,
    ),
    (
      kind: DisapprovedTime.beforeSunset,
      from: maghrib.subtract(beforeSunsetSpan),
      until: maghrib,
    ),
  ];
}
