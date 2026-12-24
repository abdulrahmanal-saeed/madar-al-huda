import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:crypto/crypto.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/config/m3_config.dart';
import 'package:madar_al_huda/core/config/m3_config_cache_io.dart';
import 'package:madar_al_huda/core/config/m3_config_cache_stub.dart';
import 'package:madar_al_huda/core/config/m3_config_controller.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';

import 'm3_test_fixture.dart';

ProviderContainer makeContainer({
  required InMemoryKeyValueStore store,
  required MemoryM3ConfigCache cache,
  required Future<M3FetchResponse> Function(Uri uri, String? etag) fetcher,
  Future<Uint8List?> Function(Uri uri)? artworkFetcher,
}) {
  final container = ProviderContainer(
    overrides: [
      keyValueStoreProvider.overrideWithValue(store),
      m3ConfigCacheProvider.overrideWithValue(cache),
      m3PinnedKeysProvider.overrideWithValue(m3TestRegistry),
      m3ClientContextProvider.overrideWithValue(m3TestClient),
      m3ConfigEndpointProvider.overrideWithValue(
        Uri.parse('https://quran.abdulrahmanalsaeed.com/admin/?feed=m3-config'),
      ),
      m3PreviewEndpointProvider.overrideWithValue(
        Uri.parse(
          'https://quran.abdulrahmanalsaeed.com/admin/?feed=m3-preview',
        ),
      ),
      m3ConfigFetcherProvider.overrideWithValue(fetcher),
      if (artworkFetcher != null)
        m3ArtworkFetcherProvider.overrideWithValue(artworkFetcher),
    ],
  );
  addTearDown(container.dispose);
  return container;
}

