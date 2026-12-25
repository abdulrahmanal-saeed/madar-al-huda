import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/features/hadith/data/hadeeth_enc.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_app_data.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_repository.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';
import 'fakes.dart';

Future<void> pumpHadith(
  WidgetTester tester, {
  FakeHadithRepository? repository,
  FakeProgressStore? progress,
  FakePackages? packages,
  List<Locale> locales = const [Locale('en', 'US')],
  Size size = phoneSize,
  String initialLocation = AppRoutes.hadith,
}) async {
  await pumpMadarApp(
    tester,
    size: size,
    deviceLocales: locales,
    initialLocation: initialLocation,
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
  if (initialLocation == AppRoutes.hadith) {
    await tester.tap(find.byKey(const Key('hadith-tab-books')));
    await tester.pumpAndSettle();
  }
}

/// Scrolls to [finder] first: on a small screen with large text it may be
/// below the fold.
Future<void> tapVisible(WidgetTester tester, Finder finder) async {
  if (finder.evaluate().isEmpty) {
    await tester.scrollUntilVisible(finder, 160, scrollable: pageScrollable);
  } else {
    await tester.ensureVisible(finder);
  }
  await tester.pumpAndSettle();
  await tester.tap(finder);
  await tester.pumpAndSettle();
}

/// Goes back in any language (`pageBack` looks for the English tooltip).
Future<void> back(WidgetTester tester) async {
  await tester.tap(find.byType(BackButton));
  await tester.pumpAndSettle();
}

Future<void> openSearch(WidgetTester tester) async {
  await tester.tap(find.byKey(const Key('hadith-open-text-search')));
  await tester.pumpAndSettle();
}

Future<void> search(WidgetTester tester, String text) async {
  await tester.enterText(find.byKey(const Key('hadith-text-search')), text);
  await tester.pump(const Duration(milliseconds: 400));
  await tester.pumpAndSettle();
}

void main() {
  group('search', () {
    testWidgets('finds hadiths in Arabic without tashkeel and marks matches', (
      tester,
    ) async {
      await pumpHadith(tester);
      await openSearch(tester);
      // ة and ه are the same search key.
      await search(tester, 'الصلاه');
      expect(find.text('1 result'), findsOneWidget);
      await search(tester, 'الصلاة');
      expect(find.byKey(const Key('hadith-result-count')), findsOneWidget);
      expect(find.text('1 result'), findsOneWidget);
      // The matched word is marked inside the unchanged text.
      final marked = find
          .byWidgetPredicate(
            (w) =>
                w is RichText &&
                w.text.toPlainText().contains('نص ثان عن الصلاة') &&
                _hasMarkedSpan(w.text),
          )
          .evaluate();
      expect(marked, isNotEmpty);
    });

    testWidgets('finds English by a word or a prefix', (tester) async {
      await pumpHadith(tester);
      await openSearch(tester);
      await search(tester, 'inten');
      expect(find.text('1 result'), findsOneWidget);
      await search(tester, 'text');
      // The hadith without an English text does not match an English word.
      expect(find.text('2 results'), findsOneWidget);
    });

    testWidgets('filters by grade, then shows an honest empty state', (
      tester,
    ) async {
      await pumpHadith(tester);
      await openSearch(tester);
      await search(tester, 'text');
      await tester.tap(find.byKey(const Key('hadith-filter-good')));
      await tester.pumpAndSettle();
      expect(find.text('1 result'), findsOneWidget);
      await tester.tap(find.byKey(const Key('hadith-filter-weak')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('hadith-no-results')), findsOneWidget);
    });

    testWidgets('favorites only keeps just the favorites', (tester) async {
      final progress = FakeProgressStore();
      await progress.setFavorite('mh:two', value: true);
      await pumpHadith(tester, progress: progress);
      await openSearch(tester);
      await search(tester, 'text');
      await tester.tap(find.byKey(const Key('hadith-filter-favorites')));
      await tester.pumpAndSettle();
      expect(find.text('1 result'), findsOneWidget);
      expect(find.text('Prayer'), findsOneWidget);
    });

    testWidgets('a result opens the hadith', (tester) async {
      await pumpHadith(tester);
      await openSearch(tester);
      await search(tester, 'prayer');
      await tester.tap(find.text('Prayer').first);
      await tester.pumpAndSettle();
      expect(find.text('Second text about prayer'), findsOneWidget);
    });

    testWidgets('with no installed book it asks for one', (tester) async {
      await pumpHadith(
        tester,
        repository: FakeHadithRepository(installed: false),
      );
      await openSearch(tester);
      expect(find.text('Install a book to search hadith texts.'), findsWidgets);
    });

    testWidgets('typing in the home search offers to search the texts', (
      tester,
    ) async {
      await pumpHadith(tester);
      await tester.tap(find.byKey(const Key('hadith-tab-topics')));
      await tester.pumpAndSettle();
      await tester.enterText(find.byKey(const Key('hadith-search')), 'prayer');
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('hadith-search-texts')));
      await tester.pumpAndSettle();
      expect(find.text('1 result'), findsOneWidget);
    });

    testWidgets('inside a book the search starts in that book', (tester) async {
      await pumpHadith(tester);
      await tester.tap(find.byKey(const Key('hadith-book-test-book')));
      await tester.pumpAndSettle();
      await tester.enterText(
        find.byKey(const Key('hadith-book-search')),
        'prayer',
      );
      await tester.testTextInput.receiveAction(TextInputAction.search);
      await tester.pumpAndSettle();
      expect(find.text('1 result'), findsOneWidget);
    });
  });

  group('downloads', () {
    Future<void> open(WidgetTester tester, {bool arabic = false}) async {
      final section = find.byKey(const Key('hadith-book-downloads'));
      expect(section, findsNothing);
      await tester.tap(
        find
            .descendant(
              of: find.byKey(const Key('downloads-section-library')),
              matching: find.byType(ListTile),
            )
            .first,
      );
      await tester.pumpAndSettle();
      await tester.ensureVisible(section);
      await tester.pumpAndSettle();
    }

    testWidgets(
      'installs from the Download Center without showing package sizes',
      (tester) async {
        final packages = FakePackages(listed: [listing()]);
        await pumpHadith(
          tester,
          packages: packages,
          initialLocation: AppRoutes.downloads,
        );
        await open(tester);
        expect(find.byKey(const Key('hadith-book-downloads')), findsOneWidget);
        expect(find.textContaining('Download size'), findsNothing);
        expect(find.byKey(const Key('hadith-remove-test-book')), findsNothing);
        await tapVisible(
          tester,
          find.byKey(const Key('hadith-install-test-book')),
        );
        await tester.pumpAndSettle();
        expect(packages.installs, ['test-book']);
        expect(
          find.textContaining('Installed · version 1.0.0'),
          findsOneWidget,
        );
        expect(find.byKey(const Key('hadith-install-test-book')), findsNothing);
        expect(
          find.byKey(const Key('hadith-remove-test-book')),
          findsOneWidget,
        );
      },
    );

    testWidgets('offers an update when the server has a newer version', (
      tester,
    ) async {
      final packages = FakePackages(
        listed: [listing(version: '1.1.0')],
        installed: {'test-book': '1.0.0'},
      );
      await pumpHadith(
        tester,
        packages: packages,
        initialLocation: AppRoutes.downloads,
      );
      await open(tester);
      expect(find.byKey(const Key('hadith-install-test-book')), findsOneWidget);
      expect(
        find.textContaining('New version 1.1.0 available'),
        findsOneWidget,
      );
      await tapVisible(
        tester,
        find.byKey(const Key('hadith-install-test-book')),
      );
      await tester.pumpAndSettle();
      expect(packages.versions['test-book'], '1.1.0');
    });

    testWidgets('a failed download says so and can be retried', (tester) async {
      final packages = FakePackages(listed: [listing()], failInstall: true);
      await pumpHadith(
        tester,
        packages: packages,
        initialLocation: AppRoutes.downloads,
      );
      await open(tester);
      await tapVisible(
        tester,
        find.byKey(const Key('hadith-install-test-book')),
      );
      await tester.pumpAndSettle();
      expect(
        find.byKey(const Key('hadith-download-error-test-book')),
        findsOneWidget,
      );
      packages.failInstall = false;
      await tapVisible(
        tester,
        find.byKey(const Key('hadith-install-test-book')),
      );
      await tester.pumpAndSettle();
      expect(packages.installs, ['test-book']);
      expect(
        find.byKey(const Key('hadith-download-error-test-book')),
        findsNothing,
      );
    });

    testWidgets('removing asks first and keeps what the user saved', (
      tester,
    ) async {
      final progress = FakeProgressStore();
      await progress.setFavorite('mh:two', value: true);
      final packages = FakePackages(
        listed: [listing()],
        installed: {'test-book': '1.0.0'},
      );
      await pumpHadith(
        tester,
        packages: packages,
        progress: progress,
        initialLocation: AppRoutes.downloads,
      );
      await open(tester);
      await tapVisible(
        tester,
        find.byKey(const Key('hadith-remove-test-book')),
      );
      await tester.pumpAndSettle();
      expect(
        find.textContaining('favorites and progress are kept'),
        findsOneWidget,
      );
      await tester.tap(find.text('Cancel'));
      await tester.pumpAndSettle();
      expect(packages.removals, isEmpty);
      await tapVisible(
        tester,
        find.byKey(const Key('hadith-remove-test-book')),
      );
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(const Key('hadith-remove-confirm')));
      await tester.pumpAndSettle();
      expect(packages.removals, ['test-book']);
      expect((await progress.progress('mh:two')).favorite, isTrue);
    });

    testWidgets('says so when nothing is published or the list cannot load', (
      tester,
    ) async {
      await pumpHadith(
        tester,
        packages: FakePackages(),
        initialLocation: AppRoutes.downloads,
      );
      await open(tester);
      expect(find.byKey(const Key('hadith-downloads-empty')), findsOneWidget);
      await tester.pumpWidget(const SizedBox.shrink());
      await tester.pumpAndSettle();

      await pumpHadith(
        tester,
        packages: FakePackages(failList: true),
        initialLocation: AppRoutes.downloads,
      );
      await open(tester);
      expect(find.byKey(const Key('hadith-downloads-offline')), findsOneWidget);
    });

    testWidgets('Arabic labels without a download size', (tester) async {
      final packages = FakePackages(listed: [listing()]);
      await pumpHadith(
        tester,
        packages: packages,
        locales: const [Locale('ar', 'EG')],
        initialLocation: AppRoutes.downloads,
      );
      await open(tester, arabic: true);
      expect(find.textContaining('حجم التنزيل'), findsNothing);
      expect(find.text('تنزيل'), findsOneWidget);
    });
  });

  group('small screens and large text', () {
    for (final locale in [const Locale('en', 'US'), const Locale('ar', 'EG')]) {
      testWidgets(
        '${locale.languageCode}: nothing overflows at 320 wide, text x2',
        (tester) async {
          tester.platformDispatcher.textScaleFactorTestValue = 2;
          addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
          await pumpHadith(
            tester,
            size: const Size(320, 640),
            locales: [locale],
            packages: FakePackages(
              listed: [listing()],
              installed: {'test-book': '0.9.0'},
            ),
          );
          // Home, search, book, chapter list, reader.
          await openSearch(tester);
          await search(tester, 'text');
          await back(tester);
          await tester.pumpAndSettle();
          await tapVisible(
            tester,
            find.byKey(const Key('hadith-book-test-book')),
          );
          await tester.pumpAndSettle();
          await tapVisible(
            tester,
            find.byKey(const Key('hadith-book-chapters')),
          );
          await tapVisible(tester, find.byKey(const Key('hadith-chapter-ch1')));
          await tester.pumpAndSettle();
          await tapVisible(tester, find.byKey(const Key('hadith-entry-1')));
          await tester.pumpAndSettle();
          expect(tester.takeException(), isNull);
        },
      );
    }
  });
}

bool _hasMarkedSpan(InlineSpan span) {
  var found = false;
  span.visitChildren((child) {
    if (child is TextSpan && child.style?.backgroundColor != null) found = true;
    return true;
  });
  return found;
}
