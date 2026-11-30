import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_riverpod/misc.dart' show Override;
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/generated/app_localizations.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/routing/app_sections.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/adhkar/presentation/dhikr_content.dart';
import 'package:madar_al_huda/features/fiqh/data/fiqh_catalog.dart';
import 'package:madar_al_huda/features/fiqh/presentation/fiqh_screen.dart';
import 'package:madar_al_huda/features/hadith/data/hadeeth_enc.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_app_data.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_repository.dart';
import 'package:madar_al_huda/features/hadith/data/local/hadith_user_store.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_day.dart';
import 'package:madar_al_huda/features/hadith/presentation/hadith_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';
import 'fakes.dart';

List<Override> overrides({
  FakeHadithRepository? repository,
  FakeProgressStore? progress,
  List<Override> extra = const [],
}) => [
  hadithCatalogProvider('en').overrideWith((_) => HadithCatalog(const [])),
  hadithCatalogProvider('ar').overrideWith((_) => HadithCatalog(const [])),
  hadithRepositoryProvider.overrideWith(
    (_) => repository ?? FakeHadithRepository(),
  ),
  hadithProgressStoreProvider.overrideWith(
    (_) => progress ?? FakeProgressStore(),
  ),
  hadithPackagesProvider.overrideWith((_) => FakePackages()),
  ...extra,
];

Future<void> pumpHadith(
  WidgetTester tester, {
  FakeHadithRepository? repository,
  FakeProgressStore? progress,
  String location = AppRoutes.hadith,
  FiqhCatalog? fiqh,
  List<Override> extra = const [],
  List<Locale> locales = const [Locale('en', 'US')],
}) => pumpMadarApp(
  tester,
  deviceLocales: locales,
  initialLocation: location,
  fiqhCatalog: fiqh,
  additionalOverrides: overrides(
    repository: repository,
    progress: progress,
    extra: extra,
  ),
);

String todaysId() =>
    hadithOfTheDay(DateTime.now(), [for (final e in testEntries) e.hadithId])!;

