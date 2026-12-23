import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:crypto/crypto.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/app/season_view.dart';
import 'package:madar_al_huda/core/config/m3_asset_validation.dart';
import 'package:madar_al_huda/core/config/m3_campaign.dart';
import 'package:madar_al_huda/core/config/m3_config.dart';
import 'package:madar_al_huda/core/config/m3_config_cache_io.dart';
import 'package:madar_al_huda/core/config/m3_config_cache_stub.dart'
    show MemoryM3ConfigCache;
import 'package:madar_al_huda/core/config/m3_config_controller.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/core/theme/app_theme.dart';
import 'package:madar_al_huda/core/theme/brand_colors.dart';
import 'package:madar_al_huda/core/theme/brand_season.dart';
import 'package:madar_al_huda/features/home/presentation/home_screen.dart';
import 'package:madar_al_huda/features/settings/data/settings_repository.dart';
import 'package:madar_al_huda/features/settings/presentation/settings_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';
import 'm3_test_fixture.dart';

/// Campaigns on the device (M5-05): they open and close by the device's own
/// day, offline, and never past what the reader chose.
final before = DateTime(2027, 2, 7);
final during = DateTime(2027, 2, 8);
final last = DateTime(2027, 3, 9);
final after = DateTime(2027, 3, 13);

String sha(List<int> bytes) => sha256.convert(bytes).toString();

Map<String, Object?> picture(Uint8List bytes) => {
  'kind': 'https',
  'url':
      'https://quran.abdulrahmanalsaeed.com/uploads/m3/m-${sha(bytes).substring(0, 32)}.png',
  'sha256': sha(bytes),
};

Map<String, Object?> campaign({
  String id = 'ramadan-1448',
  String look = 'ramadan',
  int priority = 20,
  Object? window = const {
    'type': 'hijri',
    'from': '09-01',
    'to': '09-30',
    'year': 1448,
  },
  Map<String, Object?> artwork = const {},
  String greeting = 'A blessed month',
  List<Object?> banners = const [],
  Object? sections,
  String? primary,
}) => {
  'id': id,
  'name': {'ar': 'رمضان', 'en': 'Ramadan'},
  'template': 'ramadan',
  'look': look,
  'priority': priority,
  'window': window,
  'artwork': {for (final slot in m3CampaignSlots) slot: artwork[slot]},
  'greeting': {'ar': greeting.isEmpty ? '' : 'شهر مبارك', 'en': greeting},
  'banners': banners,
  'sections': sections,
  'colors': primary == null
      ? null
      : {
          for (final (mode, value) in [('light', primary), ('dark', '#9FE0C8')])
            mode: {...m3TestHexPalettes()['regular-$mode']!, 'primary': value},
        },
};

Map<String, Object?> banner({
  String id = 'b1',
  String route = '/quran',
  Object? asset,
}) => {
  'id': id,
  'title': {'ar': 'اقرأ وردك', 'en': 'Read today $id'},
  'body': {'ar': '', 'en': ''},
  'asset': asset,
  'crop': 'center',
  'route': route,
};

int get _now => DateTime.now().toUtc().millisecondsSinceEpoch ~/ 1000;

String envelope(List<Object?>? campaigns, {int generation = 1}) => jsonEncode(
  m3TestEnvelope(generation: generation, issuedAt: _now, campaigns: campaigns),
);

M3RuntimeConfig runtime(List<Object?> campaigns) =>
    M3EnvelopeVerifier.verifyJson(
      envelope(campaigns),
      keys: m3TestRegistry,
      context: m3TestClient,
      maxGeneration: 0,
    ).config;

SeasonView view(
  List<Object?> campaigns,
  DateTime day, {
  bool decorations = true,
  Map<String, Uint8List> artwork = const {},
}) => SeasonView.of(
  runtime: runtime(campaigns),
  artwork: artwork,
  day: day,
  decorations: decorations,
);

String? assetOf(ImageProvider? image) =>
    image is AssetImage ? image.assetName : null;

final _day = NotifierProvider<_Day, DateTime>(_Day.new);

class _Day extends Notifier<DateTime> {
  @override
  DateTime build() => before;
  void to(DateTime day) => state = day;
}

