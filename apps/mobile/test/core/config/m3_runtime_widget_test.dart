import 'dart:convert';
import 'dart:typed_data';

import 'package:crypto/crypto.dart';
import 'package:flutter/services.dart' show rootBundle;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/app/app_shell.dart';
import 'package:madar_al_huda/app/first_run.dart';
import 'package:madar_al_huda/app/route_unavailable_screen.dart';
import 'package:madar_al_huda/app/startup_splash.dart';
import 'package:madar_al_huda/core/config/m3_config.dart';
import 'package:madar_al_huda/core/config/m3_config_controller.dart';
import 'package:madar_al_huda/core/config/m3_runtime_scope.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/localization/generated/app_localizations.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/core/theme/app_theme.dart';
import 'package:madar_al_huda/core/theme/brand_colors.dart';
import 'package:madar_al_huda/core/theme/design_contract.dart';
import 'package:madar_al_huda/core/widgets/madar_loader.dart';
import 'package:madar_al_huda/features/adhkar/data/adhkar_catalog.dart';
import 'package:madar_al_huda/features/hadith/data/hadeeth_enc.dart';
import 'package:madar_al_huda/features/home/presentation/home_screen.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_edition.dart';
import 'package:madar_al_huda/features/search/domain/global_search.dart';
import 'package:madar_al_huda/features/settings/application/app_updates.dart';
import 'package:madar_al_huda/features/settings/presentation/app_update_widgets.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';
import 'm3_test_fixture.dart';

Map<String, Object?> cloneMap(Map<String, Object?> source) =>
    (jsonDecode(jsonEncode(source)) as Map).cast<String, Object?>();

M3RuntimeConfig signedRuntime({
  int generation = 2,
  Map<String, Object?>? tokens,
  Map<String, Object?>? artwork,
  Map<String, Object?>? splash,
  Map<String, Object?>? loader,
  Map<String, Object?>? home,
  Map<String, Object?>? features,
  Map<String, Object?>? updatePolicy,
  Map<String, Object?>? search,
  Map<String, Object?>? rollout,
  Map<String, Map<String, String>>? lightPalettes,
  Map<String, Map<String, String>>? darkPalettes,
}) {
  final envelope = m3TestEnvelope(
    generation: generation,
    issuedAt: DateTime.now().toUtc().millisecondsSinceEpoch ~/ 1000,
    tokens: tokens,
    artwork: artwork,
    splash: splash,
    loader: loader,
    home: home,
    features: features,
    updatePolicy: updatePolicy,
    search: search,
    rollout: rollout,
    lightPalettes: lightPalettes,
    darkPalettes: darkPalettes,
  );
  return M3EnvelopeVerifier.verifyJson(
    jsonEncode(envelope),
    keys: m3TestRegistry,
    context: m3TestClient,
    maxGeneration: generation - 1,
  ).config;
}

