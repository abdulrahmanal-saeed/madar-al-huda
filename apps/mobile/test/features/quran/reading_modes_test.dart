import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/quran/application/reading_preferences.dart';
import 'package:madar_al_huda/features/quran/data/quran_services.dart';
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

  testWidgets('scroll stays the default reading mode', (tester) async {
    await pumpMadarApp(tester, initialLocation: AppRoutes.quran);
    expect(find.byType(ScrollablePositionedList), findsOneWidget);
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
}
