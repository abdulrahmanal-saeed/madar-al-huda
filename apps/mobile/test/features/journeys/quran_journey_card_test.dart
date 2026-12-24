import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/features/journeys/application/journeys_catalog.dart';
import 'package:madar_al_huda/features/journeys/data/remote_journeys.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_definition.dart';
import 'package:madar_al_huda/features/journeys/presentation/journey_plan_screen.dart';
import 'package:madar_al_huda/features/tafsir_journey/data/journey_repository.dart';
import 'package:madar_al_huda/features/tafsir_journey/domain/journey_progress.dart';
import 'package:madar_al_huda/features/tafsir_journey/domain/tafsir_journey_policy.dart';
import 'package:madar_al_huda/features/tafsir_journey/presentation/journey_design.dart';
import 'package:madar_al_huda/features/tafsir_journey/presentation/tafsir_journey_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';

/// The released Quran lessons and the built-in 120 units are one journey, so
/// only one card shows. Placeholder structure; there is no religious text.
RemoteJourney released(String id) => RemoteJourney(
  definition: JourneyDefinition(
    id: id,
    version: 1,
    title: const JourneyText(ar: 'رحلة مع القرآن', en: 'Released lessons'),
    category: JourneyCategory.learning,
    publication: JourneyPublicationState.published,
    plans: const [
      JourneyPlanOption(
        id: 'steady',
        strategy: JourneyScheduleStrategy.sequential,
      ),
    ],
    phases: const [
      JourneyPhase(
        id: 'p1',
        sessions: [
          JourneySession(id: 's1'),
          JourneySession(id: 's2'),
        ],
      ),
    ],
  ),
);

void main() {
  test('the built-in card stays until its lessons are released', () {
    List<String> ids(List<RemoteJourney> remote, {bool enabled = true}) => [
      for (final entry in builtInJourneys(remote, enabled: enabled)) entry.id,
    ];
    expect(ids(const []), [tafsirJourneyId]);
    expect(ids([released('ramadan-v2')]), [tafsirJourneyId]);
    expect(ids([released(quranJourneyId)]), isEmpty);
    expect(ids(const [], enabled: false), isEmpty);
  });

  for (final (locale, title) in const [
    (Locale('ar'), 'رحلة مع القرآن'),
    (Locale('en'), 'Quran Journey'),
  ]) {
    testWidgets('[$locale] the released lessons wear the journey\'s picture', (
      tester,
    ) async {
      await pumpMadarApp(
        tester,
        deviceLocales: [locale],
        initialLocation: AppRoutes.journeys,
        additionalOverrides: [
          journeyCatalogProvider.overrideWithValue([
            remoteJourneyEntry(released(quranJourneyId)),
          ]),
        ],
      );
      expect(find.byType(JourneyBanner), findsOneWidget);
      expect(find.text(title), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  }

  testWidgets('the stories for children wear their picture', (tester) async {
    await pumpMadarApp(
      tester,
      deviceLocales: const [Locale('ar')],
      initialLocation: AppRoutes.journeys,
      additionalOverrides: [
        journeyCatalogProvider.overrideWithValue([
          remoteJourneyEntry(released('quran-stories')),
        ]),
      ],
    );
    final banner = tester.widget<JourneyBanner>(find.byType(JourneyBanner));
    expect(
      banner.image,
      const AssetImage('assets/brand/quran-stories-hero.webp'),
    );
    expect(tester.takeException(), isNull);
  });

  testWidgets('the old address opens the released lessons', (tester) async {
    await pumpMadarApp(
      tester,
      deviceLocales: const [Locale('en')],
      initialLocation: AppRoutes.tafsirJourney,
      additionalOverrides: [
        journeyCatalogProvider.overrideWithValue([
          remoteJourneyEntry(released(quranJourneyId)),
        ]),
      ],
    );
    expect(find.byType(JourneyPlanScreen), findsOneWidget);
    expect(find.byType(TafsirJourneyScreen), findsNothing);
    expect(tester.takeException(), isNull);
  }, skip: !(journeyPreviewEnabled || journeyReleaseEnabled));
}