M3RuntimeConfig previewRuntime({
  Map<String, Object?>? home,
  Map<String, Object?>? tokens,
}) {
  final envelope = m3TestEnvelope(
    preview: true,
    issuedAt: DateTime.now().toUtc().millisecondsSinceEpoch ~/ 1000,
    expiresAt: DateTime.now().toUtc().millisecondsSinceEpoch ~/ 1000 + 900,
    home: home,
    tokens: tokens,
  );
  return M3EnvelopeVerifier.verifyJson(
    jsonEncode(envelope),
    keys: m3TestRegistry,
    context: m3TestClient,
    maxGeneration: 0,
    allowPreview: true,
  ).config;
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  testWidgets(
    'paired light/dark themes and tokens change and revert on one build',
    (tester) async {
      final tokens = cloneMap(m3TestTokens);
      tokens['baseTextScale'] = 110;
      final typography = cloneMap(
        tokens['typography']! as Map<String, Object?>,
      );
      typography['uiFont'] = 'NotoKufiArabic';
      typography['headingFont'] = 'NotoKufiArabic';
      typography['sizes'] = {'body': 105, 'title': 110, 'label': 100};
      typography['weights'] = {'body': 500, 'title': 700, 'label': 600};
      tokens['typography'] = typography;
      final radii = cloneMap(tokens['radii']! as Map<String, Object?>);
      radii['card'] = 8;
      radii['button'] = 22;
      tokens['radii'] = radii;
      tokens['spacing'] = {'scale': 110, 'density': 'comfortable'};
      tokens['components'] = {
        'cardStyle': 'filled',
        'buttonStyle': 'tonal',
        'alignment': 'center',
        'iconSize': 26,
      };
      final lightPalettes = m3TestHexPalettes();
      lightPalettes['regular-light'] = {
        ...lightPalettes['regular-light']!,
        'primary': '#0A5A4A',
      };
      final darkPalettes = m3TestHexPalettes();
      darkPalettes['regular-dark'] = {
        ...darkPalettes['regular-dark']!,
        'primary': '#AACCFF',
      };
      final runtime = signedRuntime(
        tokens: tokens,
        lightPalettes: lightPalettes,
        darkPalettes: darkPalettes,
      );
      final design = runtime.design.runtime;
      final lightTheme = AppTheme.light(design: design);
      final darkTheme = AppTheme.dark(design: design);
      expect(lightTheme.colorScheme.primary, const Color(0xFF0A5A4A));
      expect(darkTheme.colorScheme.primary, const Color(0xFFAACCFF));
      expect(lightTheme.textTheme.bodyMedium?.fontFamily, 'NotoKufiArabic');
      expect(
        (lightTheme.cardTheme.shape! as RoundedRectangleBorder).borderRadius
            .resolve(TextDirection.rtl)
            .topLeft
            .x,
        8,
      );
      expect(
        (lightTheme.filledButtonTheme.style!.shape!.resolve({})!
                as RoundedRectangleBorder)
            .borderRadius
            .resolve(TextDirection.rtl)
            .topLeft
            .x,
        22,
      );
      expect(
        lightTheme.filledButtonTheme.style!.backgroundColor!.resolve({}),
        lightTheme.colorScheme.secondaryContainer,
      );
      final extension = lightTheme.extension<MadarDesignExtension>();
      expect(extension?.tokens.spacingScale, 1.1);
      expect(extension?.tokens.baseTextScale, 1.1);

      // The same binary renders the custom pair, then the bundled pair again.
      await pumpMadarApp(
        tester,
        additionalOverrides: [
          m3RuntimeOverrideProvider.overrideWithValue(runtime),
        ],
        store: InMemoryKeyValueStore({firstRunDoneKey: true}),
      );
      final customContext = tester.element(find.byType(HomeScreen));
      expect(
        Theme.of(customContext).colorScheme.primary,
        const Color(0xFF0A5A4A),
      );
      expect(MadarDesignExtension.tokensOf(customContext).spacingScale, 1.1);
      expect(
        MediaQuery.textScalerOf(customContext).scale(10),
        closeTo(11, .001),
      );

      final bundled = M3RuntimeConfig.bundled;
      await pumpMadarApp(
        tester,
        additionalOverrides: [
          m3RuntimeOverrideProvider.overrideWithValue(bundled),
        ],
        store: InMemoryKeyValueStore({firstRunDoneKey: true}),
      );
      final revertedContext = tester.element(find.byType(HomeScreen));
      expect(
        Theme.of(revertedContext).colorScheme.primary,
        BrandColors.lightScheme.primary,
      );
      expect(MadarDesignExtension.tokensOf(revertedContext).spacingScale, 1);
    },
  );

  testWidgets(
    'Home editor reorders, hides, duplicates and adds approved actions',
    (tester) async {
      final home = m3TestHome(
        enabled: true,
        sections: [
          {
            'id': 'header',
            'component': 'header',
            'visible': true,
            'title': {'ar': 'مرحبا', 'en': 'Custom greeting'},
          },
          {
            'id': 'quick_access',
            'component': 'quick_access',
            'visible': true,
            'title': {'ar': 'اختصارات', 'en': 'Editor shortcuts'},
          },
          {
            'id': 'quick_access-copy-1',
            'component': 'quick_access',
            'visible': true,
            'title': {'ar': 'اختصارات', 'en': 'Editor shortcuts'},
          },
          {
            'id': 'featured_card',
            'component': 'featured_card',
            'visible': true,
            'title': {'ar': 'مختارة', 'en': 'Selected'},
          },
          {
            'id': 'library_promo',
            'component': 'library_promo',
            'visible': false,
            'title': {'ar': '', 'en': ''},
          },
        ],
        shortcuts: [
          short(
            'qibla-custom',
            'Custom Qibla',
            '/worship/qibla',
            icon: 'explore',
          ),
          short(
            'hadith-custom',
            'Custom Hadith',
            '/library/hadith',
            icon: 'format_quote',
          ),
        ],
        cards: [
          {
            'id': 'approved-card',
            'slot': 'featured',
            'title': {'ar': 'بطاقة معتمدة', 'en': 'Approved card'},
            'body': {'ar': '', 'en': 'Opens the library'},
            'asset': {
              'kind': 'bundled',
              'asset': 'assets/brand/logo-light.png',
            },
            'route': '/library/hadith',
            'visible': true,
            'expiresAt': null,
          },
        ],
      );
      final runtime = signedRuntime(home: home);
      expect(runtime.home.enabled, isTrue);
      expect(runtime.home.sections.first.titleEn, 'Custom greeting');
      await pumpMadarApp(
        tester,
        additionalOverrides: [
          m3RuntimeOverrideProvider.overrideWithValue(runtime),
        ],
        store: InMemoryKeyValueStore({firstRunDoneKey: true}),
        deviceLocales: const [Locale('en', 'US')],
      );
      final scope = M3RuntimeScope.maybeOf(
        tester.element(find.byType(HomeScreen)),
      );
      expect(
        scope?.runtime.home.enabled,
        isTrue,
        reason: 'scope runtime: ${scope?.runtime.home.enabled}',
      );
      final texts = tester
          .widgetList<Text>(find.byType(Text))
          .map((t) => t.data ?? t.textSpan?.toPlainText())
          .toList();
      expect(
        find.text('Custom greeting'),
        findsOneWidget,
        reason: 'texts=$texts',
      );
      expect(find.text('Editor shortcuts'), findsNWidgets(2));
      expect(find.byKey(const ValueKey('home-quick-access')), findsNWidgets(2));
      expect(find.text('Custom Qibla'), findsNWidgets(2));
      expect(find.text('Custom Hadith'), findsNWidgets(2));
      expect(find.text('Selected'), findsOneWidget);
      expect(
        find.byKey(const ValueKey('m3-home-card-approved-card')),
        findsOneWidget,
      );
      expect(find.text('Approved card'), findsOneWidget);
      expect(find.byKey(const Key('home-hadith-day-slot')), findsNothing);
      final greetingY = tester.getTopLeft(find.text('Custom greeting')).dy;
      final quickY = tester.getTopLeft(find.text('Editor shortcuts').first).dy;
      final selectedY = tester.getTopLeft(find.text('Selected')).dy;
      expect(greetingY, lessThan(quickY));
      expect(quickY, lessThan(selectedY));
      // Card action passes through the central router to the approved route.
      await tester.ensureVisible(
        find.byKey(const ValueKey('m3-home-card-approved-card')),
      );
      await tester.tap(
        find.byKey(const ValueKey('m3-home-card-approved-card')),
      );
      await tester.pumpAndSettle();
      expect(find.text('Hadith'), findsWidgets);
    },
  );

  testWidgets(
    'preview tab order is configurable while branch mapping stays stable',
    (tester) async {
      final runtime = previewRuntime(
        home: m3TestHome(
          enabled: true,
          tabs: const ['library', 'home', 'adhkar', 'quran', 'academy'],
        ),
      );
      await pumpMadarApp(
        tester,
        additionalOverrides: [
          m3RuntimeOverrideProvider.overrideWithValue(runtime),
        ],
        store: InMemoryKeyValueStore({firstRunDoneKey: true}),
        deviceLocales: const [Locale('en', 'US')],
      );
      final dock = find.byKey(AppShell.navigationBarKey);
      final labels = tester
          .widgetList<Text>(
            find.descendant(of: dock, matching: find.byType(Text)),
          )
          .map((text) => text.data)
          .toList();
      expect(labels, ['Library', 'Today', 'Adhkar', 'Quran', 'Academy']);
      expect(find.byType(HomeScreen), findsOneWidget);

      await tester.tap(
        find.descendant(of: dock, matching: find.text('Library')),
      );
      await tester.pumpAndSettle();
      expect(find.byType(HomeScreen), findsNothing);

      await tester.tap(find.descendant(of: dock, matching: find.text('Today')));
      await tester.pumpAndSettle();
      expect(find.byType(HomeScreen), findsOneWidget);
    },
  );

  testWidgets('hidden routes and disabled shortcuts redirect direct entry', (
    tester,
  ) async {
    final runtime = signedRuntime(
      features: m3TestFeatures(
        flags: const {'search': false},
        emergency: const ['qibla'],
      ),
    );
    await pumpMadarApp(
      tester,
      initialLocation: AppRoutes.qibla,
      additionalOverrides: [
        m3RuntimeOverrideProvider.overrideWithValue(runtime),
      ],
      store: InMemoryKeyValueStore({firstRunDoneKey: true}),
      deviceLocales: const [Locale('en', 'US')],
    );
    expect(find.byType(RouteUnavailableScreen), findsOneWidget);
    expect(
      find.textContaining('Qibla is temporarily unavailable'),
      findsOneWidget,
    );
    expect(find.byType(HomeScreen), findsNothing);

    // Search is disabled and hidden from Home and from direct routing.
    await pumpMadarApp(
      tester,
      initialLocation: AppRoutes.search,
      additionalOverrides: [
        m3RuntimeOverrideProvider.overrideWithValue(runtime),
      ],
      store: InMemoryKeyValueStore({firstRunDoneKey: true}),
      deviceLocales: const [Locale('en', 'US')],
    );
    expect(find.byType(RouteUnavailableScreen), findsOneWidget);
    expect(
      find.textContaining('Search is temporarily unavailable'),
      findsOneWidget,
    );

    await pumpMadarApp(
      tester,
      initialLocation: AppRoutes.home,
      additionalOverrides: [
        m3RuntimeOverrideProvider.overrideWithValue(runtime),
      ],
      store: InMemoryKeyValueStore({firstRunDoneKey: true}),
      deviceLocales: const [Locale('en', 'US')],
    );
    expect(find.byKey(const ValueKey('home-search')), findsNothing);
    expect(
      find.byKey(const ValueKey('quick-access-AppSection.qibla')),
      findsNothing,
    );
  });

  testWidgets(
    'private preview uses the same renderer without touching stored data',
    (tester) async {
      final runtime = previewRuntime(
        home: m3TestHome(
          enabled: true,
          sections: [
            {
              'id': 'header',
              'component': 'header',
              'visible': true,
              'title': {'ar': 'معاينة', 'en': 'Preview greeting'},
            },
            {
              'id': 'quick_access',
              'component': 'quick_access',
              'visible': true,
              'title': {'ar': 'معاينة', 'en': 'Preview shortcuts'},
            },
          ],
        ),
      );
      final store = InMemoryKeyValueStore({
        firstRunDoneKey: true,
        'settings.language': 'en',
        'quran.bookmarks.v1': '{"1:1":true}',
      });
      final before = Map<String, Object?>.from(store.values);
      await pumpMadarApp(
        tester,
        additionalOverrides: [
          m3RuntimeOverrideProvider.overrideWithValue(runtime),
        ],
        store: store,
        deviceLocales: const [Locale('en', 'US')],
      );
      expect(find.text('Preview greeting'), findsOneWidget);
      expect(find.text('Preview shortcuts'), findsOneWidget);
      expect(
        store.values,
        before,
        reason: 'preview never writes or migrates local data',
      );
    },
  );

  for (final dark in [false, true]) {
    final mode = dark ? 'dark' : 'light';
    testWidgets(
      'verified $mode splash replaces defaults without restarting the timer',
      (tester) async {
        final artwork = cloneMap(m3TestArtwork);
        final path = 'assets/brand/ramadan-splash-$mode.png';
        artwork[dark ? 'splashDark' : 'splashLight'] = {
          'kind': 'bundled',
          'asset': path,
        };
        final runtime = signedRuntime(
          artwork: artwork,
          splash: const {
            'durationMs': 600,
            'skippable': true,
            'transition': 'none',
          },
        );
        Widget view(M3RuntimeConfig config) => MaterialApp(
          locale: const Locale('en'),
          supportedLocales: AppLocalizations.supportedLocales,
          localizationsDelegates: AppLocalizations.localizationsDelegates,
          theme: dark ? ThemeData.dark() : ThemeData.light(),
          home: M3RuntimeScope(
            runtime: config,
            artwork: const {},
            child: const StartupSplash(
              onDismissed: _noop,
              child: Scaffold(body: Text('content')),
            ),
          ),
        );
        await tester.pumpWidget(
          view(
            signedRuntime(
              splash: const {
                'durationMs': 1800,
                'skippable': true,
                'transition': 'none',
              },
            ),
          ),
        );
        await tester.pump(const Duration(milliseconds: 300));
        await tester.pumpWidget(view(runtime));
        final image = find.byKey(const ValueKey('approved-startup-splash'));
        expect(
          (tester.widget<Image>(image).image as AssetImage).assetName,
          path,
        );
        await tester.pump(const Duration(milliseconds: 301));
        expect(image, findsNothing);
        await tester.pumpAndSettle();
      },
    );
  }

  testWidgets(
    'zero-delay splash skips and remote artwork falls back when damaged',
    (tester) async {
      final splashRuntime = signedRuntime(
        splash: const {
          'durationMs': 0,
          'skippable': true,
          'transition': 'none',
        },
      );
      var dismissed = false;
      await tester.pumpWidget(
        MaterialApp(
          key: UniqueKey(),
          locale: const Locale('en'),
          supportedLocales: AppLocalizations.supportedLocales,
          localizationsDelegates: AppLocalizations.localizationsDelegates,
          theme: AppTheme.light(design: splashRuntime.design.runtime),
          home: M3RuntimeScope(
            runtime: splashRuntime,
            artwork: const {},
            child: StartupSplash(
              onDismissed: () => dismissed = true,
              child: const Scaffold(body: Text('content')),
            ),
          ),
        ),
      );
      await tester.pump();
      await tester.pump(const Duration(milliseconds: 1));
      expect(dismissed, isTrue);
      expect(find.text('content'), findsOneWidget);

      final png = (await tester.runAsync(
        () => rootBundle.load('assets/brand/wordmark-light.png'),
      ))!.buffer.asUint8List();
      final sha = sha256.convert(png).toString();
      final artwork = cloneMap(m3TestArtwork);
      artwork['wordmarkLight'] = {
        'kind': 'https',
        'url':
            'https://quran.abdulrahmanalsaeed.com/madar-web/wordmark-test.png',
        'sha256': sha,
      };
      final artRuntime = signedRuntime(artwork: artwork);
      // Valid cached bytes render from memory.
      await tester.pumpWidget(
        MaterialApp(
          key: UniqueKey(),
          locale: const Locale('en'),
          supportedLocales: AppLocalizations.supportedLocales,
          localizationsDelegates: AppLocalizations.localizationsDelegates,
          theme: AppTheme.light(design: artRuntime.design.runtime),
          home: M3RuntimeScope(
            runtime: artRuntime,
            artwork: {'wordmarkLight': png},
            child: const StartupSplash(
              onDismissed: _noop,
              child: Scaffold(body: Text('content')),
            ),
          ),
        ),
      );
      final validWordmark = tester.widget<Image>(
        find.byKey(const ValueKey('approved-startup-splash')),
      );
      expect(validWordmark.image, isA<MemoryImage>());
      expect((validWordmark.image as MemoryImage).bytes, png);
      await tester.pump(const Duration(seconds: 2));
      await tester.pumpAndSettle();

      // Missing and damaged cached bytes fall back to the bundled mark.
      for (final cached in [
        const <String, Uint8List>{},
        {
          'wordmarkLight': Uint8List.fromList(const [1, 2, 3, 4]),
        },
      ]) {
        await tester.pumpWidget(
          MaterialApp(
            key: UniqueKey(),
            locale: const Locale('en'),
            supportedLocales: AppLocalizations.supportedLocales,
            localizationsDelegates: AppLocalizations.localizationsDelegates,
            theme: AppTheme.light(design: artRuntime.design.runtime),
            home: M3RuntimeScope(
              runtime: artRuntime,
              artwork: cached,
              child: const StartupSplash(
                onDismissed: _noop,
                child: Scaffold(body: Text('content')),
              ),
            ),
          ),
        );
        final fallback = tester.widget<Image>(
          find.byKey(const ValueKey('approved-startup-splash')),
        );
        expect(
          (fallback.image as AssetImage).assetName,
          'assets/brand/wordmark-light.png',
        );
        await tester.pump(const Duration(seconds: 2));
        await tester.pumpAndSettle();
      }
    },
  );

  testWidgets('light and dark brand marks fall back safely in both locales', (
    tester,
  ) async {
    final artwork = cloneMap(m3TestArtwork);
    artwork['logoLight'] = {
      'kind': 'https',
      'url': 'https://quran.abdulrahmanalsaeed.com/madar-web/logo-light.png',
      'sha256': 'a' * 64,
    };
    artwork['logoDark'] = {
      'kind': 'https',
      'url': 'https://quran.abdulrahmanalsaeed.com/madar-web/logo-dark.png',
      'sha256': 'b' * 64,
    };
    final runtime = signedRuntime(artwork: artwork);
    for (final locale in const [Locale('ar'), Locale('en')]) {
      for (final dark in const [false, true]) {
        await tester.pumpWidget(
          MaterialApp(
            key: UniqueKey(),
            locale: locale,
            supportedLocales: AppLocalizations.supportedLocales,
            localizationsDelegates: [
              AppLocalizations.delegate,
              ...GlobalMaterialLocalizations.delegates,
            ],
            theme: dark
                ? AppTheme.dark(design: runtime.design.runtime)
                : AppTheme.light(design: runtime.design.runtime),
            home: M3RuntimeScope(
              runtime: runtime,
              artwork: const {},
              child: Center(
                child: M3ArtworkImage(
                  slot: dark ? 'logoDark' : 'logoLight',
                  width: 48,
                  height: 48,
                  semanticLabel: 'Brand mark',
                ),
              ),
            ),
          ),
        );
        final image = tester.widget<Image>(
          find.descendant(
            of: find.byType(M3ArtworkImage),
            matching: find.byType(Image),
          ),
        );
        expect(
          (image.image as AssetImage).assetName,
          dark ? 'assets/brand/logo-dark.png' : 'assets/brand/logo-light.png',
        );
        expect(
          Localizations.localeOf(tester.element(find.byType(M3ArtworkImage))),
          locale,
        );
      }
    }
  });

  testWidgets(
    'loader honours static branding and reduced motion while fallback stays bundled',
    (tester) async {
      final runtime = signedRuntime(
        loader: const {'enabled': true, 'style': 'static'},
      );
      await tester.pumpWidget(
        MaterialApp(
          locale: const Locale('en'),
          supportedLocales: AppLocalizations.supportedLocales,
          localizationsDelegates: AppLocalizations.localizationsDelegates,
          theme: AppTheme.light(design: runtime.design.runtime),
          home: M3RuntimeScope(
            runtime: runtime,
            artwork: const {},
            child: const Scaffold(body: Center(child: MadarLoader())),
          ),
        ),
      );
      expect(find.byType(ShaderMask), findsNothing);
      expect(tester.hasRunningAnimations, isFalse);
      expect(find.byType(Image), findsNWidgets(2));
      expect(
        (tester.widget<Image>(find.byType(Image).first).image as AssetImage)
            .assetName,
        'assets/brand/loader-emblem.png',
      );
    },
  );

  testWidgets(
    'Play-only policy blocks online, but offline keeps local content',
    (tester) async {
      final runtime = signedRuntime(
        updatePolicy: m3TestUpdatePolicy(
          min: 5,
          recommended: 7,
          graceHours: 24,
        ),
      );
      Future<void> pumpGate(
        WidgetTester tester, {
        required bool unreachable,
      }) async {
        await tester.pumpWidget(
          ProviderScope(
            key: UniqueKey(),
            overrides: [
              keyValueStoreProvider.overrideWithValue(InMemoryKeyValueStore()),
              m3RuntimeOverrideProvider.overrideWithValue(runtime),
              m3ClientContextProvider.overrideWithValue(m3TestClient),
            ],
            child: MaterialApp(
              home: AppUpdateGate(
                check: () async => AppUpdateStatus(
                  'play',
                  false,
                  null,
                  unreachable,
                  installed: 3,
                ),
                child: const Text('local content'),
              ),
            ),
          ),
        );
        await tester.pumpAndSettle();
      }

      await pumpGate(tester, unreachable: false);
      expect(find.byKey(const Key('forced-update')), findsOneWidget);
      expect(find.text('local content'), findsNothing);
      expect(find.byKey(const Key('app-update-now')), findsOneWidget);

      await pumpGate(tester, unreachable: true);
      expect(find.byKey(const Key('forced-update')), findsNothing);
      expect(find.text('local content'), findsOneWidget);
    },
  );

  test(
    'search gates exclude hidden and withdrawn records from direct search',
    () async {
      final edition = await MushafEdition.load(rootBundle);
      final adhkar = AdhkarCatalog.fromJson(
        jsonDecode(await rootBundle.loadString('assets/adhkar/catalog.json'))
            as Map<String, Object?>,
      );
      final index = GlobalSearchIndex(
        edition: edition,
        adhkar: adhkar,
        hadith: HadithCatalog(const [
          HadithCategory(id: '4', title: 'الفقه وأصوله', count: 1820),
          HadithCategory(id: '50', title: 'الصلاة', count: 300, parentId: '4'),
        ]),
        shortcuts: const [
          (id: 'qibla', names: ['القبلة', 'Qibla']),
          (id: 'tasbih', names: ['السبحة', 'Tasbih']),
        ],
        excludedIds: const {'qibla', '50', 'hidden-group'},
      );
      expect(index.search('قبله').shortcuts, isEmpty);
      expect(index.search('Qibla').shortcuts, isEmpty);
      expect(index.search('الصلاة').hadithTopics, isEmpty);
      expect(index.search('Tasbih').shortcuts.single.id, 'tasbih');
      expect(index.search('الصباح').adhkar, isNotEmpty);
      // Hidden/withdrawn content never deletes local data; only search results.
      final guarded = GlobalSearchIndex(
        edition: edition,
        shortcuts: const [
          (id: 'qibla', names: ['Qibla']),
        ],
        excludedIds: const {'qibla'},
      );
      expect(guarded.search('Qibla').isEmpty, isTrue);
    },
  );
}

void _noop() {}
