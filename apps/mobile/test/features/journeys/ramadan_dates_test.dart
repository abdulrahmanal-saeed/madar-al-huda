import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/content/app_settings.dart';
import 'package:madar_al_huda/features/journeys/application/journeys_catalog.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_calendar.dart';

void main() {
  const calendar = JourneyCalendar();
  const year = 1448;
  final rajab = calendar.month(year, 7)!;
  final ramadan = calendar.month(year, 9)!;
  final eid = calendar.eventDay(JourneyCalendarEvent.eidAlFitr, year)!;
  const day = Duration(days: 1);

  group('Ramadan journey window', () {
    bool shown(DateTime date, [RamadanDates dates = noRamadanDates]) =>
        ramadanSeasonShown(date, dates, calendar);

    test('shows from 1 Rajab to a week after Eid by default', () {
      expect(shown(rajab.start.subtract(day)), isFalse);
      expect(shown(rajab.start), isTrue);
      expect(shown(ramadan.start), isTrue);
      expect(shown(eid.add(const Duration(days: 6))), isTrue);
      expect(shown(eid.add(const Duration(days: 7))), isFalse);
    });

    test("the owner's dates come first", () {
      final dates = (
        start: null,
        showFrom: DateTime.utc(2026, 11, 1),
        showUntil: DateTime.utc(2027, 3, 31),
      );
      expect(shown(DateTime.utc(2026, 10, 31), dates), isFalse);
      expect(shown(DateTime.utc(2026, 11, 1), dates), isTrue);
      expect(shown(DateTime.utc(2027, 3, 31), dates), isTrue);
      expect(shown(DateTime.utc(2027, 4, 1), dates), isFalse);
    });
  });

  group("The owner's Ramadan start", () {
    test('moves the first day of Ramadan', () {
      final announced = ramadan.start.add(day);
      final owned = calendar.withAnnounced(
        JourneyCalendar.announcedRamadan(announced),
      );
      final month = owned.month(year, 9)!;
      expect(month.start, announced);
      expect(month.source, JourneyDateSource.announced);
      expect(
        owned.eventDay(JourneyCalendarEvent.ramadanStart, year),
        announced,
      );
    });

    test("the learner's own move still wins", () {
      final announced = calendar.withAnnounced(
        JourneyCalendar.announcedRamadan(ramadan.start.add(day)),
      );
      final owned = announced.correct(
        year,
        9,
        const JourneyMonthCorrection(shiftDays: -1),
      );
      final month = owned.month(year, 9)!;
      expect(month.start, ramadan.start.subtract(day));
      expect(month.source, JourneyDateSource.adjusted);
    });

    test('a day far from Ramadan is ignored', () {
      expect(JourneyCalendar.announcedRamadan(rajab.start), isEmpty);
      expect(JourneyCalendar.announcedRamadan(null), isEmpty);
    });
  });

  test('the published settings carry the dates', () {
    final feed = <String, Object?>{
      'app': {
        'ramadan': {
          'start': '2027-02-09',
          'show_from': '2026-12-11',
          'show_until': 'soon',
        },
      },
    };
    final settings = AppSettings.fromFeed(feed, DateTime(2026, 12, 11));
    expect(settings.ramadan.start, DateTime.utc(2027, 2, 9));
    expect(settings.ramadan.showFrom, DateTime.utc(2026, 12, 11));
    expect(settings.ramadan.showUntil, isNull);
    expect(AppSettings.fromFeed(null, DateTime(2026)).ramadan, noRamadanDates);
  });
}
