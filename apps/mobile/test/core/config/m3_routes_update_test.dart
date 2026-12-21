import 'dart:convert';

import 'package:crypto/crypto.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/app/app_router.dart';
import 'package:madar_al_huda/app/route_unavailable_screen.dart';
import 'package:madar_al_huda/core/config/m3_config_cache_stub.dart';
import 'package:madar_al_huda/core/config/m3_config_controller.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/adhkar/presentation/adhkar_screen.dart';
import 'package:madar_al_huda/features/home/presentation/listening_duas.dart';
import 'package:madar_al_huda/features/search/presentation/global_search_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';
import 'm3_test_fixture.dart';

void main() {
  final nowSeconds = DateTime.now().toUtc().millisecondsSinceEpoch ~/ 1000;

  testWidgets(
    'legacy Adhkar links redirect to canonical routes and real screens',
    (tester) async {
      await pumpMadarApp(tester, initialLocation: '/adhkar/morning');
      final morning = tester.widget<AdhkarScreen>(
        find.byType(AdhkarScreen).first,
      );
      expect(morning.destination, AdhkarDestination.morning);
      final container = ProviderScope.containerOf(
        tester.element(find.byType(MaterialApp)),
      );
      expect(
        container
            .read(appRouterProvider)
            .routeInformationProvider
            .value
            .uri
            .path,
        '/worship/adhkar/morning',
      );

      await pumpMadarApp(tester, initialLocation: '/adhkar/listen?dua=evening');
      expect(find.byType(ListeningDuasScreen), findsOneWidget);
      final listenContainer = ProviderScope.containerOf(
        tester.element(find.byType(MaterialApp)),
      );
      expect(
        listenContainer
            .read(appRouterProvider)
            .routeInformationProvider
            .value
            .uri
            .path,
        '/worship/adhkar/listen',
      );

      await pumpMadarApp(tester, initialLocation: '/worship/adhkar/quran-duas');
      final duas = tester.widget<AdhkarScreen>(find.byType(AdhkarScreen).first);
      expect(duas.destination, AdhkarDestination.quranDuas);
    },
  );

  testWidgets('canonical Adhkar sub-routes all resolve under the tab branch', (
    tester,
  ) async {
    await pumpMadarApp(tester, initialLocation: '/worship/adhkar/morning');
    expect(
      tester.widget<AdhkarScreen>(find.byType(AdhkarScreen).first).destination,
      AdhkarDestination.morning,
    );
    await pumpMadarApp(tester, initialLocation: '/worship/adhkar/listen');
    expect(find.byType(ListeningDuasScreen), findsOneWidget);
    await pumpMadarApp(tester, initialLocation: '/worship/adhkar/quran-duas');
    expect(
      tester.widget<AdhkarScreen>(find.byType(AdhkarScreen).first).destination,
      AdhkarDestination.quranDuas,
    );
    await pumpMadarApp(
      tester,
      initialLocation: '/worship/adhkar/group/evening',
    );
    final group = tester.widget<AdhkarScreen>(find.byType(AdhkarScreen).first);
    expect(group.destination, AdhkarDestination.group);
    expect(group.groupId, 'evening');
  });

  testWidgets('new signed config re-evaluates gates while inside a screen', (
    tester,
  ) async {
    final gen2 = jsonEncode(
      m3TestEnvelope(
        generation: 2,
        issuedAt: nowSeconds,
        features: m3TestFeatures(flags: const {'search': true}),
      ),
    );
    final store = InMemoryKeyValueStore({
      m3ConfigCacheKeys.active: gen2,
      m3ConfigCacheKeys.meta: jsonEncode({
        'generation': 2,
        'lastVerifiedAt': nowSeconds * 1000,
      }),
    });
    final gen3 = jsonEncode(
      m3TestEnvelope(
        generation: 3,
        issuedAt: nowSeconds,
        features: m3TestFeatures(flags: const {'search': false}),
      ),
    );
    final cache = MemoryM3ConfigCache();
    await cache.activate(
      envelopeJson: gen2,
      generation: 2,
      sha256: sha256.convert(utf8.encode(gen2)).toString(),
    );
    await pumpMadarApp(
      tester,
      store: store,
      additionalOverrides: [
        m3PinnedKeysProvider.overrideWithValue(m3TestRegistry),
        m3ClientContextProvider.overrideWithValue(m3TestClient),
        m3ConfigCacheProvider.overrideWithValue(cache),
        m3ConfigFetcherProvider.overrideWithValue(
          (_, _) async => M3FetchResponse(status: 200, body: gen3),
        ),
        m3RefreshPolicyProvider.overrideWithValue(
          const M3RefreshPolicy(
            autoRefresh: false,
            refreshInterval: Duration(minutes: 15),
            baseRetryDelay: Duration(seconds: 1),
            maxRetryDelay: Duration(seconds: 4),
          ),
        ),
      ],
    );
    final container = ProviderScope.containerOf(
      tester.element(find.byType(MaterialApp)),
    );
    // Go through the real appRouterProvider (with its config refresh bridge).
    container.read(appRouterProvider).go('/search');
    await tester.pumpAndSettle();
    expect(find.byType(GlobalSearchScreen), findsOneWidget);
    await container
        .read(m3ConfigControllerProvider.notifier)
        .refresh(
          now: DateTime.fromMillisecondsSinceEpoch(
            nowSeconds * 1000,
            isUtc: true,
          ),
        );
    await tester.pumpAndSettle();
    expect(find.byType(GlobalSearchScreen), findsNothing);
    expect(find.byType(RouteUnavailableScreen), findsOneWidget);
    expect(container.read(m3ConfigControllerProvider).generation, 3);
    expect(
      container.read(appRouterProvider).routeInformationProvider.value.uri.path,
      '/unavailable',
    );
  });

  testWidgets(
    'shared /app prefix resolves canonical routes and legacy aliases stay guarded',
    (tester) async {
      await pumpMadarApp(
        tester,
        initialLocation: '/app/worship/adhkar/morning',
      );
      expect(
        tester
            .widget<AdhkarScreen>(find.byType(AdhkarScreen).first)
            .destination,
        AdhkarDestination.morning,
      );
      await pumpMadarApp(tester, initialLocation: '/app/adhkar/quran-duas');
      expect(
        tester
            .widget<AdhkarScreen>(find.byType(AdhkarScreen).first)
            .destination,
        AdhkarDestination.quranDuas,
      );
    },
  );
}
