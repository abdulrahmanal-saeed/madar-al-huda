import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/journeys/application/journeys_catalog.dart';
import 'package:madar_al_huda/features/journeys/data/journey_offline_files.dart';
import 'package:madar_al_huda/features/journeys/data/journeys_store.dart';
import 'package:madar_al_huda/features/journeys/data/remote_journeys.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_enrollment.dart';
import 'package:madar_al_huda/features/journeys/presentation/journeys_screens.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';
import 'journeys_app_gaps_test.dart' show calendarJourney, parsed;
import 'journeys_screens_test.dart' show FakeOfflineFiles, testJourney;

/// M4-12: what the owner's journey controls do in the app: only Ramadan, off
/// Home, everything stopped and brought back, and an old link to a journey
/// that was stopped. Titles only; no religious text.
void main() {
  final ramadan = parsed(calendarJourney());
  final journeys = find.byType(JourneyTile, skipOffstage: false);

  /// The app settings the dashboard publishes, with the season open.
  Map<String, Object?> settings({bool shown = true}) => {
    'version': 1,
    'app': {
      'features': {'journeys': shown},
      'ramadan': {'show_from': '2020-01-01', 'show_until': '2099-01-01'},
    },
  };

  Future<InMemoryKeyValueStore> show(
    WidgetTester tester, {
    required List<RemoteJourney> listed,
    bool shown = true,
    InMemoryKeyValueStore? store,
    String location = AppRoutes.journeys,
    JourneyOfflineFiles? files,
  }) => pumpMadarApp(
    tester,
    store: store,
    initialLocation: location,
    managedLibrary: settings(shown: shown),
    additionalOverrides: [
      remoteJourneysProvider.overrideWith((_) => listed),
      if (files != null) journeyOfflineFilesProvider.overrideWithValue(files),
    ],
  );

  List<String> catalog(WidgetTester tester) =>
      ProviderScope.containerOf(tester.element(find.byType(Scaffold).first))
          .read(journeyCatalogProvider)
          .map((entry) => entry.id)
          .toList();

  Future<InMemoryKeyValueStore> learner() async {
    final store = InMemoryKeyValueStore();
    await JourneysStore(store).write(
      const JourneyEnrollment(journeyId: 'test-journey')
          .start(DateTime(2026, 12, 1), planId: 'test-plan')
          .completeSession('s1', DateTime(2026, 12, 1)),
    );
    return store;
  }

  testWidgets('only the Ramadan journey left on: it alone is listed', (
    tester,
  ) async {
    const other = RemoteJourney(definition: testJourney);
    final season = RemoteJourney(definition: ramadan);
    await show(tester, listed: [season, other]);
    expect(catalog(tester), [ramadan.id, 'test-journey']);
    await show(tester, listed: [season]);
    expect(catalog(tester), [ramadan.id]);
    expect(journeys, findsOneWidget);
  });

  testWidgets('a journey taken off Home stays in the journeys list', (
    tester,
  ) async {
    const quiet = RemoteJourney(definition: testJourney, homeVisible: false);
    await show(tester, listed: [quiet], location: AppRoutes.home);
    expect(
      find.byKey(const ValueKey('home-journeys'), skipOffstage: false),
      findsNothing,
    );
    await show(tester, listed: [quiet]);
    expect(journeys, findsOneWidget);
  });

  testWidgets(
    'everything stopped, then back, with the learner where they were',
    (tester) async {
      final store = await learner();
      final saved = {...store.values};
      const journey = RemoteJourney(definition: testJourney);
      await show(tester, listed: [journey], shown: false, store: store);
      expect(catalog(tester), isEmpty);
      expect(journeys, findsNothing);
      await show(tester, listed: [journey], store: store);
      expect(journeys, findsOneWidget);
      expect(
        store.values,
        containsPair(saved.keys.single, saved.values.single),
      );
      expect(JourneysStore(store).read('test-journey')!.completedSessions, {
        's1',
      });
    },
  );

  testWidgets('an old link to a stopped journey says so and removes nothing', (
    tester,
  ) async {
    final store = await learner();
    final before = {...store.values};
    final files = FakeOfflineFiles({
      'test-journey': (sessions: 2, bytes: 4096),
    });
    for (final (listed, shown) in [
      (const <RemoteJourney>[], true),
      (const [RemoteJourney(definition: testJourney)], false),
    ]) {
      for (final location in [
        AppRoutes.journey('test-journey'),
        AppRoutes.journeyPlan('test-journey'),
        AppRoutes.journeySession('test-journey', 's2'),
      ]) {
        await show(
          tester,
          listed: listed,
          shown: shown,
          store: store,
          location: location,
          files: files,
        );
        expect(
          find.byKey(const ValueKey('journey-missing')),
          findsOneWidget,
          reason: '$location shown: $shown',
        );
      }
    }
    expect(files.removed, isEmpty);
    expect(files.journeys.keys, ['test-journey']);
    for (final MapEntry(:key, :value) in before.entries) {
      expect(store.values[key], value);
    }
  });
}
