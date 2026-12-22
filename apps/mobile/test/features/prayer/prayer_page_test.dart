import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/platform/share_picture.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/qibla/domain/qibla_bearing.dart';
import 'package:madar_al_huda/features/worship/application/worship_location.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';

void main() {
  final en = lookupAppLocalizations(const Locale('en'));
  InMemoryKeyValueStore cairo() => InMemoryKeyValueStore({
    WorshipLocationController.cityKey: ManualCity.cairo.id,
  });

  Future<void> reach(WidgetTester tester, Key key) async {
    await tester.scrollUntilVisible(
      find.byKey(key),
      200,
      scrollable: find.byType(Scrollable).first,
    );
    await tester.ensureVisible(find.byKey(key));
    await tester.pumpAndSettle();
  }

  testWidgets('the night card takes the place of the settings', (tester) async {
    await pumpMadarApp(
      tester,
      store: cairo(),
      initialLocation: AppRoutes.prayerTimes,
    );
    await reach(tester, const Key('night-times'));
    for (final key in [
      'night-middle',
      'night-last-third',
      'disapproved-afterSunrise',
      'disapproved-midday',
      'disapproved-beforeSunset',
    ]) {
      expect(find.byKey(Key(key)), findsOneWidget, reason: key);
    }
    expect(find.byKey(const Key('asr-method')), findsNothing);
    expect(find.byKey(const Key('iqama-settings')), findsNothing);

    await reach(tester, const Key('prayer-settings'));
    await tester.tap(find.byKey(const Key('prayer-settings')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('asr-method')), findsOneWidget);
    await tester.tap(find.text(en.asrHanafi));
    await tester.pumpAndSettle();
    expect(
      tester
          .widget<SegmentedButton<bool>>(find.byKey(const Key('asr-method')))
          .selected,
      {true},
    );
  });

  testWidgets('the month table changes calendar and is shared as a picture', (
    tester,
  ) async {
    final shared = <(Uint8List, String)>[];
    await pumpMadarApp(
      tester,
      store: cairo(),
      initialLocation: AppRoutes.prayerMonth,
      additionalOverrides: [
        pictureSharerProvider.overrideWithValue((png, name) async {
          shared.add((png, name));
          return true;
        }),
      ],
    );
    String name() =>
        tester.widget<Text>(find.byKey(const Key('prayer-month-name'))).data!;
    int rows() => tester
        .widget<Table>(find.byKey(const Key('prayer-month-table')))
        .children
        .length;
    expect(name(), isNot(contains('AH')));
    expect(rows(), inInclusiveRange(29, 32));
    final current = name();
    await tester.tap(find.byKey(const Key('prayer-month-next')));
    await tester.pumpAndSettle();
    expect(name(), isNot(current));
    await tester.tap(find.text(en.calendarHijri));
    await tester.pumpAndSettle();
    expect(name(), contains('AH'));
    expect(rows(), anyOf(30, 31));

    await tester.tap(find.byKey(const Key('prayer-month-share')));
    await tester.pumpAndSettle();
    await tester.runAsync(() async {
      await tester.tap(find.byKey(const Key('prayer-month-share-now')));
      for (var i = 0; i < 100 && shared.isEmpty; i++) {
        await Future<void>.delayed(const Duration(milliseconds: 50));
      }
    });
    await tester.pumpAndSettle();
    final (png, file) = shared.single;
    expect(png.take(4), [0x89, 0x50, 0x4E, 0x47]);
    expect(file, startsWith('prayer-times-'));
    expect(find.byKey(const Key('prayer-month-share-now')), findsNothing);
  });

  for (final language in ['ar', 'en']) {
    testWidgets('both pages hold large text ($language)', (tester) async {
      tester.platformDispatcher.textScaleFactorTestValue = 2;
      addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
      for (final route in [AppRoutes.prayerTimes, AppRoutes.prayerMonth]) {
        await pumpMadarApp(
          tester,
          store: cairo(),
          deviceLocales: [Locale(language)],
          initialLocation: route,
          size: const Size(360, 3000),
        );
        expect(tester.takeException(), isNull, reason: route);
      }
    });
  }
}
