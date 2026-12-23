import 'dart:convert';
import 'dart:math' as math;

import 'package:audio_service/audio_service.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:go_router/go_router.dart';
import 'package:madar_al_huda/app/app_router.dart';
import 'package:madar_al_huda/app/app_shell.dart';
import 'package:madar_al_huda/app/season_view.dart';
import 'package:madar_al_huda/core/audio/audio_playback.dart';
import 'package:madar_al_huda/core/config/m3_config.dart';
import 'package:madar_al_huda/core/config/m3_config_controller.dart';
import 'package:madar_al_huda/features/home/presentation/home_screen.dart';
import 'package:madar_al_huda/features/library/presentation/library_hub_screen.dart';
import 'package:madar_al_huda/features/quran/presentation/mushaf_screen.dart';
import 'package:madar_al_huda/features/worship/presentation/worship_hub_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../core/config/m3_test_fixture.dart';
import '../helpers/pump_app.dart';

/// Published screens and tabs in the running app (M5-06).
final _now = DateTime.now().toUtc().millisecondsSinceEpoch ~/ 1000;

M3RuntimeConfig arranged({
  Map<String, Object?> layouts = const {},
  Map<String, Object?>? navigation,
  Map<String, Object?>? features,
}) => M3EnvelopeVerifier.verifyJson(
  jsonEncode(
    m3TestEnvelope(
      issuedAt: _now,
      layouts: layouts,
      navigation: navigation,
      features: features,
    ),
  ),
  keys: m3TestRegistry,
  context: m3TestClient,
  maxGeneration: 0,
).config;

Map<String, Object?> link(
  String id, {
  String to = '/quran',
  String surface = 'none',
  Map<String, Object?>? when,
}) => m3TestBlock(
  'link',
  id: id,
  ar: 'زر $id',
  en: 'Go $id',
  icon: 'menu_book',
  target: to,
  surface: surface,
  when: when,
);

Map<String, Object?> tabs(
  List<String> ids, {
  Map<String, (String, String)> words = const {},
  String wide = 'rail',
  String current = 'filled',
}) => {
  'tabs': [
    for (final id in ids)
      {
        'id': id,
        'label': {'ar': words[id]?.$1 ?? '', 'en': words[id]?.$2 ?? ''},
        'icon': id == 'home' ? 'home' : 'star',
      },
  ],
  'wide': wide,
  'current': current,
};

final _config = NotifierProvider<_Config, M3RuntimeConfig>(_Config.new);

class _Config extends Notifier<M3RuntimeConfig> {
  @override
  M3RuntimeConfig build() => arranged();
  void to(M3RuntimeConfig value) => state = value;
}

