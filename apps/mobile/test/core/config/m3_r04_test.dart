import 'dart:convert';
import 'dart:io';

import 'package:crypto/crypto.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/config/m3_asset_validation.dart';
import 'package:madar_al_huda/core/config/m3_campaign.dart';
import 'package:madar_al_huda/core/config/m3_config_cache_io.dart';
import 'package:madar_al_huda/core/config/m3_config_cache_stub.dart'
    show MemoryM3ConfigCache;
import 'package:madar_al_huda/core/config/m3_config_controller.dart';
import 'package:madar_al_huda/core/config/m3_design.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';

import 'campaign_runtime_test.dart' show campaign;
import 'm3_test_fixture.dart';

String _cacheSha(String value) => sha256.convert(utf8.encode(value)).toString();

List<String> _slotsPerGeneration() => [
  ...m3ArtworkSlots,
  for (var i = 0; i < m3MaxCardSlots; i++) 'card$i',
  for (var i = 0; i < m3MaxCampaignSlots; i++)
    m3CampaignArtworkKey(_cacheSha('$i')),
];

Map<String, Object?> _envelope(int generation, int issuedAt) => m3TestEnvelope(
  generation: generation,
  issuedAt: issuedAt,
  campaigns: [
    for (var c = 0; c < 3; c++)
      campaign(
        id: 'full-$c',
        artwork: {
          for (final (n, slot) in m3CampaignSlots.indexed)
            slot: {
              'kind': 'https',
              'url':
                  'https://quran.abdulrahmanalsaeed.com/uploads/m3/$c-$n.png',
              'sha256': _cacheSha('${c * 8 + n}'),
            },
        },
      ),
  ],
);