void main() {
  final now = DateTime.now().toUtc();
  final nowSeconds = now.millisecondsSinceEpoch ~/ 1000;
  final nowForRefresh = now.add(const Duration(seconds: 1));

  test('R03 incomplete PNG must never enter cache', () async {
    final bytes = m3TruncatedPng();
    expect(
      await MemoryM3ConfigCache().cacheArtwork(
        'art:g1:logoLight',
        bytes,
        sha256.convert(bytes).toString(),
      ),
      isFalse,
    );
  });
  test(
    'memory cache is atomic on failed write and preserves previous generation',
    () async {
      final cache = MemoryM3ConfigCache();
      final env1 = jsonEncode(
        m3TestEnvelope(generation: 1, issuedAt: nowSeconds),
      );
      final env2 = jsonEncode(
        m3TestEnvelope(generation: 2, issuedAt: nowSeconds),
      );
      final sha1 = sha256.convert(utf8.encode(env1)).toString();
      final sha2 = sha256.convert(utf8.encode(env2)).toString();
      expect(
        (await cache.activate(
          envelopeJson: env1,
          generation: 1,
          sha256: sha1,
        )).ok,
        isTrue,
      );
      expect(
        (await cache.activate(
          envelopeJson: env2,
          generation: 2,
          sha256: sha2,
        )).ok,
        isTrue,
      );
      expect(await cache.readActiveEnvelope(), env2);
      expect(await cache.readPreviousEnvelope(), env1);

      final env3 = jsonEncode(
        m3TestEnvelope(generation: 3, issuedAt: nowSeconds),
      );
      final sha3 = sha256.convert(utf8.encode(env3)).toString();
      cache.failNextWrite = true;
      final failed = await cache.activate(
        envelopeJson: env3,
        generation: 3,
        sha256: sha3,
      );
      expect(failed.ok, isFalse);
      expect(failed.error, 'disk_full');
      expect(
        await cache.readActiveEnvelope(),
        env2,
        reason: 'LKG pointer stays on generation 2',
      );
      expect(await cache.readPreviousEnvelope(), env1);
    },
  );

  test('file cache uses atomic generation pointers and falls back after corruption', () async {
    final temp = Directory.systemTemp.createTempSync('madar-m3-cache-');
    addTearDown(() {
      if (temp.existsSync()) temp.deleteSync(recursive: true);
    });
    final cache = FileM3ConfigCache(() async => temp);
    final env1 = jsonEncode(
      m3TestEnvelope(generation: 1, issuedAt: nowSeconds),
    );
    final env2 = jsonEncode(
      m3TestEnvelope(generation: 2, issuedAt: nowSeconds),
    );
    final sha1 = sha256.convert(utf8.encode(env1)).toString();
    final sha2 = sha256.convert(utf8.encode(env2)).toString();
    expect(
      (await cache.activate(
        envelopeJson: env1,
        generation: 1,
        sha256: sha1,
      )).ok,
      isTrue,
    );
    expect(await cache.readActiveEnvelope(), env1);
    expect(
      (await cache.activate(
        envelopeJson: env2,
        generation: 2,
        sha256: sha2,
      )).ok,
      isTrue,
    );
    expect(await cache.readActiveEnvelope(), env2);
    expect(await cache.readPreviousEnvelope(), env1);

    // An interrupted write leaves the old pointer untouched.
    final staged = await cache.stage(
      envelopeJson: env2,
      generation: 2,
      sha256: sha2,
    );
    expect(staged.ok, isTrue);
    expect(await cache.readActiveEnvelope(), env2);

    // Damage the active generation file: reading falls back to previous.
    final activeFile = File('${temp.path}/m3-config/gen-2.json');
    expect(activeFile.existsSync(), isTrue);
    activeFile.writeAsStringSync('{"broken":true}');
    expect(await cache.readActiveEnvelope(), env1);

    // Damaged artwork is refused and never returned.
    final bytes = m3TestPng(width: 3, height: 2);
    final sha = sha256.convert(bytes).toString();
    const artworkKey = 'art:g2:logoLight';
    expect(await cache.cacheArtwork(artworkKey, bytes, sha), isTrue);
    final loaded = await cache.readArtwork(artworkKey, sha);
    expect(loaded, bytes);
    final artFiles = Directory('${temp.path}/m3-config/art')
        .listSync()
        .whereType<File>()
        .toList();
    expect(artFiles, hasLength(1));
    artFiles.first.writeAsBytesSync(const [1, 2, 3]);
    expect(await cache.readArtwork(artworkKey, sha), isNull);
    // A second generation has its own artwork key and never overwrites G2.
    expect(await cache.cacheArtwork('art:g3:logoLight', bytes, sha), isTrue);
    expect(await cache.readArtwork('art:g2:logoLight', sha), isNull);
    // Invalid signatures/dimensions are rejected before caching.
    expect(
      await cache.cacheArtwork(
        'art:g4:logoLight',
        m3TestPng(width: 5000, height: 5000),
        sha256.convert(m3TestPng(width: 5000, height: 5000)).toString(),
      ),
      isFalse,
    );

    // Recreate two valid generations then corrupt the active pointer: reads
    // fall back to the previous pointer and never pick up a staged file.
    final pngA = m3TestPng(width: 2, height: 2);
    final pngB = m3TestPng(width: 3, height: 3);
    final shaA = sha256.convert(pngA).toString();
    final shaB = sha256.convert(pngB).toString();
    expect(await cache.cacheArtwork('art:g20:logoLight', pngA, shaA), isTrue);
    expect(await cache.cacheArtwork('art:g21:logoLight', pngB, shaB), isTrue);
    expect(await cache.readArtwork('art:g20:logoLight', shaA), pngA);
    expect(await cache.readArtwork('art:g21:logoLight', shaB), pngB);
    final root = Directory('${temp.path}/m3-config');
    File('${root.path}/active.json').writeAsStringSync('{not-json');
    final afterPointerDamage =
        jsonDecode((await cache.readActiveEnvelope())!) as Map<String, Object?>;
    expect(
      (afterPointerDamage['payload']! as Map<String, Object?>)['generation'],
      1,
    );
    // Stage a newer file without swapping the pointer: old pointer still wins.
    final envStaged = jsonEncode(
      m3TestEnvelope(generation: 99, issuedAt: nowSeconds),
    );
    await cache.stage(
      envelopeJson: envStaged,
      generation: 99,
      sha256: sha256.convert(utf8.encode(envStaged)).toString(),
    );
    final afterStage =
        jsonDecode((await cache.readActiveEnvelope())!) as Map<String, Object?>;
    expect(
      (afterStage['payload']! as Map<String, Object?>)['generation'],
      isNot(99),
    );
    await cache.reset();
    expect(await cache.readActiveEnvelope(), isNull);
  });

  test('refresh verifies, persists atomically and rejects replay', () async {
    final store = InMemoryKeyValueStore();
    final cache = MemoryM3ConfigCache();
    final gen2 = jsonEncode(
      m3TestEnvelope(generation: 2, issuedAt: nowSeconds),
    );
    var response = M3FetchResponse(status: 200, body: gen2, etag: '"e2"');
    final container = makeContainer(
      store: store,
      cache: cache,
      fetcher: (uri, etag) async {
        expect(uri.queryParameters['channel'], 'play');
        expect(uri.queryParameters['platform'], 'android');
        expect(uri.queryParameters['renderer'], 'flutter');
        expect(uri.queryParameters['build'], '3');
        expect(uri.queryParameters['schema'], '3');
        return response;
      },
    );
    final controller = container.read(m3ConfigControllerProvider.notifier);
    expect(container.read(m3ConfigRuntimeForTest), M3RuntimeConfig.bundled);
    await controller.refresh(now: now);
    var state = container.read(m3ConfigControllerProvider);
    expect(state.source, M3ConfigSource.remote);
    expect(state.generation, 2);
    expect(state.runtime.preview, isFalse);
    expect(store.getString(m3ConfigCacheKeys.active), gen2);
    expect(
      store.getString(m3ConfigCacheKeys.installId),
      matches(RegExp(r'^[a-f0-9]{32}$')),
    );
    expect(await cache.readActiveEnvelope(), gen2);

    // An identical, verified response is a no-op. Different bytes still fail.
    response = M3FetchResponse(status: 200, body: gen2, etag: '"e2"');
    await controller.refresh(now: nowForRefresh);
    state = container.read(m3ConfigControllerProvider);
    expect(state.generation, 2);
    expect(state.rejectedReason, isNull);
    expect(await cache.readActiveEnvelope(), gen2);

    // A valid higher generation replaces the pointer.
    final gen3 = jsonEncode(
      m3TestEnvelope(generation: 3, issuedAt: nowSeconds),
    );
    response = M3FetchResponse(status: 200, body: gen3, etag: '"e3"');
    await controller.refresh(now: nowForRefresh);
    state = container.read(m3ConfigControllerProvider);
    expect(state.generation, 3);
    expect(state.rejectedReason, isNull);
    expect(store.getString(m3ConfigCacheKeys.previous), gen2);
    expect(await cache.readPreviousEnvelope(), gen2);
    expect(await cache.readActiveEnvelope(), gen3);

    // 304 confirms freshness without changing generation.
    response = const M3FetchResponse(status: 304, etag: '"e3"');
    await controller.refresh(
      now: nowForRefresh.add(const Duration(minutes: 1)),
    );
    expect(container.read(m3ConfigControllerProvider).generation, 3);
    expect(
      container.read(m3ConfigControllerProvider).lastVerifiedAt,
      nowForRefresh.add(const Duration(minutes: 1)),
    );
  });

  test(
    'invalid signature, disk-full failure and rollout cohort keep LKG',
    () async {
      final store = InMemoryKeyValueStore();
      final cache = MemoryM3ConfigCache();
      final gen2 = jsonEncode(
        m3TestEnvelope(generation: 2, issuedAt: nowSeconds),
      );
      var response = M3FetchResponse(status: 200, body: gen2);
      final container = makeContainer(
        store: store,
        cache: cache,
        fetcher: (_, _) async => response,
      );
      final controller = container.read(m3ConfigControllerProvider.notifier);
      await controller.refresh(now: now);
      expect(container.read(m3ConfigControllerProvider).generation, 2);

      // Tampered signature rejected; local LKG stays.
      final bad = m3TestEnvelope(generation: 3, issuedAt: nowSeconds);
      final badManifest = Map<String, Object?>.from(bad['manifest']! as Map)
        ..['generation'] = 4;
      bad['manifest'] = badManifest;
      response = M3FetchResponse(status: 200, body: jsonEncode(bad));
      await controller.refresh(now: nowForRefresh);
      var state = container.read(m3ConfigControllerProvider);
      expect(state.generation, 2);
      expect(state.rejectedReason, 'invalid_config:M3SignatureException');
      expect(await cache.readActiveEnvelope(), gen2);

      // Disk-full: generation 3 fails to persist; pointer remains generation 2.
      expect(container.read(m3ConfigControllerProvider).generation, 2);
      cache.failNextWrite = true;
      response = M3FetchResponse(
        status: 200,
        body: jsonEncode(m3TestEnvelope(generation: 3, issuedAt: nowSeconds)),
      );
      await controller.refresh(now: nowForRefresh);
      state = container.read(m3ConfigControllerProvider);
      expect(state.generation, 2);
      expect(state.rejectedReason, 'storage_disk_full');
      expect(await cache.readActiveEnvelope(), gen2);
      expect(store.getString(m3ConfigCacheKeys.active), gen2);

      // Invalid envelope content (unavailable route) fails verification safely.
      response = M3FetchResponse(
        status: 200,
        body: jsonEncode(
          m3TestEnvelope(
            generation: 3,
            issuedAt: nowSeconds,
            home: m3TestHome(
              enabled: true,
              shortcuts: [short('bad', 'Bad', 'https://evil.example')],
            ),
          ),
        ),
      );
      await controller.refresh(now: nowForRefresh);
      state = container.read(m3ConfigControllerProvider);
      expect(state.generation, 2);
      expect(state.rejectedReason, contains('invalid_config'));

      // Zero-percent rollout never applies, even when correctly signed.
      response = M3FetchResponse(
        status: 200,
        body: jsonEncode(
          m3TestEnvelope(
            generation: 4,
            issuedAt: nowSeconds,
            rollout: const {'campaign': 'pilot-zero', 'percent': 0},
          ),
        ),
      );
      await controller.refresh(now: nowForRefresh);
      state = container.read(m3ConfigControllerProvider);
      expect(state.generation, 2);
      expect(state.rejectedReason, 'rollout_cohort');
      expect(container.read(m3ConfigControllerProvider).runtime.generation, 2);

      // Reset returns to bundled defaults and clears persisted keys.
      await controller.resetLocal();
      state = container.read(m3ConfigControllerProvider);
      expect(state.source, M3ConfigSource.bundled);
      expect(state.runtime.generation, 0);
      expect(store.getString(m3ConfigCacheKeys.active), isNull);
      expect(store.getString(m3ConfigCacheKeys.previous), isNull);
      expect(await cache.readActiveEnvelope(), isNull);
    },
  );

  test(
    'cached startup restores synchronously and preview stays isolated',
    () async {
      final store = InMemoryKeyValueStore();
      final cache = MemoryM3ConfigCache();
      final gen2 = jsonEncode(
        m3TestEnvelope(generation: 2, issuedAt: nowSeconds),
      );
      await store.setString(m3ConfigCacheKeys.active, gen2);
      await store.setString(
        m3ConfigCacheKeys.meta,
        jsonEncode({'generation': 2, 'lastVerifiedAt': nowSeconds * 1000}),
      );
      final container = makeContainer(
        store: store,
        cache: cache,
        fetcher: (_, _) async => const M3FetchResponse(status: 0),
      );
      final state = container.read(m3ConfigControllerProvider);
      expect(state.source, M3ConfigSource.cache);
      expect(state.generation, 2);
      expect(
        state.lastVerifiedAt,
        DateTime.fromMillisecondsSinceEpoch(nowSeconds * 1000, isUtc: true),
      );

      final previewEnvelope = m3TestEnvelope(
        preview: true,
        issuedAt: nowSeconds,
        expiresAt: nowSeconds + 900,
      );
      var previewStatus = 200;
      final previewContainer = makeContainer(
        store: store,
        cache: cache,
        fetcher: (uri, etag) async {
          expect(uri.queryParameters['feed'], 'm3-preview');
          expect(uri.queryParameters['token'], 'a' * 48);
          return M3FetchResponse(
            status: previewStatus,
            body: jsonEncode(previewEnvelope),
          );
        },
      );
      final controller = previewContainer.read(
        m3ConfigControllerProvider.notifier,
      );
      await controller.loadPreview('a' * 48, now: now);
      final previewState = previewContainer.read(m3ConfigControllerProvider);
      expect(previewState.source, M3ConfigSource.preview);
      expect(previewState.runtime.preview, isTrue);
      expect(previewState.runtime.generation, 0);
      expect(
        store.getString(m3ConfigCacheKeys.active),
        gen2,
        reason: 'preview never overwrites published cache',
      );
      expect(
        await cache.readActiveEnvelope(),
        isNull,
        reason: 'preview never writes generation cache',
      );

      previewStatus = 403;
      await controller.loadPreview('a' * 48, now: now);
      final denied = previewContainer.read(m3ConfigControllerProvider);
      expect(denied.source, M3ConfigSource.bundled);
      expect(denied.rejectedReason, 'preview_denied');
      expect(denied.runtime.preview, isFalse);
    },
  );

  test(
    'remote artwork is hash checked and cached; bad bytes fall back',
    () async {
      final store = InMemoryKeyValueStore();
      final cache = MemoryM3ConfigCache();
      final bytes = m3TestPng(width: 4, height: 4);
      final sha = sha256.convert(bytes).toString();
      final artwork = Map<String, Object?>.from(m3TestArtwork);
      artwork['logoLight'] = {
        'kind': 'https',
        'url': 'https://quran.abdulrahmanalsaeed.com/madar-web/logo-test.png',
        'sha256': sha,
      };
      var returned = bytes;
      final container = makeContainer(
        store: store,
        cache: cache,
        fetcher: (_, _) async => M3FetchResponse(
          status: 200,
          body: jsonEncode(
            m3TestEnvelope(
              generation: 2,
              issuedAt: nowSeconds,
              artwork: artwork,
            ),
          ),
        ),
        artworkFetcher: (_) async => returned,
      );
      final controller = container.read(m3ConfigControllerProvider.notifier);
      await controller.refresh(now: now);
      await _waitForLogo(container);
      final state = container.read(m3ConfigControllerProvider);
      expect(state.runtime.design.artwork.ref('logoLight').isRemote, isTrue);
      expect(state.artwork['logoLight'], bytes);
      const artworkKey = 'art:g2:logoLight';
      expect(await cache.readArtwork(artworkKey, sha), bytes);

      // A subsequent bad remote body is ignored; existing cached bytes remain.
      returned = Uint8List.fromList(const [9, 9, 9]);
      final container2 = makeContainer(
        store: InMemoryKeyValueStore(),
        cache: MemoryM3ConfigCache(),
        fetcher: (_, _) async => M3FetchResponse(
          status: 200,
          body: jsonEncode(
            m3TestEnvelope(
              generation: 2,
              issuedAt: nowSeconds,
              artwork: artwork,
            ),
          ),
        ),
        artworkFetcher: (_) async => returned,
      );
      await container2
          .read(m3ConfigControllerProvider.notifier)
          .refresh(now: now);
      await Future<void>.delayed(const Duration(milliseconds: 20));
      final state2 = container2.read(m3ConfigControllerProvider);
      expect(state2.artwork['logoLight'], isNull);
    },
  );

  test(
    'lazy install id keeps bundled startup preference storage untouched',
    () async {
      final store = InMemoryKeyValueStore();
      final cache = MemoryM3ConfigCache();
      final container = makeContainer(
        store: store,
        cache: cache,
        fetcher: (_, _) async => const M3FetchResponse(status: 0),
      );
      final state = container.read(m3ConfigControllerProvider);
      expect(state.source, M3ConfigSource.bundled);
      expect(store.values, isEmpty);
    },
  );

  _m3R02ControllerTests();
}

