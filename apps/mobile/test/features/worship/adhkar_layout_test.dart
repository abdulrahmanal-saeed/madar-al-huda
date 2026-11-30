import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/adhkar/data/adhkar_layout.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';

void main() {
  testWidgets('the adhkar reader can show the whole group as a list', (
    tester,
  ) async {
    final store = await pumpMadarApp(
      tester,
      initialLocation: AppRoutes.adhkarGroup('morning'),
    );
    // Cards, as before: one remembrance with next and previous.
    expect(find.byKey(const Key('adhkar-list')), findsNothing);
    await tester.tap(find.byKey(const Key('adhkar-layout')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('adhkar-list')), findsOneWidget);
    expect(store.getString(AdhkarLayoutScope.adhkar.key), 'list');
    // Counting in the list advances only that remembrance.
    final counter = find
        .byWidgetPredicate(
          (widget) =>
              widget.key is ValueKey<String> &&
              (widget.key! as ValueKey<String>).value.startsWith(
                'adhkar-count-',
              ),
        )
        .first;
    final label = find.descendant(of: counter, matching: find.byType(Text));
    final before = tester.widget<Text>(label).data;
    await tester.tap(counter);
    await tester.pumpAndSettle();
    expect(tester.widget<Text>(label).data, isNot(before));
  });

  testWidgets('Quranic duas open as a list and can turn one card at a time', (
    tester,
  ) async {
    final store = InMemoryKeyValueStore();
    await pumpMadarApp(
      tester,
      store: store,
      initialLocation: AppRoutes.quranDuas,
    );
    expect(find.byKey(const Key('card-pager')), findsNothing);
    await tester.tap(find.byKey(const Key('adhkar-layout')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('card-pager')), findsOneWidget);
    expect(store.getString(AdhkarLayoutScope.duas.key), 'cards');
    expect(find.byKey(const Key('card-pager-previous')), findsOneWidget);
    final pager = tester.widget<PageView>(find.byKey(const Key('card-pager')));
    await tester.tap(find.byKey(const Key('card-pager-next')));
    await tester.pumpAndSettle();
    expect(pager.controller!.page, 1);
    // The adhkar reader keeps its own choice.
    expect(store.getString(AdhkarLayoutScope.adhkar.key), isNull);
  });
}
