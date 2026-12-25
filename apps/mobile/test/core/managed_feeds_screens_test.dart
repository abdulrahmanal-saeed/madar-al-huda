import 'dart:convert';
import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/content/managed_library.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/articles/data/article_catalog.dart';
import 'package:madar_al_huda/features/hadith/data/hadeeth_enc.dart';
import 'package:madar_al_huda/features/prayer/domain/prayer_method.dart';
import 'package:madar_al_huda/features/qibla/presentation/qibla_screen.dart';
import 'package:madar_al_huda/features/quran/data/chapter_reciters.dart';
import 'package:madar_al_huda/features/quran/data/offline_recitations.dart';
import 'package:madar_al_huda/features/quran/data/quran_services.dart';
import 'package:madar_al_huda/features/worship/application/worship_location.dart';
import 'package:material_ui/material_ui.dart';

import '../helpers/pump_app.dart';

/// M4-12: the screens a reader sees after the owner published each choice on
/// the dashboard's own pages (feeds captured by
/// hosting/tests/m4_app_library.php; see managed_feeds_test.dart).
typedef Json = Map<String, Object?>;

final Json _feeds = jsonDecode(
  File('test/fixtures/managed/feeds.json').readAsStringSync(),
) as Json;
Json _library(String moment) => (_feeds[moment]! as Json)['library']! as Json;
ArticleCatalog _articles(String moment) =>
    ArticleCatalog.decode((_feeds[moment]! as Json)['articles']);

/// The dashboard's prices as of today, whenever this test runs.
Json _priced(int daysAgo) {
  final feed = jsonDecode(jsonEncode(_library('changed'))) as Json;
  // The reader's own calendar day, as the app counts the age of a price.
  final now = DateTime.now();
  final day = DateTime.utc(now.year, now.month, now.day - daysAgo);
  final zakat =
      ((feed['library']! as Json)['worship']! as Json)['zakat']! as Json;
  for (final metal in ['gold', 'silver']) {
    (zakat[metal]! as Json)['asOf'] = day.toIso8601String().substring(0, 10);
  }
  return feed;
}

