import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/civil_hijri_date.dart';
import 'package:madar_al_huda/features/prayer/domain/night_times.dart';
import 'package:madar_al_huda/features/prayer/domain/prayer_month.dart';
import 'package:madar_al_huda/features/prayer/domain/prayer_schedule.dart';
import 'package:madar_al_huda/features/qibla/domain/qibla_bearing.dart';
import 'package:timezone/timezone.dart' as tz;

import '../../helpers/places.dart';

void main() {
  test('the middle and the last third of the night', () {
    // The night two other apps show as 11:37 and 1:37.
    final night = NightTimes(
      maghrib: tz.TZDateTime.utc(2026, 12, 22, 17, 38),
      fajr: tz.TZDateTime.utc(2026, 12, 23, 5, 37),
    );
    String clock(DateTime at) =>
        '${at.day} ${at.hour}:${at.minute.toString().padLeft(2, '0')}';
    expect(clock(night.middle), '22 23:37');
    expect(clock(night.lastThird), '23 1:37');
  });

  test('the disapproved times sit on sunrise, noon and sunset', () {
    final day = PrayerSchedule.calculate(
      place: placeOf(ManualCity.dubai),
      now: DateTime.utc(2026, 12, 22, 8),
      hanafi: false,
    );
    final spans = disapprovedTimes(day);
    expect(spans.map((s) => s.kind), DisapprovedTime.values);
    expect(spans[0].from, timeOf(day, PrayerSlot.sunrise));
    expect(spans[1].until, timeOf(day, PrayerSlot.dhuhr));
    expect(spans[2].until, timeOf(day, PrayerSlot.maghrib));
    for (final span in spans) {
      expect(span.from.isBefore(span.until), isTrue);
    }
  });

  test('Gregorian months', () {
    final today = DateTime(2026, 12, 22);
    final december = monthDays(today, hijri: false);
    expect(december.first, DateTime.utc(2026, 12));
    expect(december, hasLength(31));
    expect(monthDays(today, hijri: false, offset: 1).first, DateTime.utc(2027));
    expect(monthDays(today, hijri: false, offset: 2), hasLength(28));
  });

  test('Hijri months, with and without a correction', () {
    final today = DateTime(2026, 12, 22);
    for (final adjust in [-1, 0, 1]) {
      for (var offset = -14; offset <= 14; offset++) {
        final days = monthDays(
          today,
          hijri: true,
          offset: offset,
          hijriAdjust: adjust,
        );
        expect(days.length, anyOf(29, 30));
        final dates = [
          for (final day in days) civilHijri(day, adjust: adjust)!,
        ];
        expect(dates.first.day, 1);
        expect(dates.last.day, days.length);
        expect(dates.map((d) => d.month).toSet(), hasLength(1));
      }
    }
    expect(monthDays(today, hijri: true), contains(DateTime.utc(2026, 12, 22)));
  });

  test('a month of times has one schedule for each of its days', () {
    for (final city in ManualCity.values) {
      final days = monthDays(DateTime(2026, 3, 10), hijri: false);
      final times = monthTimes(days, place: placeOf(city), hanafi: false);
      for (final (index, day) in days.indexed) {
        final fajr = times[index].today.first.time;
        expect((fajr.year, fajr.month, fajr.day), (2026, 3, day.day));
      }
    }
  });
}
