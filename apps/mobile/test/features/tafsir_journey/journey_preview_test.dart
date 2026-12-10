import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_edition.dart';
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
    expect(initial.todaysUnits, [1, 2, 3, 4]);
    final studied = initial
        .completeUnit(1)
        .completeUnit(1)
        .recordReading(2, 54);
    final switched = studied.select(JourneyPlan.sixty, tuesday);
    expect(switched.todaysUnits, [2, 3]);
    expect(switched.completed, {1});
    expect(switched.currentUnit, 2);
    expect(switched.readingOffsets, {2: 54});
    final paused = switched.pause(tuesday);
    expect(paused.todaysUnits, isEmpty);
    final resumed = JourneyProgress.decode(paused.encode()).resume(friday);
    expect(resumed.studyDay(friday), 2);
    expect(resumed.todaysUnits, [2, 3]);
    expect(resumed.select(JourneyPlan.oneTwenty, friday).todaysUnits, [2]);
    expect(
      resumed.select(JourneyPlan.flexible, friday, target: 3).todaysUnits,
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
      await tester.tap(find.text('30 days'));
      await tester.pumpAndSettle();
      expect(find.text('1:1–2:43'), findsOneWidget);
      await tester.tap(find.text('QTJ-001'));
      await tester.pumpAndSettle();
      await tester.tap(find.text('Next verse'));
      await tester.pumpAndSettle();
      expect(
        JourneyProgress.decode(store.getString(journeyProgressKey))
            .readingOffsets,
        {1: 1},
      );
      await tester.pageBack();
      await tester.pumpAndSettle();
      await tester.tap(find.text('Continue last unit'));
      await tester.pumpAndSettle();
      expect(find.textContaining('· 2'), findsOneWidget);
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
    expect(find.text('رحلة مع القرآن — ختمة التفسير'), findsOneWidget);
    expect(
      Directionality.of(tester.element(find.byType(TafsirJourneyScreen))),
      TextDirection.rtl,
    );
    await tester.tap(find.text('٦٠ يومًا'));
    await tester.pumpAndSettle();
    expect(find.text('QTJ-001'), findsOneWidget);
    expect(find.text('QTJ-002'), findsOneWidget);
    expect(find.text('QTJ-003'), findsNothing);
  });
}
