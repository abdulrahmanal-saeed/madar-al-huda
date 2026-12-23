/// Which voluntary acts belong to this time of the day. The texts are the
/// dashboard's merits; an act whose merit is not published is not shown.
library;

import '../../prayer/domain/night_times.dart';
import '../../prayer/domain/prayer_schedule.dart';
import '../../reminders/domain/reminder_plan.dart';
import '../../reminders/domain/reminder_settings.dart';
import '../../worship/domain/worship_moment.dart';
import 'worship_log.dart';

/// [merit] is the id of the published text; [sunnah] what «done» writes in
/// the log. [fast] is the day to fast when the hint is a voluntary fast.
typedef SunnahHint = ({String merit, Sunnah? sunnah, DateTime? fast});

const _everyFast = ReminderSettings(
  fastMonThu: true,
  fastWhiteDays: true,
  fastOccasions: true,
);

/// The fitting acts at [now], the most fitting first. [yesterday] is the
/// schedule of the day before, whose Maghrib began the night.
List<SunnahHint> sunnahsNow({
  required PrayerSchedule schedule,
  required PrayerSchedule yesterday,
  required DateTime now,
  int hijriAdjust = 0,
}) {
  DateTime at(PrayerSlot slot) => timeOf(schedule, slot);
  bool between(DateTime from, DateTime until) =>
      !now.isBefore(from) && now.isBefore(until);
  SunnahHint act(String merit, Sunnah sunnah) =>
      (merit: merit, sunnah: sunnah, fast: null);

  final fajr = at(PrayerSlot.fajr);
  final asr = at(PrayerSlot.asr);
  final maghrib = at(PrayerSlot.maghrib);
  final isha = at(PrayerSlot.isha);
  final beforeFajr = now.isBefore(fajr);
  final nights = NightTimes.between(yesterday, schedule);
  final day = DateTime(fajr.year, fajr.month, fajr.day);

  // The fast that is worth an intention tonight.
  final fastDay = beforeFajr ? day : DateTime(day.year, day.month, day.day + 1);
  final fast = beforeFajr || !now.isBefore(asr)
      ? fastingDayOn(fastDay, _everyFast, hijriAdjust: hijriAdjust)
      : null;

  return [
    if (beforeFajr && !now.isBefore(nights.lastThird))
      act('sunnah-night-prayer', Sunnah.nightPrayer),
    if (between(fajr, at(PrayerSlot.sunrise)))
      act('sunnah-fajr-rawatib', Sunnah.fajrRawatib),
    if (between(
      at(PrayerSlot.sunrise).add(afterSunriseSpan),
      at(PrayerSlot.dhuhr).subtract(middaySpan),
    ))
      act('sunnah-duha', Sunnah.duha),
    if (day.weekday == DateTime.friday && between(fajr, maghrib))
      act('sunnah-kahf', Sunnah.kahf),
    // Friday's prayer has its own sunnah, so the Dhuhr one is left out.
    if (day.weekday != DateTime.friday && between(at(PrayerSlot.dhuhr), asr))
      act('sunnah-rawatib', Sunnah.dhuhrRawatib),
    if (between(maghrib, isha)) act('sunnah-rawatib', Sunnah.maghribRawatib),
    if (!now.isBefore(isha)) act('sunnah-rawatib', Sunnah.ishaRawatib),
    if (beforeFajr || !now.isBefore(isha)) act('sunnah-witr', Sunnah.witr),
    if (fast != null)
      (
        merit: switch (fast) {
          FastingDay.arafah => 'sunnah-fast-arafah',
          FastingDay.tasua || FastingDay.ashura => 'sunnah-fast-ashura',
          FastingDay.whiteDay => 'sunnah-fast-white-days',
          FastingDay.monday ||
          FastingDay.thursday => 'sunnah-fast-monday-thursday',
        },
        sunnah: null,
        fast: fastDay,
      ),
    if (day.weekday == DateTime.friday && between(fajr, maghrib))
      (merit: 'salawat-on-friday', sunnah: null, fast: null),
    if (beforeFajr || !now.isBefore(isha))
      (merit: 'last-verses-at-night', sunnah: null, fast: null),
  ];
}

/// The day a prayer or sunnah of [now] is noted on: until Fajr the night
/// still belongs to the day before.
DateTime logDayAt(PrayerSchedule schedule, DateTime now) =>
    lastPrayerAt(schedule, now).day;