void main() {
  group('hadith of the day', () {
    testWidgets('shows a hadith from the installed books and opens it', (
      tester,
    ) async {
      await pumpHadith(tester);
      expect(find.byKey(const Key('hadith-day')), findsOneWidget);
      expect(find.text('Hadith of the day'), findsOneWidget);
      final record = testRecords[todaysId()]!;
      expect(find.text(record.text.ar), findsWidgets);
      await tester.tap(find.byKey(const Key('hadith-day')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('hadith-arabic')), findsOneWidget);
      expect(find.text('1 of 1'), findsOneWidget);
    });

    testWidgets('is hidden when no book is installed', (tester) async {
      await pumpHadith(
        tester,
        repository: FakeHadithRepository(installed: false),
      );
      expect(find.byKey(const Key('hadith-day')), findsNothing);
      expect(find.byKey(const Key('hadith-open-learning')), findsNothing);
    });
  });

  group('learning and review', () {
    final today = DateTime.now();

    Future<FakeProgressStore> store() async {
      final progress = FakeProgressStore();
      await progress.setMemorization(
        'hadeethenc:9001',
        HadithMemorization.learning,
        now: today.subtract(const Duration(days: 3)),
      );
      await progress.setMemorization('mh:two', HadithMemorization.planned);
      await progress.setMemorization(
        'mh:sparse',
        HadithMemorization.memorized,
        now: today,
      );
      await progress.setRead('mh:two', HadithReadStatus.read);
      return progress;
    }

    testWidgets('the home page counts what is due today', (tester) async {
      await pumpHadith(tester, progress: await store());
      expect(find.text('1 hadith to review today'), findsOneWidget);
    });

    testWidgets('empty at first', (tester) async {
      await pumpHadith(tester);
      await tester.tap(find.byKey(const Key('hadith-open-learning')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('hadith-learning-empty')), findsOneWidget);
    });

    testWidgets('lists every state and the next review dates', (tester) async {
      await pumpHadith(tester, progress: await store());
      await tester.tap(find.byKey(const Key('hadith-open-learning')));
      await tester.pumpAndSettle();
      expect(find.text('I want to memorize'), findsOneWidget);
      expect(find.text('Memorizing now'), findsOneWidget);
      expect(find.text('Memorized'), findsOneWidget);
      expect(find.text('Recently read'), findsOneWidget);
      expect(find.byKey(const Key('hadith-due-count')), findsOneWidget);
      expect(find.textContaining('Next review:'), findsWidgets);
      await tester.tap(find.byKey(const Key('hadith-learning-mh:sparse')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('hadith-arabic')), findsOneWidget);
    });

    testWidgets('recall hides the text until asked and spaces the review', (
      tester,
    ) async {
      final progress = await store();
      await pumpHadith(tester, progress: progress);
      await tester.tap(find.byKey(const Key('hadith-open-learning')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('hadith-review-start')));
      await tester.pumpAndSettle();
      // Only a hint: the first words, not the hadith.
      expect(find.byKey(const Key('hadith-recall-hint')), findsOneWidget);
      expect(find.byKey(const Key('hadith-recall-text')), findsNothing);
      expect(find.text('First text about intention'), findsNothing);
      await tester.tap(find.byKey(const Key('hadith-recall-show')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('hadith-recall-text')), findsOneWidget);
      await tester.tap(find.byKey(const Key('hadith-recall-remembered')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('hadith-recall-done')), findsOneWidget);
      final after = await progress.progress('hadeethenc:9001');
      expect(after.reviewLevel, 1);
      expect(after.reviewAt!.isAfter(today), isTrue);
      await tester.pageBack();
      await tester.pumpAndSettle();
      // Nothing left to review today.
      expect(find.byKey(const Key('hadith-review-start')), findsNothing);
    });

    testWidgets('forgetting brings it back tomorrow', (tester) async {
      final progress = await store();
      await progress.recordReview('hadeethenc:9001', remembered: true);
      await progress.setMemorization(
        'hadeethenc:9001',
        HadithMemorization.learning,
        reviewAt: DateTime.now().subtract(const Duration(days: 1)),
      );
      await pumpHadith(tester, progress: progress);
      await tester.tap(find.byKey(const Key('hadith-open-learning')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('hadith-review-start')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('hadith-recall-show')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('hadith-recall-forgot')));
      await tester.pumpAndSettle();
      final after = await progress.progress('hadeethenc:9001');
      expect(after.reviewLevel, 0);
      expect(after.memorization, HadithMemorization.learning);
    });

    testWidgets('choosing "I want to memorize it" adds it to the list', (
      tester,
    ) async {
      final progress = FakeProgressStore();
      await pumpHadith(tester, progress: progress);
      await tester.tap(find.byKey(const Key('hadith-book-test-book')));
      await tester.pumpAndSettle();
      await tester.tap(find.text('All hadiths'));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('hadith-entry-2')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('hadith-memorization-menu')));
      await tester.pumpAndSettle();
      await tester.tap(find.text('I want to memorize it'));
      await tester.pumpAndSettle();
      expect(
        (await progress.progress('mh:two')).memorization,
        HadithMemorization.planned,
      );
      await tester.tap(find.byKey(const Key('hadith-memorization-menu')));
      await tester.pumpAndSettle();
      await tester.tap(find.text("I'm memorizing it"));
      await tester.pumpAndSettle();
      expect(find.textContaining('Next review:'), findsOneWidget);
    });

    testWidgets('Arabic labels', (tester) async {
      await pumpHadith(
        tester,
        progress: await store(),
        locales: const [Locale('ar', 'EG')],
      );
      expect(find.text('حديث اليوم'), findsOneWidget);
      await tester.tap(find.byKey(const Key('hadith-open-learning')));
      await tester.pumpAndSettle();
      expect(find.text('قيد الحفظ'), findsOneWidget);
      expect(find.text('ابدأ المراجعة'), findsOneWidget);
    });
  });

  group('links from elsewhere', () {
    testWidgets('a link opens the installed hadith', (tester) async {
      await pumpHadith(tester, location: '${AppRoutes.hadith}?open=mh%3Atwo');
      expect(find.text('Second text about prayer'), findsOneWidget);
    });

    testWidgets('a link to a hadith that is not here says so, nothing breaks', (
      tester,
    ) async {
      await pumpHadith(tester, location: '${AppRoutes.hadith}?open=mh%3Anone');
      expect(
        find.text('This hadith is not available on this device.'),
        findsOneWidget,
      );
      // Still on the hadith home page.
      expect(find.text('Books'), findsOneWidget);
    });

    testWidgets('a HadeethEnc id that is not installed still opens online', (
      tester,
    ) async {
      await pumpHadith(
        tester,
        location: '${AppRoutes.hadith}?open=hadeethenc%3A123',
      );
      expect(find.byType(HadithReaderScreen), findsOneWidget);
    });

    testWidgets('the adhkar entry opens the full hadith', (tester) async {
      late WidgetRef captured;
      await tester.pumpWidget(
        ProviderScope(
          overrides: [
            ...overrides(),
            keyValueStoreProvider.overrideWithValue(InMemoryKeyValueStore()),
            hadithDetailProvider((language: 'ar', id: '9001')).overrideWith(
              (_) => const HadithDetail(id: '9001', title: 't', text: 'نص'),
            ),
          ],
          child: MaterialApp(
            locale: const Locale('en'),
            localizationsDelegates: [
              ...AppLocalizations.localizationsDelegates,
              ...GlobalMaterialLocalizations.delegates,
            ],
            supportedLocales: AppLocalizations.supportedLocales,
            home: Scaffold(
              body: Consumer(
                builder: (context, ref, _) {
                  captured = ref;
                  return const SingleChildScrollView(
                    child: DhikrContent(hadith: 9001),
                  );
                },
              ),
            ),
          ),
        ),
      );
      await tester.pumpAndSettle();
      expect(captured, isNotNull);
      await tester.tap(find.byKey(const Key('dhikr-open-hadith')));
      await tester.pumpAndSettle();
      // 9001 is not a HadeethEnc id in the fake books ("hadeethenc:9001" is).
      expect(find.byKey(const Key('hadith-arabic')), findsOneWidget);
    });

    testWidgets(
      'fiqh evidence opens the hadith, and the hadith lists its issues',
      (tester) async {
        final catalog = FiqhCatalog.decode({
          'schemaVersion': 1,
          'kind': 'published_fiqh',
          'disclaimer': {'ar': 'اختبار', 'en': 'Synthetic data only'},
          'categories': [
            {
              'id': 'prayer',
              'title': {'ar': 'الصلاة', 'en': 'Prayer'},
            },
          ],
          'issues': [
            {
              'id': 'first',
              'slug': 'first',
              'number': 'FIQH-1',
              'categoryId': 'prayer',
              'revision': 1,
              'status': 'published',
              'title': {'ar': 'مسألة', 'en': 'A synthetic issue'},
              'summary': {'ar': 'ملخص', 'en': 'Summary'},
              'positions': {
                for (final school in fiqhSchools)
                  school: {
                    'ruling': {'ar': 'قول', 'en': 'Ruling $school'},
                  },
              },
              'evidence': [
                {
                  'id': 'e1',
                  'type': 'hadith',
                  'text': {'ar': 'دليل', 'en': 'Evidence text'},
                  'reference': {'ar': '', 'en': ''},
                  'explanation': {'ar': '', 'en': ''},
                  'sourceIds': <String>[],
                  'madhhabs': <String>[],
                  'hadithLocator': {
                    'hadithStableId': 'mh:two',
                    'number': {'ar': '١', 'en': '1'},
                    'book': {'ar': 'كتاب', 'en': 'A book'},
                  },
                },
              ],
            },
          ],
        });
        await pumpHadith(tester, fiqh: catalog, location: AppSection.fiqh.path);
        await tester.ensureVisible(
          find.byKey(const ValueKey('fiqh-issue-first')),
        );
        await tester.tap(find.byKey(const ValueKey('fiqh-issue-first')));
        await tester.pumpAndSettle();
        final button = find.byKey(const Key('fiqh-open-hadith-mh:two'));
        await tester.scrollUntilVisible(
          button,
          300,
          scrollable: find
              .descendant(
                of: find.byType(FiqhIssueScreen),
                matching: find.byType(Scrollable),
              )
              .first,
        );
        await tester.ensureVisible(button);
        await tester.pumpAndSettle();
        await tester.tap(button);
        await tester.pumpAndSettle();
        expect(find.text('Second text about prayer'), findsOneWidget);
        // The hadith page lists the issue that cites it.
        await tester.scrollUntilVisible(
          find.text('Cited in comparative fiqh'),
          300,
          scrollable: find.byType(Scrollable).last,
        );
        expect(find.byKey(const Key('hadith-fiqh-first')), findsOneWidget);
        expect(find.text('A synthetic issue'), findsOneWidget);
      },
    );

    testWidgets('a narrator link shows only when a section provides it', (
      tester,
    ) async {
      final withId = record('mh:narr', ar: 'نص', en: 'text');
      final linked = withNarrator(withId);
      testRecords['mh:narr'] = linked;
      addTearDown(() => testRecords.remove('mh:narr'));
      await pumpHadith(
        tester,
        location: '${AppRoutes.hadith}?open=mh%3Anarr',
        extra: [
          hadithNarratorLinkProvider('companion:abu-hurayra')
              .overrideWith((_) => (label: 'Open the companion', open: (_) {})),
        ],
      );
      expect(find.byKey(const Key('hadith-narrator-link')), findsOneWidget);
      await tester.pageBack();
      await tester.pumpAndSettle();
      // Without a provider (today's default) nothing is shown.
      await pumpHadith(tester, location: '${AppRoutes.hadith}?open=mh%3Anarr');
      expect(find.byKey(const Key('hadith-narrator-link')), findsNothing);
    });
  });
}
