import 'dart:async';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/quran/data/chapter_reciters.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_edition.dart';
import 'package:madar_al_huda/features/quran/data/quran_services.dart';
import 'package:madar_al_huda/features/quran/presentation/recitation_player.dart';
import 'package:madar_al_huda/features/tafsir_journey/domain/journey_progress.dart';
import 'package:madar_al_huda/features/tafsir_journey/presentation/journey_recitation_controls.dart';
import 'package:madar_al_huda/features/tafsir_journey/presentation/tafsir_journey_screen.dart';
import 'package:material_ui/material_ui.dart';

Future<InMemoryKeyValueStore> _pump(
  WidgetTester tester,
  JourneyProgress progress, {
  Locale locale = const Locale('en'),
  double textScale = 1,
}) async {
  final edition = await tester.runAsync(() => MushafEdition.load(rootBundle));
  final store = InMemoryKeyValueStore({journeyProgressKey: progress.encode()});
  await tester.pumpWidget(
    ProviderScope(
      overrides: [
        keyValueStoreProvider.overrideWithValue(store),
        mushafEditionProvider.overrideWith((_) => edition!),
      ],
      child: MaterialApp(
        locale: locale,
        localizationsDelegates: const [
          AppLocalizations.delegate,
          ...GlobalMaterialLocalizations.delegates,
        ],
        supportedLocales: AppLocalizations.supportedLocales,
        builder: (context, child) => MediaQuery.withClampedTextScaling(
          minScaleFactor: textScale,
          maxScaleFactor: textScale,
          child: child!,
        ),
        home: const TafsirJourneyScreen(),
      ),
    ),
  );
  await tester.pumpAndSettle();
  return store;
}

void main() {
  final today = DateTime.now();

  testWidgets('a finished journey can be started again, keeping history', (
    tester,
  ) async {
    final finished =
        [for (var order = 1; order <= journeyUnitCount; order++) order].fold(
          const JourneyProgress().select(JourneyPlan.thirty, today),
          (progress, order) => progress.completeUnit(order, today),
        );
    final store = await _pump(tester, finished);
    expect(find.text('You finished the tafsir journey'), findsOneWidget);
    expect(find.text('Start journey'), findsNothing);
    await tester.tap(find.text('Start a new journey'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('Start again'));
    await tester.pumpAndSettle();
    final saved = JourneyProgress.decode(store.getString(journeyProgressKey));
    expect(saved.completed, isEmpty);
    expect(saved.history.single.completed, hasLength(journeyUnitCount));
    expect(find.text('You finished the tafsir journey'), findsNothing);
  });

  testWidgets('the flexible plan is set with chips, not a dropdown', (
    tester,
  ) async {
    final store = await _pump(
      tester,
      const JourneyProgress().select(JourneyPlan.flexible, today),
    );
    expect(find.byType(DropdownButton<int>), findsNothing);
    final three = find.widgetWithText(ChoiceChip, '3 units per day');
    await tester.ensureVisible(three);
    await tester.tap(three);
    await tester.pumpAndSettle();
    expect(
      JourneyProgress.decode(store.getString(journeyProgressKey))
          .flexibleTarget,
      3,
    );
  });

  testWidgets('the progress card fits Arabic text at double size', (
    tester,
  ) async {
    await _pump(
      tester,
      const JourneyProgress().select(JourneyPlan.sixty, today),
      locale: const Locale('ar'),
      textScale: 2,
    );
    expect(tester.takeException(), isNull);
    expect(find.text('تقدّم رحلتك'), findsOneWidget);
  });

  testWidgets('recitation uses the Mushaf reciter with no picker or name', (
    tester,
  ) async {
    final edition = await tester.runAsync(() => MushafEdition.load(rootBundle));
    final store = InMemoryKeyValueStore({reciterPreferenceKey: 'mp3quran-121'});
    ChapterReciter? chosen;
    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          keyValueStoreProvider.overrideWithValue(store),
          quranCatalogProvider.overrideWith(
            (ref, language) => Completer<QuranCatalog>().future,
          ),
        ],
        child: MaterialApp(
          localizationsDelegates: const [
            AppLocalizations.delegate,
            ...GlobalMaterialLocalizations.delegates,
          ],
          supportedLocales: AppLocalizations.supportedLocales,
          home: Scaffold(
            body: Column(
              children: [
                JourneyRecitationControls(
                  edition: edition!,
                  start: 1,
                  end: 7,
                  unitId: 'QTJ-TEST',
                ),
                Consumer(
                  builder: (context, ref, _) {
                    chosen = selectedReciter(ref, publishedChapterReciters);
                    return const SizedBox.shrink();
                  },
                ),
              ],
            ),
          ),
        ),
      ),
    );
    await tester.pump();
    expect(find.byTooltip('Play unit recitation'), findsOneWidget);
    expect(find.byType(DropdownButton<ChapterReciter>), findsNothing);
    for (final reader in publishedChapterReciters) {
      expect(find.text(reader.englishName), findsNothing);
    }
    expect(chosen?.key, 'mp3quran-121');
  });
}
