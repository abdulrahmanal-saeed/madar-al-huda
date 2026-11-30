import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/prayer/domain/iqama.dart';
import 'package:madar_al_huda/features/prayer/domain/prayer_schedule.dart';
import 'package:madar_al_huda/features/qibla/domain/qibla_bearing.dart';

import '../../helpers/places.dart';

void main() {
  PrayerSchedule dubai(DateTime utc) => PrayerSchedule.calculate(
    place: placeOf(ManualCity.dubai),
    now: utc,
    hanafi: false,
  );
  // Monday 23 November 2026, noon in Dubai.
  final monday = dubai(DateTime.utc(2026, 11, 23, 8));
  PrayerEvent event(PrayerSchedule s, PrayerSlot slot) =>
      s.today.firstWhere((e) => e.slot == slot);

  test('defaults follow the country', () {
    final uae = IqamaOffsets.forCountry('AE');
    final egypt = IqamaOffsets.forCountry('EG');
    expect(iqamaPrayers.map(uae.of), [25, 20, 20, 10, 20]);
    expect(iqamaPrayers.map(egypt.of), [20, 15, 15, 10, 15]);
    // Anywhere else uses the general defaults.
    expect(IqamaOffsets.forCountry('FR'), egypt);
  });

  test('user changes override single prayers only', () {
    final offsets = IqamaOffsets.forCountry('AE').merge({PrayerSlot.isha: 30});
    expect(offsets.of(PrayerSlot.isha), 30);
    expect(offsets.of(PrayerSlot.fajr), 25);
  });

  test('saved overrides survive a round trip and reject bad values', () {
    final raw = encodeIqamaOverrides({
      PrayerSlot.fajr: 30,
      PrayerSlot.maghrib: 0,
    });
    expect(decodeIqamaOverrides(raw), {
      PrayerSlot.fajr: 30,
      PrayerSlot.maghrib: 0,
    });
    expect(decodeIqamaOverrides('{"fajr": 500, "asr": "x", "isha": 12}'), {
      PrayerSlot.isha: 12,
    });
    expect(decodeIqamaOverrides('not json'), isEmpty);
    expect(decodeIqamaOverrides(null), isEmpty);
  });

  test('iqama time is the adhan plus the gap; none for sunrise or zero', () {
    final offsets = IqamaOffsets.forCountry('AE');
    final asr = event(monday, PrayerSlot.asr);
    expect(iqamaTime(asr, offsets), asr.time.add(const Duration(minutes: 20)));
    expect(iqamaTime(event(monday, PrayerSlot.sunrise), offsets), isNull);
    expect(iqamaTime(asr, offsets.merge({PrayerSlot.asr: 0})), isNull);
  });

  test('Friday Dhuhr has no iqama countdown, other Friday prayers do', () {
    final friday = dubai(DateTime.utc(2026, 11, 27, 8));
    final offsets = IqamaOffsets.forCountry('AE');
    expect(iqamaTime(event(friday, PrayerSlot.dhuhr), offsets), isNull);
    expect(iqamaTime(event(friday, PrayerSlot.asr), offsets), isNotNull);
  });

  test('the pending iqama runs from the adhan until the iqama', () {
    final offsets = IqamaOffsets.forCountry('AE');
    final asr = event(monday, PrayerSlot.asr);
    expect(
      pendingIqama(
        monday,
        asr.time.subtract(const Duration(minutes: 1)),
        offsets,
      ),
      isNull,
    );
    final during = pendingIqama(
      monday,
      asr.time.add(const Duration(minutes: 5)),
      offsets,
    );
    expect(during?.event.slot, PrayerSlot.asr);
    expect(during?.iqama, asr.time.add(const Duration(minutes: 20)));
    expect(
      pendingIqama(monday, asr.time.add(const Duration(minutes: 20)), offsets),
      isNull,
    );
  });
}
