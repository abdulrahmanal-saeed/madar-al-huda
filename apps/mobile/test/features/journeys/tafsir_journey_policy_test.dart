import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/journeys/data/journeys_store.dart';
import 'package:madar_al_huda/features/tafsir_journey/domain/journey_progress.dart';
import 'package:madar_al_huda/features/tafsir_journey/domain/tafsir_journey_policy.dart';

void main() {
  final day1 = DateTime(2026, 12, 1);
  DateTime day(int n) => day1.add(Duration(days: n - 1));

  JourneyProgress sample() => const JourneyProgress()
      .select(JourneyPlan.sixty, day(1))
      .completeUnit(1, day(1))
      .completeUnit(2, day(2))
      .markStep(3, JourneyStep.read)
      .markStep(3, JourneyStep.listened)
      .recordAnswer(3, 'q-1', false, questionCount: 2)
      .recordReading(4, 51)
      .pause(day(3))
      .resume(day(5));

  test('Tafsir progress maps to the engine and back without loss', () {
    final progress = sample().restart(day(6)).completeUnit(1, day(6));
    final enrollment = tafsirEnrollment(progress);
    expect(enrollment.journeyId, tafsirJourneyId);
    expect(enrollment.planId, 'QTJ-60-DAY');
    expect(enrollment.completedSessions, {'QTJ-001'});
    expect(enrollment.history.single.completed, {'QTJ-001', 'QTJ-002'});
    expect(tafsirProgress(enrollment).encode(), progress.encode());

    final ongoing = sample();
    final mapped = tafsirEnrollment(ongoing);
    expect(mapped.sessions['QTJ-003']!.steps, {'read', 'listened'});
    expect(mapped.sessions['QTJ-003']!.answers, {'q-1': false});
    expect(mapped.sessions['QTJ-004']!.position, 51);
    expect(mapped.currentSession, 'QTJ-004');
    expect(mapped.pausedDays, 2);
    expect(tafsirProgress(mapped).encode(), ongoing.encode());
  });

  test('the engine pacing gives the same day as the Tafsir model', () {
    final progress = sample();
    final enrollment = tafsirEnrollment(progress);
    for (var n = 1; n <= 70; n += 7) {
      final engine = enrollment.pacing(tafsirJourneyDefinition, day(n));
      expect(engine.dailyQuota(day(n)), progress.dailyQuota(day(n)));
      expect(engine.pace(day(n)), progress.pace(day(n)));
      expect(engine.estimatedFinish(day(n)), progress.estimatedFinish(day(n)));
    }
  });

  test('existing progress is moved over on first read', () async {
    final legacy = sample().encode();
    final kv = InMemoryKeyValueStore({journeyProgressKey: legacy});
    final journeys = JourneysStore(kv);
    expect(journeys.read(tafsirJourneyId), isNull);

    final loaded = loadTafsirProgress(kv, journeys);
    expect(loaded.encode(), legacy);

    final next = loaded.completeUnit(3, day(5));
    await saveTafsirProgress(kv, journeys, next);
    expect(journeys.read(tafsirJourneyId)!.completedSessions, {
      'QTJ-001',
      'QTJ-002',
      'QTJ-003',
    });
    // The original key stays current so an older app still finds it.
    expect(kv.getString(journeyProgressKey), next.encode());
    expect(loadTafsirProgress(kv, journeys).encode(), next.encode());
  });

  test('version 1 progress from the first release is moved over', () {
    final kv = InMemoryKeyValueStore({
      journeyProgressKey: jsonEncode({
        'version': 1,
        'plan': 'QTJ-30-DAY',
        'flexibleTarget': 1,
        'started': '2026-11-20T00:00:00.000Z',
        'completed': [1, 2, 3],
        'currentUnit': 4,
        'readingOffsets': {'4': 60},
      }),
    });
    final loaded = loadTafsirProgress(kv, JourneysStore(kv));
    expect(loaded.plan, JourneyPlan.thirty);
    expect(loaded.completed, {1, 2, 3});
    expect(loaded.readingOffsets, {4: 60});
  });

  test('progress saved later by an older app version wins', () async {
    final kv = InMemoryKeyValueStore();
    final journeys = JourneysStore(kv);
    await saveTafsirProgress(kv, journeys, sample());
    // An older app version only knows the original key.
    final older = sample().completeUnit(9, day(5));
    await kv.setString(journeyProgressKey, older.encode());
    expect(loadTafsirProgress(kv, journeys).completed, contains(9));
  });

  test('archiving and other journeys survive Tafsir saves', () async {
    final kv = InMemoryKeyValueStore();
    final journeys = JourneysStore(kv);
    await saveTafsirProgress(kv, journeys, sample());
    await journeys.write(journeys.read(tafsirJourneyId)!.archive());
    await saveTafsirProgress(
      kv,
      journeys,
      loadTafsirProgress(kv, journeys).completeUnit(5, day(5)),
    );
    final saved = journeys.read(tafsirJourneyId)!;
    expect(saved.archived, isTrue);
    expect(saved.completedSessions, contains('QTJ-005'));
  });

  test('a fresh device starts with no progress', () {
    final kv = InMemoryKeyValueStore();
    final loaded = loadTafsirProgress(kv, JourneysStore(kv));
    expect(loaded.started, isNull);
    expect(loaded.completed, isEmpty);
  });
}
