import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/adhkar/data/adhkar_catalog.dart';
import 'package:madar_al_huda/features/adhkar/presentation/hisn_screen.dart';
import 'package:madar_al_huda/features/adhkar/presentation/merits_screen.dart';
import 'package:madar_al_huda/features/prayer/domain/prayer_schedule.dart';
import 'package:madar_al_huda/features/qibla/domain/qibla_bearing.dart';
import 'package:madar_al_huda/features/travel/application/travel_mode.dart';
import 'package:madar_al_huda/features/worship/application/worship_location.dart';
import 'package:madar_al_huda/features/worship_log/data/worship_log_store.dart';
import 'package:material_ui/material_ui.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../helpers/pump_app.dart';

void main() {
  InMemoryKeyValueStore cairo([Map<String, Object> more = const {}]) =>
      InMemoryKeyValueStore({
        WorshipLocationController.cityKey: ManualCity.cairo.id,
        ...more,
      });

  testWidgets('starting a journey keeps the home timetable', (tester) async {
    final store = cairo();
    await pumpMadarApp(
      tester,
      store: store,
      size: const Size(412, 1800),
      initialLocation: AppRoutes.travel,
    );
    expect(find.byKey(const Key('travel-home-times')), findsNothing);
    await tester.tap(find.byKey(const Key('travel-switch')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('travel-home-times')), findsOneWidget);
    expect(store.getString(TravelModeController.key), contains('Cairo'));

    await tester.tap(find.byKey(const Key('travel-switch')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('travel-home-times')), findsNothing);
    expect(store.getString(TravelModeController.key), isNot(contains('Cairo')));
  });

  testWidgets('opens the travel supplications', (tester) async {
    await pumpMadarApp(
      tester,
      size: const Size(412, 1800),
      initialLocation: AppRoutes.travel,
    );
    await tester.tap(find.byKey(const Key('travel-duas')));
    await tester.pumpAndSettle();
    expect(find.byType(HisnScreen), findsOneWidget);
  });

  testWidgets('published rulings stay with travel, not among the merits', (
    tester,
  ) async {
    final data = jsonDecode(
      File('assets/adhkar/catalog.json').readAsStringSync(),
    ) as Map<String, Object?>;
    (data['merits']! as List<Object?>).insert(0, {
      'id': 'travel-shortening',
      'title': {'ar': 'حكم للاختبار', 'en': 'A test ruling'},
      'wording': {'ar': 'نص للاختبار', 'en': 'Test text'},
    });
    final catalog = AdhkarCatalog.fromJson(data);
    await pumpMadarApp(
      tester,
      size: const Size(412, 1800),
      initialLocation: AppRoutes.travel,
      deviceLocales: const [Locale('ar')],
      adhkarCatalog: catalog,
    );
    expect(find.text('حكم للاختبار'), findsOneWidget);

    unawaited(
      Navigator.of(tester.element(find.text('حكم للاختبار'))).push(
        MaterialPageRoute<void>(builder: (_) => MeritsScreen(catalog: catalog)),
      ),
    );
    await tester.pumpAndSettle();
    expect(find.byType(MeritsScreen), findsOneWidget);
    expect(find.text('حكم للاختبار'), findsNothing);
    expect(find.text(catalog.merits[1].title.inLanguage('ar')), findsOneWidget);
  });

  testWidgets('a traveller can note that a prayer was shortened', (
    tester,
  ) async {
    sqfliteFfiInit();
    // Real files need real time, which the widget test's own clock stops.
    final (folder, log) = (await tester.runAsync(() async {
      final folder = await Directory.systemTemp.createTemp('travel-log');
      return (
        folder,
        await WorshipLogStore.open(
          databaseFactoryFfiNoIsolate,
          '${folder.path}/worship_log.db',
        ),
      );
    }))!;
    addTearDown(
      () => tester.runAsync(() async {
        await log.close();
        await folder.delete(recursive: true);
      }),
    );
    await pumpMadarApp(
      tester,
      store: cairo({TravelModeController.key: '{"on":true}'}),
      size: const Size(412, 2600),
      initialLocation: AppRoutes.progress,
      worshipLog: log,
    );
    Future<void> settle() async {
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 50)),
      );
      await tester.pumpAndSettle();
    }

    await settle();
    await tester.tap(find.byKey(const Key('log-day-before')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('log-prayer-maghrib')));
    await tester.pumpAndSettle();
    expect(find.byKey(const Key('mark-shortened')), findsNothing);
    expect(find.byKey(const Key('mark-joined')), findsOneWidget);
    await tester.tapAt(const Offset(10, 10));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const ValueKey('log-prayer-isha')));
    await tester.pumpAndSettle();
    await tester.tap(find.byKey(const Key('mark-shortened')));
    await settle();
    final saved = (await tester.runAsync(log.load))!;
    final (_, key) = saved.records.keys.single;
    expect(key, endsWith('/isha'));
    final day = DateTime.parse(key.split('/').first);
    expect(saved.travel(day, PrayerSlot.isha), (
      shortened: true,
      joined: false,
    ));
  });
}
