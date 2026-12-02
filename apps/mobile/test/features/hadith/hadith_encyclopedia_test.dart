import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/hadith/data/hadeeth_enc.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_app_data.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_favorites.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_repository.dart';
import 'package:madar_al_huda/features/hadith/data/local/hadith_user_store.dart';
import 'package:madar_al_huda/features/quran/presentation/mushaf_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';
import 'fakes.dart';

Future<InMemoryKeyValueStore> pumpHadith(
  WidgetTester tester, {
  FakeHadithRepository? repository,
  FakeProgressStore? progress,
  FakePackages? packages,
  InMemoryKeyValueStore? store,
  List<Locale> locales = const [Locale('en', 'US')],
}) async {
  final result = await pumpMadarApp(
    tester,
    store: store,
    deviceLocales: locales,
    initialLocation: AppRoutes.hadith,
    additionalOverrides: [
      hadithCatalogProvider('en').overrideWith((_) => HadithCatalog(const [])),
      hadithCatalogProvider('ar').overrideWith((_) => HadithCatalog(const [])),
      hadithRepositoryProvider.overrideWith(
        (_) => repository ?? FakeHadithRepository(),
      ),
      hadithProgressStoreProvider.overrideWith(
        (_) => progress ?? FakeProgressStore(),
      ),
      hadithPackagesProvider.overrideWith((_) => packages ?? FakePackages()),
    ],
  );
  await tester.tap(find.byKey(const Key('hadith-tab-books')));
  await tester.pumpAndSettle();
  return result;
}

Future<void> openBook(WidgetTester tester) async {
  await tester.tap(find.byKey(const Key('hadith-book-test-book')));
  await tester.pumpAndSettle();
}

Future<void> openFirstHadith(WidgetTester tester) async {
  await openBook(tester);
  await tester.tap(find.byKey(const Key('hadith-entry-1')));
  await tester.pumpAndSettle();
}