ProviderContainer device(
  InMemoryKeyValueStore store,
  MemoryM3ConfigCache cache, {
  required Future<M3FetchResponse> Function(Uri, String?) config,
  Future<Uint8List?> Function(Uri)? pictures,
}) {
  final container = ProviderContainer(
    overrides: [
      keyValueStoreProvider.overrideWithValue(store),
      m3ConfigCacheProvider.overrideWithValue(cache),
      m3PinnedKeysProvider.overrideWithValue(m3TestRegistry),
      m3ClientContextProvider.overrideWithValue(m3TestClient),
      m3ConfigFetcherProvider.overrideWithValue(config),
      m3ArtworkFetcherProvider.overrideWithValue(pictures ?? (_) async => null),
      localDayProvider.overrideWith((ref) => ref.watch(_day)),
    ],
  );
  addTearDown(container.dispose);
  return container;
}

Future<void> settle(bool Function() done) async {
  final limit = Stopwatch()..start();
  while (!done() && limit.elapsed < const Duration(seconds: 5)) {
    await Future<void>.delayed(const Duration(milliseconds: 10));
  }
  expect(done(), isTrue, reason: 'did not settle');
}

void main() {
  group('contract', () {
    test('schema 1 stays readable and carries no campaigns', () {
      final old = M3EnvelopeVerifier.verifyJson(
        envelope(null),
        keys: m3TestRegistry,
        context: m3TestClient,
        maxGeneration: 0,
      );
      expect(old.config.campaigns, isEmpty);
    });

    test('what is not registered is refused as a whole', () {
      void refused(List<Object?> campaigns) =>
          expect(() => runtime(campaigns), throwsFormatException);
      refused([campaign(look: 'christmas')]);
      refused([campaign(priority: 0)]);
      refused([
        campaign(window: const {'type': 'weekly', 'from': '1', 'to': '2'}),
      ]);
      refused([
        campaign(banners: [banner(route: 'https://example.com')]),
      ]);
      refused([
        campaign(banners: [for (var i = 0; i < 6; i++) banner(id: 'b$i')]),
      ]);
      refused([campaign(), campaign()]);
      refused([
        {...campaign(), 'script': 'x'},
      ]);
      // White on white: a palette nobody could read.
      refused([campaign(primary: '#FFFFFF')]);
      refused([
        for (var i = 0; i < 4; i++)
          campaign(
            id: 'many-$i',
            artwork: {
              for (final (n, slot) in m3CampaignSlots.indexed)
                slot: picture(Uint8List.fromList([i, n])),
            },
          ),
      ]);
      expect(runtime([campaign(primary: '#0A5A4A')]).campaigns, hasLength(1));
    });

    test('the pictures of the seasons belong to campaigns only', () {
      const asset = {
        'kind': 'bundled',
        'asset': 'assets/brand/eid-top-garland-light.png',
      };
      expect(
        runtime([
          campaign(artwork: {'garlandLight': asset}),
        ]).campaigns.single.artwork['garlandLight']!.key,
        isNull,
      );
      expect(
        () => M3EnvelopeVerifier.verifyJson(
          jsonEncode(
            m3TestEnvelope(
              issuedAt: _now,
              artwork: {...m3TestArtwork, 'logoLight': asset},
            ),
          ),
          keys: m3TestRegistry,
          context: m3TestClient,
          maxGeneration: 0,
        ),
        throwsFormatException,
      );
    });
  });

  group('the look of a day', () {
    test('before, during and after the season', () {
      final list = [
        campaign(
          look: 'eid',
          primary: '#0A5A4A',
          artwork: {
            'logoLight': {
              'kind': 'bundled',
              'asset': 'assets/brand/ramadan-logo-light.png',
            },
          },
        ),
      ];
      final early = view(list, before);
      expect(early.campaign, isNull);
      expect(early.season, BrandSeason.regular);
      expect(early.colors(dark: false), isNull);
      for (final day in [during, last]) {
        final open = view(list, day);
        expect(open.campaign!.id, 'ramadan-1448');
        // The campaign's look, not the season the app would show by itself.
        expect(open.season, BrandSeason.eid);
        expect(open.colors(dark: false)!['primary'], const Color(0xFF0A5A4A));
        expect(open.greeting(arabic: false), 'A blessed month');
        expect(open.greeting(arabic: true), 'شهر مبارك');
        expect(
          open.runtime.design.artwork.ref('logoLight').asset,
          'assets/brand/ramadan-logo-light.png',
        );
      }
      final later = view(list, after);
      expect(later.campaign, isNull);
      expect(later.season, BrandSeason.regular);
      expect(
        later.runtime.design.artwork.ref('logoLight').asset,
        isNot('assets/brand/ramadan-logo-light.png'),
      );
      expect(later.garland(dark: false), isNull);
    });

    test('without a campaign the built-in seasons go on', () {
      expect(view(const [], during).season, BrandSeason.ramadan);
      expect(
        assetOf(view(const [], during).garland(dark: true)),
        'assets/brand/ramadan-top-garland-dark.png',
      );
    });

    test('two at once: the higher priority, whatever the order', () {
      Map<String, Object?> at(String id, int priority, String from) => campaign(
        id: id,
        priority: priority,
        window: {'type': 'hijri', 'from': from, 'to': '12-13', 'year': 1448},
      );
      final hajj = at('hajj-1448', 20, '12-01');
      final adha = at('adha-1448', 30, '12-10');
      for (final list in [
        [hajj, adha],
        [adha, hajj],
      ]) {
        expect(view(list, DateTime(2027, 5, 16)).campaign!.id, 'hajj-1448');
        expect(view(list, DateTime(2027, 5, 17)).campaign!.id, 'adha-1448');
      }
      final raised = at('hajj-1448', 40, '12-01');
      expect(
        view([raised, adha], DateTime(2027, 5, 17)).campaign!.id,
        'hajj-1448',
      );
    });

    test('decorations off: no season at all, the words and links stay', () {
      final off = view(
        [
          campaign(
            primary: '#0A5A4A',
            banners: [banner()],
            sections: [
              {
                'id': 'only',
                'component': 'prayer',
                'visible': true,
                'title': {'ar': '', 'en': ''},
              },
            ],
            artwork: {
              // The reader who turned decorations off sees none of these.
              'garlandLight': {
                'kind': 'bundled',
                'asset': 'assets/brand/eid-top-garland-light.png',
              },
              'backgroundLight': {
                'kind': 'bundled',
                'asset': 'assets/brand/eid-screen-background-light.png',
              },
              'logoLight': {
                'kind': 'bundled',
                'asset': 'assets/brand/ramadan-logo-light.png',
              },
            },
          ),
        ],
        during,
        decorations: false,
      );
      expect(off.season, BrandSeason.regular);
      expect(off.colors(dark: false), isNull);
      expect(off.greeting(arabic: true), isEmpty);
      expect(off.garland(dark: false), isNull);
      expect(off.background(dark: false), isNull);
      expect(
        off.runtime.design.artwork.ref('logoLight').asset,
        isNot('assets/brand/ramadan-logo-light.png'),
      );
      expect(off.campaign!.banners, hasLength(1));
      expect(off.runtime.home.sections.single.component, 'prayer');
      expect(
        view(const [], during, decorations: false).season,
        BrandSeason.regular,
      );
    });

    test('a missing or damaged picture falls back', () {
      final png = m3TestPng();
      final list = [
        campaign(
          artwork: {'garlandLight': picture(png), 'logoLight': picture(png)},
        ),
      ];
      final key = m3CampaignArtworkKey(sha(png));
      final none = view(list, during);
      expect(
        assetOf(none.garland(dark: false)),
        'assets/brand/ramadan-top-garland-light.png',
      );
      expect(
        none.runtime.design.artwork.ref('logoLight').isRemote,
        isFalse,
        reason: 'the ordinary logo stays until the picture is here',
      );
      final damaged = view(
        list,
        during,
        artwork: {
          key: Uint8List.fromList([...png, 0]),
        },
      );
      expect(
        assetOf(damaged.garland(dark: false)),
        'assets/brand/ramadan-top-garland-light.png',
      );
      final whole = view(list, during, artwork: {key: png});
      expect(whole.garland(dark: false), isA<MemoryImage>());
      expect(whole.artwork['logoLight'], png);
    });

    test('high contrast outranks the campaign', () {
      final colors = view([
        campaign(primary: '#0A5A4A'),
      ], during).colors(dark: false);
      expect(
        AppTheme.light(campaign: colors).colorScheme.primary,
        const Color(0xFF0A5A4A),
      );
      expect(
        AppTheme.light(campaign: colors, highContrast: true).colorScheme,
        AppTheme.light(highContrast: true).colorScheme,
      );
    });
  });

  group('on the device', () {
    test(
      'ready before its day, whole without a connection, gone after',
      () async {
        final png = m3TestPng();
        final store = InMemoryKeyValueStore();
        final cache = MemoryM3ConfigCache();
        var fetched = 0;
        final online = device(
          store,
          cache,
          config: (_, _) async => M3FetchResponse(
            status: 200,
            body: envelope([
              campaign(artwork: {'garlandLight': picture(png)}),
            ]),
          ),
          pictures: (_) async {
            fetched++;
            return png;
          },
        );
        await online.read(m3ConfigControllerProvider.notifier).refresh();
        final key = m3CampaignArtworkKey(sha(png));
        await settle(
          () => online.read(m3ConfigControllerProvider).artwork[key] != null,
        );
        expect(online.read(seasonViewProvider).campaign, isNull);
        expect(fetched, 1);

        final offline = device(
          store,
          cache,
          config: (_, _) async => throw const SocketException('offline'),
          pictures: (_) async => throw const SocketException('offline'),
        );
        offline.read(m3ConfigControllerProvider);
        await settle(
          () => offline.read(m3ConfigControllerProvider).artwork[key] != null,
        );
        offline.read(_day.notifier).to(during);
        final open = offline.read(seasonViewProvider);
        expect(open.campaign!.id, 'ramadan-1448');
        expect(open.garland(dark: false), isA<MemoryImage>());
        offline.read(_day.notifier).to(after);
        expect(offline.read(seasonViewProvider).campaign, isNull);
        expect(offline.read(seasonViewProvider).garland(dark: false), isNull);
      },
    );

    test(
      'another campaign in front never fetches a known picture again',
      () async {
        final png = m3TestPng();
        final other = m3TestPng(width: 3, height: 3);
        final store = InMemoryKeyValueStore();
        final cache = MemoryM3ConfigCache();
        final asked = <String>[];
        final mine = campaign(artwork: {'garlandLight': picture(png)});
        final answers = [
          envelope([mine]),
          envelope([
            campaign(
              id: 'eid-1448',
              priority: 30,
              artwork: {
                'garlandLight': picture(other),
                'garlandDark': picture(png),
              },
            ),
            mine,
          ], generation: 2),
        ];
        final phone = device(
          store,
          cache,
          config: (_, _) async =>
              M3FetchResponse(status: 200, body: answers.removeAt(0)),
          pictures: (uri) async {
            asked.add(uri.path);
            return uri.path.contains(sha(png).substring(0, 32)) ? png : other;
          },
        );
        final controller = phone.read(m3ConfigControllerProvider.notifier);
        await controller.refresh();
        await settle(
          () => phone.read(m3ConfigControllerProvider).artwork.length == 1,
        );
        await controller.refresh();
        await settle(
          () =>
              phone.read(m3ConfigControllerProvider).generation == 2 &&
              phone.read(m3ConfigControllerProvider).artwork.length == 2,
        );
        expect(asked, hasLength(2));
        expect(asked.toSet(), hasLength(2));
      },
    );

    test('pruning keeps the pictures the kept releases name', () async {
      final dir = await Directory.systemTemp.createTemp('madar-campaign-');
      addTearDown(() => dir.delete(recursive: true));
      final disk = FileM3ConfigCache(() async => dir);
      final png = m3TestPng();
      final digest = sha(png);
      final slot = m3CampaignArtworkKey(digest);
      Future<void> activate(int generation, List<Object?>? campaigns) async {
        final raw = envelope(campaigns, generation: generation);
        final done = await disk.activate(
          envelopeJson: raw,
          generation: generation,
          sha256: sha(utf8.encode(raw)),
        );
        expect(done.ok, isTrue);
      }

      Future<Uint8List?> held(int generation) =>
          disk.readArtwork(m3ArtworkCacheKey(generation, slot), digest);

      final list = [
        campaign(artwork: {'garlandLight': picture(png)}),
      ];
      await activate(1, list);
      expect(
        await disk.cacheArtwork(m3ArtworkCacheKey(1, slot), png, digest),
        isTrue,
      );
      await activate(2, list);
      expect(await held(1), png, reason: 'the release before keeps its own');
      expect(
        await disk.cacheArtwork(m3ArtworkCacheKey(2, slot), png, digest),
        isTrue,
      );
      await activate(3, null);
      expect(await held(1), isNull);
      expect(await held(2), png);
      await activate(4, null);
      expect(await held(2), isNull, reason: 'nothing names it any more');
    });

    test('another day and another reader, in a private preview only', () async {
      final list = [campaign()];
      ProviderContainer open({required bool preview}) {
        final container = ProviderContainer(
          overrides: [
            keyValueStoreProvider.overrideWithValue(InMemoryKeyValueStore()),
            localDayProvider.overrideWithValue(before),
            m3RuntimeConfigProvider.overrideWithValue(runtime(list)),
            m3ConfigControllerProvider.overrideWith(
              () => _Fixed(runtime(list), preview: preview),
            ),
            previewAddressProvider.overrideWithValue(
              Uri.parse('https://x.test/?m3_day=2027-02-08&m3_season=off'),
            ),
          ],
        );
        addTearDown(container.dispose);
        return container;
      }

      final seen = open(preview: true).read(seasonViewProvider);
      expect(seen.campaign!.id, 'ramadan-1448');
      expect(seen.decorated, isFalse);
      final reader = open(preview: false).read(seasonViewProvider);
      expect(reader.campaign, isNull);
      expect(reader.decorated, isTrue);
    });
  });

  group('in the app', () {
    late M3RuntimeConfig config;
    setUp(
      () => config = runtime([
        campaign(
          primary: '#0A5A4A',
          banners: [
            banner(asset: picture(m3TestPng())),
            banner(id: 'b2', route: '/adhkar'),
          ],
        ),
      ]),
    );

    Future<ProviderContainer> open(
      WidgetTester tester,
      DateTime day, {
      InMemoryKeyValueStore? store,
      String? at,
    }) async {
      await pumpMadarApp(
        tester,
        store: store,
        initialLocation: at,
        additionalOverrides: [
          m3RuntimeConfigProvider.overrideWithValue(config),
          localDayProvider.overrideWith((ref) => ref.watch(_day)),
        ],
      );
      final container = ProviderScope.containerOf(
        tester.element(find.byType(HomeScreen, skipOffstage: false)),
      );
      container.read(_day.notifier).to(day);
      await tester.pumpAndSettle();
      return container;
    }

    Color primary(WidgetTester tester) =>
        Theme.of(tester.element(find.byType(HomeScreen))).colorScheme.primary;

    testWidgets('opens and closes in place, without losing the page', (
      tester,
    ) async {
      final container = await open(tester, before);
      final page = tester.state(find.byType(HomeScreen));
      expect(find.byKey(const ValueKey('season-garland')), findsNothing);
      expect(find.text('A blessed month'), findsNothing);

      container.read(_day.notifier).to(during);
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('season-garland')), findsOneWidget);
      expect(find.text('A blessed month'), findsOneWidget);
      expect(primary(tester), const Color(0xFF0A5A4A));
      // Its picture never arrived: the banner stays, as words.
      expect(find.text('Read today b1'), findsOneWidget);
      expect(tester.state(find.byType(HomeScreen)), same(page));

      container.read(_day.notifier).to(after);
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('season-garland')), findsNothing);
      expect(find.text('Read today b1'), findsNothing);
      expect(primary(tester), BrandColors.lightScheme.primary);
      expect(tester.state(find.byType(HomeScreen)), same(page));
      expect(tester.takeException(), isNull);
    });

    testWidgets('a banner opens its screen', (tester) async {
      await open(tester, during);
      await tester.tap(find.text('Read today b1'));
      await tester.pumpAndSettle();
      expect(find.text('Read today b1').hitTestable(), findsNothing);
    });

    testWidgets('the reader turns decorations off in Settings', (tester) async {
      final store = InMemoryKeyValueStore();
      await pumpMadarApp(
        tester,
        store: store,
        initialLocation: '/settings',
        additionalOverrides: [
          m3RuntimeConfigProvider.overrideWithValue(config),
          localDayProvider.overrideWithValue(during),
        ],
      );
      expect(find.byKey(const ValueKey('season-garland')), findsOneWidget);
      await tester.scrollUntilVisible(
        find.byKey(SettingsScreen.seasonalKey),
        200,
        scrollable: pageScrollable.first,
      );
      await tester.ensureVisible(find.byKey(SettingsScreen.seasonalKey));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(SettingsScreen.seasonalKey));
      await tester.pumpAndSettle();
      expect(find.byKey(const ValueKey('season-garland')), findsNothing);
      expect(store.values[SettingsRepository.seasonalKey], isFalse);

      // It holds after a restart, and the banner's words are still there.
      await open(tester, during, store: store);
      expect(find.byKey(const ValueKey('season-garland')), findsNothing);
      expect(find.text('A blessed month'), findsNothing);
      expect(find.text('Read today b1'), findsOneWidget);
      expect(primary(tester), BrandColors.lightScheme.primary);
    });

    testWidgets('large text and a narrow phone keep every word', (
      tester,
    ) async {
      tester.platformDispatcher.textScaleFactorTestValue = 2;
      addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
      await pumpMadarApp(
        tester,
        size: const Size(320, 700),
        deviceLocales: const [Locale('ar')],
        additionalOverrides: [
          m3RuntimeConfigProvider.overrideWithValue(config),
          localDayProvider.overrideWithValue(during),
        ],
      );
      expect(find.text('شهر مبارك'), findsOneWidget);
      expect(tester.takeException(), isNull);
    });
  });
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