void main() {
  final en = lookupAppLocalizations(const Locale('en'));
  final ar = lookupAppLocalizations(const Locale('ar'));
  const arabic = [Locale('ar')];
  InMemoryKeyValueStore cairo([Map<String, Object> more = const {}]) =>
      InMemoryKeyValueStore({
        WorshipLocationController.cityKey: 'cairo-eg',
        ...more,
      });

  group('series', () {
    testWidgets('an old link opens the season, in the order the owner gave', (
      tester,
    ) async {
      for (final (name, season, numbers) in [
        ('old-seerah', 'season-${'1' * 16}', [2, 1, 3]),
        ('sahaba', 'season-${'3' * 16}', [2, 1]),
      ]) {
        await pumpMadarApp(
          tester,
          managedLibrary: _library('changed'),
          initialLocation:
              '${AppRoutes.librarySection(name)}?season=$name-$season',
        );
        final tops = [
          for (final number in numbers)
            tester.getTopLeft(find.byKey(ValueKey('play-$number'))).dy,
        ];
        expect(tops, [...tops]..sort(), reason: name);
      }
    });

    testWidgets('a name taken back opens nothing, and says so', (tester) async {
      await pumpMadarApp(
        tester,
        managedLibrary: _library('back'),
        initialLocation: AppRoutes.librarySection('old-seerah'),
      );
      expect(find.text(en.librarySectionEmpty), findsOneWidget);
    });

    testWidgets(
      'a section hidden by the owner leaves the library; the other stays',
      (tester) async {
        final feed = jsonDecode(jsonEncode(_library('changed'))) as Json;
        final sections = ((feed['appearance']! as Json)['sections']! as List)
            .cast<Json>();
        sections.singleWhere((s) => s['id'] == 's-seerah')['visible'] = false;
        await pumpMadarApp(
          tester,
          managedLibrary: feed,
          initialLocation: AppRoutes.librarySection('s-seerah'),
        );
        expect(find.text(en.librarySectionEmpty), findsOneWidget);
        await pumpMadarApp(
          tester,
          managedLibrary: feed,
          initialLocation: AppRoutes.librarySection('s-companions'),
        );
        expect(find.text(en.librarySectionEmpty), findsNothing);
        expect(find.text('The ten'), findsOneWidget);
      },
    );

    testWidgets(
      'a cover that cannot be loaded leaves the titles as they were',
      (tester) async {
        await pumpMadarApp(
          tester,
          managedLibrary: {'version': 1, ...(_feeds['pictures']! as Json)},
          initialLocation: AppRoutes.librarySection('s-seerah'),
        );
        expect(find.byKey(const ValueKey('section-cover')), findsOneWidget);
        expect(find.text('Season one'), findsOneWidget);
        expect(tester.takeException(), isNull);
      },
    );
  });

  group('articles', () {
    testWidgets(
      'one withdrawn in Arabic is not listed in Arabic, and is in English',
      (tester) async {
        await pumpMadarApp(
          tester,
          deviceLocales: arabic,
          articleCatalog: _articles('changed'),
          initialLocation: AppRoutes.articles,
        );
        expect(find.byKey(const ValueKey('article-both-stay')), findsOneWidget);
        expect(
          find.byKey(const ValueKey('article-english-only')),
          findsNothing,
        );
        await pumpMadarApp(
          tester,
          articleCatalog: _articles('changed'),
          initialLocation: AppRoutes.articles,
        );
        expect(
          find.byKey(const ValueKey('article-english-only')),
          findsOneWidget,
        );
      },
    );

    testWidgets('a text standing in for another says which language it is', (
      tester,
    ) async {
      await pumpMadarApp(
        tester,
        deviceLocales: arabic,
        articleCatalog: _articles('changed'),
        initialLocation: AppRoutes.articles,
      );
      final row = find.byKey(const ValueKey('article-english-stands-in'));
      await tester.scrollUntilVisible(
        row,
        200,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.tap(row);
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('article-stand-in')), findsOneWidget);
      expect(find.text('متاح بالإنجليزية فقط'), findsOneWidget);
    });
  });

  testWidgets('hadith topics leave with their publisher; the books stay', (
    tester,
  ) async {
    await pumpMadarApp(
      tester,
      managedLibrary: _library('changed'),
      initialLocation: AppRoutes.hadith,
      additionalOverrides: [
        hadithCatalogProvider('en')
            .overrideWith((_) => HadithCatalog(const [])),
      ],
    );
    expect(find.byKey(const Key('hadith-topics-tab')), findsNothing);
    expect(find.byKey(const Key('hadith-books-tab')), findsOneWidget);
    await pumpMadarApp(
      tester,
      managedLibrary: _library('back'),
      initialLocation: AppRoutes.hadith,
      additionalOverrides: [
        hadithCatalogProvider('en')
            .overrideWith((_) => HadithCatalog(const [])),
      ],
    );
    expect(find.byKey(const Key('hadith-topics-tab')), findsOneWidget);
  });

  testWidgets("the reciter's riwaya shows where the reciter is chosen", (
    tester,
  ) async {
    final client = MockClient((_) async => http.Response('', 503));
    addTearDown(client.close);
    await pumpMadarApp(
      tester,
      managedLibrary: _library('changed'),
      initialLocation: AppRoutes.mushaf,
      quranApi: QuranApi(client, 'https://test.invalid/quran', 'test-public'),
    );
    await tester.tap(find.byKey(const Key('reciter-picker')));
    await tester.pumpAndSettle();
    final banna = find.byKey(const ValueKey('reciter-mp3quran-121'));
    expect(
      find.descendant(of: banna, matching: find.text('Warsh')),
      findsOneWidget,
    );
    expect(find.text('Hafs'), findsNothing);
  });

  testWidgets('a stopped surah is not offered; its saved copy can be removed', (
    tester,
  ) async {
    final reader = publishedChapterReciters.singleWhere(
      (reader) => reader.key == 'mp3quran-121',
    );
    Future<void> show(Set<OfflineAudioKey> saved) => pumpMadarApp(
      tester,
      managedLibrary: _library('changed'),
      initialLocation: AppRoutes.downloads,
      additionalOverrides: [
        offlineAudioLibraryProvider.overrideWith((_) => saved),
      ],
    );
    Finder row() =>
        find.byKey(const ValueKey('downloads-reciter-mp3quran-121'));
    Future<void> reach() async {
      // The recitations are in a section of their own, closed at first.
      if (row().evaluate().isEmpty) {
        await tester.tap(
          find
              .descendant(
                of: find.byKey(const Key('downloads-section-recitations')),
                matching: find.byType(ListTile),
              )
              .first,
        );
        await tester.pumpAndSettle();
      }
      await tester.scrollUntilVisible(
        row(),
        200,
        scrollable: find.byType(Scrollable).first,
      );
    }

    Finder says(String done, String all) => find.descendant(
      of: row(),
      matching: find.text(en.downloadsReciterProgress(done, all)),
    );
    await show({offlineAudioKey(reader, 1)});
    await reach();
    expect(says('1', '112'), findsOneWidget);
    await show({offlineAudioKey(reader, 1), offlineAudioKey(reader, 2)});
    await reach();
    expect(says('2', '113'), findsOneWidget);
    expect(
      find.descendant(
        of: row(),
        matching: find.byTooltip(en.downloadsRemoveAll),
      ),
      findsOneWidget,
    );
  });

  testWidgets('prayer: the method, the date and the occasions of the owner', (
    tester,
  ) async {
    await pumpMadarApp(
      tester,
      store: cairo(),
      managedLibrary: _library('changed'),
      initialLocation: AppRoutes.prayerTimes,
    );
    final tile = find.byKey(const Key('prayer-occasions'));
    await tester.scrollUntilVisible(
      tile,
      200,
      scrollable: find.byType(Scrollable).first,
    );
    await tester.tap(tile);
    await tester.pumpAndSettle();
    expect(find.byKey(const ValueKey('occasion-ashura')), findsWidgets);
    expect(
      find.byKey(const ValueKey('occasion-islamic-new-year')),
      findsNothing,
    );
    expect(find.text(en.occasionsNote), findsOneWidget);
  });

  testWidgets('the automatic method names the one the owner gave the country', (
    tester,
  ) async {
    Future<void> show(String moment, [String? chosen]) => pumpMadarApp(
      tester,
      store: cairo({PrayerMethodChoice.key: ?chosen}),
      managedLibrary: _library(moment),
      initialLocation: AppRoutes.prayerTimes,
    );
    Finder named(PrayerMethod method) => find.descendant(
      of: find.byKey(const Key('prayer-method')),
      matching: find.textContaining(en.prayerMethodName(method.name)),
    );
    // The method sits in the sheet behind the settings row.
    Future<void> reach() async {
      final row = find.byKey(const Key('prayer-settings'));
      await tester.scrollUntilVisible(
        row,
        200,
        scrollable: find.byType(Scrollable).first,
      );
      await tester.ensureVisible(row);
      await tester.pumpAndSettle();
      await tester.tap(row);
      await tester.pumpAndSettle();
    }

    await show('changed');
    await reach();
    expect(named(PrayerMethod.muslimWorldLeague), findsWidgets);
    await show('changed', PrayerMethod.egyptian.name);
    await reach();
    expect(named(PrayerMethod.muslimWorldLeague), findsNothing);
    expect(named(PrayerMethod.egyptian), findsWidgets);
    await show('back');
    await reach();
    expect(named(PrayerMethod.egyptian), findsWidgets);
  });

  testWidgets(
    'qibla guidance follows the language; the bearing does not move',
    (tester) async {
      Future<double> bearing(String moment, List<Locale> locales) async {
        await pumpMadarApp(
          tester,
          store: cairo(),
          deviceLocales: locales,
          managedLibrary: _library(moment),
          initialLocation: AppRoutes.qibla,
          additionalOverrides: [
            magneticHeadingProvider.overrideWith((_) => const Stream.empty()),
          ],
        );
        final container = ProviderScope.containerOf(
          tester.element(find.byKey(const Key('qibla-dial'))),
        );
        expect(container.read(managedLibraryProvider).asData, isNotNull);
        return container.read(worshipLocationProvider).point!.latitude;
      }

      final before = await bearing('start', arabic);
      expect(find.byKey(const Key('qibla-guidance')), findsNothing);
      expect(await bearing('changed', arabic), before);
      await tester.scrollUntilVisible(
        find.byKey(const Key('qibla-guidance')),
        200,
        scrollable: find.byType(Scrollable).first,
      );
      expect(find.text('ابتعد عن المعادن'), findsOneWidget);
      expect(await bearing('changed', const [Locale('en')]), before);
      await tester.scrollUntilVisible(
        find.byKey(const Key('qibla-guidance')),
        200,
        scrollable: find.byType(Scrollable).first,
      );
      expect(find.text('Stay away from metal'), findsOneWidget);
    },
  );

  group('zakat', () {
    Future<void> show(WidgetTester tester, Json feed) => pumpMadarApp(
      tester,
      managedLibrary: feed,
      initialLocation: AppRoutes.zakat,
    );
    String price(WidgetTester tester) => tester
        .widget<TextField>(find.byKey(const ValueKey('zakat-goldPrice')))
        .controller!
        .text;

    testWidgets(
      'a price is offered with its source, and used only when asked',
      (tester) async {
        await show(tester, _priced(1));
        expect(price(tester), isEmpty);
        expect(find.textContaining('Synthetic source'), findsWidgets);
        final use = find.byKey(const ValueKey('zakat-use-goldPrice'));
        await tester.ensureVisible(use);
        await tester.tap(use);
        await tester.pumpAndSettle();
        expect(price(tester), '5000.5');
      },
    );

    testWidgets('one past its age is shown as old and cannot be used', (
      tester,
    ) async {
      await show(tester, _priced(31));
      expect(find.text(en.zakatReferenceOld(31)), findsWidgets);
      expect(find.byKey(const ValueKey('zakat-use-goldPrice')), findsNothing);
      expect(price(tester), isEmpty);
    });
  });

  testWidgets('a new tasbih and a new session start where the owner chose', (
    tester,
  ) async {
    await pumpMadarApp(
      tester,
      managedLibrary: _library('changed'),
      initialLocation: AppRoutes.tasbih,
    );
    expect(find.textContaining('100'), findsWidgets);
    await pumpMadarApp(
      tester,
      managedLibrary: _library('changed'),
      initialLocation: AppRoutes.memorize,
    );
    await tester.tap(find.byKey(const ValueKey('memorize-surah-1')));
    await tester.pumpAndSettle();
    expect(find.text(en.memorizeTapToReveal), findsWidgets);
    expect(find.text(en.memorizeRepeated('0', '7')), findsWidgets);
  });

  test('Arabic and English carry every new sentence', () {
    for (final l10n in [ar, en]) {
      expect(l10n.occasionsNote.trim(), isNotEmpty);
      expect(l10n.zakatReferenceUse.trim(), isNotEmpty);
    }
  });
}