void main() {
  group('home and book', () {
    testWidgets('lists installed books with real counts', (tester) async {
      await pumpHadith(tester);
      expect(find.text('Books'), findsOneWidget);
      expect(find.text('Test Book'), findsOneWidget);
      expect(find.textContaining('Test Author'), findsOneWidget);
      expect(find.textContaining('3 hadiths'), findsOneWidget);
      expect(find.byKey(const Key('hadith-continue')), findsNothing);
    });

    testWidgets('with no books it shows an empty catalogue', (tester) async {
      await pumpHadith(
        tester,
        repository: FakeHadithRepository(installed: false),
      );
      expect(find.byKey(const Key('hadith-book-test-book')), findsNothing);
      expect(find.text('No published books yet.'), findsOneWidget);
      expect(find.byKey(const Key('hadith-open-downloads')), findsNothing);
    });

    testWidgets('the book page shows details, chapters and progress', (
      tester,
    ) async {
      final progress = FakeProgressStore();
      await progress.setRead('mh:two', HadithReadStatus.read);
      await pumpHadith(tester, progress: progress);
      await openBook(tester);
      expect(find.text('Test Author'), findsOneWidget);
      expect(find.text('A test description'), findsOneWidget);
      expect(find.byKey(const Key('hadith-book-counts')), findsOneWidget);
      expect(
        tester.widget<Text>(find.byKey(const Key('hadith-book-counts'))).data,
        '3 hadiths · 2 chapters',
      );
      expect(find.text('1 of 3 read'), findsOneWidget);
      expect(find.byKey(const Key('hadith-book-search')), findsOneWidget);
      expect(find.text('All hadiths'), findsNothing);
      expect(find.byKey(const Key('hadith-entry-1')), findsOneWidget);
      await tester.tap(find.byKey(const Key('hadith-book-chapters')));
      await tester.pumpAndSettle();
      // A sub-chapter is listed under its parent.
      expect(find.text('First chapter'), findsOneWidget);
      expect(find.text('Sub chapter'), findsOneWidget);
      expect(find.byKey(const Key('hadith-book-continue')), findsNothing);
    });

    testWidgets('a chapter lists only its own hadiths', (tester) async {
      await pumpHadith(tester);
      await openBook(tester);
      await tester.tap(find.byKey(const Key('hadith-book-chapters')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('hadith-chapter-ch2')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('hadith-entry-3')), findsOneWidget);
      expect(find.byKey(const Key('hadith-entry-1')), findsNothing);
      // A hadith without a title shows the start of its text.
      expect(find.text('نص مختصر'), findsOneWidget);
    });

    testWidgets('a chapter shows its introduction, verses and guidance', (
      tester,
    ) async {
      await pumpHadith(tester);
      await openBook(tester);
      await tester.tap(find.byKey(const Key('hadith-book-chapters')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('hadith-chapter-ch2')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('hadith-chapter-header')), findsOneWidget);
      expect(find.text('Intro of the sub chapter'), findsOneWidget);
      expect(find.text('Verses mentioned'), findsOneWidget);
      expect(find.byKey(const Key('hadith-verse-2-255')), findsOneWidget);
      expect(find.byKey(const Key('hadith-verse-1-1')), findsOneWidget);
      expect(find.text('Guidance from the verses'), findsOneWidget);
      // The hadiths still follow the header.
      expect(find.byKey(const Key('hadith-entry-3')), findsOneWidget);
    });

    testWidgets('a verse chip opens the Quran at that verse and back returns', (
      tester,
    ) async {
      await pumpHadith(tester);
      await openBook(tester);
      await tester.tap(find.byKey(const Key('hadith-book-chapters')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('hadith-chapter-ch2')));
      await tester.pumpAndSettle();
      expect(find.byType(MushafScreen), findsNothing);

      await tester.tap(find.byKey(const Key('hadith-verse-2-255')));
      await tester.pumpAndSettle();
      final reader = tester.widget<MushafScreen>(find.byType(MushafScreen));
      expect(reader.initialVerse?.surah, 2);
      expect(reader.initialVerse?.ayah, 255);

      // Back goes to the hadith chapter, not out of the encyclopedia.
      await tester.binding.handlePopRoute(); // the system back button
      await tester.pumpAndSettle();
      expect(find.byType(MushafScreen), findsNothing);
      expect(find.byKey(const Key('hadith-chapter-header')), findsOneWidget);
      expect(find.byKey(const Key('hadith-entry-3')), findsOneWidget);
    });

    testWidgets('a chapter without an introduction has no header', (
      tester,
    ) async {
      await pumpHadith(tester);
      await openBook(tester);
      await tester.tap(find.byKey(const Key('hadith-book-chapters')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('hadith-chapter-ch1')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('hadith-chapter-header')), findsNothing);
    });
  });

  group('the hadith page', () {
    testWidgets('shows every field it has, with credit and version', (
      tester,
    ) async {
      await pumpHadith(tester);
      await openFirstHadith(tester);
      expect(find.text('Hadith 1'), findsOneWidget);
      expect(find.text('Intention'), findsOneWidget);
      expect(find.text('Narrator: A narrator'), findsOneWidget);
      expect(find.text('نص أول عن النية'), findsOneWidget);
      expect(find.text('First text about intention'), findsOneWidget);
      expect(find.text('Authentic'), findsOneWidget);
      expect(find.text('Graded by First scholar'), findsOneWidget);
      expect(find.text('Weak'), findsOneWidget);
      expect(find.text('Graded by Second scholar'), findsOneWidget);
      // Scholars differ: the page says so instead of picking one grade.
      expect(find.byKey(const Key('hadith-grades-differ')), findsOneWidget);
      expect(find.text('Agreed upon'), findsOneWidget);
      expect(find.text('Reference book · 12'), findsOneWidget);
      await tester.scrollUntilVisible(
        find.byKey(const Key('hadith-publisher-credit')),
        300,
        scrollable: find.byType(Scrollable).last,
      );
      expect(find.text('An explanation'), findsOneWidget);
      expect(find.text('A benefit'), findsOneWidget);
      expect(find.text('A topic'), findsOneWidget);
      expect(find.text('Test publisher · version 2.0.0'), findsOneWidget);
      expect(find.text('Related hadiths'), findsOneWidget);
    });

    testWidgets('fields the record lacks are hidden, not invented', (
      tester,
    ) async {
      await pumpHadith(tester);
      await openBook(tester);
      await tester.tap(find.byKey(const Key('hadith-entry-3')));
      await tester.pumpAndSettle();
      expect(find.text('نص مختصر'), findsWidgets);
      for (final heading in [
        'Grading',
        'References',
        'Explanation',
        'Benefits',
        'Word meanings',
        'Translation',
        'Related hadiths',
      ]) {
        expect(find.text(heading), findsNothing, reason: heading);
      }
      expect(find.byKey(const Key('hadith-publisher-credit')), findsNothing);
      expect(find.textContaining('Narrator'), findsNothing);
    });

    testWidgets('next and previous move through the book', (tester) async {
      final progress = FakeProgressStore();
      await pumpHadith(tester, progress: progress);
      await openFirstHadith(tester);
      expect(find.text('1 of 3'), findsOneWidget);
      await tester.tap(find.text('Next hadith'));
      await tester.pumpAndSettle();
      expect(find.text('2 of 3'), findsOneWidget);
      expect(find.text('Second text about prayer'), findsOneWidget);
      // Where the reader stopped is kept for «continue reading».
      expect((await progress.readingPosition('test-book'))?.stableId, 'mh:two');
      await tester.tap(find.text('Previous hadith'));
      await tester.pumpAndSettle();
      expect(find.text('1 of 3'), findsOneWidget);
    });

    testWidgets('favorite keeps the old key for HadeethEnc hadiths', (
      tester,
    ) async {
      final store = InMemoryKeyValueStore();
      await pumpHadith(tester, store: store);
      await openFirstHadith(tester);
      await tester.tap(find.byKey(const Key('hadith-favorite')));
      await tester.pumpAndSettle();
      expect(store.getString(HadithFavorites.key), '9001');
      await tester.tap(find.byKey(const Key('hadith-favorite')));
      await tester.pumpAndSettle();
      expect(store.getString(HadithFavorites.key), '');
    });

    testWidgets('favorite for a hadith without an old id goes to the device', (
      tester,
    ) async {
      final progress = FakeProgressStore();
      final store = InMemoryKeyValueStore();
      await pumpHadith(tester, progress: progress, store: store);
      await openBook(tester);
      await tester.tap(find.byKey(const Key('hadith-entry-2')));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('hadith-favorite')));
      await tester.pumpAndSettle();
      expect((await progress.progress('mh:two')).favorite, isTrue);
      expect(store.getString(HadithFavorites.key), isNull);
    });

    testWidgets('the favorites list also shows installed-only favorites', (
      tester,
    ) async {
      final progress = FakeProgressStore();
      await progress.setFavorite('mh:two', value: true);
      await pumpHadith(tester, progress: progress);
      await tester.tap(find.byTooltip('Favorite hadiths'));
      await tester.pumpAndSettle();
      expect(
        find.byKey(const Key('hadith-local-favorite-mh:two')),
        findsOneWidget,
      );
      expect(find.text('Prayer'), findsOneWidget);
      await tester.tap(find.byKey(const Key('hadith-local-favorite-mh:two')));
      await tester.pumpAndSettle();
      expect(find.text('Second text about prayer'), findsOneWidget);
    });

    testWidgets('read, memorized and bookmark are saved', (tester) async {
      final progress = FakeProgressStore();
      await pumpHadith(tester, progress: progress);
      await openFirstHadith(tester);
      expect(
        (await progress.progress('hadeethenc:9001')).read,
        HadithReadStatus.unread,
      );
      // The action bar is near the top of the reader. Use its controls before
      // scrolling to the end, just as a reader can do in the app.
      await tester.tap(find.byKey(const Key('hadith-bookmark')));
      await tester.pumpAndSettle();
      expect((await progress.progress('hadeethenc:9001')).bookmarked, isTrue);
      await tester.tap(find.byKey(const Key('hadith-memorization-menu')));
      await tester.pumpAndSettle();
      await tester.tap(find.text('I have memorized it'));
      await tester.pumpAndSettle();
      expect(
        (await progress.progress('hadeethenc:9001')).read,
        HadithReadStatus.unread,
      );
      await tester.drag(
        find.byKey(const Key('hadith-record-scroll')),
        const Offset(0, -5000),
      );
      await tester.pumpAndSettle();
      final saved = await progress.progress('hadeethenc:9001');
      expect(saved.read, HadithReadStatus.read);
      expect(saved.memorization, HadithMemorization.memorized);
      expect(saved.bookmarked, isTrue);
      expect(find.text('Read'), findsOneWidget);
      expect(find.text('Memorized'), findsOneWidget);
      // A memorized hadith is reviewed again later, not never.
      expect(saved.reviewAt, isNotNull);
    });

    testWidgets('the book page shows progress and continues where it stopped', (
      tester,
    ) async {
      final progress = FakeProgressStore();
      await pumpHadith(tester, progress: progress);
      await openFirstHadith(tester);
      await tester.tap(find.text('Next hadith'));
      await tester.pumpAndSettle();
      await tester.drag(
        find.byKey(const Key('hadith-record-scroll')),
        const Offset(0, -5000),
      );
      await tester.pumpAndSettle();
      await tester.binding.handlePopRoute(); // the system back button
      await tester.pumpAndSettle();
      expect(find.text('1 of 3 read'), findsOneWidget);
      await tester.tap(find.byKey(const Key('hadith-book-continue')));
      await tester.pumpAndSettle();
      expect(find.text('Hadith 2'), findsOneWidget);
    });

    testWidgets('text size is chosen, saved and applied', (tester) async {
      final store = InMemoryKeyValueStore();
      await pumpHadith(tester, store: store);
      await openFirstHadith(tester);
      double size() => tester
          .widget<SelectableText>(find.byKey(const Key('hadith-arabic')))
          .style!
          .fontSize!;
      final before = size();
      await tester.tap(find.byTooltip('Text size'));
      await tester.pumpAndSettle();
      final slider = tester.widget<Slider>(
        find.byKey(const Key('hadith-text-size')),
      );
      slider.onChanged!(1.6);
      await tester.pumpAndSettle();
      expect(store.getString(HadithTextScale.key), '1.60');
      expect(size(), greaterThan(before));
    });

    testWidgets('report an error opens the form about this hadith', (
      tester,
    ) async {
      await pumpHadith(tester);
      await openFirstHadith(tester);
      await tester.tap(find.byTooltip('Report an error'));
      await tester.pumpAndSettle();
      expect(find.text('About hadith hadeethenc:9001: '), findsOneWidget);
    });

    testWidgets('a hadith that is missing says so', (tester) async {
      // Removed before the app starts, so no screen has it cached.
      final removed = testRecords.remove('mh:sparse');
      addTearDown(() => testRecords['mh:sparse'] = removed!);
      await pumpHadith(tester);
      await openBook(tester);
      await tester.tap(find.byKey(const Key('hadith-entry-3')));
      await tester.pumpAndSettle();
      expect(
        find.text('This hadith is not available on this device.'),
        findsOneWidget,
      );
    });

    testWidgets('Arabic: right-to-left page with Arabic labels', (
      tester,
    ) async {
      await pumpHadith(tester, locales: const [Locale('ar', 'EG')]);
      await tester.tap(find.byKey(const Key('hadith-book-test-book')));
      await tester.pumpAndSettle();
      expect(find.text('مؤلف اختبار'), findsOneWidget);
      expect(find.text('كل الأحاديث'), findsNothing);
      await tester.tap(find.byKey(const Key('hadith-entry-1')));
      await tester.pumpAndSettle();
      expect(find.text('الحديث ١'), findsOneWidget);
      expect(find.text('الراوي: راوٍ'), findsOneWidget);
      expect(find.text('حكم عليه: عالم أول'), findsOneWidget);
      expect(find.text('اختلف العلماء في درجة هذا الحديث.'), findsOneWidget);
      expect(
        Directionality.of(
          tester.element(find.byKey(const Key('hadith-arabic'))),
        ),
        TextDirection.rtl,
      );
      // The English translation is not shown in Arabic.
      expect(find.text('First text about intention'), findsNothing);
    });
  });
}