void main() {
  Future<ProviderContainer> open(
    WidgetTester tester,
    M3RuntimeConfig config, {
    String? at,
    Size size = phoneSize,
    Locale locale = const Locale('en'),
    bool playing = false,
  }) async {
    await pumpMadarApp(
      tester,
      initialLocation: at,
      size: size,
      deviceLocales: [locale],
      additionalOverrides: [
        m3RuntimeConfigProvider.overrideWith((ref) => ref.watch(_config)),
        localDayProvider.overrideWithValue(DateTime(2026, 12, 23)),
        if (playing) audioPlaybackProvider.overrideWith(_Playing.new),
      ],
    );
    final container = ProviderScope.containerOf(
      tester.element(find.byType(MaterialApp)),
    );
    container.read(_config.notifier).to(config);
    await tester.pumpAndSettle();
    return container;
  }

  Finder block(String id) => find.byKey(ValueKey('block-$id'));
  double top(WidgetTester tester, String id) => tester.getTopLeft(block(id)).dy;

  group('Home', () {
    testWidgets('shows the published sections in their order', (tester) async {
      await open(
        tester,
        arranged(
          layouts: {
            'home': [
              m3TestBlock('header'),
              m3TestBlock('khatma'),
              m3TestBlock(
                'row',
                columns: 2,
                items: [
                  link('a'),
                  link('b', to: '/worship/adhkar'),
                ],
              ),
              m3TestBlock('quick_access', ar: 'اختصارات', en: 'Shortcuts'),
            ],
          },
        ),
      );
      expect(top(tester, 'header'), lessThan(top(tester, 'khatma')));
      expect(top(tester, 'khatma'), lessThan(top(tester, 'row')));
      expect(top(tester, 'a'), top(tester, 'b'), reason: 'two columns');
      await tester.scrollUntilVisible(
        find.text('Shortcuts'),
        200,
        scrollable: pageScrollable.first,
      );
      expect(find.text('Daily verse'), findsNothing);
      await tester.ensureVisible(block('b'));
      await tester.tap(block('b'));
      await tester.pumpAndSettle();
      expect(find.byType(HomeScreen).hitTestable(), findsNothing);
      expect(tester.takeException(), isNull);
    });

    testWidgets('a new order keeps the page and the place on it', (
      tester,
    ) async {
      List<Object?> order(List<String> ids) => [
        m3TestBlock('header'),
        m3TestBlock('khatma'),
        for (final id in ids) link(id),
      ];
      final ids = [for (var i = 0; i < 12; i++) 'n$i'];
      final container = await open(
        tester,
        arranged(layouts: {'home': order(ids)}),
      );
      final page = tester.state(find.byType(HomeScreen));
      final scroll = tester.state<ScrollableState>(pageScrollable.first);
      scroll.position.jumpTo(300);
      await tester.pumpAndSettle();
      container
          .read(_config.notifier)
          .to(arranged(layouts: {'home': order(ids.reversed.toList())}));
      await tester.pumpAndSettle();
      expect(tester.state(find.byType(HomeScreen)), same(page));
      expect(scroll.mounted, isTrue);
      expect(scroll.position.pixels, 300);
      expect(top(tester, 'n9'), lessThan(top(tester, 'n8')));
      // And back to the arrangement the app came with.
      container.read(_config.notifier).to(arranged());
      await tester.pumpAndSettle();
      expect(tester.state(find.byType(HomeScreen)), same(page));
      expect(block('khatma'), findsNothing);
      expect(tester.takeException(), isNull);
    });

    testWidgets('what is missing or closed leaves no hole', (tester) async {
      await open(
        tester,
        arranged(
          layouts: {
            'home': [
              m3TestBlock('header'),
              m3TestBlock('journey', target: '/journeys/nobody'),
              m3TestBlock(
                'lessons',
                ar: 'دروس',
                en: 'Featured lessons',
                items: [m3TestBlock('lesson', target: '/academy/lesson/NONE')],
              ),
              m3TestBlock('campaign'),
              link(
                'hidden',
                when: {
                  'season': 'ramadan',
                  'weekdays': <int>[],
                  'from': null,
                  'to': null,
                },
              ),
              link('last'),
            ],
          },
        ),
      );
      expect(find.text('Featured lessons'), findsNothing);
      expect(block('hidden'), findsNothing);
      final gap =
          top(tester, 'last') - tester.getBottomLeft(block('header')).dy;
      expect(gap, inInclusiveRange(12, 28));
    });

    testWidgets('inside a row too: a closed hour and a closed page', (
      tester,
    ) async {
      final layouts = {
        'home': [
          m3TestBlock('header'),
          m3TestBlock(
            'row',
            columns: 2,
            items: [
              link(
                'hidden',
                when: {
                  'season': 'ramadan',
                  'weekdays': <int>[],
                  'from': null,
                  'to': null,
                },
              ),
              link('closed', to: '/worship/qibla'),
              link('last'),
            ],
          ),
        ],
      };
      final container = await open(tester, arranged(layouts: layouts));
      expect(block('hidden'), findsNothing);
      expect(block('closed'), findsOneWidget);
      container
          .read(_config.notifier)
          .to(
            arranged(
              layouts: layouts,
              features: m3TestFeatures(emergency: ['qibla']),
            ),
          );
      await tester.pumpAndSettle();
      expect(block('closed'), findsNothing);
      expect(block('last'), findsOneWidget);
    });

    for (final (size, scale, locale) in [
      (const Size(320, 700), 2.0, const Locale('ar')),
      (const Size(390, 800), 1.0, const Locale('en')),
      (const Size(1000, 800), 1.3, const Locale('ar')),
    ]) {
      testWidgets('every kind fits ${size.width} at $scale [$locale]', (
        tester,
      ) async {
        tester.platformDispatcher.textScaleFactorTestValue = scale;
        addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
        Map<String, Object?> long(String id, String surface) => m3TestBlock(
          'link',
          id: id,
          ar: 'المراجعة اليومية للمحفوظات',
          en: 'Daily review of what was memorised',
          bodyAr: 'خمس دقائق تكفي',
          bodyEn: 'Five minutes are enough',
          icon: 'book',
          target: '/quran',
          surface: surface,
        );
        await open(
          tester,
          arranged(
            layouts: {
              'home': [
                m3TestBlock('header'),
                for (final surface in ['none', 'soft', 'accent']) ...[
                  long('link-$surface', surface),
                  for (var columns = 1; columns < 5; columns++)
                    m3TestBlock(
                      'grid',
                      id: 'grid-$surface-$columns',
                      ar: 'شبكة',
                      en: 'Grid',
                      bodyAr: 'نص',
                      bodyEn: 'Text',
                      surface: surface,
                      columns: columns,
                      items: [
                        for (var i = 0; i < 3; i++)
                          long('g-$surface-$columns-$i', 'none'),
                      ],
                    ),
                ],
                m3TestBlock(
                  'banner',
                  ar: 'بنر',
                  en: 'Banner',
                  target: '/quran',
                  surface: 'accent',
                  asset: {
                    'kind': 'bundled',
                    'asset': 'assets/brand/ramadan-screen-background-light.png',
                  },
                ),
                m3TestBlock(
                  'row',
                  columns: 2,
                  items: [
                    m3TestBlock('khatma', id: 'k'),
                    m3TestBlock(
                      'grid',
                      id: 'g',
                      columns: 2,
                      items: [link('g1')],
                    ),
                    long('r', 'soft'),
                  ],
                ),
              ],
            },
          ),
          size: size,
          locale: locale,
        );
        final list = pageScrollable.first;
        final place = tester.state<ScrollableState>(list).position;
        while (place.pixels < place.maxScrollExtent) {
          expect(tester.takeException(), isNull, reason: 'at ${place.pixels}');
          place.jumpTo(math.min(place.pixels + 500, place.maxScrollExtent));
          await tester.pump(const Duration(milliseconds: 300));
        }
        await tester.pumpAndSettle();
        expect(tester.takeException(), isNull);
        if (size.width == 320) {
          expect(
            top(tester, 'r'),
            greaterThan(tester.getBottomLeft(block('g')).dy),
            reason: 'one under the other',
          );
        }
      });
    }
  });

  group('the other screens', () {
    for (final (screen, path, type) in [
      ('library', '/library', LibraryHubScreen),
      ('worship', '/worship', WorshipHubScreen),
    ]) {
      testWidgets('$screen keeps its own content between the blocks', (
        tester,
      ) async {
        final container = await open(
          tester,
          arranged(
            layouts: {
              screen: [link('above'), m3TestBlock('main'), link('below')],
            },
          ),
          at: path,
          size: const Size(400, 2400),
        );
        expect(find.byType(type), findsOneWidget);
        final own = find.byType(Card).evaluate().isEmpty
            ? find.byType(GridView)
            : find.byType(Card);
        expect(top(tester, 'above'), lessThan(top(tester, 'below')));
        if (own.evaluate().isNotEmpty) {
          expect(
            top(tester, 'above'),
            lessThan(tester.getTopLeft(own.first).dy),
          );
          expect(
            top(tester, 'below'),
            greaterThan(tester.getTopLeft(own.last).dy),
          );
        }
        container.read(_config.notifier).to(arranged());
        await tester.pumpAndSettle();
        expect(block('above'), findsNothing);
        expect(find.byType(type), findsOneWidget);
      });
    }
  });

  group('the tabs', () {
    List<String> shown(WidgetTester tester) => [
      for (final tip in tester.widgetList<Tooltip>(
        find.descendant(
          of: find.byKey(AppShell.navigationBarKey),
          matching: find.byType(Tooltip),
        ),
      ))
        tip.message!,
    ];

    testWidgets('order, words and what was left out', (tester) async {
      final container = await open(
        tester,
        arranged(
          navigation: tabs(
            ['quran', 'home', 'library'],
            words: {'home': ('بيتي', 'My home')},
          ),
        ),
      );
      expect(shown(tester), ['Quran', 'My home', 'Library']);
      final left = find.byKey(const ValueKey('page-outside-bar-academy'));
      await tester.scrollUntilVisible(
        left,
        300,
        scrollable: pageScrollable.first,
      );
      expect(
        find.byKey(const ValueKey('page-outside-bar-adhkar')),
        findsOneWidget,
      );
      expect(
        find.byKey(const ValueKey('page-outside-bar-quran')),
        findsNothing,
      );
      await tester.ensureVisible(left);
      await tester.pumpAndSettle();
      await tester.tap(left);
      await tester.pumpAndSettle();
      expect(find.byType(HomeScreen).hitTestable(), findsNothing);
      expect(container.read(appRouterProvider).state.uri.path, '/academy');
      // The way back is still in the bar.
      await tester.tap(find.byTooltip('My home'));
      await tester.pumpAndSettle();
      expect(find.byType(HomeScreen).hitTestable(), findsOneWidget);
    });

    testWidgets('taking away the open tab keeps its page', (tester) async {
      final container = await open(tester, arranged(), at: '/quran');
      final page = tester.element(find.byType(MushafScreen));
      container
          .read(_config.notifier)
          .to(arranged(navigation: tabs(['library', 'home', 'academy'])));
      await tester.pumpAndSettle();
      expect(tester.element(find.byType(MushafScreen)), same(page));
      expect(shown(tester), ['Library', 'Today', 'Academy']);
      final marked = tester
          .widgetList<Semantics>(
            find.descendant(
              of: find.byKey(AppShell.navigationBarKey),
              matching: find.byType(Semantics),
            ),
          )
          .where((s) => s.properties.selected ?? false);
      expect(marked, isEmpty);
      await tester.tap(find.byTooltip('Library'));
      await tester.pumpAndSettle();
      expect(find.byType(LibraryHubScreen).hitTestable(), findsOneWidget);
    });

    testWidgets('a change while reading and listening disturbs neither', (
      tester,
    ) async {
      _Playing.started = 0;
      final container = await open(
        tester,
        arranged(),
        at: '/quran?surah=2&ayah=255',
        playing: true,
      );
      final reader = tester.state(find.byType(MushafScreen));
      final text = [
        for (final place in tester.stateList<ScrollableState>(
          find.descendant(
            of: find.byType(MushafScreen),
            matching: find.byType(Scrollable),
          ),
        ))
          place.position.pixels,
      ];
      expect(find.text('Al-Baqarah recitation'), findsOneWidget);
      container
          .read(_config.notifier)
          .to(
            arranged(
              layouts: {
                'home': [m3TestBlock('header'), link('only')],
              },
              navigation: tabs(['library', 'quran', 'home']),
            ),
          );
      await tester.pumpAndSettle();
      expect(tester.state(find.byType(MushafScreen)), same(reader));
      expect([
        for (final place in tester.stateList<ScrollableState>(
          find.descendant(
            of: find.byType(MushafScreen),
            matching: find.byType(Scrollable),
          ),
        ))
          place.position.pixels,
      ], text);
      expect(find.text('Al-Baqarah recitation'), findsOneWidget);
      expect(_Playing.started, 1);
    });

    testWidgets('a link into a page without a tab, and the way back', (
      tester,
    ) async {
      await open(
        tester,
        arranged(
          layouts: {
            'library': [link('above', to: '/search'), m3TestBlock('main')],
          },
          navigation: tabs(['home', 'quran', 'library']),
        ),
        at: '/worship/adhkar/morning',
      );
      expect(find.byType(HomeScreen).hitTestable(), findsNothing);
      expect(shown(tester), ['Today', 'Quran', 'Library']);
      await tester.tap(find.byTooltip('Library'));
      await tester.pumpAndSettle();
      await tester.tap(block('above'));
      await tester.pumpAndSettle();
      expect(find.byType(LibraryHubScreen).hitTestable(), findsNothing);
      await tester.binding.handlePopRoute();
      await tester.pumpAndSettle();
      expect(find.byType(LibraryHubScreen).hitTestable(), findsOneWidget);
    });

    testWidgets('a wide screen: at the side, or at the bottom', (tester) async {
      const wide = Size(1100, 800);
      final container = await open(
        tester,
        arranged(navigation: tabs(['home', 'quran', 'library'])),
        at: '/worship/adhkar',
        size: wide,
      );
      final rail = tester.widget<NavigationRail>(
        find.byKey(AppShell.navigationRailKey),
      );
      expect(rail.selectedIndex, isNull);
      expect(rail.destinations, hasLength(3));
      container
          .read(_config.notifier)
          .to(
            arranged(
              navigation: tabs(
                ['home', 'adhkar', 'library'],
                wide: 'bar',
                current: 'outlined',
              ),
            ),
          );
      await tester.pumpAndSettle();
      expect(find.byKey(AppShell.navigationRailKey), findsNothing);
      expect(
        find.descendant(
          of: find.byKey(AppShell.navigationBarKey),
          matching: find.byIcon(Icons.star),
        ),
        findsNothing,
        reason: 'the open tab keeps the outline',
      );
      expect(tester.takeException(), isNull);
    });
  });

  testWidgets('what a preview was asked for is read before the first page', (
    tester,
  ) async {
    final order = <String>[];
    await pumpMadarApp(
      tester,
      additionalOverrides: [
        previewAddressProvider.overrideWith((ref) {
          order.add('address');
          return Uri.parse('https://x.test/');
        }),
        appRouterProvider.overrideWith((ref) {
          order.add('router');
          return GoRouter(
            routes: [GoRoute(path: '/', builder: (_, _) => const SizedBox())],
          );
        }),
      ],
    );
    expect(order, ['address', 'router']);
  });

  testWidgets('a private preview imagines another hour', (tester) async {
    DateTime? seen;
    for (final (preview, ask, expected) in [
      (true, 'm3_day=2027-02-08&m3_time=21:00', DateTime(2027, 2, 8, 21)),
      (true, 'm3_time=25:00', DateTime(2026, 12, 23, 9, 30)),
      (false, 'm3_time=21:00', DateTime(2026, 12, 23, 9, 30)),
    ]) {
      await tester.pumpWidget(
        ProviderScope(
          key: UniqueKey(),
          overrides: [
            m3ConfigControllerProvider.overrideWith(
              () => _Fixed(arranged(), preview: preview),
            ),
            previewAddressProvider.overrideWithValue(
              Uri.parse('https://x.test/?$ask'),
            ),
          ],
          child: Consumer(
            builder: (context, ref, _) {
              seen = layoutNow(ref, DateTime(2026, 12, 23, 9, 30));
              return const SizedBox();
            },
          ),
        ),
      );
      expect(seen, expected, reason: ask);
    }
  });
}

class _Playing extends AudioPlayback {
  static int started = 0;

  @override
  Playback build() {
    started++;
    return (
      track: const MediaItem(id: 'quran:2', title: 'Al-Baqarah recitation'),
      pending: null,
      failedId: null,
    );
  }
}

class _Fixed extends M3ConfigController {
  _Fixed(this.config, {required this.preview});

  final M3RuntimeConfig config;
  final bool preview;

  @override
  M3ConfigState build() => M3ConfigState(
    runtime: config,
    source: preview ? M3ConfigSource.preview : M3ConfigSource.bundled,
    generation: 0,
    installId: 'test',
  );
}
