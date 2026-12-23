import 'dart:convert';
import 'dart:math' as math;
import 'dart:typed_data';

import 'package:crypto/crypto.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/app/app_router.dart';
import 'package:madar_al_huda/app/first_run.dart';
import 'package:madar_al_huda/app/look_gallery.dart';
import 'package:madar_al_huda/app/season_view.dart';
import 'package:madar_al_huda/core/config/m3_asset_validation.dart';
import 'package:madar_al_huda/core/config/m3_config.dart';
import 'package:madar_al_huda/core/config/m3_config_controller.dart';
import 'package:madar_al_huda/core/config/m3_runtime_scope.dart';
import 'package:madar_al_huda/core/localization/generated/app_localizations.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/theme/app_look.dart';
import 'package:madar_al_huda/core/theme/app_theme.dart';
import 'package:madar_al_huda/core/theme/remote_theme.dart' show contrastRatio;
import 'package:madar_al_huda/core/widgets/app_style.dart';
import 'package:madar_al_huda/core/widgets/madar_loader.dart';
import 'package:madar_al_huda/core/widgets/madar_surfaces.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_widgets.dart';
import 'package:madar_al_huda/features/home/presentation/home_screen.dart';
import 'package:madar_al_huda/features/library/presentation/library_hub_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../core/config/m3_test_fixture.dart';
import '../helpers/pump_app.dart';

/// The released look and words in the running app (M5-07).
final _now = DateTime.now().toUtc().millisecondsSinceEpoch ~/ 1000;

final Uint8List _pixel = base64Decode(
  'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mNk+M9QDwADhgGA'
  'WjR9awAAAABJRU5ErkJggg==',
);

Map<String, Object?> _picture(Uint8List bytes) {
  final sha = sha256.convert(bytes).toString();
  return {
    'kind': 'https',
    'url': 'https://quran.abdulrahmanalsaeed.com/uploads/m3/m-$sha.png',
    'sha256': sha,
  };
}

const _night = {
  'kind': 'bundled',
  'asset': 'assets/brand/ramadan-screen-background-dark.png',
};
const _day = {
  'kind': 'bundled',
  'asset': 'assets/brand/ramadan-screen-background-light.png',
};

Map<String, Object?> _behind(String screen) => {
  for (final id in ['home', 'library', 'worship', 'academy'])
    id: id == screen ? {'light': _day, 'dark': _night, 'veil': 'soft'} : null,
};

M3RuntimeConfig released({
  Map<String, Object?>? style,
  Map<String, Object?>? words,
  Map<String, Object?>? tokens,
}) => M3EnvelopeVerifier.verifyJson(
  jsonEncode(
    m3TestEnvelope(
      issuedAt: _now,
      style: style == null ? null : m3TestStyle(style),
      words: words,
      tokens: tokens,
    ),
  ),
  keys: m3TestRegistry,
  context: m3TestClient,
  maxGeneration: 0,
).config;

const _words = {
  'appName': {'ar': 'مدار', 'en': 'Madar'},
  'retry': {'ar': 'أعد', 'en': 'Once more'},
  'problemText': {'ar': 'لم يصل المحتوى.', 'en': 'It did not arrive.'},
  'welcomeTitle': {'ar': 'أهلًا بك', 'en': 'Good to see you'},
  'splashWelcome': {'ar': 'أهلًا وسهلًا', 'en': 'Peace be upon you'},
};

final _config = NotifierProvider<_Config, M3RuntimeConfig>(_Config.new);

class _Config extends Notifier<M3RuntimeConfig> {
  @override
  M3RuntimeConfig build() => released();
  void to(M3RuntimeConfig value) => state = value;
}

/// The gallery always has something turning: wait for the windows, not for it.
Future<void> _still(WidgetTester tester) async {
  for (var i = 0; i < 6; i++) {
    await tester.pump(const Duration(milliseconds: 120));
  }
}

