import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/content/app_settings.dart';
import '../../../core/storage/key_value_store.dart';
import '../../../core/storage/storage_providers.dart';
import '../../prayer/application/prayer_preferences.dart';
import '../../prayer/domain/prayer_schedule.dart';
import '../../worship/application/worship_location.dart';
import '../domain/journey_calendar.dart';

/// The learner's corrections to Hijri month dates for journeys, such as
/// Ramadan starting a day later where they live. Only dates are kept, never
/// anything about the learner's worship.
const journeyCalendarStorageKey = 'journeys.calendar.v1';

class JourneyCalendarStore {
  const JourneyCalendarStore(this._store);

  final KeyValueStore _store;

  JourneyCalendar read() {
    final raw = _store.getString(journeyCalendarStorageKey);
    if (raw == null) return const JourneyCalendar();
    try {
      return JourneyCalendar.parse(jsonDecode(raw));
    } on FormatException {
      return const JourneyCalendar();
    }
  }

  Future<void> write(JourneyCalendar calendar) => calendar.corrections.isEmpty
      ? _store.remove(journeyCalendarStorageKey)
      : _store.setString(
          journeyCalendarStorageKey,
          jsonEncode(calendar.toJson()),
        );
}

final journeyCalendarStoreProvider = Provider<JourneyCalendarStore>(
  (ref) => JourneyCalendarStore(ref.watch(keyValueStoreProvider)),
);

class JourneyCalendarNotifier extends Notifier<JourneyCalendar> {
  @override
  JourneyCalendar build() {
    final start = ref.watch(appSettingsProvider).ramadan.start;
    return ref
        .watch(journeyCalendarStoreProvider)
        .read()
        .withAnnounced(JourneyCalendar.announcedRamadan(start));
  }

  /// Moves the start of [month] in [hijriYear] by one day either way, or
  /// records how many days it had.
  Future<void> correct(
    int hijriYear,
    int month,
    JourneyMonthCorrection correction,
  ) async {
    final next = state.correct(hijriYear, month, correction);
    state = next;
    await ref.read(journeyCalendarStoreProvider).write(next);
  }
}

final journeyCalendarProvider =
    NotifierProvider<JourneyCalendarNotifier, JourneyCalendar>(
      JourneyCalendarNotifier.new,
    );

/// Sunset on a civil day at the learner's prayer place, or null when no
/// place is set. Journeys use it for sessions that open at Maghrib.
final journeyMaghribProvider = Provider<DateTime? Function(DateTime day)>((
  ref,
) {
  final place = ref.watch(prayerPlaceProvider);
  if (place == null) return (_) => null;
  final hanafi = ref.watch(hanafiAsrProvider);
  return (day) {
    try {
      return PrayerSchedule.calculate(
        place: place,
        now: DateTime.utc(day.year, day.month, day.day, 9),
        hanafi: hanafi,
      ).today.firstWhere((event) => event.slot == PrayerSlot.maghrib).time;
    } on Object {
      return null;
    }
  };
});
