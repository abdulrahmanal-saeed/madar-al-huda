import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/journeys/data/journeys_store.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_definition.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_enrollment.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_pacing.dart';
import 'package:madar_al_huda/features/tafsir_journey/domain/tafsir_journey_policy.dart';

Map<String, dynamic> _fixture() =>
    jsonDecode(File('test/fixtures/synthetic_journey.json').readAsStringSync())
        as Map<String, dynamic>;

void main() {
  final day1 = DateTime(2026, 12, 1);
  DateTime day(int n) => day1.add(Duration(days: n - 1));

  group('definitions', () {
    test('a journey configured only as data reads and validates', () {
      final definition = JourneyDefinition.parse(_fixture())!;
      expect(definition.validate(), isEmpty);
      expect(definition.phases, hasLength(2));
      expect(definition.sessions, hasLength(8));
      // The optional session does not count toward finishing.
      expect(definition.requiredSessionIds, hasLength(7));
      expect(definition.requiredSessionIds, isNot(contains('TEST-03')));
      expect(definition.sessions.first.blocks.first.reference!.revision, 'r1');
      expect(definition.sessions.first.blocks.last.required, isFalse);
      expect(definition.plan('TEST-7-DAY')!.perDay, 1);
      expect(definition.publication, JourneyPublicationState.draft);
    });

    test('a definition survives a round trip through JSON', () {
      final definition = JourneyDefinition.parse(_fixture())!;
      final again = JourneyDefinition.parse(
        jsonDecode(jsonEncode(definition.toJson())),
      )!;
      expect(again.toJson(), definition.toJson());
    });

    test('the Tafsir journey is described on the engine', () {
      final definition = tafsirJourneyDefinition;
      expect(definition.validate(), isEmpty);
      expect(definition.phases, hasLength(30));
      expect(definition.requiredSessionIds, hasLength(120));
      expect(definition.requiredSessionIds.first, 'QTJ-001');
      expect(definition.requiredSessionIds.last, 'QTJ-120');
      expect(definition.plans.map((plan) => plan.id), [
        'QTJ-30-DAY',
        'QTJ-60-DAY',
        'QTJ-120-DAY',
        'QTJ-FLEX',
      ]);
      // References only: no text travels with the definition.
      expect(
        definition.sessions.every(
          (session) => session.blocks.every((block) => block.reference != null),
        ),
        isTrue,
      );
      expect(
        JourneyDefinition.parse(jsonDecode(jsonEncode(definition.toJson())))!
            .toJson(),
        definition.toJson(),
      );
    });

    test('malformed definitions are refused as a whole', () {
      final bad = _fixture()..['version'] = 0;
      expect(JourneyDefinition.parse(bad), isNull);
      final badSession = _fixture();
      ((badSession['phases'] as List).first as Map)['sessions'] = [
        {'id': 'has space'},
      ];
      expect(JourneyDefinition.parse(badSession), isNull);
      final badStrategy = _fixture();
      (badStrategy['plans'] as List).first = {'id': 'X', 'strategy': 'weekly'};
      expect(JourneyDefinition.parse(badStrategy), isNull);
    });

    test('validation names structural problems', () {
      final data = _fixture();
      final phases = data['phases'] as List;
      (phases.last as Map)['sessions'] = [
        {'id': 'TEST-01'},
        {
          'id': 'TEST-09',
          'prerequisites': ['TEST-99'],
          'blocks': [
            {
              'id': 'x',
              'type': 'quiz',
              'ref': {'kind': 'made-up', 'id': '1'},
            },
          ],
        },
      ];
      (data['plans'] as List).add({
        'id': 'NO-PACE',
        'strategy': 'fixed-duration',
      });
      data['title'] = {'ar': '', 'en': 'Test'};
      final issues = JourneyDefinition.parse(data)!.validate();
      expect(issues, contains('sessions: duplicate id TEST-01'));
      expect(
        issues,
        contains('session TEST-09: prerequisite TEST-99 must come earlier'),
      );
      expect(
        issues,
        contains('session TEST-09: unknown reference kind made-up'),
      );
      expect(issues, contains('plans: NO-PACE needs perDay'));
      expect(issues, contains('title: Arabic and English are both required'));
    });

    test('calendar strategies are named in the contract', () {
      expect(
        JourneyScheduleStrategy.values.where((s) => s.usesCalendar),
        hasLength(3),
      );
    });
  });

  group('enrollment', () {
    final definition = JourneyDefinition.parse(_fixture())!;

    test('tracks sessions, steps and answers by session id', () {
      var e = const JourneyEnrollment(journeyId: 'synthetic-test-journey')
          .start(day(1), planId: 'TEST-7-DAY');
      expect(e.stateFor(definition), JourneyEnrollmentState.active);
      expect(e.nextSession(definition), 'TEST-01');
      e = e
          .markStep('TEST-01', 'read')
          .markStep('TEST-01', 'read')
          .recordAnswer('TEST-01', 'q1', false)
          .recordAnswer('TEST-01', 'q1', true)
          .completeSession('TEST-01', day(1));
      expect(e.sessions['TEST-01']!.steps, {'read'});
      expect(e.sessions['TEST-01']!.answers, {'q1': true});
      expect(e.nextSession(definition), 'TEST-02');
      expect(e.pacing(definition, day(1)).isDayDone(day(1)), isTrue);
      // Optional sessions never hold up the next required one.
      e = e.completeSession('TEST-02', day(2));
      expect(e.nextSession(definition), 'TEST-04');
    });

    test('pace, pause and resume follow the shared pacing', () {
      var e = const JourneyEnrollment(journeyId: 'synthetic-test-journey')
          .start(day(1), planId: 'TEST-7-DAY');
      expect(e.pacing(definition, day(3)).pace(day(3)), (
        state: JourneyPaceState.behind,
        units: 2,
      ));
      // Missed sessions are spread over the remaining days, at most double.
      expect(e.pacing(definition, day(3)).dailyQuota(day(3)), 2);
      e = e.pause(day(3));
      expect(e.stateFor(definition), JourneyEnrollmentState.paused);
      e = e.resume(day(6));
      expect(e.pausedDays, 3);
      expect(e.pacing(definition, day(6)).studyDay(day(6)), 3);
      final flexible = e.copyWith(planId: 'TEST-SELF', perDay: 3);
      expect(
        flexible.pacing(definition, day(6)).pace(day(6)).state,
        JourneyPaceState.flexible,
      );
      expect(flexible.pacing(definition, day(6)).dailyQuota(day(6)), 3);
    });

    test('several journeys keep separate progress', () async {
      final kv = InMemoryKeyValueStore();
      final store = JourneysStore(kv);
      final test = const JourneyEnrollment(journeyId: 'synthetic-test-journey')
          .start(day(1))
          .completeSession('TEST-01', day(1));
      final tafsir = const JourneyEnrollment(journeyId: tafsirJourneyId)
          .start(day(2))
          .completeSession('QTJ-001', day(2));
      await Future.wait([store.write(test), store.write(tafsir)]);
      expect(store.all().map((e) => e.journeyId).toSet(), {
        'synthetic-test-journey',
        tafsirJourneyId,
      });
      expect(store.read('synthetic-test-journey')!.completedSessions, {
        'TEST-01',
      });
      expect(store.read(tafsirJourneyId)!.completedSessions, {'QTJ-001'});
      await store.forget('synthetic-test-journey');
      expect(store.read('synthetic-test-journey'), isNull);
      expect(store.read(tafsirJourneyId), isNotNull);
    });

    test('a journey this version cannot read is kept untouched', () async {
      final kv = InMemoryKeyValueStore({
        journeysStorageKey: jsonEncode({
          'version': 1,
          'journeys': {
            'future-journey': {'journeyId': 'future-journey', 'newField': 7},
            'broken': 'not an object',
          },
        }),
      });
      final store = JourneysStore(kv);
      await store.write(
        const JourneyEnrollment(journeyId: 'synthetic-test-journey'),
      );
      final saved = jsonDecode(kv.getString(journeysStorageKey)!) as Map;
      final journeys = saved['journeys'] as Map;
      expect(journeys['future-journey'], {
        'journeyId': 'future-journey',
        'newField': 7,
      });
      expect(journeys['broken'], 'not an object');
      expect(store.all().map((e) => e.journeyId), [
        'future-journey',
        'synthetic-test-journey',
      ]);
    });

    test('an unreadable store starts empty instead of failing', () {
      expect(
        JourneysStore(InMemoryKeyValueStore({journeysStorageKey: '{oops'}))
            .all(),
        isEmpty,
      );
    });

    test('archive, restart and a new definition version keep progress', () {
      var e = const JourneyEnrollment(journeyId: 'synthetic-test-journey')
          .start(day(1), planId: 'TEST-7-DAY')
          .completeSession('TEST-01', day(1));
      e = e.archive();
      expect(e.stateFor(definition), JourneyEnrollmentState.archived);
      e = e.unarchive();
      expect(e.completedSessions, {'TEST-01'});

      final v2 = JourneyDefinition.parse(
        _fixture()
          ..['version'] = 2
          ..['plans'] = [
            {'id': 'TEST-SELF', 'strategy': 'flexible'},
          ],
      )!;
      final upgraded = e.upgradeTo(v2);
      expect(upgraded.definitionVersion, 2);
      expect(upgraded.planId, 'TEST-SELF');
      expect(upgraded.completedSessions, {'TEST-01'});

      final again = upgraded.restart(day(5));
      expect(again.completedSessions, isEmpty);
      expect(again.history.single.completed, {'TEST-01'});
      expect(again.started, journeyDay(day(5)));
      expect(
        JourneyEnrollment.parse(jsonDecode(jsonEncode(again.toJson())))!
            .toJson(),
        again.toJson(),
      );
    });

    test('bad fields are dropped, the rest of the progress is kept', () {
      final e = JourneyEnrollment.parse({
        'journeyId': 'synthetic-test-journey',
        'perDay': -4,
        'started': 'not a date',
        'sessions': {
          'TEST-01': {
            'completed': true,
            'completedOn': '2026-12-01T00:00:00.000Z',
            'steps': ['read', 'bad step'],
            'answers': {'q1': true, 'q2': 'yes'},
            'position': -1,
          },
          'bad id': {'completed': true},
        },
      })!;
      expect(e.perDay, 1);
      expect(e.started, isNull);
      expect(e.sessions.keys, ['TEST-01']);
      expect(e.sessions['TEST-01']!.steps, {'read'});
      expect(e.sessions['TEST-01']!.answers, {'q1': true});
      expect(e.sessions['TEST-01']!.position, isNull);
    });
  });
}
