import 'dart:convert';
import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_riverpod/misc.dart' show ProviderListenable;
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/content/library_defaults.dart';
import 'package:madar_al_huda/core/content/managed_library.dart';
import 'package:madar_al_huda/core/localization/civil_hijri_date.dart';
import 'package:madar_al_huda/core/localization/hijri_occasions.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/articles/data/article_catalog.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_repository.dart';
import 'package:madar_al_huda/features/learning/data/learning_catalog.dart';
import 'package:madar_al_huda/features/library/domain/library_sections.dart';
import 'package:madar_al_huda/features/prayer/application/prayer_preferences.dart';
import 'package:madar_al_huda/features/prayer/domain/iqama.dart';
import 'package:madar_al_huda/features/prayer/domain/prayer_method.dart';
import 'package:madar_al_huda/features/prayer/domain/prayer_schedule.dart';
import 'package:madar_al_huda/features/quran/application/reading_preferences.dart';
import 'package:madar_al_huda/features/quran/data/chapter_reciters.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_edition.dart';
import 'package:madar_al_huda/features/quran/data/quran_enc.dart';
import 'package:madar_al_huda/features/tasbih/application/tasbih_controller.dart';
import 'package:madar_al_huda/features/worship/application/worship_location.dart';
import 'package:madar_al_huda/features/worship/data/daily_reading_plan.dart';

/// M4-12: what the owner changes on the dashboard's own pages, as this app
/// reads it. The feeds were captured from a running dashboard by
/// hosting/tests/m4_app_library.php: before any choice (`start`), after every
/// choice was published (`changed`), and after they were taken back (`back`).
typedef Json = Map<String, Object?>;

final Json _feeds = jsonDecode(
  File('test/fixtures/managed/feeds.json').readAsStringSync(),
) as Json;
Json _library(String moment) => (_feeds[moment]! as Json)['library']! as Json;
Json _articles(String moment, [String reader = 'articles']) =>
    (_feeds[moment]! as Json)[reader]! as Json;

/// An app whose published library can be replaced while it runs.
class _App {
  _App(Json? feed, [Map<String, Object> saved = const {}])
    : store = InMemoryKeyValueStore({
        WorshipLocationController.cityKey: 'cairo-eg',
        ...saved,
      }),
      _feed = feed {
    container = ProviderContainer(
      overrides: [
        keyValueStoreProvider.overrideWithValue(store),
        managedLibraryProvider.overrideWith((_) => _feed),
      ],
    );
    addTearDown(container.dispose);
    container.listen(managedLibraryProvider, (_, _) {});
  }

  final InMemoryKeyValueStore store;
  late final ProviderContainer container;
  Json? _feed;

  T read<T>(ProviderListenable<T> provider) => container.read(provider);

  Future<void> ready() => container.read(managedLibraryProvider.future);

  Future<void> publish(Json feed) {
    _feed = feed;
    container.invalidate(managedLibraryProvider);
    return ready();
  }
}

