import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../prayer/application/prayer_preferences.dart';
import '../../prayer/domain/prayer_schedule.dart';
import '../../reminders/application/reminder_settings_controller.dart';
import '../domain/worship_moment.dart';
import 'worship_location.dart';

final adhkarClockProvider = StreamProvider.autoDispose<DateTime>((ref) async* {
  yield DateTime.now();
  yield* Stream.periodic(const Duration(seconds: 15), (_) => DateTime.now());
});

final currentWorshipMomentProvider = Provider.autoDispose<WorshipMoment?>((
  ref,
) {
  final now = ref.watch(adhkarClockProvider).asData?.value ?? DateTime.now();
  final bedtime = ref.watch(reminderSettingsProvider).bedtimeMinutes;
  final place = ref.watch(prayerPlaceProvider);
  if (place != null) {
    final schedule = PrayerSchedule.calculate(
      place: place,
      now: now,
      hanafi: ref.watch(hanafiAsrProvider),
    );
    return worshipMomentAt(schedule, now, bedtimeMinutes: bedtime);
  }

  // Without a city we can suggest a daily routine, but have no prayer time.
  final minutes = now.hour * 60 + now.minute;
  if (minutes < 5 * 60 || minutes >= bedtime) return WorshipMoment.bedtime;
  if (minutes < 12 * 60) return WorshipMoment.morning;
  // Maghrib is around 17:00–20:00 in the app's markets.
  if (minutes >= 19 * 60) return WorshipMoment.evening;
  return null;
});

/// The prayer whose remembrance to offer now, and the local day it counts
/// for. Without a city the clock gives a rough guess; the reader lets the
/// user pick another prayer.
final lastPrayerProvider =
    Provider.autoDispose<({PrayerSlot slot, DateTime day})>((ref) {
      final now = DateTime.now();
      final place = ref.watch(prayerPlaceProvider);
      if (place != null) {
        return lastPrayerAt(
          PrayerSchedule.calculate(
            place: place,
            now: now,
            hanafi: ref.watch(hanafiAsrProvider),
          ),
          now,
        );
      }
      final today = DateTime(now.year, now.month, now.day);
      return switch (now.hour) {
        < 5 => (
          slot: PrayerSlot.isha,
          day: DateTime(now.year, now.month, now.day - 1),
        ),
        < 12 => (slot: PrayerSlot.fajr, day: today),
        < 15 => (slot: PrayerSlot.dhuhr, day: today),
        < 18 => (slot: PrayerSlot.asr, day: today),
        < 20 => (slot: PrayerSlot.maghrib, day: today),
        _ => (slot: PrayerSlot.isha, day: today),
      };
    });
