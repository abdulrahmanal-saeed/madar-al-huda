import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_calendar.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_definition.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_enrollment.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_schedule.dart';

/// A made-up calendar journey: three days before Ramadan, every night of
/// Ramadan (the thirtieth only when the month has one) and two days from
/// Eid. Labels are placeholders; there is no religious text.
Map<String, Object?> calendarJourney({
  String strategy = 'conditional-calendar',
  int? hijriYear,
}) => {
  'id': 'synthetic-calendar-journey',
  'version': 1,
  'title': {'ar': 'رحلة اختبار', 'en': 'Test calendar journey'},
  'category': 'season',
  'plans': [
    {'id': 'TEST-CAL', 'strategy': strategy, 'hijriYear': ?hijriYear},
  ],
  'phases': [
    {
      'id': 'before',
      'sessions': [
        for (final offset in [-3, -2, -1])
          {
            'id': 'PRE${offset.abs()}',
            'anchor': {'event': 'ramadan-start', 'offsetDays': offset},
          },
      ],
    },
    {
      'id': 'nights',
      'sessions': [
        for (var day = 1; day <= 30; day++)
          {
            'id': 'NIGHT-$day',
            'anchor': {
              'event': 'ramadan-start',
              'offsetDays': day - 1,
              'unlock': 'eve',
              if (day == 30) 'condition': 'month-has-30-days',
            },
          },
      ],
    },
    {
      'id': 'after',
      'sessions': [
        {
          'id': 'EID-0',
          'anchor': {'event': 'eid-al-fitr', 'unlock': 'maghrib'},
        },
        {
          'id': 'EID-1',
          'anchor': {'event': 'eid-al-fitr', 'offsetDays': 1},
        },
      ],
    },
  ],
};

JourneyDefinition definition([Map<String, Object?>? raw]) =>
    JourneyDefinition.parse(jsonDecode(jsonEncode(raw ?? calendarJourney())))!;

/// 1448's Ramadan begins on 8 February 2027 and the Umm al-Qura calendar
/// gives it 29 days, so the expected Eid is 9 March 2027.
final ramadanStart = DateTime.utc(2027, 2, 8);

/// A made-up sunset at 18:00 UTC on every day.
DateTime sunset(DateTime day) => DateTime.utc(day.year, day.month, day.day, 18);

JourneyEnrollment enrolled() => const JourneyEnrollment(
  journeyId: 'synthetic-calendar-journey',
  definitionVersion: 1,
).start(DateTime.utc(2027, 1, 1), planId: 'TEST-CAL');

