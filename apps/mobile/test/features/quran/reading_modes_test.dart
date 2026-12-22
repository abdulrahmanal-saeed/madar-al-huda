import 'dart:convert';

import 'package:flutter/gestures.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/app/app_shell.dart';
import 'package:madar_al_huda/app/first_run.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/quran/application/reading_preferences.dart';
import 'package:madar_al_huda/features/quran/data/quran_services.dart';
import 'package:madar_al_huda/features/quran/presentation/mushaf_fixed_page.dart';
import 'package:madar_al_huda/features/quran/presentation/mushaf_page_view.dart';
import 'package:madar_al_huda/features/quran/presentation/page_flip_view.dart';
import 'package:material_ui/material_ui.dart';
import 'package:scrollable_positioned_list/scrollable_positioned_list.dart';

import '../../helpers/pump_app.dart';

InMemoryKeyValueStore _store(ReadingMode mode) => InMemoryKeyValueStore({
  ReadingPreferencesController.key: jsonEncode({
    'fontSize': 22,
    'paper': 'auto',
    'mode': mode.name,
  }),
});

int _savedPage(InMemoryKeyValueStore store) {
  final saved = jsonDecode(store.getString(LocalReadingPosition.key)!) as List;
  return saved[1] as int; // surah
}

void main() {
  testWidgets('the bar shows only the surah; actions are in the menu', (
    tester,
  ) async {
    await pumpMadarApp(tester, initialLocation: AppRoutes.quran);
    expect(find.byIcon(Icons.search), findsNothing);
    expect(find.byIcon(Icons.fullscreen), findsNothing);
    await tester.tap(find.byKey(const ValueKey('reader-menu')));
    await tester.pumpAndSettle();
    for (final key in ['reader-appearance', 'reader-fullscreen']) {
      expect(find.byKey(ValueKey(key)), findsOneWidget);
    }
    expect(find.byIcon(Icons.search), findsOneWidget);
  });

  testWidgets('a reader who chose nothing opens the whole page', (
    tester,
  ) async {
    await pumpMadarApp(tester, initialLocation: AppRoutes.quran);
    expect(find.byType(MushafFixedPage), findsWidgets);
    expect(find.byType(ScrollablePositionedList), findsNothing);
  });

  testWidgets('the whole page leaves its bars to the reader bar, and has them '
      'back in full screen', (tester) async {
    await pumpMadarApp(tester, initialLocation: AppRoutes.quran);
    final inPage = find.descendant(
      of: find.byType(MushafFixedPage),
      matching: find.byIcon(Icons.more_horiz),
    );
    final inBar = find.byKey(const ValueKey('reader-page-actions'));
    expect(inPage, findsNothing);
    await tester.tap(inBar);
    await tester.pumpAndSettle();
    expect(find.byType(BottomSheet), findsOneWidget);
    await tester.tapAt(const Offset(20, 20));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('reader-menu')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('reader-fullscreen')));
    await tester.pumpAndSettle();
    expect(inBar, findsNothing);
    expect(inPage, findsWidgets);
    await tester.tap(find.byKey(const ValueKey('reader-exit-fullscreen')));
    await tester.pumpAndSettle();
    expect(inBar, findsOneWidget);
  });

  for (final language in ['ar', 'en']) {
    for (final mode in [ReadingMode.page, ReadingMode.flip]) {
      testWidgets('leaving full screen covers no part of the page row: '
          '$language, ${mode.name}', (tester) async {
        await pumpMadarApp(
          tester,
          store: _store(mode),
          deviceLocales: [Locale(language)],
          initialLocation: AppRoutes.quran,
        );
        await tester.tap(find.byKey(const ValueKey('reader-menu')));
        await tester.pumpAndSettle();
        await tester.tap(find.byKey(const ValueKey('reader-fullscreen')));
        await tester.pumpAndSettle();
        final exit = find.byKey(const ValueKey('reader-exit-fullscreen'));
        final button = tester.getRect(exit);
        final more = find.byIcon(Icons.more_horiz).hitTestable();
        expect(more, findsOneWidget);
        final row = find.ancestor(of: more, matching: find.byType(Row)).first;
        final title = find.descendant(
          of: row,
          matching: find.byWidgetPredicate(
            (w) => w is Text && (w.data?.length ?? 0) > 3,
          ),
        );
        expect(button.overlaps(tester.getRect(title)), isFalse);
        expect(button.overlaps(tester.getRect(more)), isFalse);
        await tester.tap(exit);
        await tester.pumpAndSettle();
      });
    }
  }

  testWidgets('a saved scroll choice stays scroll', (tester) async {
    await pumpMadarApp(
      tester,
      store: _store(ReadingMode.scroll),
      initialLocation: AppRoutes.quran,
    );
    expect(find.byType(ScrollablePositionedList), findsOneWidget);
    expect(find.byType(MushafFixedPage), findsNothing);
    expect(find.byType(PageView), findsNothing);
    expect(find.byType(PageFlipView), findsNothing);
  });

  testWidgets('swipe mode turns one page at a time, right to left', (
    tester,
  ) async {
    final store = _store(ReadingMode.swipe);
    await pumpMadarApp(tester, store: store, initialLocation: AppRoutes.quran);
    expect(find.byType(PageView), findsOneWidget);
    final view = tester.widget<PageView>(find.byType(PageView));
    expect(view.controller!.page, 0);
    // In a right-to-left book the next page comes from the left.
    await tester.drag(find.byType(PageView), const Offset(300, 0));
    await tester.pumpAndSettle();
    expect(view.controller!.page, 1);
    expect(find.byType(MushafPageView), findsWidgets);
    // Page 2 starts in Al-Baqarah: the reading position follows the page.
    expect(_savedPage(store), 2);
  });

  testWidgets('flip mode turns the page by dragging or tapping the edge', (
    tester,
  ) async {
    final store = _store(ReadingMode.flip);
    await pumpMadarApp(tester, store: store, initialLocation: AppRoutes.quran);
    final flip = find.byType(PageFlipView);
    expect(flip, findsOneWidget);
    final controller = tester.widget<PageFlipView>(flip).controller;
    expect(controller.page, 0);
    await tester.drag(flip, const Offset(400, 0));
    await tester.pumpAndSettle();
    expect(controller.page, 1);
    expect(_savedPage(store), 2);
    // A tap near the right edge (the spine) goes back.
    final box = tester.getRect(flip);
    await tester.tapAt(Offset(box.right - 8, box.center.dy));
    await tester.pumpAndSettle();
    expect(controller.page, 0);
    // A short drag springs back without turning.
    await tester.drag(flip, const Offset(40, 0));
    await tester.pumpAndSettle();
    expect(controller.page, 0);
  });

  group('on a computer', () {
    double page(WidgetTester tester) =>
        tester.widget<PageView>(find.byType(PageView)).controller!.page!;

    Future<void> wheel(
      WidgetTester tester,
      Offset delta, {
      required Duration at,
    }) async {
      final mouse = TestPointer(9, PointerDeviceKind.mouse);
      await tester.sendEventToBinding(
        mouse.hover(tester.getCenter(find.byType(PageView)), timeStamp: at),
      );
      await tester.sendEventToBinding(mouse.scroll(delta, timeStamp: at));
    }

    double scale(WidgetTester tester) => tester
        .widget<InteractiveViewer>(find.byType(InteractiveViewer).first)
        .transformationController!
        .value
        .getMaxScaleOnAxis();

    testWidgets('the arrows and the page keys turn whole pages', (
      tester,
    ) async {
      final store = _store(ReadingMode.page);
      await pumpMadarApp(
        tester,
        store: store,
        initialLocation: AppRoutes.quran,
      );
      await tester.pumpAndSettle();
      for (final (key, expected) in [
        (LogicalKeyboardKey.arrowRight, 0),
        (LogicalKeyboardKey.arrowLeft, 1),
        (LogicalKeyboardKey.pageDown, 2),
        (LogicalKeyboardKey.pageUp, 1),
        (LogicalKeyboardKey.arrowRight, 0),
        (LogicalKeyboardKey.arrowLeft, 1),
      ]) {
        await tester.sendKeyEvent(key);
        await tester.pumpAndSettle();
        expect(page(tester), expected, reason: key.keyLabel);
      }
      expect(_savedPage(store), 2);
      // Alt with an arrow is the browser's own Back.
      await tester.sendKeyDownEvent(LogicalKeyboardKey.altLeft);
      await tester.sendKeyEvent(LogicalKeyboardKey.arrowLeft);
      await tester.sendKeyUpEvent(LogicalKeyboardKey.altLeft);
      await tester.pumpAndSettle();
      expect(page(tester), 1);
    });

    testWidgets('keys do nothing behind another tab, and work on return', (
      tester,
    ) async {
      await pumpMadarApp(
        tester,
        store: _store(ReadingMode.page),
        initialLocation: AppRoutes.quran,
      );
      await tester.pumpAndSettle();
      final controller = tester
          .widget<PageView>(find.byType(PageView))
          .controller!;
      Finder tab(String label) => find.descendant(
        of: find.byKey(AppShell.navigationBarKey),
        matching: find.byTooltip(label),
      );
      await tester.tap(tab('Library'));
      await tester.pumpAndSettle();
      await tester.sendKeyEvent(LogicalKeyboardKey.arrowLeft);
      await tester.pumpAndSettle();
      expect(controller.page, 0);
      await tester.tap(tab('Quran'));
      await tester.pumpAndSettle();
      await tester.sendKeyEvent(LogicalKeyboardKey.arrowLeft);
      await tester.pumpAndSettle();
      expect(controller.page, 1);
    });

    testWidgets('a flick of the wheel turns one page and never enlarges it', (
      tester,
    ) async {
      await pumpMadarApp(
        tester,
        store: _store(ReadingMode.page),
        initialLocation: AppRoutes.quran,
      );
      await tester.pumpAndSettle();
      for (final ms in [1000, 1030, 1060, 1090]) {
        await wheel(
          tester,
          const Offset(0, 100),
          at: Duration(milliseconds: ms),
        );
      }
      await tester.pumpAndSettle();
      expect(page(tester), 1);
      await wheel(tester, const Offset(0, 100), at: const Duration(seconds: 2));
      await tester.pumpAndSettle();
      expect(page(tester), 2);
      await wheel(
        tester,
        const Offset(0, -100),
        at: const Duration(seconds: 3),
      );
      await tester.pumpAndSettle();
      expect(page(tester), 1);
      expect(scale(tester), 1);
    });

    testWidgets('an enlarged page holds still until a double click', (
      tester,
    ) async {
      await pumpMadarApp(
        tester,
        store: _store(ReadingMode.page),
        initialLocation: AppRoutes.quran,
      );
      await tester.pumpAndSettle();
      final centre = tester.getCenter(find.byType(PageView));
      final mouse = TestPointer(9, PointerDeviceKind.mouse);
      await tester.sendEventToBinding(mouse.hover(centre));
      await tester.sendEventToBinding(mouse.scale(2));
      await tester.pumpAndSettle();
      expect(scale(tester), closeTo(2, .001));
      await tester.sendKeyEvent(LogicalKeyboardKey.arrowLeft);
      await wheel(tester, const Offset(0, 100), at: const Duration(seconds: 2));
      await tester.pumpAndSettle();
      expect(page(tester), 0);
      await tester.tapAt(centre, kind: PointerDeviceKind.mouse);
      await tester.pump(const Duration(milliseconds: 80));
      await tester.tapAt(centre, kind: PointerDeviceKind.mouse);
      await tester.pumpAndSettle();
      expect(scale(tester), closeTo(1, .001));
      await tester.sendKeyEvent(LogicalKeyboardKey.arrowLeft);
      await tester.pumpAndSettle();
      expect(page(tester), 1);
    });

    testWidgets('the arrows work as soon as the opening screen is gone', (
      tester,
    ) async {
      await pumpMadarApp(
        tester,
        initialLocation: AppRoutes.quran,
        showStartupSplash: true,
        store: InMemoryKeyValueStore({firstRunDoneKey: true}),
      );
      await tester.pump(const Duration(seconds: 2));
      await tester.pumpAndSettle();
      await tester.sendKeyEvent(LogicalKeyboardKey.arrowLeft);
      await tester.pumpAndSettle();
      expect(page(tester), 1);
    });

    testWidgets('a mouse drag turns the page wherever it starts', (
      tester,
    ) async {
      // Wide and low, so the page leaves room beside its lines.
      await pumpMadarApp(
        tester,
        store: _store(ReadingMode.page),
        initialLocation: AppRoutes.quran,
        size: const Size(820, 520),
      );
      await tester.pumpAndSettle();
      final controller = tester
          .widget<PageView>(find.byType(PageView))
          .controller!;
      final area = tester.getRect(find.byType(PageView));
      for (final x in [.1, .3, .5]) {
        for (final y in [.2, .31, .42, .53, .64, .75]) {
          for (final (by, expected) in [(.4, 11), (-.4, 10)]) {
            controller.jumpToPage(by > 0 ? 10 : 11);
            await tester.pumpAndSettle();
            final from =
                area.topLeft +
                Offset(area.width * (by > 0 ? x : x + .4), area.height * y);
            final hand = await tester.startGesture(
              from,
              kind: PointerDeviceKind.mouse,
            );
            for (var i = 0; i < 20; i++) {
              await hand.moveBy(
                Offset(area.width * by / 20, 0),
                timeStamp: Duration(milliseconds: i * 10),
              );
              await tester.pump(const Duration(milliseconds: 10));
            }
            await hand.up(timeStamp: const Duration(milliseconds: 200));
            await tester.pumpAndSettle();
            expect(controller.page, expected, reason: '$x, $y, $by');
          }
        }
      }
    });

    for (final mode in [ReadingMode.page, ReadingMode.swipe]) {
      testWidgets('${mode.name}: dragging with the mouse turns the page', (
        tester,
      ) async {
        await pumpMadarApp(
          tester,
          store: _store(mode),
          initialLocation: AppRoutes.quran,
        );
        await tester.pumpAndSettle();
        // Slowly, a few pixels at a time, and in one quick pull.
        for (final (steps, expected) in [(60, 1), (3, 2)]) {
          final hand = await tester.startGesture(
            tester.getCenter(find.byType(PageView)) - const Offset(200, 0),
            kind: PointerDeviceKind.mouse,
          );
          for (var i = 0; i < steps; i++) {
            await hand.moveBy(Offset(420 / steps, 0));
            await tester.pump(const Duration(milliseconds: 8));
          }
          await hand.up();
          await tester.pumpAndSettle();
          expect(page(tester), expected);
        }
      });
    }

    testWidgets('flip: the arrows turn the page like paper', (tester) async {
      final store = _store(ReadingMode.flip);
      await pumpMadarApp(
        tester,
        store: store,
        initialLocation: AppRoutes.quran,
      );
      await tester.pumpAndSettle();
      final controller = tester
          .widget<PageFlipView>(find.byType(PageFlipView))
          .controller;
      await tester.sendKeyEvent(LogicalKeyboardKey.arrowLeft);
      await tester.pumpAndSettle();
      expect(controller.page, 1);
      expect(_savedPage(store), 2);
      await tester.sendKeyEvent(LogicalKeyboardKey.arrowRight);
      await tester.pumpAndSettle();
      await tester.sendKeyEvent(LogicalKeyboardKey.arrowRight);
      await tester.pumpAndSettle();
      expect(controller.page, 0);
    });
  });
}
