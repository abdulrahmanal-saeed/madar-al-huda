import 'dart:async';

import 'package:flutter/rendering.dart' show RenderParagraph;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_riverpod/misc.dart' show Override;
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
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
import 'package:madar_al_huda/features/hadith/data/online/hadith_online_source.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_day.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_records.dart';
import 'package:madar_al_huda/features/hadith/presentation/hadith_learning.dart';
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
  HadithOnlineSource? online,
  List<Override> extra = const [],
  List<Locale> locales = const [Locale('en', 'US')],
}) async {
  await pumpMadarApp(
    tester,
    deviceLocales: locales,
    initialLocation: location,
    fiqhCatalog: fiqh,
    hadithOnline: online,
    additionalOverrides: overrides(
      repository: repository,
      progress: progress,
      extra: extra,
    ),
  );
  if (location == AppRoutes.hadith) {
    await tester.tap(find.byKey(const Key('hadith-tab-books')));
    await tester.pumpAndSettle();
  } else if (location == AppRoutes.home) {
    // Home uses a lazy sliver list. Build the daily card by scrolling to its
    // slot, even when it is temporarily empty while its provider loads.
    await tester.scrollUntilVisible(
      find.byKey(const Key('home-hadith-day-slot')),
      200,
      scrollable: pageScrollable,
    );
    await tester.pumpAndSettle();
  }
}

/// A repository whose reads can be held back, made to fail, or made to
/// report that a hadith's book was removed.
class ControlledRepository extends FakeHadithRepository {
  Completer<void>? gate;
  bool failReads = false;
  final removed = <String>{};

  @override
  Future<HadithRecord?> hadith(String stableId) async {
    final hold = gate;
    if (hold != null) await hold.future;
    if (failReads) throw StateError('database is locked');
    if (removed.contains(stableId)) return null;
    return super.hadith(stableId);
  }
}

/// A progress store that counts saves, can hold them, and can fail them.
class ControlledProgress extends FakeProgressStore {
  int saves = 0;
  int failNext = 0;
  Completer<void>? gate;

  @override
  Future<void> recordReview(
    String stableId, {
    required bool remembered,
    DateTime? now,
  }) async {
    saves++;
    final hold = gate;
    if (hold != null) await hold.future;
    if (failNext > 0) {
      failNext--;
      throw StateError('disk full');
    }
    await super.recordReview(stableId, remembered: remembered, now: now);
  }
}

Future<void> openRecall(WidgetTester tester, List<String> queue) async {
  final navigator = tester.state<NavigatorState>(find.byType(Navigator).first);
  unawaited(
    navigator.push(
      MaterialPageRoute<void>(builder: (_) => HadithRecallScreen(queue: queue)),
    ),
  );
  await tester.pump();
  await tester.pump();
}

String todaysId() =>
    hadithOfTheDay(DateTime.now(), [for (final e in testEntries) e.hadithId])!;

class _PublishedDailyHadiths extends HadithOnlineSource {
  _PublishedDailyHadiths()
    : super(client: MockClient((_) async => http.Response('', 404)));

  @override
  Future<List<String>> dailyIds() async => [
    for (final entry in testEntries) entry.hadithId,
  ];
}

