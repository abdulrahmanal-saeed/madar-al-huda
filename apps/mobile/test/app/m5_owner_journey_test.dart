import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/app/app_router.dart';
import 'package:madar_al_huda/app/season_view.dart';
import 'package:madar_al_huda/core/config/m3_asset_validation.dart';
import 'package:madar_al_huda/core/config/m3_config.dart';
import 'package:madar_al_huda/core/config/m3_config_cache_stub.dart';
import 'package:madar_al_huda/core/config/m3_config_controller.dart';
import 'package:madar_al_huda/core/config/m3_crypto.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/home/presentation/home_screen.dart';
import 'package:madar_al_huda/features/library/presentation/library_hub_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../helpers/pump_app.dart';

/// M5-08: what the owner approved in hosting/tests/m5_owner_journey_test.php,
/// on the phone. The releases arrive while there is a connection; then the
/// connection is gone for good and the season begins and ends by itself.
/// Run through hosting/tests/m5_owner_journey_test.py; skipped otherwise.
final _day = NotifierProvider<_Day, DateTime>(_Day.new);

class _Day extends Notifier<DateTime> {
  @override
  DateTime build() => DateTime(2027, 2, 7);
  void to(DateTime day) => state = day;
}

void main() {
  final dir = Platform.environment['M5_JOURNEY_DIR'];
  final skip = dir == null;
  String read(String name) => File('$dir/$name').readAsStringSync();
  Map<String, dynamic> meta() =>
      jsonDecode(read('meta.json')) as Map<String, dynamic>;
  const phone = M3ClientContext(platform: 'android', channel: 'play', build: 7);
  const green = Color(0xFF0F6A43);

  Future<(InMemoryKeyValueStore, MemoryM3ConfigCache)> receive() async {
    final store = InMemoryKeyValueStore();
    final cache = MemoryM3ConfigCache();
    final banner = File('$dir/banner').readAsBytesSync();
    final answers = [
      'ordinary.json',
      'delta.json',
      'normal.json',
      'season.json',
    ];
    final asked = <Uri>[];
    var pictures = 0;
    final device = ProviderContainer(
      overrides: [
        keyValueStoreProvider.overrideWithValue(store),
        m3ConfigCacheProvider.overrideWithValue(cache),
        m3PinnedKeysProvider.overrideWithValue(
          M3KeyRegistry.fromJson(read('public_keys.json')),
        ),
        m3ClientContextProvider.overrideWithValue(phone),
        m3ConfigFetcherProvider.overrideWithValue((uri, _) async {
          asked.add(uri);
          return M3FetchResponse(status: 200, body: read(answers.removeAt(0)));
        }),
        m3ArtworkFetcherProvider.overrideWithValue((uri) async {
          pictures++;
          return uri.toString() == (meta()['banner'] as Map)['url']
              ? banner
              : null;
        }),
        localDayProvider.overrideWith((ref) => ref.watch(_day)),
      ],
    );
    addTearDown(device.dispose);
    final controller = device.read(m3ConfigControllerProvider.notifier);
    M3ConfigState state() => device.read(m3ConfigControllerProvider);
    await controller.refresh();
    final first = state().generation;
    await controller.refresh();
    // The change of the corners came as a difference, and is the whole release.
    expect(asked[1].queryParameters['delta'], isNotNull);
    expect(asked, hasLength(2), reason: 'no complete release was needed');
    expect(state().generation, greaterThan(first));
    expect(
      M3CanonicalJson.encode(jsonDecode(state().envelopeJson!)),
      M3CanonicalJson.encode(jsonDecode(read('changed.json'))),
    );
    await controller.refresh();
    expect(state().runtime.campaigns, isEmpty);
    await controller.refresh();
    expect(state().runtime.campaigns.single.id, meta()['campaign']);
    final key = m3CampaignArtworkKey(
      (meta()['banner'] as Map)['sha256'] as String,
    );
    final limit = Stopwatch()..start();
    while (state().artwork[key] == null && limit.elapsedMilliseconds < 5000) {
      await Future<void>.delayed(const Duration(milliseconds: 10));
    }
    expect(state().artwork[key], banner, reason: 'the picture came ahead');
    expect(pictures, 1);
    expect(device.read(seasonViewProvider).campaign, isNull);
    return (store, cache);
  }

  test('an older build reads its own release and nothing of the season', () {
    final old = M3EnvelopeVerifier.verifyJson(
      read('twin.json'),
      keys: M3KeyRegistry.fromJson(read('public_keys.json')),
      context: const M3ClientContext(
        platform: 'android',
        channel: 'play',
        build: 6,
      ),
      maxGeneration: 0,
    );
    expect(old.payload['schemaVersion'], 1);
    expect(old.config.campaigns, isEmpty);
    expect(old.config.design.enabled, isTrue);
  }, skip: skip);

  testWidgets('Ramadan without a connection: before, during and after', (
    tester,
  ) async {
    final (store, cache) = (await tester.runAsync(receive))!;
    var tried = 0;
    await pumpMadarApp(
      tester,
      store: store,
      additionalOverrides: [
        m3ConfigCacheProvider.overrideWithValue(cache),
        m3PinnedKeysProvider.overrideWithValue(
          M3KeyRegistry.fromJson(read('public_keys.json')),
        ),
        m3ClientContextProvider.overrideWithValue(phone),
        m3ConfigFetcherProvider.overrideWithValue((_, _) async {
          tried++;
          throw const SocketException('offline');
        }),
        m3ArtworkFetcherProvider.overrideWithValue(
          (_) async => throw const SocketException('offline'),
        ),
        localDayProvider.overrideWith((ref) => ref.watch(_day)),
      ],
    );
    final container = ProviderScope.containerOf(
      tester.element(find.byType(HomeScreen)),
    );
    await tester.runAsync(
      () => container.read(m3ConfigControllerProvider.notifier).refresh(),
    );
    // What the phone kept, read back after the restart.
    final key = m3CampaignArtworkKey(
      (meta()['banner'] as Map)['sha256'] as String,
    );
    await tester.runAsync(() async {
      for (var i = 0; i < 200; i++) {
        if (container.read(m3ConfigControllerProvider).artwork[key] != null) {
          return;
        }
        await Future<void>.delayed(const Duration(milliseconds: 10));
      }
    });
    expect(container.read(m3ConfigControllerProvider).artwork[key], isNotNull);
    await tester.pumpAndSettle();
    expect(tried, greaterThan(0));
    Future<void> on(DateTime day) async {
      container.read(_day.notifier).to(day);
      await tester.pumpAndSettle();
      expect(tester.takeException(), isNull);
    }

    void ordinary() {
      final theme = Theme.of(tester.element(find.byType(HomeScreen)));
      expect(theme.colorScheme.primary, green);
      expect(find.byKey(const ValueKey('season-garland')), findsNothing);
      expect(find.text('Ramadan khatma'), findsNothing);
    }

    final home = tester.state(find.byType(HomeScreen));
    // The owner's tabs, in the owner's order and words.
    expect(find.text('My books'), findsOneWidget);
    double x(String label) => tester.getCenter(find.text(label).last).dx;
    expect(x('My books'), lessThan(x('Quran')), reason: 'Quran was moved last');
    ordinary();

    await on(DateTime(2027, 2, 8));
    expect(find.byKey(const ValueKey('season-garland')), findsOneWidget);
    expect(find.text('Ramadan khatma'), findsOneWidget);
    final pictures = tester
        .widgetList<Image>(find.byType(Image))
        .map((i) => i.image)
        .map((i) => i is ResizeImage ? i.imageProvider : i)
        .whereType<MemoryImage>()
        .map((i) => i.bytes);
    expect(
      pictures.any((b) => _same(b, File('$dir/banner').readAsBytesSync())),
      isTrue,
      reason: 'the picture the owner uploaded, from the phone itself',
    );

    // The last day, on another tab: the season ends around the reader.
    await on(DateTime(2027, 3, 8));
    expect(find.text('Ramadan khatma'), findsOneWidget);
    await tester.tap(find.byTooltip('My books').last);
    await tester.pumpAndSettle();
    final library = tester.state(find.byType(LibraryHubScreen));
    await on(DateTime(2027, 3, 12));
    expect(tester.state(find.byType(LibraryHubScreen)), same(library));
    expect(container.read(appRouterProvider).state.uri.path, AppRoutes.library);
    await tester.tap(find.byTooltip('Today').last);
    await tester.pumpAndSettle();
    expect(tester.state(find.byType(HomeScreen)), same(home));
    ordinary();
  }, skip: skip);
}

bool _same(Uint8List a, Uint8List b) =>
    a.length == b.length && base64Encode(a) == base64Encode(b);
