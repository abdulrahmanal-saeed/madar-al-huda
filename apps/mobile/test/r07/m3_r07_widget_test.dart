import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/app/first_run.dart';
import 'package:madar_al_huda/app/route_unavailable_screen.dart';
import 'package:madar_al_huda/core/config/m3_config.dart';
import 'package:madar_al_huda/core/config/m3_config_controller.dart';
import 'package:madar_al_huda/core/config/m3_crypto.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/theme/brand_colors.dart';
import 'package:madar_al_huda/core/theme/design_contract.dart';
import 'package:madar_al_huda/features/home/presentation/home_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../helpers/pump_app.dart';

/// R07 signed-pack widget checks: the same renderer accepts the R07 theme,
/// Home order, flags and maintenance cases using client build 306, and the
/// Academy quick-access tile is fully visible at 360dp / 125% text scale.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  final packDir = Platform.environment['MADAR_R07_PACK_DIR'];
  if (packDir == null || packDir.isEmpty) {
    test(
      'R07 signed-pack widget checks require MADAR_R07_PACK_DIR',
      () {},
      skip: 'Temporary signed R07 pack is generated outside the repository.',
    );
    return;
  }

  late Map<String, Object?> meta;
  late List<Map<String, Object?>> cases;
  late M3KeyRegistry keys;
  const packClient = M3ClientContext(
    platform: 'android',
    channel: 'dev',
    build: 306,
  );
  final results = <Map<String, Object?>>[];

  setUpAll(() {
    meta = (jsonDecode(File('$packDir/cases.json').readAsStringSync()) as Map)
        .cast<String, Object?>();
    cases = (meta['cases'] as List)
        .map((item) => (item as Map).cast<String, Object?>())
        .toList();
    keys = M3KeyRegistry.fromJson(jsonEncode([meta['publicKeyJwk']]));
  });

  tearDownAll(() {
    final target = Platform.environment['MADAR_R07_WIDGET_RESULTS_JSON'];
    if (target != null && target.isNotEmpty) {
      File(target).writeAsStringSync(
        const JsonEncoder.withIndent(' ').convert({
          'packId': meta['packId'],
          'keyId': meta['keyId'],
          'clientBuild': packClient.build,
          'results': results,
        }),
      );
    }
  });

  M3RuntimeConfig runtimeFor(String id, {int? maxGeneration}) {
    final item = cases.firstWhere((entry) => entry['id'] == id);
    final raw = File('$packDir/${item['file']}').readAsStringSync();
    final generation = item['generation'] as int;
    final envelope = M3EnvelopeVerifier.verifyJson(
      raw,
      keys: keys,
      context: packClient,
      maxGeneration: maxGeneration ?? (id == 'control' ? 0 : generation - 1),
      now: DateTime.fromMillisecondsSinceEpoch(
        (meta['evaluatedAtEpoch'] as int) * 1000,
        isUtc: true,
      ),
    );
    return envelope.config;
  }

  testWidgets(
    'R07 pack theme applies to the renderer then reverts to control',
    (tester) async {
      await pumpMadarApp(
        tester,
        store: InMemoryKeyValueStore({firstRunDoneKey: true}),
        deviceLocales: const [Locale('en', 'US')],
        additionalOverrides: [
          m3ClientContextProvider.overrideWithValue(packClient),
          m3RuntimeOverrideProvider.overrideWithValue(
            runtimeFor('feature_theme'),
          ),
        ],
      );
      var context = tester.element(find.byType(HomeScreen));
      expect(
        Theme.of(context).colorScheme.primary,
        BrandColors.palettes['ramadan-light']!['primary'],
      );
      expect(
        MadarDesignExtension.tokensOf(context).baseTextScale,
        closeTo(1.12, 0.0001),
      );
      expect(
        MadarDesignExtension.tokensOf(context).cardRadius,
        closeTo(22, 0.0001),
      );
      final themePrimary =
          Theme.of(context).colorScheme.primary.toARGB32() & 0xFFFFFF;

      await pumpMadarApp(
        tester,
        store: InMemoryKeyValueStore({firstRunDoneKey: true}),
        deviceLocales: const [Locale('en', 'US')],
        additionalOverrides: [
          m3ClientContextProvider.overrideWithValue(packClient),
          m3RuntimeOverrideProvider.overrideWithValue(runtimeFor('control')),
        ],
      );
      context = tester.element(find.byType(HomeScreen));
      expect(
        Theme.of(context).colorScheme.primary,
        BrandColors.palettes['regular-light']!['primary'],
      );
      expect(
        MadarDesignExtension.tokensOf(context).baseTextScale,
        closeTo(1, 0.0001),
      );
      final controlPrimary =
          Theme.of(context).colorScheme.primary.toARGB32() & 0xFFFFFF;
      expect(themePrimary, isNot(controlPrimary));
      results.add({
        'id': 'widget_theme_change_and_revert',
        'status': 'pass',
        'themePrimary': '#${themePrimary.toRadixString(16).padLeft(6, '0')}',
        'controlPrimary':
            '#${controlPrimary.toRadixString(16).padLeft(6, '0')}',
      });
    },
  );

  testWidgets('R07 pack Home order, flags and dev-build maintenance gating', (
    tester,
  ) async {
    await pumpMadarApp(
      tester,
      store: InMemoryKeyValueStore({firstRunDoneKey: true}),
      deviceLocales: const [Locale('en', 'US')],
      additionalOverrides: [
        m3ClientContextProvider.overrideWithValue(packClient),
        m3RuntimeOverrideProvider.overrideWithValue(
          runtimeFor('feature_home_order'),
        ),
      ],
    );
    expect(find.text('R07 Home'), findsOneWidget);
    expect(find.text('R07 shortcuts'), findsOneWidget);
    final homeY = tester.getTopLeft(find.text('R07 Home')).dy;
    final quickY = tester.getTopLeft(find.text('R07 shortcuts')).dy;
    expect(homeY, lessThan(quickY));
    expect(find.byKey(const ValueKey('m3-shortcut-reading')), findsOneWidget);
    expect(find.byKey(const ValueKey('m3-shortcut-academy')), findsOneWidget);
    final quickRect = tester.getRect(
      find.byKey(const ValueKey('home-quick-access')),
    );
    final academyRect = tester.getRect(
      find.byKey(const ValueKey('m3-shortcut-academy')),
    );
    expect(academyRect.left, greaterThanOrEqualTo(quickRect.left - 0.01));
    expect(academyRect.right, lessThanOrEqualTo(quickRect.right + 0.01));
    results.add({
      'id': 'widget_home_order',
      'status': 'pass',
      'homeY': homeY,
      'quickY': quickY,
      'academyWidth': academyRect.width,
      'quickWidth': quickRect.width,
    });

    await pumpMadarApp(
      tester,
      store: InMemoryKeyValueStore({firstRunDoneKey: true}),
      deviceLocales: const [Locale('en', 'US')],
      additionalOverrides: [
        m3ClientContextProvider.overrideWithValue(packClient),
        m3RuntimeOverrideProvider.overrideWithValue(
          runtimeFor('feature_flags'),
        ),
      ],
    );
    expect(find.byKey(const ValueKey('home-search')), findsNothing);
    expect(find.byKey(const ValueKey('m3-shortcut-radio')), findsNothing);
    expect(find.byKey(const ValueKey('m3-shortcut-academy')), findsOneWidget);
    await pumpMadarApp(
      tester,
      store: InMemoryKeyValueStore({firstRunDoneKey: true}),
      deviceLocales: const [Locale('en', 'US')],
      initialLocation: AppRoutes.search,
      additionalOverrides: [
        m3ClientContextProvider.overrideWithValue(packClient),
        m3RuntimeOverrideProvider.overrideWithValue(
          runtimeFor('feature_flags'),
        ),
      ],
    );
    expect(find.byType(RouteUnavailableScreen), findsOneWidget);

    await pumpMadarApp(
      tester,
      store: InMemoryKeyValueStore({firstRunDoneKey: true}),
      deviceLocales: const [Locale('en', 'US')],
      additionalOverrides: [
        m3ClientContextProvider.overrideWithValue(packClient),
        m3RuntimeOverrideProvider.overrideWithValue(
          runtimeFor('feature_maintenance'),
        ),
      ],
    );
    expect(find.byKey(const ValueKey('m3-shortcut-radio')), findsNothing);
    await pumpMadarApp(
      tester,
      store: InMemoryKeyValueStore({firstRunDoneKey: true}),
      deviceLocales: const [Locale('en', 'US')],
      initialLocation: AppRoutes.cairoRadio,
      additionalOverrides: [
        m3ClientContextProvider.overrideWithValue(packClient),
        m3RuntimeOverrideProvider.overrideWithValue(
          runtimeFor('feature_maintenance'),
        ),
      ],
    );
    expect(find.byType(RouteUnavailableScreen), findsNothing);
    expect(find.byKey(const ValueKey('library-radio')), findsNothing);
    results.add({
      'id': 'widget_flags_and_maintenance_306',
      'status': 'pass',
      'build': packClient.build,
      'searchHiddenAndRouteBlocked': true,
      'radioShortcutHiddenInMaintenance': true,
    });
  });

  testWidgets(
    'R07 Academy quick-access is fully visible at 360dp and 125% text with pack config',
    (tester) async {
      tester.platformDispatcher.textScaleFactorTestValue = 1.25;
      addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
      await pumpMadarApp(
        tester,
        size: const Size(360, 780),
        store: InMemoryKeyValueStore({firstRunDoneKey: true}),
        deviceLocales: const [Locale('en', 'US')],
        additionalOverrides: [
          m3ClientContextProvider.overrideWithValue(packClient),
          m3RuntimeOverrideProvider.overrideWithValue(
            runtimeFor('feature_remote_art_v2'),
          ),
        ],
      );
      expect(tester.takeException(), isNull);
      final quick = find.byKey(const ValueKey('home-quick-access'));
      expect(quick, findsOneWidget);
      await tester.ensureVisible(quick);
      await tester.pumpAndSettle();
      expect(tester.widget(quick), isA<Wrap>());
      final quickRect = tester.getRect(quick);
      for (final key in const [
        ValueKey('m3-shortcut-reading'),
        ValueKey('m3-shortcut-academy'),
        ValueKey('m3-shortcut-qibla'),
        ValueKey('m3-shortcut-radio'),
      ]) {
        final tile = find.byKey(key);
        expect(tile, findsOneWidget, reason: '$key');
        await tester.ensureVisible(tile);
        await tester.pumpAndSettle();
        final rect = tester.getRect(tile);
        expect(
          rect.left,
          greaterThanOrEqualTo(quickRect.left - 0.01),
          reason: '$key',
        );
        expect(
          rect.right,
          lessThanOrEqualTo(quickRect.right + 0.01),
          reason: '$key',
        );
        expect(rect.left, greaterThanOrEqualTo(0), reason: '$key');
        expect(rect.right, lessThanOrEqualTo(360), reason: '$key');
        expect(rect.width, greaterThanOrEqualTo(48), reason: '$key');
        expect(rect.height, greaterThanOrEqualTo(48), reason: '$key');
        expect(tile.hitTestable(), findsOneWidget, reason: '$key');
      }
      final academyRect = tester.getRect(
        find.byKey(const ValueKey('m3-shortcut-academy')),
      );
      expect(academyRect.width, greaterThanOrEqualTo(48));
      final scale =
          MediaQuery.textScalerOf(tester.element(find.byType(HomeScreen)))
              .scale(10) /
          10;
      expect(scale, closeTo(1.25, 0.001));
      results.add({
        'id': 'widget_quick_access_360_125',
        'status': 'pass',
        'viewportWidth': 360,
        'textScale': scale,
        'academyWidth': academyRect.width,
        'academyVisibleWidth': academyRect.width,
        'quickWidth': quickRect.width,
      });
    },
  );
}