Future<_App> _open(
  String moment, [
  Map<String, Object> saved = const {},
]) async {
  final app = _App(_library(moment), saved);
  await app.ready();
  return app;
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  group('series', () {
    LinksEntry section(String moment, String id) =>
        librarySectionsFrom(_library(moment))
            .whereType<LinksEntry>()
            .singleWhere((entry) => entry.id == id);

    test('the seerah and the companions follow the order the owner gave; every playback key stays', () {
      for (final (id, before, after) in [
        ('s-seerah', [1, 2, 3], [2, 1, 3]),
        ('s-companions', [1, 2], [2, 1]),
      ]) {
        final was = section('start', id).seasons.first;
        final now = section('changed', id).seasons.first;
        expect(was.episodes.map((e) => e.number), before, reason: id);
        expect(now.episodes.map((e) => e.number), after, reason: id);
        for (final episode in now.episodes) {
          final same = was.episodes.singleWhere(
            (e) => e.number == episode.number,
          );
          expect(now.trackId(episode), was.trackId(same));
          expect(
            episode.media[LessonFormat.audio]!.fileName,
            same.media[LessonFormat.audio]!.fileName,
          );
        }
        // Listening goes on in the order shown, from the episode opened.
        expect(
          now.queue(LessonFormat.audio, after.first).map((e) => e.number),
          after,
        );
      }
    });

    test(
      'an old name leads to its series, and leads nowhere once taken back',
      () {
        LinksEntry? named(String moment, String name) =>
            linksSectionNamed(librarySectionsFrom(_library(moment)), name);
        expect(named('start', 'old-seerah'), isNull);
        expect(named('changed', 'old-seerah')?.id, 's-seerah');
        expect(named('changed', 'sahaba')?.id, 's-companions');
        expect(named('back', 'old-seerah'), isNull);
        expect(named('back', 's-seerah')?.id, 's-seerah');
      },
    );

    test(
      'covers are read as the dashboard keeps them; none is published yet',
      () {
        final drafts = librarySectionsFrom(_feeds['pictures']! as Json)
            .whereType<LinksEntry>();
        expect(
          drafts.singleWhere((s) => s.id == 's-seerah').cover?.host,
          'covers.example.test',
        );
        expect(
          drafts
              .singleWhere((s) => s.id == 's-companions')
              .seasons
              .single
              .cover,
          isNotNull,
        );
        for (final id in ['s-seerah', 's-companions']) {
          expect(section('changed', id).cover, isNull);
          expect(section('changed', id).seasons.first.cover, isNull);
        }
      },
    );
  });

  group('articles', () {
    ArticleRecord? article(String moment, String id) =>
        ArticleCatalog.decode(_articles(moment)).articles
            .where((row) => row['id'] == id)
            .firstOrNull;

    test(
      'Arabic withdrawn: read in English only, and never offered in Arabic',
      () {
        expect(
          articleReadableIn(article('start', 'english-only')!, true),
          isTrue,
        );
        final row = article('changed', 'english-only')!;
        expect(articleReadableIn(row, true), isFalse);
        expect(articleReadingLanguage(row, false), 'en');
        expect(jsonEncode(row), isNot(contains('نص عربي')));
        expect(
          articleReadableIn(article('back', 'english-only')!, true),
          isTrue,
        );
      },
    );

    test(
      'where the owner allows it, English stands in and is known to be English',
      () {
        final row = article('changed', 'english-stands-in')!;
        expect(articleReadingLanguage(row, true), 'en');
        expect(articleText(row['body'], true), startsWith('English body'));
        expect(jsonEncode(row), isNot(contains('نص عربي')));
      },
    );

    test('an app that predates single-language articles is not sent one', () {
      final rows = (_articles('changed', 'articlesOld')['articles']! as List)
          .cast<Json>();
      expect(rows.map((row) => row['id']), isNot(contains('english-only')));
      for (final row in rows) {
        for (final field in ['title', 'body']) {
          expect((row[field]! as Json).keys, containsAll(['ar', 'en']));
        }
      }
    });
  });

  test(
    'the hadith sources follow the choice, and topics go with HadeethEnc',
    () async {
      final app = await _open('start');
      expect(app.read(hadithProvidersProvider), isNull);
      expect(app.read(hadithTopicsProvider), isTrue);
      await app.publish(_library('changed'));
      expect(app.read(hadithProvidersProvider), (
        first: HadithProvider.archive,
        second: null,
        saved: false,
      ));
      expect(app.read(hadithTopicsProvider), isFalse);
      await app.publish(_library('back'));
      expect(app.read(hadithProvidersProvider), (
        first: HadithProvider.hadeethEnc,
        second: HadithProvider.archive,
        saved: true,
      ));
      expect(app.read(hadithTopicsProvider), isTrue);
    },
  );

  test(
    'the translation is offered until switched off, and again after',
    () async {
      final app = await _open('start');
      expect(app.read(quranTranslationOfferProvider).on, isTrue);
      await app.publish(_library('changed'));
      expect(app.read(quranTranslationOfferProvider).on, isFalse);
      await app.publish(_library('back'));
      expect(app.read(quranTranslationOfferProvider).on, isTrue);
    },
  );

  test("a reciter's riwaya, timing and stopped surahs", () async {
    ChapterReciter banna(_App app) => app
        .read(reciterSelectionProvider)
        .all
        .singleWhere((reader) => reader.key == 'mp3quran-121');
    final app = await _open('changed');
    final reader = banna(app);
    expect(reader.otherRiwaya('ar'), 'رواية ورش');
    expect(reader.highlights, isFalse);
    expect(reader.covers(1), isTrue);
    for (final surah in [2, 18]) {
      expect(reader.covers(surah), isFalse);
      expect(reader.publisherStream(surah), isNull);
      // The address of a recording already saved is still known.
      expect(reader.publisherAudio(surah), isNotNull);
    }
    await app.publish(_library('back'));
    final restored = banna(app);
    expect(restored.otherRiwaya('ar'), isNull);
    expect(restored.highlights, isTrue);
    expect(restored.covers(2), isTrue);
  });

  group('a starting point', () {
    test('is used where nothing was saved, and saves nothing itself', () async {
      final app = await _open('changed');
      final before = {...app.store.values};
      expect(app.read(readingPreferencesProvider), (
        fontSize: 32.0,
        paper: ReadingPaper.warm,
        mode: ReadingMode.swipe,
      ));
      final tasbih = app.read(tasbihProvider);
      expect((tasbih.phrase, tasbih.goal, tasbih.count), (2, 100, 0));
      expect(app.read(dailyReadingPlanProvider), (
        pagesPerSession: 4,
        pagesRead: 0,
      ));
      expect(app.read(startingDefaultsProvider).speed, 1.25);
      expect(app.read(startingDefaultsProvider).memorizeTarget, 7);
      expect(app.store.values, before);
    });

    test(
      'never replaces a saved choice, even one equal to the old default',
      () async {
        final app = await _open('changed', {
          ReadingPreferencesController.key: jsonEncode({
            'fontSize': 27.0,
            'paper': 'auto',
            'mode': 'page',
          }),
          TasbihController.key: jsonEncode({
            'phrase': 0,
            'goal': 33,
            'count': 5,
            'day': '2026-01-01',
            'today': 5,
            'total': 40,
          }),
          DailyReadingPlanController.key: '${MushafEdition.id}|20|30',
          PrayerMethodChoice.key: PrayerMethod.egyptian.name,
          HanafiAsr.key: false,
          IqamaOverrides.key: encodeIqamaOverrides({PrayerSlot.fajr: 20}),
        });
        expect(app.read(readingPreferencesProvider), (
          fontSize: 27.0,
          paper: ReadingPaper.auto,
          mode: ReadingMode.page,
        ));
        final tasbih = app.read(tasbihProvider);
        expect(
          (tasbih.phrase, tasbih.goal, tasbih.count, tasbih.total),
          (0, 33, 5, 40),
        );
        expect(app.read(dailyReadingPlanProvider).pagesPerSession, 20);
        expect(app.read(prayerPlaceProvider)!.method, PrayerMethod.egyptian);
        expect(app.read(hanafiAsrProvider), isFalse);
        expect(app.read(iqamaOffsetsProvider).minutes[PrayerSlot.fajr], 20);
      },
    );

    test('published while the app is open waits for the next start', () async {
      final app = await _open('start');
      expect(app.read(readingPreferencesProvider).mode, ReadingMode.page);
      expect(app.read(tasbihProvider).goal, 33);
      await app.publish(_library('changed'));
      expect(app.read(readingPreferencesProvider).mode, ReadingMode.page);
      expect(app.read(tasbihProvider).goal, 33);
      expect(app.read(dailyReadingPlanProvider).pagesPerSession, 20);
      expect(app.read(startingDefaultsProvider).speed, isNull);
      final next = await _open('changed');
      expect(next.read(readingPreferencesProvider).mode, ReadingMode.swipe);
    });

    test('taken back gives the app its own again', () async {
      final app = await _open('back');
      expect(app.read(readingPreferencesProvider), (
        fontSize: defaultReadingFontSize,
        paper: ReadingPaper.auto,
        mode: ReadingMode.page,
      ));
      expect(app.read(tasbihProvider).goal, 33);
      expect(app.read(dailyReadingPlanProvider).pagesPerSession, 20);
    });
  });

  test(
    "prayer by country: the owner's for that country only, until taken back",
    () async {
      final app = await _open('changed');
      expect(
        app.read(prayerPlaceProvider)!.method,
        PrayerMethod.muslimWorldLeague,
      );
      expect(app.read(hanafiAsrProvider), isTrue);
      final iqama = app.read(iqamaOffsetsProvider).minutes;
      expect(iqama[PrayerSlot.fajr], 33);
      expect(
        iqama[PrayerSlot.dhuhr],
        IqamaOffsets.forCountry('EG').minutes[PrayerSlot.dhuhr],
      );
      final dubai = await _open('changed', {
        WorshipLocationController.cityKey: 'dubai-ae',
      });
      expect(dubai.read(prayerPlaceProvider)!.method, PrayerMethod.dubai);
      expect(dubai.read(hanafiAsrProvider), isFalse);
      await app.publish(_library('back'));
      expect(app.read(prayerPlaceProvider)!.method, PrayerMethod.egyptian);
      expect(app.read(hanafiAsrProvider), isFalse);
    },
  );

  group('the calendar', () {
    final changed = LibraryDefaults.parse(_library('changed')).calendar;
    final tabular = DateTime.parse(
      '${(_feeds['changed']! as Json)['ramadanTabular']}T00:00:00Z',
    );

    test('a hidden occasion is gone, a sighted date wins, the rest shift', () {
      expect(civilHijriDay(1450, 9, 1), tabular);
      final today = tabular.subtract(const Duration(days: 60));
      final rows = upcomingOccasions(changed, today);
      final ramadan = rows.singleWhere(
        (row) => row.occasion == HijriOccasion.ramadan && row.hijriYear == 1450,
      );
      expect(ramadan.sighted, isTrue);
      expect(ramadan.date, tabular.add(const Duration(days: 1)));
      final fitr = rows.firstWhere(
        (row) => row.occasion == HijriOccasion.eidFitr,
      );
      expect(fitr.sighted, isFalse);
      expect(
        fitr.date,
        civilHijriDay(1450, 10, 1).subtract(const Duration(days: 1)),
      );
      expect(
        rows.map((row) => row.occasion),
        isNot(contains(HijriOccasion.newYear)),
      );
      final plain = upcomingOccasions(
        LibraryDefaults.parse(_library('back')).calendar,
        today,
      );
      expect(plain.map((row) => row.occasion), contains(HijriOccasion.newYear));
      expect(
        plain.firstWhere((row) => row.occasion == HijriOccasion.eidFitr).date,
        civilHijriDay(1450, 10, 1),
      );
    });

    test('the date shown is shifted by the same day', () {
      final day = tabular.subtract(const Duration(days: 1));
      expect(
        civilHijriDate(day, 'en', adjust: changed.adjust),
        civilHijriDate(tabular, 'en'),
      );
    });
  });

  test('zakat prices carry their source and age, and grow old', () {
    final owner = LibraryDefaults.parse(_library('changed'));
    expect(owner.silverNisab, isTrue);
    final gold = owner.gold!;
    expect(
      (gold.perGram, gold.currency, gold.source),
      (5000.5, 'EGP', 'Synthetic source'),
    );
    expect(gold.link?.scheme, 'https');
    expect(
      metalPriceIsOld(gold, gold.asOf.add(const Duration(days: 30))),
      isFalse,
    );
    expect(
      metalPriceIsOld(gold, gold.asOf.add(const Duration(days: 31))),
      isTrue,
    );
    final back = LibraryDefaults.parse(_library('back'));
    expect(back.silverNisab, isFalse);
    expect(back.silver, isNull);
    expect(back.gold, isNotNull);
  });

  test('values this build cannot read are ignored whole, not guessed', () {
    Json mutated(void Function(Json library) change) {
      final feed = jsonDecode(jsonEncode(_library('changed'))) as Json;
      change(feed['library']! as Json);
      return feed;
    }

    final newer = LibraryDefaults.parse(
      mutated((l) {
        (l['defaults']! as Json)['readerLevel'] = libraryDefaultsReader + 1;
        (l['worship']! as Json)['readerLevel'] = libraryDefaultsReader + 1;
      }),
    );
    expect(newer.fontSize, isNull);
    expect(newer.prayer, isEmpty);
    expect(newer.gold, isNull);
    expect(newer.tasbihGoal, isNull);
    final damaged = LibraryDefaults.parse(
      mutated((l) {
        (l['defaults']! as Json)['reading'] = {'fontSize': 400, 'paper': 7};
        ((l['worship']! as Json)['zakat']! as Json)['gold'] = {
          'perGram': -5,
          'currency': 'EGP',
          'source': 's',
          'asOf': '2026-02-31',
        };
      }),
    );
    expect(damaged.fontSize, isNull);
    expect(damaged.paper, isNull);
    expect(damaged.gold, isNull);
    expect(
      parseHadithProviders(
        mutated((l) => (l['hadithProvider']! as Json)['secondary'] = 'unknown'),
      ),
      isNull,
    );
  });
}