void main() {
  group('hadith of the day', () {
    test('loads the published IDs without fetching entry pages', () async {
      final client = MockClient((request) async {
        expect(request.url.queryParameters['feed'], 'hadith-daily-ids');
        return http.Response(
          '{"schemaVersion":1,"kind":"hadith_daily_ids",'
          '"ids":["mh:two","mh:sparse","hadeethenc:9001"]}',
          200,
        );
      });
      addTearDown(client.close);
      expect(await HadithOnlineSource(client: client).dailyIds(), [
        'mh:two',
        'mh:sparse',
        'hadeethenc:9001',
      ]);
    });

    testWidgets('daily card saves a bookmark without opening the reader', (
      tester,
    ) async {
      final progress = FakeProgressStore();
      await pumpHadith(tester, progress: progress, location: AppRoutes.home);
      final button = find.byKey(const Key('hadith-day-bookmark'));
      // The cards above it settle their real heights once built, so reveal
      // it again after they do.
      await tester.ensureVisible(button);
      await tester.pumpAndSettle();
      await tester.ensureVisible(button);
      await tester.pumpAndSettle();
      await tester.tap(button);
      await tester.pumpAndSettle();
      expect((await progress.progress(todaysId())).bookmarked, isTrue);
      expect(find.byKey(const Key('hadith-arabic')), findsNothing);
    });

    testWidgets('previews the matn and opens the full hadith', (tester) async {
      final id = todaysId();
      const matn =
          'أَنَا عِنْدَ ظَنِّ عَبْدِي بِي، وَأَنَا مَعَهُ إِذَا ذَكَرَنِي، '
          'فَإِنْ ذَكَرَنِي فِي نَفْسِهِ، ذَكَرْتُهُ فِي نَفْسِي';
      const text =
          'عَنْ أَبِي هُرَيْرَةَ رَضِيَ اللَّهُ عَنْهُ قَالَ: '
          'قَالَ النَّبِيُّ صَلَّى اللَّهُ عَلَيْهِ وَسَلَّمَ : '
          '"يَقُولُ اللَّهُ تَعَالَى: $matn"';
      final record = HadithRecord(
        stableId: id,
        packageId: testBook.id,
        text: const LocalizedText(ar: text),
        topics: const [
          HadithTopicInfo(
            id: 'a',
            title: LocalizedText(ar: 'النية'),
          ),
          HadithTopicInfo(
            id: 'b',
            title: LocalizedText(ar: 'الإخلاص'),
          ),
        ],
      );
      await pumpHadith(
        tester,
        location: AppRoutes.home,
        locales: const [Locale('ar')],
        extra: [hadithRecordProvider(id).overrideWith((_) async => record)],
      );
      expect(find.byKey(const Key('hadith-day')), findsOneWidget);
      final preview = find.byKey(const Key('hadith-day-text'));
      final subject = find.text('عن النية، الإخلاص');
      expect(tester.widget<Text>(preview).data, startsWith(matn));
      expect(tester.widget<Text>(preview).maxLines, 2);
      expect(tester.widget<Text>(preview).overflow, TextOverflow.ellipsis);
      final paragraph = tester.renderObject<RenderParagraph>(
        find.descendant(of: preview, matching: find.byType(RichText)),
      );
      expect(paragraph.didExceedMaxLines, isTrue);
      expect(
        tester.getBottomLeft(preview).dy,
        lessThan(tester.getTopLeft(subject).dy),
      );
      // Variable-height home cards can leave the tap target at the viewport edge.
      await Scrollable.ensureVisible(tester.element(preview), alignment: 0.5);
      await tester.pumpAndSettle();
      expect(preview.hitTestable(), findsOneWidget);
      await tester.tap(preview);
      await tester.pumpAndSettle();
      final full = tester.widget<SelectableText>(
        find.byKey(const Key('hadith-arabic')),
      );
      expect(full.data, text);
      expect(full.maxLines, isNull);
    });

    testWidgets('is hidden when there are no readable books', (tester) async {
      await pumpHadith(
        tester,
        location: AppRoutes.home,
        repository: FakeHadithRepository(installed: false),
      );
      expect(find.byKey(const Key('home-hadith-day-slot')), findsOneWidget);
      expect(find.byKey(const Key('hadith-day')), findsNothing);
      expect(find.byKey(const Key('hadith-open-learning')), findsNothing);
    });

    testWidgets('books keep learning but no longer show the daily card', (
      tester,
    ) async {
      await pumpHadith(tester);
      expect(find.byKey(const Key('hadith-day')), findsNothing);
      expect(find.byKey(const Key('hadith-open-learning')), findsOneWidget);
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

    testWidgets('daily goal preference persists and counts todays reads', (
      tester,
    ) async {
      final preferences = InMemoryKeyValueStore();
      final progress = FakeProgressStore();
      await progress.setRead(
        'mh:two',
        HadithReadStatus.read,
        at: DateTime.now(),
      );
      final container = ProviderContainer(
        overrides: [
          keyValueStoreProvider.overrideWithValue(preferences),
          hadithProgressStoreProvider.overrideWith((_) => progress),
        ],
      );
      addTearDown(container.dispose);
      expect(container.read(hadithGoalProvider), 5);
      await container.read(hadithGoalProvider.notifier).set(3);
      expect(preferences.getString(HadithGoalPreference.key), '3');
      expect(await container.read(hadithDailyGoalCountProvider.future), 1);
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
      expect(find.byKey(const Key('hadith-learning-summary')), findsOneWidget);
      expect(find.byKey(const Key('hadith-due-count')), findsOneWidget);
      expect(find.text('I want to memorize'), findsOneWidget);
      expect(find.textContaining('Next review:'), findsWidgets);
      // The sections are cards now, so the later ones sit further down.
      final list = find.byType(Scrollable).first;
      await tester.scrollUntilVisible(
        find.text('Memorizing now'),
        200,
        scrollable: list,
      );
      expect(find.text('Memorizing now'), findsOneWidget);
      await tester.scrollUntilVisible(
        find.text('Memorized'),
        200,
        scrollable: list,
      );
      expect(find.text('Memorized'), findsOneWidget);
      await tester.scrollUntilVisible(
        find.text('Recently read'),
        200,
        scrollable: list,
      );
      expect(find.text('Recently read'), findsOneWidget);
      await tester.scrollUntilVisible(
        find.byKey(const Key('hadith-learning-mh:sparse')),
        -200,
        scrollable: list,
      );
      await tester.ensureVisible(
        find.byKey(const Key('hadith-learning-mh:sparse')),
      );
      await tester.pumpAndSettle();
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

    testWidgets('the next review date is the stored calendar day in any zone', (
      tester,
    ) async {
      final progress = FakeProgressStore();
      await progress.setMemorization(
        'mh:two',
        HadithMemorization.learning,
        reviewAt: DateTime.utc(2027, 3, 5),
      );
      await pumpHadith(tester, progress: progress);
      await tester.tap(find.byKey(const Key('hadith-open-learning')));
      await tester.pumpAndSettle();
      // Not "March 4": midnight UTC must not slide back a day in the Americas.
      expect(find.textContaining('Mar 5'), findsOneWidget);
      expect(find.textContaining('Mar 4'), findsNothing);
    });

    testWidgets('Arabic labels', (tester) async {
      await pumpHadith(
        tester,
        progress: await store(),
        locales: const [Locale('ar', 'EG')],
      );
      expect(find.text('حديث اليوم'), findsNothing);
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
      // Still on the default Topics tab of the hadith home page.
      expect(find.byKey(const Key('hadith-topics-tab')), findsOneWidget);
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
      // The source waits behind a tap.
      await tester.tap(find.byKey(const Key('dhikr-source')));
      await tester.pumpAndSettle();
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

  group('recall screen reliability', () {
    testWidgets('a hadith that is still loading is not called unavailable', (
      tester,
    ) async {
      final repository = ControlledRepository()..gate = Completer<void>();
      await pumpHadith(tester, repository: repository);
      await openRecall(tester, ['mh:two']);
      expect(find.byKey(const Key('hadith-recall-loading')), findsOneWidget);
      expect(find.byKey(const Key('hadith-recall-unavailable')), findsNothing);
      expect(find.byKey(const Key('hadith-recall-error')), findsNothing);
      repository.gate!.complete();
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('hadith-recall-loading')), findsNothing);
      expect(find.byKey(const Key('hadith-recall-hint')), findsOneWidget);
    });

    testWidgets('a read that fails says so and can be tried again', (
      tester,
    ) async {
      final repository = ControlledRepository()..failReads = true;
      await pumpHadith(tester, repository: repository);
      await openRecall(tester, ['mh:two']);
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('hadith-recall-error')), findsOneWidget);
      expect(find.byKey(const Key('hadith-recall-unavailable')), findsNothing);
      repository.failReads = false;
      await tester.tap(find.byKey(const Key('hadith-recall-retry')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('hadith-recall-error')), findsNothing);
      expect(find.byKey(const Key('hadith-recall-hint')), findsOneWidget);
    });

    testWidgets('a hadith whose book was removed is unavailable and skipped', (
      tester,
    ) async {
      final repository = ControlledRepository()..removed.add('mh:two');
      await pumpHadith(tester, repository: repository);
      await openRecall(tester, ['mh:two', 'mh:sparse']);
      await tester.pumpAndSettle();
      expect(
        find.byKey(const Key('hadith-recall-unavailable')),
        findsOneWidget,
      );
      await tester.tap(find.byKey(const Key('hadith-recall-skip')));
      await tester.pumpAndSettle();
      // The next hadith starts hidden, whatever the skipped one showed.
      expect(find.byKey(const Key('hadith-recall-hint')), findsOneWidget);
      expect(find.byKey(const Key('hadith-recall-text')), findsNothing);
    });

    testWidgets('removing the content while it is open ends in "unavailable"', (
      tester,
    ) async {
      final repository = ControlledRepository();
      await pumpHadith(tester, repository: repository);
      await openRecall(tester, ['mh:two']);
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('hadith-recall-hint')), findsOneWidget);
      repository.removed.add('mh:two');
      ProviderScope.containerOf(tester.element(find.byType(HadithRecallScreen)))
          .read(hadithContentVersionProvider.notifier)
          .bump();
      await tester.pumpAndSettle();
      expect(
        find.byKey(const Key('hadith-recall-unavailable')),
        findsOneWidget,
      );
    });

    testWidgets('rapid taps record one review, and the queue moves once', (
      tester,
    ) async {
      final progress = ControlledProgress()..gate = Completer<void>();
      await pumpHadith(tester, progress: progress);
      await openRecall(tester, ['mh:two', 'mh:sparse']);
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('hadith-recall-show')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('hadith-recall-remembered')));
      // More taps while the first is still being saved, on both buttons.
      await tester.tap(
        find.byKey(const Key('hadith-recall-remembered')),
        warnIfMissed: false,
      );
      await tester.tap(
        find.byKey(const Key('hadith-recall-forgot')),
        warnIfMissed: false,
      );
      await tester.pump();
      expect(progress.saves, 1);
      // Not advanced until the result is saved.
      expect(find.text('1 of 2'), findsOneWidget);
      progress.gate!.complete();
      await tester.pumpAndSettle();
      expect(progress.saves, 1);
      expect(find.text('2 of 2'), findsOneWidget);
      expect((await progress.progress('mh:two')).reviewLevel, 1);
    });

    testWidgets(
      'a failed save keeps the hadith, says so, and can be repeated',
      (tester) async {
        final progress = ControlledProgress()..failNext = 1;
        await pumpHadith(tester, progress: progress);
        await openRecall(tester, ['mh:two', 'mh:sparse']);
        await tester.pumpAndSettle();
        await tester.tap(find.byKey(const Key('hadith-recall-show')));
        await tester.pumpAndSettle();
        await tester.tap(find.byKey(const Key('hadith-recall-remembered')));
        await tester.pumpAndSettle();
        expect(
          find.byKey(const Key('hadith-recall-save-failed')),
          findsOneWidget,
        );
        expect(find.text('1 of 2'), findsOneWidget);
        expect((await progress.progress('mh:two')).reviewLevel, 0);
        // The same answer works the second time.
        await tester.tap(find.byKey(const Key('hadith-recall-remembered')));
        await tester.pumpAndSettle();
        expect(
          find.byKey(const Key('hadith-recall-save-failed')),
          findsNothing,
        );
        expect(find.text('2 of 2'), findsOneWidget);
        expect(progress.saves, 2);
        expect((await progress.progress('mh:two')).reviewLevel, 1);
        // The next hadith starts hidden.
        expect(find.byKey(const Key('hadith-recall-text')), findsNothing);
      },
    );

    testWidgets('closing the screen while saving does not crash', (
      tester,
    ) async {
      final progress = ControlledProgress()..gate = Completer<void>();
      await pumpHadith(tester, progress: progress);
      await openRecall(tester, ['mh:two']);
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('hadith-recall-show')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('hadith-recall-forgot')));
      await tester.pump();
      await tester.pageBack();
      await tester.pumpAndSettle();
      progress.gate!.complete();
      await tester.pumpAndSettle();
      expect(tester.takeException(), isNull);
      expect((await progress.progress('mh:two')).reviewLevel, 0);
      expect(progress.saves, 1);
    });
  });

  group('the day changes while the app is open', () {
    DateTime clockNow = DateTime(2026, 12, 5, 23, 59);

    List<Override> clock() => [
      hadithClockProvider.overrideWithValue(() => clockNow),
    ];

    String arabicOf(DateTime day) {
      final ids = [for (final e in testEntries) e.hadithId];
      return testRecords[hadithOfTheDay(day, ids)]!.text.ar;
    }

    setUp(() => clockNow = DateTime(2026, 12, 5, 23, 59));

    testWidgets('the card moves to the next published hadith at midnight', (
      tester,
    ) async {
      final online = _PublishedDailyHadiths();
      addTearDown(online.client.close);
      await pumpHadith(
        tester,
        extra: clock(),
        location: AppRoutes.home,
        online: online,
        repository: FakeHadithRepository(installed: false),
      );
      final before = arabicOf(DateTime(2026, 12, 5));
      final after = arabicOf(DateTime(2026, 12, 6));
      expect(before, isNot(after));
      expect(find.text(before), findsWidgets);
      clockNow = DateTime(2026, 12, 6, 0, 0, 30);
      await tester.pump(const Duration(minutes: 2));
      await tester.pumpAndSettle();
      expect(find.text(after), findsWidgets);
      expect(find.text(before), findsNothing);
    });

    testWidgets('the review count follows the same day', (tester) async {
      final progress = FakeProgressStore();
      await progress.setMemorization(
        'mh:two',
        HadithMemorization.learning,
        reviewAt: DateTime.utc(2026, 12, 6),
      );
      await pumpHadith(tester, progress: progress, extra: clock());
      expect(find.text('1 hadith to review today'), findsNothing);
      clockNow = DateTime(2026, 12, 6, 0, 0, 30);
      await tester.pump(const Duration(minutes: 2));
      await tester.pumpAndSettle();
      expect(find.text('1 hadith to review today'), findsOneWidget);
    });

    testWidgets('coming back to the app after a long sleep refreshes it', (
      tester,
    ) async {
      await pumpHadith(tester, extra: clock(), location: AppRoutes.home);
      final before = arabicOf(DateTime(2026, 12, 5));
      expect(find.text(before), findsWidgets);
      // The phone slept through midnight, so the timer never ran.
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.hidden);
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.paused);
      clockNow = DateTime(2026, 12, 9, 7);
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.hidden);
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
      await tester.pumpAndSettle();
      expect(find.text(arabicOf(DateTime(2026, 12, 9))), findsWidgets);
    });

    testWidgets('a new time zone on resume can change the date', (
      tester,
    ) async {
      // Flying west: the same instant is still the 5th, hours earlier. The
      // clock now reads the 5th at 11:00, so the card keeps the 5th.
      await pumpHadith(tester, extra: clock(), location: AppRoutes.home);
      clockNow = DateTime(2026, 12, 5, 11);
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
      await tester.pumpAndSettle();
      expect(find.text(arabicOf(DateTime(2026, 12, 5))), findsWidgets);
      // Flying east across the date line: the clock reads the 7th.
      clockNow = DateTime(2026, 12, 7, 11);
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.inactive);
      tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
      await tester.pumpAndSettle();
      expect(find.text(arabicOf(DateTime(2026, 12, 7))), findsWidgets);
    });
  });
}