void main() {
  test(
    'R04 storage arithmetic is 50 slots x 2 generations = 100 files / 200 MiB',
    () {
      expect(m3ArtworkSlots, hasLength(10));
      expect(m3MaxCardSlots, 16);
      expect(m3MaxCampaignSlots, 24);
      expect(m3MaxArtworkSlots, 50);
      expect(_slotsPerGeneration(), hasLength(50));
      expect(m3MaxCacheFiles, 100);
      expect(m3MaxArtworkBytes, 2 * 1024 * 1024);
      expect(m3MaxCacheFiles * m3MaxArtworkBytes, 200 * 1024 * 1024);
    },
  );

  test('R04 File and Memory caches fill 100 files across two generations and reject a 101st', () async {
    final dir = await Directory.systemTemp.createTemp('madar-m3-r04-cap-');
    addTearDown(() => dir.delete(recursive: true));
    final disk = FileM3ConfigCache(() async => dir);
    final memory = MemoryM3ConfigCache();
    final png = m3TestPng(width: 2, height: 2);
    final digest = sha256HexBytes(png);
    final slots = _slotsPerGeneration();
    final issued = DateTime.now().toUtc().millisecondsSinceEpoch ~/ 1000;

    Future<void> activate(Object cache, int generation) async {
      final raw = jsonEncode(_envelope(generation, issued));
      final result = cache is FileM3ConfigCache
          ? await cache.activate(
              envelopeJson: raw,
              generation: generation,
              sha256: sha256.convert(utf8.encode(raw)).toString(),
            )
          : await (cache as MemoryM3ConfigCache).activate(
              envelopeJson: raw,
              generation: generation,
              sha256: sha256.convert(utf8.encode(raw)).toString(),
            );
      expect(result.ok, isTrue, reason: 'activate g$generation');
    }

    await activate(disk, 1);
    await activate(memory, 1);
    for (final slot in slots) {
      final key = m3ArtworkCacheKey(1, slot);
      expect(await disk.cacheArtwork(key, png, digest), isTrue);
      expect(await memory.cacheArtwork(key, png, digest), isTrue);
    }
    // All 50 remote artwork slots of one generation fit.
    expect(memory.artwork, hasLength(50));

    await activate(disk, 2);
    await activate(memory, 2);
    for (final slot in slots) {
      final key = m3ArtworkCacheKey(2, slot);
      expect(await disk.cacheArtwork(key, png, digest), isTrue);
      expect(await memory.cacheArtwork(key, png, digest), isTrue);
    }
    final artFiles = Directory('${dir.path}/m3-config/art')
        .listSync()
        .whereType<File>()
        .toList();
    expect(artFiles, hasLength(100));
    expect(memory.artwork, hasLength(100));
    expect(
      artFiles.fold<int>(0, (sum, f) => sum + f.lengthSync()),
      100 * png.length,
    );
    expect(100 * png.length, lessThanOrEqualTo(200 * 1024 * 1024));
    // A 101st new artwork file is rejected when both generations are full.
    expect(await disk.cacheArtwork('art:g3:extra', png, digest), isFalse);
    expect(await memory.cacheArtwork('art:g3:extra', png, digest), isFalse);
    expect(
      await disk.readArtwork(m3ArtworkCacheKey(1, slots.first), digest),
      png,
    );
    expect(
      await memory.readArtwork(m3ArtworkCacheKey(2, slots.last), digest),
      png,
    );
    expect(await disk.readArtwork('art:g3:extra', digest), isNull);
  });

  test('R04 third generation prunes oldest artwork and frees room for new downloads', () async {
    final dir = await Directory.systemTemp.createTemp('madar-m3-r04-prune-');
    addTearDown(() => dir.delete(recursive: true));
    final disk = FileM3ConfigCache(() async => dir);
    final memory = MemoryM3ConfigCache();
    final png = m3TestPng(width: 2, height: 2);
    final digest = sha256HexBytes(png);
    final slots = _slotsPerGeneration();
    final issued = DateTime.now().toUtc().millisecondsSinceEpoch ~/ 1000;

    Future<void> fill(int generation) async {
      final raw = jsonEncode(_envelope(generation, issued));
      final sha = sha256.convert(utf8.encode(raw)).toString();
      expect(
        (await disk.activate(
          envelopeJson: raw,
          generation: generation,
          sha256: sha,
        )).ok,
        isTrue,
      );
      expect(
        (await memory.activate(
          envelopeJson: raw,
          generation: generation,
          sha256: sha,
        )).ok,
        isTrue,
      );
      for (final slot in slots) {
        final key = m3ArtworkCacheKey(generation, slot);
        expect(await disk.cacheArtwork(key, png, digest), isTrue);
        expect(await memory.cacheArtwork(key, png, digest), isTrue);
      }
    }

    await fill(1);
    await fill(2);
    // Activating G3 keeps G2+G3 and removes G1 before the new art sync.
    final raw3 = jsonEncode(_envelope(3, issued));
    final sha3 = sha256.convert(utf8.encode(raw3)).toString();
    expect(
      (await disk.activate(envelopeJson: raw3, generation: 3, sha256: sha3)).ok,
      isTrue,
    );
    expect(
      (await memory.activate(
        envelopeJson: raw3,
        generation: 3,
        sha256: sha3,
      )).ok,
      isTrue,
    );
    var artFiles = Directory('${dir.path}/m3-config/art')
        .listSync()
        .whereType<File>()
        .toList();
    expect(artFiles, hasLength(50));
    expect(
      await disk.readArtwork(m3ArtworkCacheKey(1, slots.first), digest),
      isNull,
    );
    expect(
      await memory.readArtwork(m3ArtworkCacheKey(1, slots.first), digest),
      isNull,
    );
    expect(
      await disk.readArtwork(m3ArtworkCacheKey(2, slots.first), digest),
      png,
    );
    expect(
      await memory.readArtwork(m3ArtworkCacheKey(2, slots.first), digest),
      png,
    );

    // G3 artwork downloads succeed immediately after the prune.
    for (final slot in slots) {
      final key = m3ArtworkCacheKey(3, slot);
      expect(await disk.cacheArtwork(key, png, digest), isTrue);
      expect(await memory.cacheArtwork(key, png, digest), isTrue);
    }
    artFiles = Directory('${dir.path}/m3-config/art')
        .listSync()
        .whereType<File>()
        .toList();
    expect(artFiles, hasLength(100));
    expect(memory.artwork, hasLength(100));
    expect(
      await disk.readArtwork(m3ArtworkCacheKey(1, slots.first), digest),
      isNull,
    );
    expect(
      await disk.readArtwork(m3ArtworkCacheKey(3, slots.first), digest),
      png,
    );
    expect(
      await memory.readArtwork(m3ArtworkCacheKey(3, slots.last), digest),
      png,
    );
  });

  test(
    'R04 generation files, recovery reads and temporary cleanup stay bounded',
    () async {
      final dir = await Directory.systemTemp.createTemp('madar-m3-r04-gen-');
      addTearDown(() => dir.delete(recursive: true));
      final cache = FileM3ConfigCache(() async => dir);
      final issued = DateTime.now().toUtc().millisecondsSinceEpoch ~/ 1000;
      for (var g = 1; g <= 6; g++) {
        final raw = jsonEncode(_envelope(g, issued));
        expect(
          (await cache.activate(
            envelopeJson: raw,
            generation: g,
            sha256: _cacheSha(raw),
          )).ok,
          isTrue,
        );
      }
      final root = Directory('${dir.path}/m3-config');
      final genFiles = root
          .listSync()
          .whereType<File>()
          .where((f) => RegExp(r'gen-\d+\.json$').hasMatch(f.path))
          .toList();
      expect(genFiles.length, lessThanOrEqualTo(3));
      expect(await cache.readActiveEnvelope(), contains('"generation":6'));
      expect(await cache.readPreviousEnvelope(), contains('"generation":5'));
      expect(File('${root.path}/gen-1.json').existsSync(), isFalse);

      // Failed art write cleans its temp file and leaves existing art usable.
      final png = m3TestPng(width: 2, height: 2);
      final digest = sha256HexBytes(png);
      const goodKey = 'art:g6:logoLight';
      expect(await cache.cacheArtwork(goodKey, png, digest), isTrue);
      final artDir = Directory('${root.path}/art');
      const blockedKey = 'art:g6:logoDark';
      final blockedPath = '${artDir.path}/${_cacheSha(blockedKey)}.bin';
      Directory(blockedPath).createSync();
      expect(await cache.cacheArtwork(blockedKey, png, digest), isFalse);
      expect(
        artDir.listSync().whereType<File>().where(
          (f) => f.path.contains('.tmp-'),
        ),
        isEmpty,
      );
      expect(await cache.readArtwork(goodKey, digest), png);

      // Abandoned temporary files older than one day are reaped on activation;
      // fresh temp files are left for the active writer.
      final oldTemp = File('${artDir.path}/abandoned.bin.tmp-111-222')
        ..writeAsBytesSync([1, 2, 3])
        ..setLastModifiedSync(DateTime.now().subtract(const Duration(days: 2)));
      final freshTemp = File('${artDir.path}/active.bin.tmp-333-444')
        ..writeAsBytesSync([1, 2, 3]);
      final raw7 = jsonEncode(_envelope(7, issued));
      expect(
        (await cache.activate(
          envelopeJson: raw7,
          generation: 7,
          sha256: _cacheSha(raw7),
        )).ok,
        isTrue,
      );
      expect(oldTemp.existsSync(), isFalse);
      expect(freshTemp.existsSync(), isTrue);
    },
  );

  test(
    'R04 controller keeps last-known-good release on revoked/404 feed response',
    () async {
      final now = DateTime.now().toUtc();
      final seconds = now.millisecondsSinceEpoch ~/ 1000;
      final store = InMemoryKeyValueStore();
      final cache = MemoryM3ConfigCache();
      final gen2 = jsonEncode(m3TestEnvelope(generation: 2, issuedAt: seconds));
      await store.setString(m3ConfigCacheKeys.active, gen2);
      await store.setString(
        m3ConfigCacheKeys.meta,
        jsonEncode({'generation': 2, 'lastVerifiedAt': seconds * 1000}),
      );
      expect(
        (await cache.activate(
          envelopeJson: gen2,
          generation: 2,
          sha256: _cacheSha(gen2),
        )).ok,
        isTrue,
      );
      final container = ProviderContainer(
        overrides: [
          keyValueStoreProvider.overrideWithValue(store),
          m3ConfigCacheProvider.overrideWithValue(cache),
          m3PinnedKeysProvider.overrideWithValue(m3TestRegistry),
          m3ClientContextProvider.overrideWithValue(m3TestClient),
          m3ConfigEndpointProvider.overrideWithValue(
            Uri.parse(
              'https://quran.abdulrahmanalsaeed.com/admin/?feed=m3-config',
            ),
          ),
          m3ConfigFetcherProvider.overrideWithValue(
            (_, _) async => const M3FetchResponse(
              status: 404,
              body: '{"error":"not_found"}',
            ),
          ),
        ],
      );
      addTearDown(container.dispose);
      expect(container.read(m3ConfigControllerProvider).generation, 2);
      await container
          .read(m3ConfigControllerProvider.notifier)
          .refresh(now: now.add(const Duration(seconds: 1)));
      final state = container.read(m3ConfigControllerProvider);
      expect(state.generation, 2);
      expect(state.runtime.generation, 2);
      expect(state.source, M3ConfigSource.cache);
      expect(state.busy, isFalse);
      expect(state.rejectedReason, isNull);
      expect(store.getString(m3ConfigCacheKeys.active), gen2);
      expect(await cache.readActiveEnvelope(), gen2);
    },
  );
}