void main() {
  group('calendar', () {
    test('Umm al-Qura month dates', () {
      const calendar = JourneyCalendar();
      final ramadan = calendar.month(1448, 9)!;
      expect(ramadan.start, ramadanStart);
      expect(ramadan.length, 29);
      expect(ramadan.source, JourneyDateSource.expected);
      expect(ramadan.lengthConfirmed, isFalse);
      expect(
        calendar.eventDay(JourneyCalendarEvent.eidAlFitr, 1448),
        DateTime.utc(2027, 3, 9),
      );
      expect(calendar.month(1447, 9)!.start, DateTime.utc(2026, 2, 18));
      expect(calendar.month(1447, 9)!.length, 30);
      expect(calendar.month(1449, 12), isNotNull);
      expect(calendar.month(0, 9), isNull);
      expect(calendar.month(1448, 13), isNull);
    });

    test('a correction moves one year only and confirms the length', () {
      final calendar = const JourneyCalendar().correct(
        1448,
        9,
        const JourneyMonthCorrection(shiftDays: 1, length: 29),
      );
      final ramadan = calendar.month(1448, 9)!;
      expect(ramadan.start, DateTime.utc(2027, 2, 9));
      expect(ramadan.length, 29);
      expect(ramadan.source, JourneyDateSource.confirmed);
      expect(ramadan.dayAfter, DateTime.utc(2027, 3, 10));
      expect(
        calendar.month(1449, 9)!.source,
        JourneyDateSource.expected,
        reason: 'next year is untouched',
      );
      final round = JourneyCalendar.parse(
        jsonDecode(jsonEncode(calendar.toJson())),
      );
      expect(round.month(1448, 9)!.start, ramadan.start);
      final cleared = round.correct(1448, 9, const JourneyMonthCorrection());
      expect(cleared.corrections, isEmpty);
    });

    test('bad corrections are dropped, never half applied', () {
      final calendar = JourneyCalendar.parse({
        '1448-09': {'shift': 5},
        '1448-10': {'length': 31},
        'not-a-month': {'shift': 1},
        '1449-09': {'shift': -1},
      });
      expect(calendar.corrections.keys, ['1449-09']);
      expect(JourneyCalendar.parse('garbage').corrections, isEmpty);
    });
  });

  group('definitions', () {
    test('anchors round-trip and validate', () {
      final journey = definition();
      expect(journey.validate(), isEmpty);
      expect(journey.usesCalendar, isTrue);
      expect(journey.requiredSessionIds, isNot(contains('NIGHT-30')));
      expect(journey.requiredSessionIds, hasLength(34));
      final again = JourneyDefinition.parse(
        jsonDecode(jsonEncode(journey.toJson())),
      )!;
      final night = again.sessions.firstWhere((s) => s.id == 'NIGHT-30');
      expect(night.anchor!.unlock, JourneyUnlock.eve);
      expect(night.anchor!.offsetDays, 29);
      expect(night.anchor!.condition, JourneyCondition.monthHas30Days);
    });

    test('a malformed anchor makes the whole definition unreadable', () {
      final raw = calendarJourney();
      ((raw['phases']! as List).first as Map)['sessions'] = [
        {
          'id': 'BAD',
          'anchor': {'event': 'ramadan-start', 'offsetDays': 999},
        },
      ];
      expect(JourneyDefinition.parse(jsonDecode(jsonEncode(raw))), isNull);
    });

    test('validation explains calendar mistakes', () {
      final undated = definition({
        ...calendarJourney(),
        'phases': [
          {
            'id': 'p',
            'sessions': [
              {'id': 'S1'},
            ],
          },
        ],
      });
      expect(
        undated.validate(),
        contains('session S1: a calendar journey needs a date'),
      );
      final unconditional = definition(
        calendarJourney(strategy: 'calendar-anchored'),
      );
      expect(
        unconditional.validate(),
        contains(
          'plans: conditional sessions need a conditional-calendar plan',
        ),
      );
      final misplacedYear = definition({
        ...calendarJourney(),
        'plans': [
          {'id': 'P', 'strategy': 'recurring-annual', 'hijriYear': 1448},
        ],
      });
      expect(
        misplacedYear.validate(),
        contains('plans: P names a year but is not calendar-anchored'),
      );
    });
  });

  group('calendar schedule', () {
    test('places every session and picks the nearest year', () {
      final schedule = JourneySchedule.build(
        definition(),
        enrolled(),
        now: DateTime.utc(2027, 1, 20, 12),
        maghribOn: sunset,
      );
      expect(schedule.hijriYear, 1448);
      expect(schedule.slot('PRE3')!.day, DateTime.utc(2027, 2, 5));
      expect(schedule.slot('NIGHT-1')!.day, ramadanStart);
      expect(schedule.slot('NIGHT-30')!.day, DateTime.utc(2027, 3, 9));
      expect(schedule.slot('EID-0')!.day, DateTime.utc(2027, 3, 9));
      expect(schedule.slot('NIGHT-1')!.dateExpected, isTrue);
      expect(schedule.slot('NIGHT-30')!.mayNotApply, isTrue);
      // Expected to have 29 days: the thirtieth night waits for a sighting
      // and is not asked for.
      expect(schedule.slot('NIGHT-30')!.state, JourneySlotState.skipped);
      expect(
        schedule.slots
            .where((s) => s.session.id != 'NIGHT-30')
            .every((s) => s.state == JourneySlotState.upcoming),
        isTrue,
      );
      expect(schedule.requiredIds, isNot(contains('NIGHT-30')));
    });

    test('a Ramadan expected to have 30 days asks for the last night', () {
      final schedule = JourneySchedule.build(
        definition(),
        enrolled(),
        now: DateTime.utc(2026, 2, 1, 12),
        maghribOn: sunset,
      );
      expect(schedule.hijriYear, 1447);
      expect(schedule.slot('NIGHT-30')!.state, JourneySlotState.upcoming);
      expect(schedule.slot('NIGHT-30')!.mayNotApply, isTrue);
      expect(schedule.requiredIds, contains('NIGHT-30'));
    });

    test('a night session opens at Maghrib on its eve', () {
      final journey = definition();
      final before = JourneySchedule.build(
        journey,
        enrolled(),
        now: DateTime.utc(2027, 2, 7, 17, 59),
        maghribOn: sunset,
      );
      expect(before.slot('NIGHT-1')!.state, JourneySlotState.upcoming);
      expect(before.slot('PRE1')!.state, JourneySlotState.due);
      final after = JourneySchedule.build(
        journey,
        enrolled(),
        now: DateTime.utc(2027, 2, 7, 18, 1),
        maghribOn: sunset,
      );
      expect(after.slot('NIGHT-1')!.state, JourneySlotState.due);
      expect(after.slot('NIGHT-1')!.opensAt, DateTime.utc(2027, 2, 7, 18));
      expect(after.slot('NIGHT-2')!.state, JourneySlotState.upcoming);
    });

    test(
      'without a place, a sunset session waits for the start of its day',
      () {
        final schedule = JourneySchedule.build(
          definition(),
          enrolled(),
          now: DateTime.utc(2027, 2, 7, 20),
        );
        final night = schedule.slot('NIGHT-1')!;
        expect(night.timeKnown, isFalse);
        expect(night.opensAt, DateTime(2027, 2, 8));
      },
    );

    test('earlier days stay open to catch up, gently', () {
      final schedule = JourneySchedule.build(
        definition(),
        enrolled().completeSession('PRE3', DateTime.utc(2027, 2, 5)),
        now: DateTime.utc(2027, 2, 10, 9),
        maghribOn: sunset,
      );
      expect(schedule.slot('PRE3')!.state, JourneySlotState.done);
      expect(schedule.slot('PRE2')!.state, JourneySlotState.open);
      expect(schedule.slot('NIGHT-3')!.state, JourneySlotState.due);
      expect(schedule.catchUp(DateTime.utc(2027, 2, 10, 9)).map((s) => s.id), [
        'PRE2',
        'PRE1',
        'NIGHT-1',
        'NIGHT-2',
      ]);
    });

    test('Eid days open when Ramadan ends, with no confirmation', () {
      // The owner's rule: Eid comes straight after Ramadan, so the days
      // after Eid open on the expected date without waiting for anyone to
      // confirm it. The date stays marked as expected.
      JourneySlot slot(DateTime now) => JourneySchedule.build(
        definition(),
        enrolled(),
        now: now,
        maghribOn: sunset,
      ).slot('EID-1')!;
      final before = slot(DateTime.utc(2027, 3, 9, 9));
      expect(before.day, DateTime.utc(2027, 3, 10));
      expect(before.state, JourneySlotState.upcoming);
      final on = slot(DateTime.utc(2027, 3, 10, 9));
      expect(on.state, JourneySlotState.due);
      expect(on.dateExpected, isTrue);
    });

    test('a confirmed 29-day Ramadan skips day 30 and moves Eid', () {
      final calendar = const JourneyCalendar().correct(
        1448,
        9,
        const JourneyMonthCorrection(length: 29),
      );
      final schedule = JourneySchedule.build(
        definition(),
        enrolled(),
        now: DateTime.utc(2027, 3, 8, 12),
        calendar: calendar,
        maghribOn: sunset,
      );
      expect(schedule.slot('NIGHT-30')!.state, JourneySlotState.skipped);
      expect(schedule.slot('NIGHT-30')!.mayNotApply, isFalse);
      expect(schedule.slot('EID-0')!.day, DateTime.utc(2027, 3, 9));
      expect(schedule.slot('EID-0')!.dateExpected, isFalse);
      expect(schedule.requiredIds, isNot(contains('NIGHT-30')));
    });

    test('a confirmed 30-day Ramadan requires day 30', () {
      final calendar = const JourneyCalendar().correct(
        1448,
        9,
        const JourneyMonthCorrection(length: 30),
      );
      var enrollment = enrolled();
      final journey = definition();
      for (final session in journey.sessions) {
        if (session.id != 'NIGHT-30') {
          enrollment = enrollment.completeSession(
            session.id,
            DateTime.utc(2027, 3, 1),
          );
        }
      }
      final schedule = JourneySchedule.build(
        journey,
        enrollment,
        now: DateTime.utc(2027, 3, 11),
        calendar: calendar,
        maghribOn: sunset,
      );
      expect(schedule.slot('NIGHT-30')!.state, JourneySlotState.open);
      expect(schedule.isComplete, isFalse);
      expect(
        enrollment.isComplete(journey),
        isTrue,
        reason: 'the definition alone cannot know about day 30',
      );
    });

    test('moving the start by a day moves every session', () {
      final calendar = const JourneyCalendar().correct(
        1448,
        9,
        const JourneyMonthCorrection(shiftDays: 1),
      );
      final schedule = JourneySchedule.build(
        definition(),
        enrolled(),
        now: DateTime.utc(2027, 1, 20),
        calendar: calendar,
      );
      expect(schedule.slot('NIGHT-1')!.day, DateTime.utc(2027, 2, 9));
      expect(schedule.slot('PRE1')!.day, DateTime.utc(2027, 2, 8));
      expect(schedule.slot('NIGHT-1')!.dateExpected, isFalse);
      expect(schedule.slot('EID-0')!.dateExpected, isTrue);
    });

    test(
      'after the last session the next year is placed, without old ticks',
      () {
        final journey = definition(
          calendarJourney(strategy: 'conditional-calendar'),
        );
        final lastYear = enrolled().completeSession(
          'PRE3',
          DateTime.utc(2027, 2, 5),
        );
        final schedule = JourneySchedule.build(
          journey,
          lastYear,
          now: DateTime.utc(2027, 6, 1),
          maghribOn: sunset,
        );
        expect(schedule.hijriYear, 1449);
        expect(schedule.slot('PRE3')!.state, JourneySlotState.upcoming);
        expect(schedule.slot('NIGHT-1')!.day, DateTime.utc(2028, 1, 28));
      },
    );

    test('a calendar-anchored plan keeps its one year', () {
      final raw = calendarJourney(
        strategy: 'calendar-anchored',
        hijriYear: 1448,
      );
      for (final phase in raw['phases']! as List) {
        for (final session in (phase as Map)['sessions'] as List) {
          ((session as Map)['anchor'] as Map).remove('condition');
        }
      }
      final journey = definition(raw);
      expect(journey.validate(), isEmpty);
      final schedule = JourneySchedule.build(
        journey,
        enrolled(),
        now: DateTime.utc(2027, 6, 1),
      );
      expect(schedule.hijriYear, 1448);
      expect(
        schedule.slots.where((s) => s.state == JourneySlotState.open),
        hasLength(journey.sessions.length),
      );
    });
  });

  group('self-paced schedule', () {
    final journey = JourneyDefinition.parse(
      jsonDecode(
        File('test/fixtures/synthetic_journey.json').readAsStringSync(),
      ),
    )!;

    test('a fixed plan asks for its daily share and leaves one open ahead', () {
      final day = DateTime.utc(2026, 1, 5);
      final enrollment = JourneyEnrollment(
        journeyId: journey.id,
        definitionVersion: journey.version,
      ).start(day, planId: 'TEST-7-DAY');
      final schedule = JourneySchedule.build(journey, enrollment, now: day);
      expect(schedule.due.map((s) => s.id), ['TEST-01']);
      expect(schedule.slot('TEST-02')!.state, JourneySlotState.locked);
      expect(schedule.slot('TEST-03')!.state, JourneySlotState.open);
      expect(schedule.slot('TEST-04')!.state, JourneySlotState.open);
      expect(schedule.slot('TEST-05')!.state, JourneySlotState.upcoming);
      expect(schedule.hijriYear, isNull);

      final next = JourneySchedule.build(
        journey,
        enrollment.completeSession('TEST-01', day),
        now: day,
      );
      expect(next.slot('TEST-01')!.state, JourneySlotState.done);
      expect(next.due, isEmpty, reason: 'today asked for one session');
      expect(next.slot('TEST-02')!.state, JourneySlotState.open);
    });

    test('a flexible plan follows the chosen amount', () {
      final day = DateTime.utc(2026, 1, 5);
      final enrollment = JourneyEnrollment(
        journeyId: journey.id,
        definitionVersion: journey.version,
      ).start(day, planId: 'TEST-SELF', perDay: 3);
      final schedule = JourneySchedule.build(
        journey,
        enrollment.completeSession('TEST-01', day),
        now: day,
      );
      expect(schedule.due.map((s) => s.id), ['TEST-02', 'TEST-04']);
    });

    test('a paused journey asks for nothing', () {
      final day = DateTime.utc(2026, 1, 5);
      final enrollment = JourneyEnrollment(
        journeyId: journey.id,
        definitionVersion: journey.version,
      ).start(day, planId: 'TEST-7-DAY').pause(day);
      final schedule = JourneySchedule.build(journey, enrollment, now: day);
      expect(schedule.due, isEmpty);
      expect(schedule.slot('TEST-01')!.state, JourneySlotState.upcoming);
    });
  });
}
