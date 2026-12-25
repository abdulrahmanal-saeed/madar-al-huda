import 'dart:async';
import 'dart:convert';

import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/quran/application/reading_preferences.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_cache.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_cache_memory.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_edition.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_source.dart';
import 'package:madar_al_huda/features/quran/data/quran_services.dart';
import 'package:madar_al_huda/features/quran/presentation/mushaf_fixed_page.dart';
import 'package:madar_al_huda/features/worship/data/daily_reading_plan.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/fixed_page_host.dart';
import '../../helpers/hosted_mushaf_support.dart';
import '../../helpers/pump_app.dart';

// M4-11: the whole-page reading mode, the default for a reader who has never chosen. SYNTHETIC glyphs (boxes).

const _colors = (
  paper: Color(0xFFFFFFFF),
  ink: Color(0xFF000000),
  border: Color(0xFF888888),
  banner: Color(0xFFEEEEEE),
);

MushafLine _text(int number, List<String> verses, {bool centered = false}) =>
    MushafLine.text(number, [
      for (final verse in verses) (verse: verse, glyph: 'ﭑ'),
    ], centered: centered);

String _shape(List<MushafLine> lines) => lines
    .map(
      (l) => switch (l.type) {
        MushafLineType.surah => '${l.number}S${l.surah}',
        MushafLineType.basmala => '${l.number}B',
        MushafLineType.text => '${l.number}',
      },
    )
    .join(' ');

/// Page 1 of the synthetic edition, with its own font loaded.
Future<QcfPage> _page(WidgetTester tester) async {
  final edition = MushafSource.hosted(
    // The row the dashboard published.
    (parseHosted()),
  );
  final data = parseMushafPage(
    jsonDecode(utf8.decode(hostedFixture('p1.json'))) as Map<String, dynamic>,
    edition,
    1,
  );
  await tester.runAsync(
    () =>
        (FontLoader('synthetic')..addFont(
              Future.value(ByteData.sublistView(hostedFixture('p1.ttf'))),
            ))
            .load(),
  );
  return (
    fonts: (light: 'synthetic', dark: null),
    glyphs: data.glyphs,
    lines: data.lines,
  );
}

/// Storage that answers only once [open] is completed.
class _SlowCache extends MemoryMushafCache {
  final open = Completer<void>();

  @override
  Future<Uint8List?> read(String name) async {
    await open.future;
    return super.read(name);
  }
}

Finder get _lines => find.descendant(
  of: find.byType(FittedBox),
  matching: find.byType(RichText),
);

