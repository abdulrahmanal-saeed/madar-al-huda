import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_edition.dart';
import 'package:madar_al_huda/features/tafsir_journey/data/journey_repository.dart';
import 'package:madar_al_huda/features/tafsir_journey/domain/journey_progress.dart';
import 'package:madar_al_huda/features/tafsir_journey/presentation/tafsir_journey_screen.dart';
import 'package:material_ui/material_ui.dart';

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  test('switch plans, recover missed days and keep local history', () {
    final monday = DateTime(2026, 12, 7);
    final tuesday = DateTime(2026, 12, 8);
    final friday = DateTime(2026, 12, 11);
    final initial = const JourneyProgress().select(JourneyPlan.thirty, monday);
    expect(initial.todaysUnits(monday), [1, 2, 3, 4]);
    final studied = initial
        .completeUnit(1, monday)
        .completeUnit(1, monday)
        .recordReading(2, 54);
    final switched = studied.select(JourneyPlan.sixty, tuesday);
    expect(switched.todaysUnits(tuesday), [2, 3]);
    expect(switched.completed, {1});
    expect(switched.currentUnit, 2);
    expect(switched.readingOffsets, {2: 54});
    final paused = switched.pause(tuesday);
    expect(paused.todaysUnits(tuesday), isEmpty);
    final resumed = JourneyProgress.decode(paused.encode()).resume(friday);
    // The 60-day plan was re-anchored on Tuesday, and the paused days
    // do not count against it.
    expect(resumed.studyDay(friday), 1);
    expect(resumed.todaysUnits(friday), [2, 3]);
    expect(resumed.select(JourneyPlan.oneTwenty, friday).todaysUnits(friday), [
      2,
    ]);
    expect(
      resumed
          .select(JourneyPlan.flexible, friday, target: 3)
          .todaysUnits(friday),
      [2, 3, 4],
    );
    final next = resumed.restart(friday);
    expect(next.completed, isEmpty);
    expect(next.history.single.completed, {1});
    expect(JourneyProgress.decode(next.encode()).history.single.completed, {1});
  });

  test('malformed progress and out-of-range values are ignored', () {
    expect(JourneyProgress.decode('invalid').remaining.length, 120);
    final partial = JourneyProgress.decode(
      '{"version":1,"completed":[0,1,1,121],"currentUnit":-1,"readingOffsets":{"5":-1,"2":61}}',
    );
    expect(partial.completed, {1});
    expect(partial.currentUnit, isNull);
    expect(partial.readingOffsets, {2: 61});
  });

  testWidgets(
    'English preview opens the first unit and restores the verse cursor',
    (tester) async {
      final edition = await tester.runAsync(
        () => MushafEdition.load(rootBundle),
      );
      final store = InMemoryKeyValueStore();
      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            keyValueStoreProvider.overrideWithValue(store),
            mushafEditionProvider.overrideWith((_) => edition!),
            journeyPreviewTitlesProvider.overrideWith(
              (_) async => const {
                1: (ar: 'الهداية والعبادة', en: 'Guidance and Worship'),
                2: (
                  ar: 'الإيمان والشكر والاستجابة',
                  en: 'Faith, Gratitude and Obedience',
                ),
              },
            ),
          ],
          child: const MaterialApp(
            localizationsDelegates: [
              AppLocalizations.delegate,
              ...GlobalMaterialLocalizations.delegates,
            ],
            supportedLocales: AppLocalizations.supportedLocales,
            home: TafsirJourneyScreen(),
          ),
        ),
      );
      await tester.pumpAndSettle();
      await tester.tap(find.text('Start journey'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('30 days'));
      await tester.pumpAndSettle();
      final firstUnit = find.text('Guidance and Worship');
      await tester.scrollUntilVisible(firstUnit, 180);
      expect(
        find.textContaining(RegExp(r'From .* 1 to .* 43')),
        findsOneWidget,
      );
      expect(find.text('QTJ-001'), findsNothing);
      // The unit's opening words, from the Mushaf, tell units of one surah
      // apart.
      expect(find.textContaining('«'), findsWidgets);
      await tester.tap(firstUnit);
      await tester.pumpAndSettle();
      await tester.tap(find.text('Next verse'));
      await tester.pumpAndSettle();
      expect(
        JourneyProgress.decode(store.getString(journeyProgressKey))
            .readingOffsets,
        {1: 1},
      );
      // The session opens on the verses: no list of steps to tick.
      expect(find.text('Reading'), findsNothing);

      // A swipe towards the end of the line turns to the next verse.
      await tester.fling(
        find.byKey(const ValueKey('journey-verse-swipe')),
        const Offset(-300, 0),
        1000,
      );
      await tester.pumpAndSettle();
      expect(find.textContaining('· verse 3'), findsOneWidget);
      await tester.fling(
        find.byKey(const ValueKey('journey-verse-swipe')),
        const Offset(300, 0),
        1000,
      );
      await tester.pumpAndSettle();
      expect(find.textContaining('· verse 2'), findsOneWidget);

      await tester.pageBack();
      await tester.pumpAndSettle();
      final resume = find.text('Continue last unit');
      await tester.scrollUntilVisible(resume, -180);
      await tester.pumpAndSettle();
      await tester.tap(resume);
      await tester.pumpAndSettle();
      expect(find.textContaining('· verse 2'), findsOneWidget);

      // The whole passage lists every verse of the unit, numbered, and
      // reaching its end completes the unit without any button.
      expect(find.text('Mark unit studied'), findsNothing);
      expect(find.text('I read the passage'), findsNothing);
      await tester.tap(find.text('Whole passage'));
      await tester.pumpAndSettle();
      expect(
        JourneyProgress.decode(store.getString(journeyProgressKey)).completed,
        isEmpty,
      );
      final lastVerse = find.textContaining('﴿43﴾');
      expect(lastVerse, findsOneWidget);
      await tester.ensureVisible(lastVerse);
      await tester.pumpAndSettle();
      final saved = JourneyProgress.decode(store.getString(journeyProgressKey));
      expect(saved.steps[1], contains(JourneyStep.read));
      expect(saved.completed, {1});
      expect(find.text('Well done, keep going'), findsOneWidget);
    },
  );
  testWidgets('Arabic preview uses RTL and exposes the same plans', (
    tester,
  ) async {
    final edition = await tester.runAsync(() => MushafEdition.load(rootBundle));
    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          keyValueStoreProvider.overrideWithValue(InMemoryKeyValueStore()),
          mushafEditionProvider.overrideWith((_) => edition!),
        ],
        child: const MaterialApp(
          locale: Locale('ar'),
          localizationsDelegates: [
            AppLocalizations.delegate,
            ...GlobalMaterialLocalizations.delegates,
          ],
          supportedLocales: AppLocalizations.supportedLocales,
          home: TafsirJourneyScreen(),
        ),
      ),
    );
    await tester.pumpAndSettle();
    expect(find.text('رحلة مع القرآن'), findsOneWidget);
    expect(
      Directionality.of(tester.element(find.byType(TafsirJourneyScreen))),
      TextDirection.rtl,
    );
    await tester.tap(find.text('ابدأ الرحلة'));
    await tester.pumpAndSettle();
    await tester.tap(find.text('٦٠ يومًا'));
    await tester.pumpAndSettle();
    await tester.scrollUntilVisible(find.text('الوحدة ٢'), 160);
    expect(find.textContaining('من الآية ٤٤ إلى ٧٤'), findsOneWidget);
    expect(find.text('QTJ-002'), findsNothing);
    expect(find.text('الوحدة ٣'), findsNothing);

    final index = find.text('كل الوحدات');
    await tester.scrollUntilVisible(index, -200);
    await tester.tap(index);
    await tester.pumpAndSettle();
    // The juz being read opens by itself, with its progress.
    expect(find.text('٠ من ٤ وحدات مكتملة'), findsWidgets);
    expect(find.textContaining('من الآية ٤٤ إلى ٧٤'), findsOneWidget);
    expect(find.text('QTJ-002'), findsNothing);
  });
}
