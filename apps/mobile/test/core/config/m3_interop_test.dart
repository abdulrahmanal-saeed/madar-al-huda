import 'dart:convert';
import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/config/m3_config.dart';
import 'package:madar_al_huda/core/config/m3_config_cache_stub.dart';
import 'package:madar_al_huda/core/config/m3_config_controller.dart';
import 'package:madar_al_huda/core/config/m3_crypto.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';

/// Real PHP publisher -> Dart verifier/activation -> higher-generation rollback.
/// Run through `hosting/tests/m3_interop_test.py`; skipped in plain unit runs.
void main() {
  final dirPath = Platform.environment['M3_INTEROP_DIR'];
  test(
    'PHP-signed envelopes verify, activate and roll back in Dart',
    () async {
      final dir = Directory(dirPath!);
      String read(String name) => File('${dir.path}/$name').readAsStringSync();
      expect(const bool.fromEnvironment('MADAR_F1_ENABLED'), isTrue);
      final keys = M3KeyRegistry.fromEnvironment();
      const client = M3ClientContext(
        platform: 'android',
        channel: 'play',
        build: 3,
      );
      final first = M3EnvelopeVerifier.verifyJson(
        read('envelope1.json'),
        keys: keys,
        context: client,
        maxGeneration: 0,
      );
      final second = M3EnvelopeVerifier.verifyJson(
        read('envelope2.json'),
        keys: keys,
        context: client,
        maxGeneration: first.config.generation,
      );
      final rollback = M3EnvelopeVerifier.verifyJson(
        read('rollback.json'),
        keys: keys,
        context: client,
        maxGeneration: second.config.generation,
      );
      expect(first.config.generation, 1);
      expect(second.config.generation, 2);
      expect(rollback.config.generation, 3);
      expect(second.config.home.sections.first.titleEn, 'Signed update');
      expect(rollback.config.home.sections.first.titleEn, 'Welcome');
      expect(first.config.features.flags, isEmpty);
      expect(rollback.config.features.flags, isEmpty);

      // Canonical serialization matches PHP exactly for the real payload and
      // for a mixed vector (empty object, Arabic, slash, integral double).
      expect(
        M3CanonicalJson.encode(first.payload),
        read('payload1_canonical.txt').trim(),
      );
      final vector = jsonDecode(read('canonical_vector.json'));
      expect(
        M3CanonicalJson.encode(vector),
        read('canonical_expected.txt').trim(),
      );

      // Real controller activation and higher-generation rollback against the
      // same cache/store the app uses.
      final store = InMemoryKeyValueStore();
      final cache = MemoryM3ConfigCache();
      final envelopes = [
        read('envelope1.json'),
        read('envelope2.json'),
        read('rollback.json'),
      ];
      var index = 0;
      final container = ProviderContainer(
        overrides: [
          keyValueStoreProvider.overrideWithValue(store),
          m3ConfigCacheProvider.overrideWithValue(cache),
          m3PinnedKeysProvider.overrideWithValue(keys),
          m3ClientContextProvider.overrideWithValue(client),
          m3ConfigEndpointProvider.overrideWithValue(
            Uri.parse(
              'https://quran.abdulrahmanalsaeed.com/admin/?feed=m3-config',
            ),
          ),
          m3ConfigFetcherProvider.overrideWithValue(
            (_, _) async => M3FetchResponse(
              status: 200,
              body: envelopes[index++],
              etag: '"php-$index"',
            ),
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
      addTearDown(container.dispose);
      final controller = container.read(m3ConfigControllerProvider.notifier);
      await controller.refresh();
      expect(container.read(m3ConfigControllerProvider).generation, 1);
      await controller.refresh();
      var state = container.read(m3ConfigControllerProvider);
      expect(state.generation, 2);
      expect(state.runtime.home.sections.first.titleEn, 'Signed update');
      expect(
        await cache.readActiveEnvelope(),
        envelopes[1],
        reason: 'PHP payload activates atomically on Dart',
      );
      await controller.refresh();
      state = container.read(m3ConfigControllerProvider);
      expect(state.generation, 3);
      expect(state.runtime.home.sections.first.titleEn, 'Welcome');
      expect(await cache.readPreviousEnvelope(), envelopes[1]);
      expect(await cache.readActiveEnvelope(), envelopes[2]);
      expect((state.envelopeJson ?? '').contains('"flags":{}'), isTrue);
      expect(store.getString(m3ConfigCacheKeys.active), envelopes[2]);

      // The same journey through PHP-made differences ends in the same
      // documents: one step at a time, and in one step over a missed release.
      for (final path in const [
        ['envelope1.json', 'delta12.json', 'delta23.json'],
        ['envelope1.json', 'delta13.json'],
      ]) {
        var requests = 0;
        final device = ProviderContainer(
          overrides: [
            keyValueStoreProvider.overrideWithValue(InMemoryKeyValueStore()),
            m3ConfigCacheProvider.overrideWithValue(MemoryM3ConfigCache()),
            m3PinnedKeysProvider.overrideWithValue(keys),
            m3ClientContextProvider.overrideWithValue(client),
            m3ConfigFetcherProvider.overrideWithValue((uri, _) async {
              expect(uri.queryParameters.containsKey('delta'), requests > 0);
              return M3FetchResponse(status: 200, body: read(path[requests++]));
            }),
          ],
        );
        addTearDown(device.dispose);
        final reader = device.read(m3ConfigControllerProvider.notifier);
        for (var i = 0; i < path.length; i++) {
          await reader.refresh();
        }
        expect(requests, path.length, reason: 'no complete release was needed');
        final held = device.read(m3ConfigControllerProvider);
        expect(held.generation, 3);
        expect(
          M3CanonicalJson.encode(jsonDecode(held.envelopeJson!)),
          M3CanonicalJson.encode(jsonDecode(read('rollback.json'))),
        );
      }
    },
    skip: dirPath == null
        ? 'Requires M3_INTEROP_DIR from hosting/tests/m3_interop_test.py'
        : false,
  );
}