/// The Download center keeps each kind in a closed section.
Future<void> _openMushafDownloads(WidgetTester tester) async {
  await tester.tap(
    find
        .descendant(
          of: find.byKey(const Key('downloads-section-mushaf')),
          matching: find.byType(ListTile),
        )
        .first,
  );
  await tester.pump(const Duration(milliseconds: 400));
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  late MushafEdition standard;
  setUpAll(() async => standard = await MushafEdition.load(rootBundle));

  group('headings of the installed editions come from their empty lines', () {
    String complete(int index, List<MushafLine> lines) =>
        _shape(completeMushafLines(lines, standard, index: index));

    test('two empty lines inside a page: heading and basmala', () {
      expect(
        complete(603, [
          _text(3, ['112:1']),
          _text(4, ['112:4']),
          _text(7, ['113:1']),
          _text(8, ['113:5']),
          _text(11, ['114:1']),
          _text(15, ['114:6']),
        ]),
        '1S112 2B 3 4 5S113 6B 7 8 9S114 10B 11 15',
      );
    });
    test('one empty line at the top is the basmala alone', () {
      expect(
        complete(76, [
          _text(2, ['4:1']),
          _text(15, ['4:6']),
        ]),
        '1B 2 15',
      );
    });
    test(
      'an empty line at the foot after the last verse is the next heading',
      () {
        expect(
          complete(75, [
            _text(1, ['3:195']),
            _text(14, ['3:200']),
          ]),
          '1 14 15S4',
        );
      },
    );
    test('At-Tawbah has no basmala, nor has Al-Fatihah', () {
      expect(
        complete(186, [
          _text(2, ['9:1']),
        ]),
        '1S9 2',
      );
      expect(
        complete(0, [
          _text(2, ['1:1']),
          _text(8, ['1:7']),
        ]),
        '1S1 2 8',
      );
      expect(
        complete(185, [
          _text(1, ['8:70']),
          _text(14, ['8:75']),
        ]),
        '1 14 15S9',
      );
    });
    test('the short opening page gets no heading at its foot', () {
      expect(
        complete(0, [
          _text(2, ['1:1']),
          _text(8, ['1:7']),
        ]),
        isNot(contains('S2')),
      );
    });
    test('an edition that lists its headings is left as it is', () {
      final lines = [
        const MushafLine.surah(1, 1),
        _text(3, ['1:1']),
      ];
      expect(completeMushafLines(lines, standard, index: 5), same(lines));
    });
  });

  for (final (size, scale, dark) in [
    (const Size(360, 640), 1.0, false),
    (const Size(320, 480), 2.0, false),
    (const Size(412, 915), 1.3, true),
    (const Size(800, 360), 1.0, false),
    (const Size(1280, 900), 1.0, true),
  ]) {
    testWidgets(
      'the whole page is inside $size at text scale $scale, dark: $dark',
      (tester) async {
        final page = await _page(tester);
        final edition = standard.withPageStarts(['1:1', '2:133']);
        tester.view
          ..devicePixelRatio = 1
          ..physicalSize = size;
        addTearDown(tester.view.reset);
        await tester.pumpWidget(
          fixedPageHost(
            dark: dark,
            textScale: scale,
            child: MushafFixedPage(
              edition: edition,
              index: 0,
              source: MushafSource.hosted(parseHosted()),
              page: page,
              loading: false,
              family: 'synthetic',
              colors: _colors,
              highlight: const Color(0x5500FF00),
              selected: null,
              onVerse: (_) {},
              onChooseVerse: () {},
            ),
          ),
        );
        expect(tester.takeException(), isNull);
        expect(find.byType(Scrollable), findsNothing);
        final frame = tester.getRect(
          find.byKey(const ValueKey('mushaf-fixed-0')),
        );
        final rects = [
          for (final line in _lines.evaluate())
            tester.getRect(find.byWidget(line.widget)),
        ];
        expect(rects.length, greaterThanOrEqualTo(page.lines.length));
        for (final rect in rects) {
          expect(
            frame.inflate(.5).contains(rect.topLeft) &&
                frame.inflate(.5).contains(rect.bottomRight),
            isTrue,
            reason: '$rect outside $frame',
          );
        }
        // Lines keep the printed order, none on top of another.
        for (var i = 1; i < page.lines.length; i++) {
          expect(rects[i].center.dy, greaterThan(rects[i - 1].center.dy));
        }
      },
    );
  }

  testWidgets(
    'every full line is as wide as the widest; a centred one is not',
    (tester) async {
      final page = await _page(tester);
      final lines = [
        ...page.lines.where((l) => l.type == MushafLineType.text).take(4),
        MushafLine.text(
          9,
          page.lines
              .firstWhere((l) => l.words.length > 4)
              .words
              .take(3)
              .toList(),
          centered: true,
        ),
      ];
      final fit = MushafLineFit.measure(
        lines,
        'synthetic',
        width: 300,
        lineHeight: 60,
      );
      expect(fit.width, lessThanOrEqualTo(300.01));
      for (var i = 0; i < lines.length; i++) {
        final painter = TextPainter(
          text: TextSpan(
            text: '\u202E${lines[i].words.map((w) => w.glyph).join(' ')}\u202C',
            style: TextStyle(
              fontFamily: 'synthetic',
              fontSize: fit.fontSize,
              wordSpacing: fit.spacing[i],
            ),
          ),
          textDirection: TextDirection.rtl,
        )..layout();
        if (lines[i].centered) {
          expect(painter.width, lessThan(fit.width * .8));
        } else {
          expect(painter.width, closeTo(fit.width, 1.5), reason: 'line $i');
        }
        painter.dispose();
      }
    },
  );

  group('in the app', () {
    testWidgets('a page not on the device shows its text, whole, unscrolled', (
      tester,
    ) async {
      for (final size in [const Size(360, 640), const Size(412, 915)]) {
        await pumpMadarApp(
          tester,
          size: size,
          initialLocation: AppRoutes.verse(2, 255),
        );
        await tester.pump(const Duration(milliseconds: 700));
        await tester.pumpAndSettle();
        expect(tester.takeException(), isNull);
        final page = find.byKey(const ValueKey('mushaf-fixed-41'));
        expect(page, findsOneWidget);
        final verse = standard.surahs[1].verses[254];
        final text = find.descendant(
          of: page,
          matching: find.byWidgetPredicate(
            (w) => w is RichText && w.text.toPlainText().contains(verse),
          ),
        );
        expect(text, findsOneWidget);
        // The size is chosen to fit: the page fills its width as painted, it
        // is not a taller one shrunk to a narrow strip.
        expect(
          tester.getRect(text).width,
          moreOrLessEquals(tester.renderObject<RenderBox>(text).size.width),
        );
      }
    });

    testWidgets('a swipe turns one page, saves the place and counts the page', (
      tester,
    ) async {
      final store = await pumpMadarApp(
        tester,
        initialLocation: AppRoutes.quran,
      );
      await tester.pump(const Duration(milliseconds: 700));
      await tester.drag(find.byType(PageView), const Offset(300, 0));
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('mushaf-fixed-1')), findsOneWidget);
      expect(
        jsonDecode(store.getString(LocalReadingPosition.key)!) as List,
        containsAllInOrder([MushafEdition.id, 2, 1]),
      );
      expect(store.getString(DailyReadingPlanController.key), endsWith('|1'));
    });

    testWidgets('two fingers enlarge, pages hold still, a double tap returns', (
      tester,
    ) async {
      await pumpMadarApp(tester, initialLocation: AppRoutes.quran);
      await tester.pump(const Duration(milliseconds: 700));
      final page = find.byKey(const ValueKey('mushaf-fixed-0'));
      final centre = tester.getCenter(page);
      double scale() => tester
          .widget<InteractiveViewer>(
            find.descendant(of: page, matching: find.byType(InteractiveViewer)),
          )
          .transformationController!
          .value
          .getMaxScaleOnAxis();
      final a = await tester.startGesture(centre - const Offset(30, 0));
      final b = await tester.startGesture(centre + const Offset(30, 0));
      await tester.pump();
      for (var i = 0; i < 6; i++) {
        await a.moveBy(const Offset(-15, 0));
        await b.moveBy(const Offset(15, 0));
        await tester.pump();
      }
      await a.up();
      await b.up();
      await tester.pumpAndSettle();
      expect(scale(), greaterThan(1.5));
      final controller = tester
          .widget<PageView>(find.byType(PageView))
          .controller!;
      expect(controller.page, 0);
      // Enlarged: a drag moves the page itself, it does not turn it.
      await tester.dragFrom(centre, const Offset(300, 0));
      await tester.pumpAndSettle();
      expect(controller.page, 0);
      await tester.tapAt(centre);
      await tester.pump(const Duration(milliseconds: 80));
      await tester.tapAt(centre);
      await tester.pumpAndSettle();
      expect(scale(), closeTo(1, .001));
      await tester.dragFrom(centre, const Offset(300, 0));
      await tester.pumpAndSettle();
      expect(controller.page, 1);
    });

    testWidgets('settings: four modes; the size waits for the other three', (
      tester,
    ) async {
      final store = await pumpMadarApp(
        tester,
        initialLocation: AppRoutes.quran,
      );
      await tester.tap(find.byKey(const ValueKey('reader-appearance-quick')));
      await tester.pumpAndSettle();
      final modes = tester.widget<SegmentedButton<ReadingMode>>(
        find.byKey(const Key('reading-mode')),
      );
      expect(modes.segments.map((s) => s.value), ReadingMode.values);
      expect(modes.selected, {ReadingMode.page});
      Slider slider() =>
          tester.widget<Slider>(find.byKey(const ValueKey('reader-font-size')));
      // In Page mode there is no size to change, so none is offered.
      expect(find.byKey(const ValueKey('reader-font-size')), findsNothing);
      expect(find.textContaining('Pinch'), findsOneWidget);
      // Opening the settings alone chooses nothing.
      expect(store.getString(ReadingPreferencesController.key), isNull);
      await tester.tap(find.text('Scroll'));
      await tester.pumpAndSettle();
      expect(slider().onChanged, isNotNull);
      expect(find.textContaining('Pinch'), findsNothing);
      expect(
        jsonDecode(store.getString(ReadingPreferencesController.key)!),
        containsPair('mode', 'scroll'),
      );
    });

    testWidgets('settings fit a narrow phone with large text', (tester) async {
      tester.platformDispatcher.textScaleFactorTestValue = 1.6;
      addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
      await pumpMadarApp(
        tester,
        size: const Size(320, 640),
        deviceLocales: const [Locale('ar')],
        initialLocation: AppRoutes.quran,
      );
      await tester.tap(find.byKey(const ValueKey('reader-appearance-quick')));
      await tester.pumpAndSettle();
      expect(tester.takeException(), isNull);
    });

    testWidgets('tablets show two whole pages, the earlier on the right', (
      tester,
    ) async {
      await pumpMadarApp(
        tester,
        size: const Size(1280, 900),
        initialLocation: AppRoutes.verse(2, 255),
      );
      await tester.pump(const Duration(milliseconds: 700));
      await tester.pumpAndSettle();
      expect(tester.takeException(), isNull);
      final right = tester.getRect(
        find.byKey(const ValueKey('mushaf-fixed-40')),
      );
      final left = tester.getRect(
        find.byKey(const ValueKey('mushaf-fixed-41')),
      );
      expect(right.left, greaterThan(left.right));
      expect(right.height, left.height);
    });

    testWidgets('an owner who stops an edition: the settings say it waits', (
      tester,
    ) async {
      await pumpMadarApp(
        tester,
        initialLocation: AppRoutes.quran,
        store: InMemoryKeyValueStore({
          MushafSourceController.key: 'x.trial-print',
        }),
        managedLibrary: {
          'version': 1,
          'library': {'quran': hostedFeed(stopped: true)},
        },
      );
      await tester.tap(find.byKey(const ValueKey('reader-appearance-quick')));
      await tester.pumpAndSettle();
      expect(find.textContaining('paused now'), findsOneWidget);
      expect(find.text('Synthetic test mushaf'), findsNothing);
    });

    testWidgets(
      'a published edition is in the settings and the download list',
      (tester) async {
        final library = {
          'version': 1,
          'library': {'quran': hostedFeed()},
        };
        await pumpMadarApp(
          tester,
          initialLocation: AppRoutes.quran,
          managedLibrary: library,
        );
        await tester.tap(find.byKey(const ValueKey('reader-appearance-quick')));
        await tester.pumpAndSettle();
        final field = find.byType(DropdownButtonFormField<MushafSource>);
        await tester.ensureVisible(field);
        await tester.tap(field);
        await tester.pumpAndSettle();
        expect(find.text('Synthetic test mushaf'), findsWidgets);
      },
    );

    testWidgets('saved pages are being counted: never shown as none', (
      tester,
    ) async {
      final small = SmallEdition(pages: 4);
      final cache = _SlowCache();
      for (final MapEntry(:key, :value) in small.files.entries) {
        if (key != 'p4.ttf') await cache.write('x.small-print.1/$key', value);
      }
      await pumpMadarApp(
        tester,
        initialLocation: AppRoutes.downloads,
        managedLibrary: {
          'version': 1,
          'library': {
            'quran': {
              'hosted': [small.row()],
            },
          },
        },
        additionalOverrides: [mushafCacheProvider.overrideWithValue(cache)],
      );
      final row = find.byKey(const ValueKey('mushaf-download-x.small-print'));
      Finder said(String text) =>
          find.descendant(of: row, matching: find.textContaining(text));
      await _openMushafDownloads(tester);
      await tester.scrollUntilVisible(
        row,
        200,
        scrollable: find.byType(Scrollable).first,
      );
      expect(said('Checking saved pages'), findsOneWidget);
      expect(said('0 of 4'), findsNothing);
      cache.open.complete();
      await tester.pumpAndSettle();
      expect(said('3 of 4 pages'), findsOneWidget);
    });

    testWidgets(
      'the download centre lists it, and a stopped one only to free it',
      (tester) async {
        final small = SmallEdition(pages: 4);
        final cache = memoryCache();
        final title = find.descendant(
          of: find.byKey(const ValueKey('mushaf-download-x.small-print')),
          matching: find.text('Small print'),
        );
        Future<void> open({required bool available}) async {
          await pumpMadarApp(
            tester,
            initialLocation: AppRoutes.downloads,
            managedLibrary: {
              'version': 1,
              'library': {
                'quran': {
                  'hosted': [small.row(available: available)],
                },
              },
            },
            additionalOverrides: [mushafCacheProvider.overrideWithValue(cache)],
          );
          await tester.pumpAndSettle();
          await _openMushafDownloads(tester);
          await tester.pumpAndSettle();
        }

        await open(available: true);
        await tester.scrollUntilVisible(
          title,
          200,
          scrollable: find.byType(Scrollable).first,
        );
        expect(find.textContaining('0 of 4 pages'), findsOneWidget);
        // Stopped and never downloaded: nothing to show.
        await open(available: false);
        expect(title, findsNothing);
        // Stopped with files on the device: listed, to be removed.
        for (final MapEntry(:key, :value) in small.files.entries) {
          await cache.write('x.small-print.1/$key', value);
        }
        await open(available: false);
        expect(title, findsOneWidget);
        expect(find.textContaining('Paused now'), findsOneWidget);
      },
    );
  });
}