/// Reads the controller runtime through the public runtime provider.
final m3ConfigRuntimeForTest = Provider<M3RuntimeConfig>(
  (ref) => ref.watch(m3ConfigControllerProvider).runtime,
);

class _ManualTimer implements Timer {
  bool _active = true;

  @override
  bool get isActive => _active;

  @override
  int get tick => 0;

  @override
  void cancel() => _active = false;
}

class _ManualScheduler {
  final entries = <(Duration, void Function())>[];
  Timer call(Duration delay, void Function() run) {
    entries.add((delay, run));
    return _ManualTimer();
  }

  int get length => entries.length;
  Duration get lastDelay => entries.last.$1;
  void fireLast() => entries.last.$2();
}

M3RefreshPolicy _testAutoPolicy({
  Duration base = const Duration(seconds: 1),
  Duration max = const Duration(seconds: 4),
  Duration interval = const Duration(minutes: 15),
}) => M3RefreshPolicy(
  autoRefresh: true,
  refreshInterval: interval,
  baseRetryDelay: base,
  maxRetryDelay: max,
);

ProviderContainer _makeAutoContainer({
  required InMemoryKeyValueStore store,
  required MemoryM3ConfigCache cache,
  required Future<M3FetchResponse> Function(Uri uri, String? etag) fetcher,
  required M3RefreshPolicy policy,
  required _ManualScheduler scheduler,
  Future<Uint8List?> Function(Uri uri)? artworkFetcher,
}) {
  final container = ProviderContainer(
    overrides: [
      keyValueStoreProvider.overrideWithValue(store),
      m3ConfigCacheProvider.overrideWithValue(cache),
      m3PinnedKeysProvider.overrideWithValue(m3TestRegistry),
      m3ClientContextProvider.overrideWithValue(m3TestClient),
      m3ConfigEndpointProvider.overrideWithValue(
        Uri.parse('https://quran.abdulrahmanalsaeed.com/admin/?feed=m3-config'),
      ),
      m3PreviewEndpointProvider.overrideWithValue(
        Uri.parse(
          'https://quran.abdulrahmanalsaeed.com/admin/?feed=m3-preview',
        ),
      ),
      m3ConfigFetcherProvider.overrideWithValue(fetcher),
      m3RefreshPolicyProvider.overrideWithValue(policy),
      m3RetrySchedulerProvider.overrideWithValue(scheduler.call),
      if (artworkFetcher != null)
        m3ArtworkFetcherProvider.overrideWithValue(artworkFetcher),
    ],
  );
  addTearDown(container.dispose);
  return container;
}

