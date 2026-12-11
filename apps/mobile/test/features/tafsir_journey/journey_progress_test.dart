import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/tafsir_journey/domain/journey_progress.dart';

void main() {
  final day1 = DateTime(2026, 12, 1);
  DateTime day(int n) => day1.add(Duration(days: n - 1));

  JourneyProgress completeRange(
    JourneyProgress progress,
    Iterable<int> orders,
    DateTime on,
  ) => orders.fold(progress, (state, order) => state.completeUnit(order, on));

  test('version 1 progress is read in place and saved as version 2', () {
    const v1 =
        '{"version":1,"plan":"QTJ-30-DAY","flexibleTarget":2,'
        '"started":"2026-12-01T00:00:00.000Z","paused":null,"pausedDays":1,'
        '"completed":[1,2,3],"currentUnit":4,"readingOffsets":{"4":160},'
        '"history":[{"started":"2026-10-01T00:00:00.000Z",'
        '"ended":"2026-11-01T00:00:00.000Z","completed":[1]}]}';
    final progress = JourneyProgress.decode(v1);
    expect(progress.plan, JourneyPlan.thirty);
    expect(progress.completed, {1, 2, 3});
    expect(progress.completedOn, isEmpty);
    expect(progress.readingOffsets, {4: 160});
    expect(progress.currentUnit, 4);
    expect(progress.pausedDays, 1);
    expect(progress.history.single.completed, {1});

    final saved = jsonDecode(progress.encode()) as Map<String, dynamic>;
    expect(saved['version'], 2);
    final again = JourneyProgress.decode(progress.encode());
    expect(again.completed, {1, 2, 3});
    expect(again.readingOffsets, {4: 160});
    expect(again.history.single.completed, {1});
    // Units completed before version 2 count as done before today.
    expect(again.completedToday(day(2)), isEmpty);
  });

  test('finishing today does not pull tomorrow forward', () {
    var progress = const JourneyProgress().select(JourneyPlan.thirty, day(1));
    progress = completeRange(progress, [1, 2, 3, 4], day(1));
    expect(progress.todaysUnits(day(1)), [1, 2, 3, 4]);
    expect(progress.isDayDone(day(1)), isTrue);
    expect(progress.pace(day(1)).state, JourneyPaceState.onTrack);
    expect(progress.estimatedFinish(day(1)), DateTime.utc(2026, 12, 30));
    expect(progress.todaysUnits(day(2)), [5, 6, 7, 8]);
    expect(progress.isDayDone(day(2)), isFalse);
  });

  test('postponing the finish keeps the usual amount and progress', () {
    final progress = const JourneyProgress()
        .select(JourneyPlan.oneTwenty, day(1))
        .completeUnit(1, day(1));
    // Units 2 to 4 were missed on days 2 to 4.
    expect(progress.pace(day(5)), (state: JourneyPaceState.behind, units: 3));
    final later = progress.postponeFinish(day(5));
    expect(later.pace(day(5)).state, isNot(JourneyPaceState.behind));
    expect(later.dailyQuota(day(5)), 1);
    expect(later.completed, progress.completed);
    expect(
      later.plannedFinish!.difference(progress.plannedFinish!).inDays,
      3,
    );
    // Nothing to postpone when on plan, and no fixed finish when flexible.
    expect(later.postponeFinish(day(5)).pausedDays, later.pausedDays);
    expect(
      const JourneyProgress()
          .select(JourneyPlan.flexible, day(1))
          .plannedFinish,
      isNull,
    );
  });

  test('missed days are spread gently over the remaining days', () {
    final progress = const JourneyProgress().select(
      JourneyPlan.oneTwenty,
      day(1),
    );
    // Nothing studied on days 1 to 4.
    expect(progress.pace(day(5)), (state: JourneyPaceState.behind, units: 4));
    expect(progress.dailyQuota(day(5)), 2);
    expect(progress.todaysUnits(day(5)), [1, 2]);

    // Far behind on the 30-day plan, today asks for at most double.
    final thirty = const JourneyProgress().select(JourneyPlan.thirty, day(1));
    expect(thirty.dailyQuota(day(20)), 8);

    // Past the planned end, the usual pace returns and the finish moves.
    expect(thirty.dailyQuota(day(40)), 4);
  });

  test('studying ahead of the plan is reported', () {
    var progress = const JourneyProgress().select(JourneyPlan.sixty, day(1));
    progress = completeRange(progress, [1, 2, 3, 4, 5], day(1));
    expect(progress.pace(day(1)), (state: JourneyPaceState.ahead, units: 3));
  });

  test('changing plan keeps progress and does not open as behind', () {
    var progress = const JourneyProgress().select(JourneyPlan.thirty, day(1));
    progress = completeRange(progress, [1, 2, 3, 4, 5, 6, 7, 8], day(2));
    // Day 10 on the 30-day plan is far behind.
    expect(progress.pace(day(10)).state, JourneyPaceState.behind);
    final switched = progress.select(JourneyPlan.sixty, day(10));
    expect(switched.completed, progress.completed);
    expect(switched.pace(day(10)).state, JourneyPaceState.onTrack);
    expect(switched.todaysUnits(day(10)), [9, 10]);
  });

  test(
    'reading, listening and questions are tracked apart from completion',
    () {
      var progress = const JourneyProgress().select(
        JourneyPlan.flexible,
        day(1),
      );
      progress = progress.markStep(1, JourneyStep.listened);
      expect(progress.completed, isEmpty);
      progress = progress.recordReading(1, 5);
      expect(progress.steps[1], {JourneyStep.listened});
      progress = progress.recordReading(1, 6, reachedEnd: true);
      expect(progress.steps[1], {JourneyStep.listened, JourneyStep.read});

      progress = progress.recordAnswer(1, 'q1', false, questionCount: 2);
      expect(progress.steps[1], isNot(contains(JourneyStep.questions)));
      progress = progress.recordAnswer(1, 'q2', true, questionCount: 2);
      expect(progress.steps[1], contains(JourneyStep.questions));
      expect(progress.missedQuestions, {
        1: ['q1'],
      });
      progress = progress.recordAnswer(1, 'q1', true, questionCount: 2);
      expect(progress.missedQuestions, isEmpty);
      expect(progress.answers[1], {'q1': true, 'q2': true});

      // Unsafe or unknown identifiers are ignored.
      expect(
        progress.recordAnswer(1, '../x', true, questionCount: 2),
        progress,
      );
      expect(
        progress.recordAnswer(121, 'q1', true, questionCount: 1),
        progress,
      );
      expect(progress.completed, isEmpty);
    },
  );

  test('reaching the last verse or every answer completes the unit', () {
    var progress = const JourneyProgress().select(JourneyPlan.flexible, day(1));
    // Listening and the explanation alone leave the unit open.
    progress = progress
        .markStep(1, JourneyStep.listened)
        .markStep(1, JourneyStep.explanation)
        .completeIfStudied(1, day(1));
    expect(progress.completed, isEmpty);
    progress = progress.recordReading(1, 5).completeIfStudied(1, day(1));
    expect(progress.completed, isEmpty);
    progress = progress
        .recordReading(1, 6, reachedEnd: true)
        .completeIfStudied(1, day(1));
    expect(progress.completed, {1});
    expect(progress.completedOn.keys, {1});

    progress = progress
        .recordAnswer(2, 'q1', true, questionCount: 2)
        .completeIfStudied(2, day(2));
    expect(progress.completed, {1});
    progress = progress
        .recordAnswer(2, 'q2', false, questionCount: 2)
        .completeIfStudied(2, day(2));
    expect(progress.completed, {1, 2});

    // Completing again keeps the first day.
    final first = DateTime.utc(day(1).year, day(1).month, day(1).day);
    expect(progress.completeIfStudied(1, day(3)).completedOn[1], first);
  });

  test('every new field survives a save and a restart keeps history', () {
    var progress = const JourneyProgress().select(JourneyPlan.sixty, day(1));
    progress = completeRange(progress, [1, 2, 3, 4], day(1))
        .markStep(5, JourneyStep.explanation)
        .recordAnswer(5, 'q1', false, questionCount: 3);
    final again = JourneyProgress.decode(progress.encode());
    expect(again.completedOn, {
      for (final order in [1, 2, 3, 4]) order: DateTime.utc(2026, 12, 1),
    });
    expect(again.steps, {
      5: {JourneyStep.explanation},
    });
    expect(again.answers, {
      5: {'q1': false},
    });
    expect(again.completedJuz, {1});

    final next = again.restart(day(3));
    expect(next.completed, isEmpty);
    expect(next.steps, isEmpty);
    expect(next.answers, isEmpty);
    expect(next.history.single.completed, {1, 2, 3, 4});
  });

  test('counters cover completed verses and whole juz only', () {
    var progress = const JourneyProgress();
    progress = completeRange(progress, [1, 2, 3, 4, 5], day(1));
    expect(progress.completedJuz, {1});
    expect(progress.versesCovered((order) => order * 10), 150);
  });

  test('malformed version 2 fields are ignored', () {
    final progress = JourneyProgress.decode(
      jsonEncode({
        'version': 2,
        'completed': [1],
        'completedOn': {'1': 'not a date', '2': '2026-12-01'},
        'steps': {
          '1': ['read', 'flying'],
          '300': ['read'],
          '2': 'read',
        },
        'answers': {
          '1': {'q1': true, 'q2': 'yes', '../q': false},
          '2': [],
        },
      }),
    );
    expect(progress.completed, {1});
    expect(progress.completedOn, isEmpty);
    expect(progress.steps, {
      1: {JourneyStep.read},
    });
    expect(progress.answers, {
      1: {'q1': true},
    });
    expect(JourneyProgress.decode('{"version":3}').completed, isEmpty);
  });
}
