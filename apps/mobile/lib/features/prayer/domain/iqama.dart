import 'dart:convert';

import 'prayer_schedule.dart';

/// The five prayers that have an iqama.
const iqamaPrayers = [
  PrayerSlot.fajr,
  PrayerSlot.dhuhr,
  PrayerSlot.asr,
  PrayerSlot.maghrib,
  PrayerSlot.isha,
];

/// Largest gap between the adhan and the iqama the settings accept.
const maxIqamaMinutes = 60;

/// Minutes between the adhan and the iqama of each prayer.
class IqamaOffsets {
  const IqamaOffsets(this.minutes);

  /// The usual gaps in the country's mosques. The user can change each one.
  factory IqamaOffsets.forCountry(String country) => switch (country) {
    'AE' => const IqamaOffsets({
      PrayerSlot.fajr: 25,
      PrayerSlot.dhuhr: 20,
      PrayerSlot.asr: 20,
      PrayerSlot.maghrib: 10,
      PrayerSlot.isha: 20,
    }),
    _ => const IqamaOffsets({
      PrayerSlot.fajr: 20,
      PrayerSlot.dhuhr: 15,
      PrayerSlot.asr: 15,
      PrayerSlot.maghrib: 10,
      PrayerSlot.isha: 15,
    }),
  };

  final Map<PrayerSlot, int> minutes;

  int of(PrayerSlot slot) => minutes[slot] ?? 0;

  /// [overrides] replace the country defaults, slot by slot.
  IqamaOffsets merge(Map<PrayerSlot, int> overrides) =>
      IqamaOffsets({...minutes, ...overrides});

  @override
  bool operator ==(Object other) =>
      other is IqamaOffsets &&
      iqamaPrayers.every((slot) => other.of(slot) == of(slot));

  @override
  int get hashCode => Object.hashAll(iqamaPrayers.map(of));

  @override
  String toString() => iqamaPrayers.map(of).join(',');
}

/// Reads saved per-prayer overrides; anything invalid is ignored.
Map<PrayerSlot, int> decodeIqamaOverrides(String? raw) {
  if (raw == null) return const {};
  try {
    final data = jsonDecode(raw);
    if (data is! Map) return const {};
    return {
      for (final slot in iqamaPrayers)
        if (data[slot.name] case final int value
            when value >= 0 && value <= maxIqamaMinutes)
          slot: value,
    };
  } on Object {
    return const {};
  }
}

String encodeIqamaOverrides(Map<PrayerSlot, int> overrides) => jsonEncode({
  for (final entry in overrides.entries) entry.key.name: entry.value,
});

/// When the iqama of [event] is, or null when it has none: sunrise, a gap
/// of zero, and Friday's Dhuhr, which is the Jumu'ah with its sermon.
DateTime? iqamaTime(PrayerEvent event, IqamaOffsets offsets) {
  if (!iqamaPrayers.contains(event.slot)) return null;
  if (event.slot == PrayerSlot.dhuhr && event.time.weekday == DateTime.friday) {
    return null;
  }
  final minutes = offsets.of(event.slot);
  if (minutes <= 0) return null;
  return event.time.add(Duration(minutes: minutes));
}

/// The prayer whose adhan has been called and whose iqama is still to come
/// at [now], with the iqama time; null outside that window.
({PrayerEvent event, DateTime iqama})? pendingIqama(
  PrayerSchedule schedule,
  DateTime now,
  IqamaOffsets offsets,
) {
  for (final event in schedule.today) {
    final iqama = iqamaTime(event, offsets);
    if (iqama != null && !now.isBefore(event.time) && now.isBefore(iqama)) {
      return (event: event, iqama: iqama);
    }
  }
  return null;
}