Future<void> _waitForLogo(ProviderContainer container) async {
  final limit = Stopwatch()..start();
  while (container.read(m3ConfigControllerProvider).artwork['logoLight'] ==
          null &&
      limit.elapsed < const Duration(seconds: 5)) {
    await Future<void>.delayed(const Duration(milliseconds: 10));
  }
}

Future<void> _settle() async {
  for (var i = 0; i < 8; i++) {
    await Future<void>.delayed(Duration.zero);
  }
}

void _m3R02ControllerTests() {
  final now = DateTime.now().toUtc();
  final nowSeconds = now.millisecondsSinceEpoch ~/ 1000;

  Future<(InMemoryKeyValueStore, MemoryM3ConfigCache)> seedCache() async {
    final store = InMemoryKeyValueStore();
    final cache = MemoryM3ConfigCache();
    final gen2 = jsonEncode(
      m3TestEnvelope(generation: 2, issuedAt: nowSeconds),
    );
    await store.setString(m3ConfigCacheKeys.active, gen2);
    await store.setString(
      m3ConfigCacheKeys.meta,
      jsonEncode({'generation': 2, 'lastVerifiedAt': nowSeconds * 1000}),
    );
    final activated = await cache.activate(
      envelopeJson: gen2,
      generation: 2,
      sha256: sha256.convert(utf8.encode(gen2)).toString(),
    );
    if (!activated.ok) throw StateError('seed cache activation failed');
    return (store, cache);
  }

  test('R03 remote Home card has independent validated artwork', () async {
    final png = m3TestPng(width: 3, height: 2);
    final home = m3TestHome(
      enabled: true,
      cards: [
        {
          'id': 'featured',
          'slot': 'featured',
          'title': {'ar': 'بطاقة', 'en': 'Card'},
          'body': {'ar': '', 'en': ''},
          'asset': {
            'kind': 'https',
            'url': 'https://quran.abdulrahmanalsaeed.com/madar-web/card.png',
            'sha256': sha256.convert(png).toString(),
          },
          'route': '/home',
          'visible': true,
          'expiresAt': null,
        },
      ],
    );
    final body = jsonEncode(
      m3TestEnvelope(generation: 2, issuedAt: nowSeconds, home: home),
    );
    final container = makeContainer(
      store: InMemoryKeyValueStore(),
      cache: MemoryM3ConfigCache(),
      fetcher: (_, _) async => M3FetchResponse(status: 200, body: body),
      artworkFetcher: (_) async => png,
    );
    await container.read(m3ConfigControllerProvider.notifier).refresh(now: now);
    final limit = Stopwatch()..start();
    while (container.read(m3ConfigControllerProvider).artwork['card0'] ==
            null &&
        limit.elapsed < const Duration(seconds: 5)) {
      await Future<void>.delayed(const Duration(milliseconds: 10));
    }
    final art = container.read(m3ConfigControllerProvider).artwork;
    expect(art['card0'], png);
    expect(art['logoLight'], isNull);
  });

  test(
    'R03 unchanged 200 after restart restores validator and rejects conflicts',
    () async {
      final (store, cache) = await seedCache();
      final raw = store.getString(m3ConfigCacheKeys.active)!;
      var body = raw;
      final tags = <String?>[];
      final scheduler = _ManualScheduler();
      ProviderContainer client() => _makeAutoContainer(
        store: store,
        cache: cache,
        policy: _testAutoPolicy(),
        scheduler: scheduler,
        fetcher: (_, tag) async {
          tags.add(tag);
          return M3FetchResponse(
            status: tag == null ? 200 : 304,
            body: body,
            etag: '"g2"',
          );
        },
      );
      final first = client();
      expect(first.read(m3ConfigControllerProvider).generation, 2);
      final writes = cache.writes;
      scheduler.fireLast();
      await _settle();
      expect(first.read(m3ConfigControllerProvider).rejectedReason, isNull);
      expect(scheduler.lastDelay, const Duration(minutes: 15));
      final second = client();
      expect(second.read(m3ConfigControllerProvider).generation, 2);
      scheduler.fireLast();
      await _settle();
      expect(tags, [null, '"g2"']);
      expect(cache.writes, writes);
      expect(second.read(m3ConfigControllerProvider).rejectedReason, isNull);
      await store.remove(m3ConfigCacheKeys.meta);
      body = jsonEncode(
        m3TestEnvelope(generation: 2, issuedAt: nowSeconds - 5),
      );
      final conflict = client();
      conflict.read(m3ConfigControllerProvider);
      scheduler.fireLast();
      await _settle();
      expect(
        conflict.read(m3ConfigControllerProvider).rejectedReason,
        contains('invalid_config'),
      );
      expect(await cache.readActiveEnvelope(), raw);
    },
  );

  test('R03 reset invalidates pending refresh', () async {
    final (store, cache) = await seedCache();
    final pending = Completer<M3FetchResponse>();
    final c = _makeAutoContainer(
      store: store,
      cache: cache,
      policy: _testAutoPolicy(),
      scheduler: _ManualScheduler(),
      fetcher: (_, _) => pending.future,
    );
    final controller = c.read(m3ConfigControllerProvider.notifier);
    final run = controller.refresh();
    await controller.resetLocal();
    pending.complete(
      M3FetchResponse(
        status: 200,
        body: jsonEncode(m3TestEnvelope(generation: 3, issuedAt: nowSeconds)),
      ),
    );
    await run;
    expect(c.read(m3ConfigControllerProvider).generation, 0);
    expect(await cache.readActiveEnvelope(), isNull);
  });

  test('R03 interrupted preferences recover newer disk commit', () async {
    final (store, cache) = await seedCache();
    final body = jsonEncode(
      m3TestEnvelope(generation: 3, issuedAt: nowSeconds),
    );
    await cache.activate(
      envelopeJson: body,
      generation: 3,
      sha256: sha256.convert(utf8.encode(body)).toString(),
    );
    final c = _makeAutoContainer(
      store: store,
      cache: cache,
      policy: _testAutoPolicy(),
      scheduler: _ManualScheduler(),
      fetcher: (_, _) async => const M3FetchResponse(status: 503),
    );
    expect(c.read(m3ConfigControllerProvider).generation, 2);
    await _settle();
    expect(c.read(m3ConfigControllerProvider).generation, 3);
  });

  test(
    'R03 corrupt mirror ignores unsolicited 304 and coalesces resumes',
    () async {
      final store = InMemoryKeyValueStore();
      await store.setString(m3ConfigCacheKeys.active, 'broken');
      await store.setString(
        m3ConfigCacheKeys.meta,
        '{"generation":1,"etag":"old"}',
      );
      var calls = 0;
      final c = _makeAutoContainer(
        store: store,
        cache: MemoryM3ConfigCache(),
        policy: _testAutoPolicy(),
        scheduler: _ManualScheduler(),
        fetcher: (_, tag) async {
          calls++;
          expect(tag, isNull);
          return const M3FetchResponse(status: 304);
        },
      );
      final controller = c.read(m3ConfigControllerProvider.notifier);
      await controller.onAppResumed(now: now);
      await controller.onAppResumed(now: now.add(const Duration(seconds: 1)));
      expect(calls, 1);
      expect(c.read(m3ConfigControllerProvider).lastVerifiedAt, isNull);
      expect(c.read(m3ConfigControllerProvider).generation, 0);
    },
  );

  test(
    'auto refresh still runs when a synchronous cached config exists',
    () async {
      final (store, cache) = await seedCache();
      final scheduler = _ManualScheduler();
      var fetches = 0;
      final gen3 = jsonEncode(
        m3TestEnvelope(generation: 3, issuedAt: nowSeconds),
      );
      final container = _makeAutoContainer(
        store: store,
        cache: cache,
        policy: _testAutoPolicy(),
        scheduler: scheduler,
        fetcher: (_, _) async {
          fetches++;
          return M3FetchResponse(status: 200, body: gen3, etag: '"g3"');
        },
      );
      final state = container.read(m3ConfigControllerProvider);
      expect(state.source, M3ConfigSource.cache);
      expect(state.generation, 2);
      expect(scheduler.length, 1);
      expect(scheduler.lastDelay, Duration.zero);
      scheduler.fireLast();
      await _settle();
      expect(fetches, 1);
      final refreshed = container.read(m3ConfigControllerProvider);
      expect(refreshed.source, M3ConfigSource.remote);
      expect(refreshed.generation, 3);
      expect(scheduler.lastDelay, const Duration(minutes: 15));
    },
  );

  test(
    'auto refresh deduplicates concurrent refresh and lifecycle resume',
    () async {
      final (store, cache) = await seedCache();
      final scheduler = _ManualScheduler();
      var fetches = 0;
      final pending = Completer<M3FetchResponse>();
      final gen3 = jsonEncode(
        m3TestEnvelope(generation: 3, issuedAt: nowSeconds),
      );
      final container = _makeAutoContainer(
        store: store,
        cache: cache,
        policy: _testAutoPolicy(),
        scheduler: scheduler,
        fetcher: (_, _) async {
          fetches++;
          return pending.future;
        },
      );
      expect(container.read(m3ConfigControllerProvider).generation, 2);
      final controller = container.read(m3ConfigControllerProvider.notifier);
      scheduler.fireLast();
      await _settle();
      expect(fetches, 1);
      expect(container.read(m3ConfigControllerProvider).busy, isTrue);
      // Concurrent manual refresh and lifecycle resume do not issue a second request.
      unawaited(controller.refresh(now: now));
      final resumed = controller.onAppResumed(now: now);
      await _settle();
      expect(fetches, 1);
      pending.complete(M3FetchResponse(status: 200, body: gen3, etag: '"e3"'));
      await resumed;
      await _settle();
      expect(container.read(m3ConfigControllerProvider).generation, 3);
      expect(container.read(m3ConfigControllerProvider).busy, isFalse);
    },
  );

  test(
    'failed background refresh keeps LKG and backs off exponentially up to cap',
    () async {
      final (store, cache) = await seedCache();
      final scheduler = _ManualScheduler();
      final container = _makeAutoContainer(
        store: store,
        cache: cache,
        policy: _testAutoPolicy(),
        scheduler: scheduler,
        fetcher: (_, _) async => const M3FetchResponse(status: 0),
      );
      expect(container.read(m3ConfigControllerProvider).generation, 2);
      const expected = [
        Duration(seconds: 1),
        Duration(seconds: 2),
        Duration(seconds: 4),
        Duration(seconds: 4),
      ];
      for (final delay in expected) {
        scheduler.fireLast();
        await _settle();
        final state = container.read(m3ConfigControllerProvider);
        expect(state.generation, 2, reason: 'LKG stays active offline');
        expect(state.runtime.generation, 2);
        expect(scheduler.lastDelay, delay);
      }
    },
  );

  test(
    'resume refreshes cached config, recovers success and cancels retry timer',
    () async {
      final (store, cache) = await seedCache();
      final scheduler = _ManualScheduler();
      var respond = false;
      final gen3 = jsonEncode(
        m3TestEnvelope(generation: 3, issuedAt: nowSeconds),
      );
      final container = _makeAutoContainer(
        store: store,
        cache: cache,
        policy: _testAutoPolicy(),
        scheduler: scheduler,
        fetcher: (_, _) async => respond
            ? M3FetchResponse(status: 200, body: gen3, etag: '"g3"')
            : const M3FetchResponse(status: 0),
      );
      expect(
        container.read(m3ConfigControllerProvider).source,
        M3ConfigSource.cache,
      );
      scheduler.fireLast();
      await _settle();
      expect(scheduler.lastDelay, const Duration(seconds: 1));
      respond = true;
      final controller = container.read(m3ConfigControllerProvider.notifier);
      await controller.onAppResumed(now: now);
      expect(container.read(m3ConfigControllerProvider).generation, 3);
      expect(scheduler.lastDelay, const Duration(minutes: 15));
    },
  );

  test(
    'preview and disabled auto-refresh never schedule or refresh on resume',
    () async {
      final (store, cache) = await seedCache();
      final scheduler = _ManualScheduler();
      var fetches = 0;
      final gen2 = jsonEncode(
        m3TestEnvelope(generation: 2, issuedAt: nowSeconds),
      );
      final disabled = _makeAutoContainer(
        store: store,
        cache: cache,
        policy: const M3RefreshPolicy(
          autoRefresh: false,
          refreshInterval: Duration(minutes: 15),
          baseRetryDelay: Duration(seconds: 1),
          maxRetryDelay: Duration(seconds: 4),
        ),
        scheduler: scheduler,
        fetcher: (_, _) async {
          fetches++;
          return M3FetchResponse(status: 200, body: gen2);
        },
      );
      expect(
        disabled.read(m3ConfigControllerProvider).source,
        M3ConfigSource.cache,
      );
      expect(scheduler.length, 0);
      await disabled
          .read(m3ConfigControllerProvider.notifier)
          .onAppResumed(now: now);
      expect(fetches, 0);
      expect(disabled.read(m3ConfigControllerProvider).generation, 2);

      // Preview path is memory-only: resume/refresh do nothing and resetLocal
      // leaves the published cache/preferences untouched.
      final previewEnvelope = m3TestEnvelope(
        preview: true,
        issuedAt: nowSeconds,
        expiresAt: nowSeconds + 900,
      );
      final previewContainer = _makeAutoContainer(
        store: store,
        cache: cache,
        policy: _testAutoPolicy(),
        scheduler: scheduler,
        fetcher: (uri, etag) async {
          fetches++;
          if (uri.queryParameters['feed'] == 'm3-preview') {
            return M3FetchResponse(
              status: 200,
              body: jsonEncode(previewEnvelope),
            );
          }
          return const M3FetchResponse(status: 0);
        },
      );
      final controller = previewContainer.read(
        m3ConfigControllerProvider.notifier,
      );
      await controller.loadPreview('a' * 48, now: now);
      expect(
        previewContainer.read(m3ConfigControllerProvider).source,
        M3ConfigSource.preview,
      );
      await controller.onAppResumed(now: now);
      await controller.refresh(now: now);
      expect(fetches, 1, reason: 'only the explicit preview fetch ran');
      await controller.resetLocal();
      expect(
        previewContainer.read(m3ConfigControllerProvider).source,
        M3ConfigSource.bundled,
      );
      expect(store.getString(m3ConfigCacheKeys.active), gen2);
      expect(await cache.readActiveEnvelope(), gen2);
    },
  );

  test('preview remote artwork stays in memory and never writes the published cache', () async {
    final (store, cache) = await seedCache();
    final scheduler = _ManualScheduler();
    final png = m3TestPng(width: 5, height: 4);
    final sha = sha256.convert(png).toString();
    final artwork = Map<String, Object?>.from(m3TestArtwork);
    artwork['logoLight'] = {
      'kind': 'https',
      'url': 'https://quran.abdulrahmanalsaeed.com/madar-web/preview-logo.png',
      'sha256': sha,
    };
    var previewFetches = 0;
    final envelope = m3TestEnvelope(
      preview: true,
      issuedAt: nowSeconds,
      expiresAt: nowSeconds + 900,
      artwork: artwork,
    );
    final container = _makeAutoContainer(
      store: store,
      cache: cache,
      policy: _testAutoPolicy(),
      scheduler: scheduler,
      fetcher: (uri, _) async {
        previewFetches++;
        return M3FetchResponse(status: 200, body: jsonEncode(envelope));
      },
      artworkFetcher: (uri) async => png,
    );
    final controller = container.read(m3ConfigControllerProvider.notifier);
    await controller.loadPreview('b' * 48, now: now);
    await _waitForLogo(container);
    final state = container.read(m3ConfigControllerProvider);
    expect(previewFetches, 1);
    expect(state.source, M3ConfigSource.preview);
    expect(state.artwork['logoLight'], png);
    expect(await cache.readArtwork('art:g0:logoLight', sha), isNull);
    expect(await cache.readArtwork('art:g2:logoLight', sha), isNull);
    expect(await cache.readArtwork('art:logoLight', sha), isNull);
  });

  test('missing optional remote artwork keeps activation and resume fills cache', () async {
    final (store, cache) = await seedCache();
    final scheduler = _ManualScheduler();
    final oldPng = m3TestPng(width: 2, height: 2);
    final newPng = m3TestPng(width: 6, height: 5);
    final oldSha = sha256.convert(oldPng).toString();
    final newSha = sha256.convert(newPng).toString();
    final oldArtwork = Map<String, Object?>.from(m3TestArtwork);
    oldArtwork['logoLight'] = {
      'kind': 'https',
      'url': 'https://quran.abdulrahmanalsaeed.com/madar-web/old.png',
      'sha256': oldSha,
    };
    final oldEnvelope = jsonEncode(
      m3TestEnvelope(generation: 2, issuedAt: nowSeconds, artwork: oldArtwork),
    );
    await store.setString(m3ConfigCacheKeys.active, oldEnvelope);
    await cache.reset();
    await cache.activate(
      envelopeJson: oldEnvelope,
      generation: 2,
      sha256: sha256.convert(utf8.encode(oldEnvelope)).toString(),
    );
    await cache.cacheArtwork('art:g2:logoLight', oldPng, oldSha);

    final newArtwork = Map<String, Object?>.from(m3TestArtwork);
    newArtwork['logoLight'] = {
      'kind': 'https',
      'url': 'https://quran.abdulrahmanalsaeed.com/madar-web/new.png',
      'sha256': newSha,
    };
    final newEnvelope = jsonEncode(
      m3TestEnvelope(generation: 3, issuedAt: nowSeconds, artwork: newArtwork),
    );
    var artworkAvailable = false;
    var serveNewConfig = true;
    final container = _makeAutoContainer(
      store: store,
      cache: cache,
      policy: _testAutoPolicy(),
      scheduler: scheduler,
      fetcher: (uri, etag) async => serveNewConfig
          ? M3FetchResponse(status: 200, body: newEnvelope, etag: '"g3"')
          : const M3FetchResponse(status: 304),
      artworkFetcher: (uri) async => artworkAvailable ? newPng : null,
    );
    expect(
      container.read(m3ConfigControllerProvider).source,
      M3ConfigSource.cache,
    );
    scheduler.fireLast();
    await _settle();
    var state = container.read(m3ConfigControllerProvider);
    // Decoration is optional: missing bytes never block signed config activation.
    expect(state.source, M3ConfigSource.remote);
    expect(state.generation, 3);
    expect(state.artwork['logoLight'], isNull);
    // The previous generation's artwork cache remains intact (LKG / rollback).
    expect(await cache.readArtwork('art:g2:logoLight', oldSha), oldPng);
    expect(await cache.readArtwork('art:g3:logoLight', newSha), isNull);

    // Resume when the asset becomes reachable fills the missing asset (304
    // keeps the config and retries the incomplete decoration).
    artworkAvailable = true;
    serveNewConfig = false;
    await container
        .read(m3ConfigControllerProvider.notifier)
        .onAppResumed(now: now);
    await _waitForLogo(container);
    state = container.read(m3ConfigControllerProvider);
    expect(state.generation, 3);
    expect(state.artwork['logoLight'], newPng);
    expect(await cache.readArtwork('art:g3:logoLight', newSha), newPng);
    expect(await cache.readArtwork('art:g2:logoLight', oldSha), oldPng);
  });

  test('memory cache rejects failed artwork replacement without touching old bytes', () async {
    final cache = MemoryM3ConfigCache();
    final png = m3TestPng(width: 2, height: 1);
    final sha = sha256.convert(png).toString();
    expect(await cache.cacheArtwork('art:g2:logoLight', png, sha), isTrue);
    final replacement = m3TestPng(width: 3, height: 1);
    final replacementSha = sha256.convert(replacement).toString();
    cache.failNextWrite = true;
    expect(
      await cache.cacheArtwork('art:g3:logoLight', replacement, replacementSha),
      isFalse,
    );
    expect(await cache.readArtwork('art:g2:logoLight', sha), png);
    expect(await cache.readArtwork('art:g3:logoLight', replacementSha), isNull);
  });
}
