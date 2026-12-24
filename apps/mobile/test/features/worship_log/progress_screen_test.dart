import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/prayer/domain/prayer_schedule.dart';
import 'package:madar_al_huda/features/qibla/domain/qibla_bearing.dart';
import 'package:madar_al_huda/features/worship/application/worship_location.dart';
import 'package:madar_al_huda/features/worship_log/data/worship_log_store.dart';
import 'package:madar_al_huda/features/worship_log/domain/sunnah_now.dart';
import 'package:madar_al_huda/features/worship_log/domain/worship_log.dart';
import 'package:material_ui/material_ui.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../helpers/places.dart';
import '../../helpers/pump_app.dart';

void main() {
  final en = lookupAppLocalizations(const Locale('en'));
  late Directory folder;
  late WorshipLogStore store;

  setUp(() async {
    folder = await Directory.systemTemp.createTemp('progress-screen');
    sqfliteFfiInit();
    store = await WorshipLogStore.open(
      databaseFactoryFfiNoIsolate,
      '${folder.path}/worship_log.db',
    );
  });
  tearDown(() async {
    await store.close();
    await folder.delete(recursive: true);
  });

  Future<void> open(WidgetTester tester, String route) => pumpMadarApp(
    tester,
    store: InMemoryKeyValueStore({
      WorshipLocationController.cityKey: ManualCity.cairo.id,
    }),
    initialLocation: route,
    size: const Size(412, 2600),
    worshipLog: store,
  );

  Future<WorshipLog> saved(WidgetTester tester) async =>
      (await tester.runAsync(store.load))!;

  /// Yesterday in Cairo, whose prayers have all come in.
  final now = DateTime.now();
  final today = logDayAt(
    PrayerSchedule.calculate(
      place: placeOf(ManualCity.cairo),
      now: now,
      hanafi: false,
    ),
    now,
  );
  final yesterday = DateTime(today.year, today.month, today.day - 1);

  Future<void> settle(WidgetTester tester) async {
    await tester.runAsync(
      () => Future<void>.delayed(const Duration(milliseconds: 50)),
    );
    await tester.pumpAndSettle();
  }

  testWidgets('a missed prayer is only owed when the user says so', (
    tester,
  ) async {
    await open(tester, AppRoutes.progress);
    await settle(tester);
    await tester.tap(find.byKey(const Key('log-day-before')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('log-prayer-asr')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('mark-missed')));
    await settle(tester);
    var log = await saved(tester);
    expect(log.prayer(yesterday, PrayerSlot.asr), PrayerMark.missed);
    expect(log.owed(Qada.asr), 0);

    await tester.tap(find.text(en.logAddToQada));
    await settle(tester);
    log = await saved(tester);
    expect(log.owed(Qada.asr), 1);
    await tester.tap(find.byKey(const ValueKey('qada-less-asr')));
    await settle(tester);
    expect((await saved(tester)).owed(Qada.asr), 0);
  });

  testWidgets('the calculator adds what the user agreed to', (tester) async {
    await open(tester, AppRoutes.progress);
    await settle(tester);
    await tester.tap(find.byKey(const Key('qada-calculator')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('qada-years-more')));
    await tester.pumpAndSettle();
    expect(find.text('354'), findsOneWidget);
    await tester.enterText(find.byKey(const Key('qada-amount')), '300');
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('qada-add')));
    await settle(tester);
    final log = await saved(tester);
    expect(log.owed(Qada.fajr), 300);
    expect(log.owed(Qada.isha), 300);
    expect(log.owed(Qada.fast), 0);
  });

  testWidgets('the statistics are the second half of the page', (tester) async {
    await open(tester, AppRoutes.stats);
    await settle(tester);
    expect(find.text(en.progressLogTab), findsOneWidget);
    expect(find.byKey(const Key('stats-month')), findsOneWidget);
    await tester.tap(find.text(en.progressLogTab));
    await tester.pumpAndSettle();
    await tester.scrollUntilVisible(
      find.byKey(const Key('log-legend')),
      200,
      scrollable: find.byType(Scrollable).last,
    );
    expect(find.text(en.logLegendFast), findsOneWidget);
  });

  testWidgets('an excused day hides its prayers', (tester) async {
    await open(tester, AppRoutes.progress);
    await settle(tester);
    expect(find.byKey(const ValueKey('log-prayer-fajr')), findsOneWidget);
    await tester.tap(find.byKey(const Key('log-excused')));
    await settle(tester);
    expect(find.byKey(const ValueKey('log-prayer-fajr')), findsNothing);
    expect((await saved(tester)).excused(today), isTrue);
  });

  testWidgets('Today ticks the last prayer in one tap', (tester) async {
    await open(tester, AppRoutes.home);
    await settle(tester);
    // Isha stays open to a tap only once its time has come, so take the
    // earliest prayer that has: before Fajr that is any of yesterday's.
    await tester.tap(find.byKey(const ValueKey('worship-today-fajr')));
    await settle(tester);
    expect(
      (await saved(tester)).prayer(today, PrayerSlot.fajr),
      PrayerMark.onTime,
    );
    await tester.tap(find.byKey(const Key('worship-today-open')));
    await tester.pumpAndSettle();
    expect(find.text(en.logPrivate), findsOneWidget);
  });

  testWidgets('without a device database the page says so', (tester) async {
    await pumpMadarApp(tester, initialLocation: AppRoutes.progress);
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('log-unavailable')), findsOneWidget);
  });
}
