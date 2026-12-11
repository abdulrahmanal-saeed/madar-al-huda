import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/journeys/application/journeys_catalog.dart';
import 'package:madar_al_huda/features/journeys/data/journey_offline_files.dart';
import 'package:madar_al_huda/features/journeys/data/journeys_store.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_definition.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_enrollment.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_schedule.dart';
import 'package:madar_al_huda/features/reminders/application/reminder_sync.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';

/// A third journey, added only as data: a different category, a sequential
/// plan, three phases, a prerequisite chain and placeholder references. No
/// code below is specific to it, and it holds no religious text.
Map<String, dynamic> _raw() =>
    jsonDecode(File('test/fixtures/third_journey.json').readAsStringSync())
        as Map<String, dynamic>;

final _definition = JourneyDefinition.parse(_raw())!;
final _entry = JourneyEntry(
  definition: _definition,
  route: AppRoutes.journeyPlan(_definition.id),
);

List<JourneySlotState> _states(JourneySchedule schedule) => [
  for (final slot in schedule.slots) slot.state,
];

/// A synthetic offline session for the third journey.
JourneyOfflineSession _offline(String id, {String visibility = 'published'}) =>
    JourneyOfflineSession(
      journeyId: _definition.id,
      sessionId: id,
      json: jsonEncode({
        'journeyId': _definition.id,
        'sessionId': id,
        'visibility': visibility,
        'editorial': 'approved',
        'rights': 'cleared',
        'offlineLicensed': true,
        'body': 'Synthetic fixture $id',
      }),
    );

/// Offline files with nothing saved yet; nothing touches the disk.
class _EmptyOfflineFiles implements JourneyOfflineFiles {
  @override
  bool get available => true;
  @override
  Future<String?> readSession(String journeyId, String sessionId) async => null;
  @override
  Future<void> saveSession(JourneyOfflineSession session) async {}
  @override
  Future<void> confirm(JourneyOfflineSession session) async {}
  @override
  Future<Uri?> mediaFile(JourneyOfflineMedia media) async => null;
  @override
  Future<void> saveMedia(JourneyOfflineMedia media) async {}
  @override
  Future<JourneyOfflineUsage> usage() async => const JourneyOfflineUsage();
  @override
  Future<void> removeJourney(String journeyId) async {}
}

void main() {
  final day1 = DateTime(2026, 12, 1);

  test('reads and validates with no code of its own', () {
    expect(_definition.validate(), isEmpty);
    expect(_definition.category, JourneyCategory.character);
    expect(_definition.publication, JourneyPublicationState.draft);
    expect(_definition.phases.map((phase) => phase.id), [
      't3-intro',
      't3-middle',
      't3-end',
    ]);
    expect(_definition.requiredSessionIds, [
      'T3-01',
      'T3-02',
      'T3-04',
      'T3-05',
      'T3-06',
    ]);
    // Every reference is a placeholder of a kind the engine knows.
    final references = <JourneyContentReference>[
      for (final session in _definition.sessions)
        for (final block in session.blocks) ?block.reference,
    ];
    expect(references, hasLength(4));
    expect(references.every((reference) => reference.isKnownKind), isTrue);
    expect(references.every((r) => r.id.startsWith('T3-')), isTrue);
    expect(
      JourneyDefinition.parse(jsonDecode(jsonEncode(_definition.toJson())))!
          .toJson(),
      _definition.toJson(),
    );
  });

  test('a sequential plan asks for one session and keeps the order', () {
    var enrollment = JourneyEnrollment(journeyId: _definition.id)
        .start(day1, planId: 'T3-STEP');
    expect(_states(JourneySchedule.build(_definition, enrollment, now: day1)), [
      JourneySlotState.due,
      JourneySlotState.locked,
      JourneySlotState.open,
      JourneySlotState.locked,
      JourneySlotState.upcoming,
      JourneySlotState.upcoming,
    ]);
    enrollment = enrollment.completeSession('T3-01', day1);
    expect(_states(JourneySchedule.build(_definition, enrollment, now: day1)), [
      JourneySlotState.done,
      JourneySlotState.due,
      JourneySlotState.open,
      JourneySlotState.locked,
      JourneySlotState.upcoming,
      JourneySlotState.upcoming,
    ]);
    expect(enrollment.nextSession(_definition), 'T3-02');
  });

  test('a flexible plan takes its pace from the definition', () {
    final enrollment = JourneyEnrollment(journeyId: _definition.id)
        .start(day1, planId: 'T3-SELF');
    final pacing = enrollment.pacing(_definition, day1);
    expect(pacing.perDay, 2);
    expect(pacing.dailyQuota(day1), 2);
    final schedule = JourneySchedule.build(_definition, enrollment, now: day1);
    expect(schedule.due.map((slot) => slot.id), ['T3-01', 'T3-05']);
  });

  test(
    'the catalog, reminders and removal treat it like any journey',
    () async {
      final kv = InMemoryKeyValueStore();
      final journeys = JourneysStore(kv);
      expect(
        summarizeJourney(_entry, _entry.enrollment(kv, journeys)).state,
        JourneyEnrollmentState.notStarted,
      );
      expect(journeyReminder([_entry], kv, journeys, day1, 'ar'), isNull);

      await journeys.write(
        JourneyEnrollment(journeyId: _definition.id)
            .start(day1, planId: 'T3-SELF')
            .completeSession('T3-01', day1),
      );
      final summary = summarizeJourney(_entry, _entry.enrollment(kv, journeys));
      expect(summary.state, JourneyEnrollmentState.active);
      expect((summary.completed, summary.total), (1, 5));
      expect(journeySessionsDue([_entry], kv, journeys, day1), [
        1,
        2,
        1,
        0,
        0,
        0,
        0,
      ]);
      final reminder = journeyReminder([_entry], kv, journeys, day1, 'en')!;
      expect(reminder.route, AppRoutes.journeyPlan('third-test-journey'));
      // The reminder names no session and carries none of its content.
      expect(reminder.body, isNot(contains('T3-')));

      await _entry.forget(kv, journeys);
      expect(journeys.read(_definition.id), isNull);
      expect(journeySessionsDue([_entry], kv, journeys, day1).sum, 0);
    },
  );

  test('only published, licensed sessions can be saved offline', () async {
    final plan = await JourneyOfflinePlan.prepare(_EmptyOfflineFiles(), [
      _offline('T3-01'),
      _offline('T3-02', visibility: 'draft'),
      _offline('T3-04', visibility: 'in-review'),
    ]);
    expect(plan.sessions.map((s) => s.sessionId), ['T3-01']);
    expect(plan.refused, 2);
  });

  testWidgets('it appears in the journey list and opens its page', (
    tester,
  ) async {
    await pumpMadarApp(
      tester,
      store: InMemoryKeyValueStore(),
      deviceLocales: const [Locale('ar')],
      initialLocation: AppRoutes.journeys,
      additionalOverrides: [
        journeyCatalogProvider.overrideWithValue([_entry]),
      ],
    );
    expect(find.text('رحلة اختبار ثالثة'), findsWidgets);
    await tester.tap(
      find.byKey(const ValueKey('journey-tile-third-test-journey')),
    );
    await tester.pumpAndSettle();
    expect(
      find.byKey(const ValueKey('journey-plan-third-test-journey')),
      findsOneWidget,
    );
  });
}

extension on List<int> {
  int get sum => fold(0, (total, value) => total + value);
}