void main() {
  Future<ProviderContainer> open(
    WidgetTester tester,
    M3RuntimeConfig config, {
    String? at,
    Locale locale = const Locale('en'),
  }) async {
    await pumpMadarApp(
      tester,
      initialLocation: at,
      deviceLocales: [locale],
      additionalOverrides: [
        m3RuntimeConfigProvider.overrideWith((ref) => ref.watch(_config)),
        localDayProvider.overrideWithValue(DateTime(2026, 12, 23)),
      ],
    );
    final container = ProviderScope.containerOf(
      tester.element(find.byType(MaterialApp)),
    );
    container.read(_config.notifier).to(config);
    await tester.pumpAndSettle();
    return container;
  }

  /// One part alone, in the real theme of a release.
  Widget alone(
    M3RuntimeConfig config,
    Widget child, {
    Brightness brightness = Brightness.light,
    double text = 1,
    bool still = false,
    Map<String, Uint8List> artwork = const {},
    Locale locale = const Locale('en'),
  }) => M3RuntimeScope(
    runtime: config,
    artwork: artwork,
    child: MaterialApp(
      locale: locale,
      localizationsDelegates: const [
        AppLocalizations.delegate,
        ...GlobalMaterialLocalizations.delegates,
      ],
      supportedLocales: AppLocalizations.supportedLocales,
      theme: brightness == Brightness.light
          ? AppTheme.light(
              design: config.design.runtime,
              look: config.style.look,
            )
          : AppTheme.dark(
              design: config.design.runtime,
              look: config.style.look,
            ),
      builder: (context, child) => MediaQuery(
        data: MediaQuery.of(context).copyWith(
          textScaler: TextScaler.linear(text),
          disableAnimations: still,
        ),
        child: child!,
      ),
      home: child,
    ),
  );

  group('in the app', () {
    testWidgets('one change shows on two screens and goes back', (
      tester,
    ) async {
      final app = await open(tester, released());
      double lift(Type screen) => tester
          .widgetList<Material>(
            find.descendant(
              of: find.byType(screen, skipOffstage: false),
              matching: find.byType(Material, skipOffstage: false),
              skipOffstage: false,
            ),
          )
          .map((m) => m.elevation)
          .fold(0, math.max);
      Future<void> go(String to) async {
        ProviderScope.containerOf(tester.element(find.byType(MaterialApp)))
            .read(appRouterProvider)
            .go(to);
        await tester.pumpAndSettle();
      }

      await go(AppRoutes.library);
      expect((lift(HomeScreen), lift(LibraryHubScreen)), (0, 0));
      app.read(_config.notifier).to(released(style: {'depth': 'raised'}));
      await tester.pumpAndSettle();
      expect((lift(HomeScreen), lift(LibraryHubScreen)), (6, 6));
      app.read(_config.notifier).to(released());
      await tester.pumpAndSettle();
      expect((lift(HomeScreen), lift(LibraryHubScreen)), (0, 0));
    });

    testWidgets('a background is behind its own screen only', (tester) async {
      final app = await open(
        tester,
        released(style: {'backgrounds': _behind('library')}),
      );
      expect(find.byKey(ScreenBackground.pictureKey), findsNothing);
      ProviderScope.containerOf(tester.element(find.byType(MaterialApp)))
          .read(appRouterProvider)
          .go(AppRoutes.library);
      await tester.pumpAndSettle();
      expect(find.byKey(ScreenBackground.pictureKey), findsOneWidget);
      // Whoever asks their phone for high contrast reads on a plain page.
      tester.platformDispatcher.accessibilityFeaturesTestValue =
          const FakeAccessibilityFeatures(highContrast: true);
      await tester.pumpAndSettle();
      expect(find.byKey(ScreenBackground.pictureKey), findsNothing);
      tester.platformDispatcher.clearAccessibilityFeaturesTestValue();
      await tester.pumpAndSettle();
      expect(find.byKey(ScreenBackground.pictureKey), findsOneWidget);
      // A new release while reading keeps the reader's place.
      final list = find.descendant(
        of: find.byType(LibraryHubScreen),
        matching: find.byType(Scrollable),
      );
      final at = tester.state<ScrollableState>(list.first).position;
      at.jumpTo(40);
      app.read(_config.notifier).to(released());
      await tester.pumpAndSettle();
      expect(find.byKey(ScreenBackground.pictureKey), findsNothing);
      expect(tester.state<ScrollableState>(list.first).position.pixels, 40);
    });

    testWidgets('the changed words, in each language, and nothing official', (
      tester,
    ) async {
      for (final (locale, name, own) in [
        (const Locale('en'), 'Madar', 'Madar Al-Huda'),
        (const Locale('ar'), 'مدار', 'مدار الهدى'),
      ]) {
        await open(
          tester,
          released(words: _words),
          at: '/no-such-page',
          locale: locale,
        );
        expect(find.text(name), findsWidgets);
        // What the phone calls the app does not come from a release.
        final app = tester.widget<MaterialApp>(find.byType(MaterialApp));
        expect(
          app.onGenerateTitle!(tester.element(find.byType(Scaffold).first)),
          own,
        );
      }
    });

    testWidgets('the gallery opens for a private preview only', (tester) async {
      await open(tester, released(), at: AppRoutes.lookGallery);
      expect(find.byType(LookGallery), findsNothing);
      expect(find.byType(HomeScreen), findsOneWidget);
    });
  });

  group('the parts', () {
    testWidgets('today’s look is untouched when nothing is released', (
      tester,
    ) async {
      final plain = AppTheme.light();
      expect(plain.cardTheme.elevation, 0);
      expect(plain.dialogTheme.barrierColor, isNull);
      expect(plain.progressIndicatorTheme.linearMinHeight, 6);
      expect(
        plain.inputDecorationTheme.enabledBorder,
        isA<OutlineInputBorder>(),
      );
      expect(plain.filledButtonTheme.style!.side, isNull);
      expect(
        plain.filledButtonTheme.style!.overlayColor!.resolve({
          WidgetState.pressed,
        })!.a,
        closeTo(.1, .005),
        reason: 'what the framework gives a filled button',
      );
    });

    test('a raised card at night stays readable in every season', () {
      for (final depth in ['soft', 'raised']) {
        final theme = AppTheme.dark(look: AppLook({'depth': depth}));
        final scheme = theme.colorScheme;
        for (final ink in [scheme.onSurface, scheme.onSurfaceVariant]) {
          expect(
            contrastRatio(ink, theme.cardTheme.color!),
            greaterThanOrEqualTo(4.5),
          );
        }
      }
    });

    test('no picture can hide the words on it', () {
      for (final theme in [AppTheme.light(), AppTheme.dark()]) {
        final colors = theme.colorScheme;
        final inks = [
          colors.onSurface,
          colors.onSurfaceVariant,
          colors.primary,
        ];
        final veil = readableVeil(colors.surface, inks, .1);
        for (final under in [Colors.black, Colors.white, Colors.red]) {
          final seen = Color.alphaBlend(
            colors.surface.withValues(alpha: veil),
            under,
          );
          for (final ink in inks) {
            expect(contrastRatio(ink, seen), greaterThanOrEqualTo(4.5));
          }
        }
      }
    });

    testWidgets('windows, fields, focus and errors follow the choices', (
      tester,
    ) async {
      final config = released(
        style: {
          'dialog': 'outlined',
          'veil': 'strong',
          'field': 'line',
          'focus': 'thick',
          'bar': 'thick',
        },
      );
      await tester.pumpWidget(alone(config, const LookGallery()));
      await tester.ensureVisible(find.byKey(const ValueKey('gallery-check')));
      await tester.tap(find.byKey(const ValueKey('gallery-check')));
      await _still(tester);
      expect(find.text('Write something first.'), findsOneWidget);
      final theme = Theme.of(tester.element(find.byType(LookGallery)));
      final fields = theme.inputDecorationTheme;
      expect(fields.enabledBorder, isA<UnderlineInputBorder>());
      expect(fields.errorBorder!.borderSide.color, theme.colorScheme.error);
      expect(fields.focusedErrorBorder!.borderSide.width, 3);
      final focused = theme.filledButtonTheme.style!.side!.resolve({
        WidgetState.focused,
      });
      expect(focused!.width, 3);
      await tester.ensureVisible(find.byKey(const ValueKey('gallery-dialog')));
      await tester.tap(find.byKey(const ValueKey('gallery-dialog')));
      await _still(tester);
      final barrier = tester.widgetList<ModalBarrier>(
        find.byType(ModalBarrier),
      );
      expect(barrier.last.color, const Color(0xBF000000));
      expect(
        (theme.dialogTheme.shape! as RoundedRectangleBorder).side,
        isNot(BorderSide.none),
      );
      await tester.tap(find.text('Cancel'));
      await _still(tester);
      expect(find.byType(AlertDialog), findsNothing);
    });

    testWidgets('reduced motion is stronger than any choice of motion', (
      tester,
    ) async {
      final config = released(style: {'loader': 'pulse', 'screens': 'rise'});
      await tester.pumpWidget(
        alone(config, const Scaffold(body: MadarLoader()), still: true),
      );
      await tester.pump();
      expect(tester.binding.hasScheduledFrame, isFalse);
      final still = AppTheme.light(reduceMotion: true, look: config.style.look);
      expect(
        still.pageTransitionsTheme,
        AppTheme.light(reduceMotion: true).pageTransitionsTheme,
      );
      await tester.pumpWidget(
        alone(config, const Scaffold(body: MadarLoader())),
      );
      await tester.pump(const Duration(milliseconds: 100));
      expect(tester.binding.hasScheduledFrame, isTrue);
    });
  });

  group('states', () {
    testWidgets('a problem keeps the screen’s own way to try again', (
      tester,
    ) async {
      var tried = 0;
      await tester.pumpWidget(
        alone(
          released(words: _words),
          Scaffold(
            body: AppStatePanel.problem('Its own text', onRetry: () => tried++),
          ),
        ),
      );
      await tester.pump();
      expect(find.text('It did not arrive.'), findsOneWidget);
      await tester.tap(find.text('Once more'));
      expect(tried, 1);
    });

    testWidgets('a picture that is damaged or missing leaves the text', (
      tester,
    ) async {
      // Not a picture at all, and one whose header is right and whose inside
      // is not: only the second reaches the decoder.
      final broken = Uint8List.fromList([1, 2, 3]);
      final torn = Uint8List.fromList(_pixel)..fillRange(37, 62, 0);
      M3RuntimeConfig config(Uint8List bytes) => released(
        style: {
          'pictures': {
            'welcome': null,
            'problem': null,
            'empty': {'light': _picture(bytes), 'dark': _picture(_pixel)},
          },
        },
      );
      const panel = Scaffold(
        body: AppStatePanel.empty('Nothing here yet', icon: Icons.inbox),
      );
      for (final (bytes, arrived) in [
        (broken, false),
        (broken, true),
        (torn, true),
      ]) {
        await tester.pumpWidget(
          alone(
            config(bytes),
            panel,
            artwork: {
              if (arrived)
                m3CampaignArtworkKey('${_picture(bytes)['sha256']}'): bytes,
            },
          ),
        );
        await tester.runAsync(
          () => Future<void>.delayed(const Duration(milliseconds: 50)),
        );
        await tester.pumpAndSettle();
        expect(find.text('Nothing here yet'), findsOneWidget);
        expect(find.byIcon(Icons.inbox), findsOneWidget);
        expect(tester.takeException(), isNull);
      }
    });

    testWidgets('the Academy uses the same panel', (tester) async {
      var tried = 0;
      await tester.pumpWidget(
        ProviderScope(
          child: alone(
            released(words: _words),
            Scaffold(body: AcademyRetry(onRetry: () => tried++)),
          ),
        ),
      );
      await tester.pump();
      await tester.tap(find.byKey(const ValueKey('academy-retry')));
      expect(tried, 1);
      expect(find.text('It did not arrive.'), findsOneWidget);
    });
  });

  group('the gallery', () {
    for (final locale in AppLocalizations.supportedLocales) {
      for (final brightness in Brightness.values) {
        testWidgets(
          '${locale.languageCode} ${brightness.name}: a small phone and '
          'double text lose nothing',
          (tester) async {
            tester.view.devicePixelRatio = 1;
            tester.view.physicalSize = const Size(320, 640);
            addTearDown(tester.view.reset);
            final handle = tester.ensureSemantics();
            await tester.pumpWidget(
              alone(
                released(
                  style: {
                    'depth': 'raised',
                    'dialog': 'raised',
                    'sheet': 'outlined',
                    'field': 'filled',
                    'backgrounds': _behind('home'),
                  },
                ),
                const LookGallery(),
                brightness: brightness,
                locale: locale,
                text: 2,
                still: true,
              ),
            );
            await _still(tester);
            expect(tester.takeException(), isNull);
            await expectLater(
              tester,
              meetsGuideline(androidTapTargetGuideline),
            );
            await expectLater(
              tester,
              meetsGuideline(labeledTapTargetGuideline),
            );
            await tester.ensureVisible(
              find.byKey(const ValueKey('gallery-sheet')),
            );
            await tester.tap(find.byKey(const ValueKey('gallery-sheet')));
            await _still(tester);
            expect(tester.takeException(), isNull);
            handle.dispose();
          },
        );
      }
    }

    testWidgets('corners drawn by hand follow the cards', (tester) async {
      const tokens = m3TestTokens;
      await tester.pumpWidget(
        alone(
          released(
            tokens: {
              ...tokens,
              'radii': {...tokens['radii']! as Map<String, Object?>, 'card': 0},
            },
          ),
          const Scaffold(body: MadarHero(child: Text('Hero'))),
        ),
      );
      final clip = tester.widgetList<Material>(
        find.descendant(
          of: find.byType(MadarHero),
          matching: find.byType(Material),
        ),
      );
      final context = tester.element(find.text('Hero'));
      expect(context.corners(24), BorderRadius.zero);
      expect(
        clip.map((m) => m.borderRadius).whereType<BorderRadius>(),
        everyElement(BorderRadius.zero),
      );
    });
  });

  group('the start', () {
    testWidgets('the welcome under the artwork delays nothing', (tester) async {
      await pumpMadarApp(
        tester,
        showStartupSplash: true,
        store: InMemoryKeyValueStore({firstRunDoneKey: true}),
        additionalOverrides: [
          m3RuntimeConfigProvider.overrideWithValue(released(words: _words)),
          localDayProvider.overrideWithValue(DateTime(2026, 12, 23)),
        ],
      );
      expect(
        find.byKey(const ValueKey('approved-startup-splash')),
        findsOneWidget,
      );
      expect(find.text('Peace be upon you'), findsOneWidget);
      await tester.pump(const Duration(seconds: 2));
      await tester.pumpAndSettle();
      expect(find.text('Peace be upon you'), findsNothing);
      expect(find.byType(HomeScreen), findsOneWidget);
    });
  });
}
