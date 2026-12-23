import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/prayer/domain/prayer_schedule.dart';
import 'package:madar_al_huda/features/qibla/domain/qibla_bearing.dart';
import 'package:madar_al_huda/features/worship/domain/worship_moment.dart';

import '../../helpers/places.dart';

void main() {
  // Noon in Dubai on 23 November 2026.
  final schedule = PrayerSchedule.calculate(
    place: placeOf(ManualCity.dubai),
    now: DateTime.utc(2026, 11, 23, 8),
    hanafi: false,
  );
  DateTime at(PrayerSlot slot, [Duration offset = Duration.zero]) =>
      schedule.today.firstWhere((e) => e.slot == slot).time.add(offset);
  WorshipMoment? moment(DateTime now, {int? bedtime}) => worshipMomentAt(
    schedule,
    now,
    bedtimeMinutes: bedtime ?? defaultBedtimeMinutes,
  );

  test('right after each prayer suggests the after-prayer remembrance', () {
    for (final slot in [
      PrayerSlot.fajr,
      PrayerSlot.dhuhr,
      PrayerSlot.asr,
      PrayerSlot.maghrib,
      PrayerSlot.isha,
    ]) {
      expect(
        moment(at(slot, const Duration(minutes: 5))),
        WorshipMoment.afterPrayer,
        reason: '$slot',
      );
    }
  });

  test('morning runs from after Fajr until Dhuhr', () {
    expect(
      moment(at(PrayerSlot.fajr, const Duration(minutes: 45))),
      WorshipMoment.morning,
    );
    expect(
      moment(at(PrayerSlot.dhuhr, const Duration(minutes: -1))),
      WorshipMoment.morning,
    );
  });

  test('Isha and Fajr suggestions change at fifteen minutes', () {
    const before = Duration(minutes: 14, seconds: 59);
    const boundary = Duration(minutes: 15);
    expect(moment(at(PrayerSlot.isha, before)), WorshipMoment.afterPrayer);
    expect(moment(at(PrayerSlot.isha, boundary)), WorshipMoment.evening);
    expect(moment(at(PrayerSlot.fajr, before)), WorshipMoment.afterPrayer);
    expect(moment(at(PrayerSlot.fajr, boundary)), WorshipMoment.morning);
  });

  test('nothing is suggested between Dhuhr and Maghrib', () {
    expect(moment(at(PrayerSlot.dhuhr, const Duration(hours: 1))), isNull);
    expect(moment(at(PrayerSlot.asr, const Duration(minutes: 45))), isNull);
    expect(moment(at(PrayerSlot.maghrib, const Duration(minutes: -1))), isNull);
  });

  test('evening runs from after Maghrib until bedtime, around Isha', () {
    for (final (slot, offset) in [
      (PrayerSlot.maghrib, const Duration(minutes: 15)),
      (PrayerSlot.isha, const Duration(minutes: -1)),
      (PrayerSlot.isha, const Duration(minutes: 45)),
    ]) {
      expect(moment(at(slot, offset)), WorshipMoment.evening);
    }
    expect(
      moment(at(PrayerSlot.isha, const Duration(minutes: 5))),
      WorshipMoment.afterPrayer,
    );
  });

  test('the last prayer is the one whose time began last', () {
    final today = DateTime(2026, 11, 23);
    for (final (slot, offset, expected, day) in [
      (PrayerSlot.fajr, -1, PrayerSlot.isha, DateTime(2026, 11, 22)),
      (PrayerSlot.fajr, 0, PrayerSlot.fajr, today),
      (PrayerSlot.sunrise, 5, PrayerSlot.fajr, today),
      (PrayerSlot.dhuhr, 1, PrayerSlot.dhuhr, today),
      (PrayerSlot.maghrib, -1, PrayerSlot.asr, today),
      (PrayerSlot.isha, 90, PrayerSlot.isha, today),
    ]) {
      expect(lastPrayerAt(schedule, at(slot, Duration(minutes: offset))), (
        slot: expected,
        day: day,
      ));
    }
  });

  test('bedtime starts at the chosen time and lasts until Fajr', () {
    final bedtime = bedtimeFor(schedule, defaultBedtimeMinutes);
    expect(bedtime.hour, 22);
    expect(bedtime.minute, 30);
    expect(moment(bedtime), WorshipMoment.bedtime);
    expect(
      moment(at(PrayerSlot.fajr, const Duration(minutes: -10))),
      WorshipMoment.bedtime,
    );
  });

  test('the evening reminder is 15 minutes after Maghrib', () {
    expect(
      eveningReminderFor(schedule),
      at(PrayerSlot.maghrib, const Duration(minutes: 15)),
    );
  });

  test('an early bedtime never starts before an hour after Isha', () {
    final bedtime = bedtimeFor(schedule, 19 * 60);
    expect(bedtime, at(PrayerSlot.isha, const Duration(hours: 1)));
  });
}
