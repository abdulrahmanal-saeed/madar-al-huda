import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/app/first_run.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/journeys/application/journeys_catalog.dart';
import 'package:madar_al_huda/features/journeys/data/journeys_store.dart';
import 'package:madar_al_huda/features/journeys/data/remote_journeys.dart';
import 'package:madar_al_huda/features/journeys/presentation/journey_lesson_view.dart';
import 'package:madar_al_huda/features/journeys/presentation/journey_plan_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../helpers/pump_app.dart';

/// R07B fresh RAM-BEF-01 snapshot checks. The fresh snapshot (10 documents
/// including real AR/EN lesson documents) is fetched read-only into the temp
/// lab workspace and is not added to Git. The legacy 8-document repo fixture
/// stays for backward-compatibility coverage.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  final workspace = Platform.environment['MADAR_R07_WORKSPACE'];
  final freshPath =
      Platform.environment['MADAR_R07_FRESH_SESSION'] ??
      (workspace == null || workspace.isEmpty
          ? null
          : '$workspace/fixtures/journey_session_probe_r07b.json');
  if (freshPath == null || !File(freshPath).existsSync()) {
    test(
      'R07B fresh RAM-BEF-01 snapshot checks require MADAR_R07_WORKSPACE or MADAR_R07_FRESH_SESSION',
      () {},
      skip: 'Fresh released snapshot is kept only in the temporary lab workspace.',
    );
    return;
  }

  Map<String, dynamic> readJson(String path) =>
      jsonDecode(File(path).readAsStringSync()) as Map<String, dynamic>;

  Map<String, dynamic> freshRaw() => readJson(freshPath);
  Map<String, dynamic> legacyRaw() =>
      readJson('test/fixtures/r07/journey_session_probe.json');

  JourneySessionContent parseFresh() => JourneySessionContent.parse(
    freshRaw(),
    journeyId: 'ramadan-v2',
    sessionId: 'RAM-BEF-01',
  );

  JourneyEntry ramadanEntry() => remoteJourneyEntry(
    parseRemoteJourneys(readJson('test/fixtures/r07/journeys_prod.json'))
        .single,
  );

  test('R07B fresh snapshot has 10 documents with real AR/EN lessons; legacy snapshot still parses', () {
    final fresh = parseFresh();
    expect(fresh.documents, hasLength(10));
    expect(fresh.documents.where((doc) => doc.kind == 'lesson').length, 2);
    expect(
      fresh.documents.map((doc) => '${doc.kind}:${doc.language}').toList(),
      containsAllInOrder([
        'overview:ar',
        'overview:en',
        'detailed:ar',
        'detailed:en',
        'note:ar',
        'note:en',
        'reflection:ar',
        'reflection:en',
        'lesson:ar',
        'lesson:en',
      ]),
    );
    final ar = fresh.lesson('ar')!;
    final en = fresh.lesson('en')!;
    expect(ar.title, 'التوبة: الباب الذي تبدأ منه');
    expect(en.title, 'Repentance: The Door You Begin With');
    expect(ar.blocks, isNotEmpty);
    expect(en.blocks, isNotEmpty);
    expect(ar.subtitle, isNotEmpty);
    expect(en.subtitle, isNotEmpty);
    expect(ar.wordCount, greaterThan(300));
    expect(en.wordCount, greaterThan(900));
    expect(fresh.lessonLanguage('ar'), 'ar');
    expect(fresh.lessonLanguage('en'), 'en');
    // Legacy parts still return the reviewed short texts.
    expect(fresh.text('overview', 'ar'), contains('أن تبدأ توبة صادقة اليوم'));
    expect(
      fresh.text('overview', 'en'),
      contains('Begin a sincere return to Allah today'),
    );

    // The legacy snapshot stays readable with 8 documents and no lesson.
    final legacy = JourneySessionContent.parse(
      legacyRaw(),
      journeyId: 'ramadan-v2',
      sessionId: 'RAM-BEF-01',
    );
    expect(legacy.documents, hasLength(8));
    expect(legacy.documents.any((doc) => doc.kind == 'lesson'), isFalse);
    expect(legacy.lesson('ar'), isNull);
    expect(legacy.lesson('en'), isNull);
    expect(legacy.text('overview', 'en'), fresh.text('overview', 'en'));
    expect(legacy.title?.ar, fresh.title?.ar);
    expect(legacy.title?.en, fresh.title?.en);
  });

  for (final locale in const [Locale('ar'), Locale('en')]) {
    final ar = locale.languageCode == 'ar';
    testWidgets(
      'R07B JourneyLessonView renders real fresh RAM-BEF-01 lesson in ${locale.languageCode} with related material after notes',
      (tester) async {
        final fresh = parseFresh();
        final expectedTitle = ar
            ? 'التوبة: الباب الذي تبدأ منه'
            : 'Repentance: The Door You Begin With';
        await pumpMadarApp(
          tester,
          store: InMemoryKeyValueStore({firstRunDoneKey: true}),
          deviceLocales: [locale],
          initialLocation: AppRoutes.journeySession('ramadan-v2', 'RAM-BEF-01'),
          additionalOverrides: [
            journeyCatalogProvider.overrideWithValue([ramadanEntry()]),
            journeySessionContentProvider.overrideWith((_, _) async => fresh),
          ],
        );
        expect(find.byType(JourneySessionScreen), findsOneWidget);
        expect(find.byType(JourneyLessonView), findsOneWidget);
        expect(find.byKey(const ValueKey('journey-lesson')), findsOneWidget);
        expect(
          find.byKey(const ValueKey('journey-lesson-title')),
          findsOneWidget,
        );
        expect(find.text(expectedTitle), findsOneWidget);
        expect(
          tester
              .widget<Text>(find.byKey(const ValueKey('journey-lesson-title')))
              .data,
          expectedTitle,
        );
        expect(
          find.textContaining(
            ar ? 'ابدأ توبة صادقة اليوم' : 'Start a sincere repentance today',
          ),
          findsOneWidget,
        );
        expect(
          find.byKey(const ValueKey('journey-lesson-practice')),
          findsOneWidget,
        );
        expect(
          find.byKey(const ValueKey('journey-lesson-summary')),
          findsOneWidget,
        );
        expect(
          find.byKey(const ValueKey('journey-lesson-quran-39:53')),
          findsOneWidget,
        );
        expect(
          find.byKey(const ValueKey('journey-lesson-hadith-muslim:2759')),
          findsOneWidget,
        );
        expect(
          find.byKey(const ValueKey('journey-lesson-related')),
          findsOneWidget,
        );
        // The lesson replaces the session's old short texts.
        expect(
          find.textContaining(
            ar
                ? 'أن تبدأ توبة صادقة اليوم'
                : 'Begin a sincere return to Allah today',
          ),
          findsNothing,
        );
        expect(
          Directionality.of(
            tester.element(find.byKey(const ValueKey('journey-lesson'))),
          ),
          ar ? TextDirection.rtl : TextDirection.ltr,
        );
        final notes = tester.getTopLeft(
          find.byKey(const ValueKey('journey-lesson-notes')),
        );
        final related = tester.getTopLeft(
          find.byKey(const ValueKey('journey-lesson-related')),
        );
        expect(related.dy, greaterThan(notes.dy));
        expect(tester.takeException(), isNull);
      },
    );
  }

  testWidgets(
    'R07B legacy progress survives switching to the fresh lesson snapshot',
    (tester) async {
      // Progress written by an older app/snapshot version, keyed by stable id.
      final store = InMemoryKeyValueStore({
        firstRunDoneKey: true,
        journeysStorageKey: jsonEncode({
          'version': 1,
          'journeys': {
            'ramadan-v2': {
              'journeyId': 'ramadan-v2',
              'planId': 'ramadan',
              'sessions': {
                'RAM-BEF-01': {'completed': true},
              },
            },
          },
        }),
      });
      final fresh = parseFresh();
      expect(fresh.lesson('en'), isNotNull);
      expect(fresh.documents, hasLength(10));
      final enrollment = JourneysStore(store).read('ramadan-v2');
      expect(enrollment, isNotNull);
      expect(enrollment!.completedSessions, contains('RAM-BEF-01'));

      await pumpMadarApp(
        tester,
        store: store,
        deviceLocales: const [Locale('en')],
        initialLocation: AppRoutes.journeySession('ramadan-v2', 'RAM-BEF-01'),
        additionalOverrides: [
          journeyCatalogProvider.overrideWithValue([ramadanEntry()]),
          journeySessionContentProvider.overrideWith((_, _) async => fresh),
        ],
      );
      expect(find.byType(JourneyLessonView), findsOneWidget);
      expect(find.text('Repentance: The Door You Begin With'), findsOneWidget);
      final done = find.byKey(const ValueKey('journey-session-done'));
      expect(done, findsOneWidget);
      await tester.scrollUntilVisible(done, 300, scrollable: pageScrollable);
      await tester.pumpAndSettle();
      expect(done, findsOneWidget);
      // Existing completion record remains untouched.
      final saved = JourneysStore(store).read('ramadan-v2');
      expect(saved!.completedSessions, contains('RAM-BEF-01'));
      final raw = jsonDecode(
        store.getString(journeysStorageKey)!,
      ) as Map<String, dynamic>;
      expect((raw['journeys'] as Map).containsKey('ramadan-v2'), isTrue);
    },
  );
}
