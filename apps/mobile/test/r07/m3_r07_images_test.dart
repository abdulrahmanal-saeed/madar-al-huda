import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:crypto/crypto.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:madar_al_huda/core/config/m3_asset_validation.dart';
import 'package:madar_al_huda/core/config/m3_config.dart';
import 'package:madar_al_huda/core/config/m3_config_cache_io.dart';
import 'package:madar_al_huda/core/config/m3_config_controller.dart';
import 'package:madar_al_huda/core/config/m3_crypto.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/dev_lab/lab_network.dart';

/// R07 isolated local image tests. A loopback HTTP server on 127.0.0.1 serves
/// the temporary R07 pack assets while LabHttpOverrides maps only the approved
/// public origin to it. Every URL, MIME type, size, SHA-256 and decode check
/// runs through the production code path; production builds never import the
/// lab transport.
void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  final packDir = Platform.environment['MADAR_R07_PACK_DIR'];
  if (packDir == null || packDir.isEmpty) {
    test(
      'R07 local image network checks require MADAR_R07_PACK_DIR',
      () {},
      skip: 'Temporary signed R07 pack is generated outside the repository.',
    );
    return;
  }

  test('R07 loopback image server validates, caches, replaces, rolls back, survives loss and restores offline', () async {
    late Map<String, Object?> meta;
    late List<Map<String, Object?>> cases;
    late Map<String, String> artworkByUrl;
    meta = (jsonDecode(File('$packDir/cases.json').readAsStringSync()) as Map)
        .cast<String, Object?>();
    cases = (meta['cases'] as List)
        .map((item) => (item as Map).cast<String, Object?>())
        .toList();
    artworkByUrl = (meta['artworkResponses'] as Map).cast<String, String>();
    Map<String, Object?> caseById(String id) =>
        cases.firstWhere((item) => item['id'] == id);
    Uint8List assetBytes(String url) =>
        File('$packDir/${artworkByUrl[url]!}').readAsBytesSync();
    String envelopeFor(String id) =>
        File('$packDir/${caseById(id)['file']!}').readAsStringSync();
    final now = DateTime.fromMillisecondsSinceEpoch(
      (meta['evaluatedAtEpoch'] as int) * 1000,
      isUtc: true,
    );
    final keys = M3KeyRegistry.fromJson(jsonEncode([meta['publicKeyJwk']]));
    const client = M3ClientContext(
      platform: 'android',
      channel: 'dev',
      build: 306,
      schemaVersion: 1,
      renderer: 'flutter',
    );

    final validLight = assetBytes(
      'https://quran.abdulrahmanalsaeed.com/madar-web/r07-logo-light.png',
    );
    final validDark = assetBytes(
      'https://quran.abdulrahmanalsaeed.com/madar-web/r07-logo-dark.png',
    );
    final v2Light = assetBytes(
      'https://quran.abdulrahmanalsaeed.com/madar-web/r07-logo-v2-light.png',
    );
    final v2Dark = assetBytes(
      'https://quran.abdulrahmanalsaeed.com/madar-web/r07-logo-v2-dark.png',
    );
    final truncated = assetBytes(
      'https://quran.abdulrahmanalsaeed.com/madar-web/r07-logo-truncated.png',
    );

    String currentCase = 'feature_remote_art';
    int configFailure = 0;
    String? assetFault;
    final requests = <String>[];
    final server = await HttpServer.bind(InternetAddress.loopbackIPv4, 0);
    final serverSub = server.listen((request) async {
      final uri = request.uri;
      requests.add('${request.headers.host}${uri.path}?${uri.query}');
      try {
        if (uri.path == '/admin/') {
          final q = uri.queryParameters;
          if (q['feed'] != 'm3-config' ||
              q['channel'] != 'dev' ||
              q['platform'] != 'android' ||
              q['renderer'] != 'flutter' ||
              q['build'] != '306' ||
              q['schema'] != '1') {
            request.response.statusCode = HttpStatus.badRequest;
            await request.response.close();
            return;
          }
          if (configFailure != 0) {
            request.response.statusCode = configFailure;
            await request.response.close();
            return;
          }
          final body = envelopeFor(currentCase);
          request.response.headers.contentType = ContentType(
            'application',
            'json',
            charset: 'utf-8',
          );
          request.response.headers.set(
            'etag',
            '"r07-image-${caseById(currentCase)['generation']}"',
          );
          request.response.write(body);
          await request.response.close();
          return;
        }
        if (uri.path.startsWith('/madar-web/')) {
          final url = 'https://quran.abdulrahmanalsaeed.com${uri.path}';
          final rel = artworkByUrl[url];
          if (rel == null) {
            request.response.statusCode = HttpStatus.notFound;
            await request.response.close();
            return;
          }
          if (assetFault == 'drop') {
            final socket = await request.response.detachSocket();
            socket.destroy();
            return;
          }
          final bytes = File('$packDir/$rel').readAsBytesSync();
          request.response.headers.set(
            'content-type',
            assetFault == 'wrong_mime' ? 'text/plain' : 'image/png',
          );
          request.response.headers.contentLength = bytes.length;
          request.response.add(bytes);
          await request.response.close();
          return;
        }
        if (uri.path == '/__blocked_external__') {
          request.response.statusCode = HttpStatus.forbidden;
          await request.response.close();
          return;
        }
        request.response.statusCode = HttpStatus.notFound;
        await request.response.close();
      } on Object {
        try {
          await request.response.close();
        } on Object {
          // Socket already gone in a connection-drop fault.
        }
      }
    });
    addTearDown(() async {
      await serverSub.cancel();
      try {
        await server.close(force: true);
      } on Object {
        // Already closed during the offline phase.
      }
    });

    final previousOverrides = HttpOverrides.current;
    HttpOverrides.global = LabHttpOverrides(localPort: server.port);
    addTearDown(() => HttpOverrides.global = previousOverrides);

    ProviderContainer makeContainer(
      InMemoryKeyValueStore store,
      FileM3ConfigCache cache,
    ) => ProviderContainer(
      overrides: [
        keyValueStoreProvider.overrideWithValue(store),
        m3ConfigCacheProvider.overrideWithValue(cache),
        m3PinnedKeysProvider.overrideWithValue(keys),
        m3ClientContextProvider.overrideWithValue(client),
        m3RefreshPolicyProvider.overrideWithValue(
          const M3RefreshPolicy(
            autoRefresh: false,
            refreshInterval: Duration(hours: 6),
            baseRetryDelay: Duration(seconds: 1),
            maxRetryDelay: Duration(minutes: 30),
          ),
        ),
      ],
    );

    Future<void> waitFor(
      ProviderContainer container,
      bool Function(M3ConfigState state) ready, {
      String reason = '',
      int attempts = 250,
    }) async {
      for (var i = 0; i < attempts; i++) {
        if (ready(container.read(m3ConfigControllerProvider))) return;
        await Future<void>.delayed(const Duration(milliseconds: 20));
      }
      throw StateError('Timed out waiting for image controller state: $reason');
    }

    final results = <Map<String, Object?>>[];
    final temp = Directory.systemTemp.createTempSync('madar-r07-images-');
    addTearDown(() => temp.deleteSync(recursive: true));
    final store = InMemoryKeyValueStore();
    final cache = FileM3ConfigCache(() async => temp);
    final artDir = Directory('${temp.path}/m3-config/art');
    List<File> artFiles() =>
        artDir.existsSync() ? artDir.listSync().whereType<File>().toList() : [];
    final container = makeContainer(store, cache);
    addTearDown(container.dispose);
    final controller = container.read(m3ConfigControllerProvider.notifier);

    Future<void> pull(String id, int generation) async {
      currentCase = id;
      await controller.refresh(now: now);
      final state = container.read(m3ConfigControllerProvider);
      expect(state.generation, generation, reason: id);
      expect(state.source, M3ConfigSource.remote, reason: id);
    }

    // 1. Valid remote artwork is fetched over loopback, validated and cached.
    await pull('feature_remote_art', 7);
    await waitFor(
      container,
      (s) => s.artwork['logoLight'] != null && s.artwork['logoDark'] != null,
      reason: 'valid v1 artwork',
    );
    var state = container.read(m3ConfigControllerProvider);
    expect(state.artwork['logoLight'], validLight);
    expect(state.artwork['logoDark'], validDark);
    expect(artFiles(), hasLength(2));
    expect(
      requests.any(
        (r) =>
            r.contains('127.0.0.1') &&
            r.contains('/admin/?') &&
            r.contains('build=306'),
      ),
      isTrue,
    );
    expect(
      requests.any((r) => r.contains('/madar-web/r07-logo-light.png')),
      isTrue,
    );
    expect(
      requests.any((r) => r.contains('/madar-web/r07-logo-dark.png')),
      isTrue,
    );
    // Wrong MIME type at the approved URL is refused by the production reader.
    assetFault = 'wrong_mime';
    final clientHttp = http.Client();
    final wrongMime = await m3ReadArtwork(
      clientHttp,
      Uri.parse(
        'https://quran.abdulrahmanalsaeed.com/madar-web/r07-logo-light.png',
      ),
    );
    // A blocked non-approved origin is never contacted externally.
    final blocked = await m3ReadArtwork(
      clientHttp,
      Uri.parse('https://example.com/madar-web/r07-logo-light.png'),
    );
    clientHttp.close();
    assetFault = null;
    expect(wrongMime, isNull);
    expect(blocked, isNull);
    expect(requests.any((r) => r.contains('example.com')), isFalse);
    results.add({
      'id': 'valid_image_and_mime',
      'status': 'pass',
      'bytes': validLight.length,
      'darkBytes': validDark.length,
      'cachedFiles': artFiles().length,
      'wrongMimeRejected': true,
      'externalOriginBlocked': true,
    });

    // 2. Corrupt image bytes fail the real decoder and are not cached.
    await pull('feature_corrupt_art', 8);
    await Future<void>.delayed(const Duration(milliseconds: 200));
    state = container.read(m3ConfigControllerProvider);
    expect(state.artwork['logoLight'], isNull);
    expect(state.artwork['logoDark'], isNull);
    expect(
      requests.any((r) => r.contains('/madar-web/r07-logo-truncated.png')),
      isTrue,
    );
    expect(
      await cache.readArtwork(
        m3ArtworkCacheKey(8, 'logoLight'),
        sha256.convert(truncated).toString(),
      ),
      isNull,
    );
    // Generation 7 remains previous, so its cached pair is still intact.
    expect(
      await cache.readArtwork(
        m3ArtworkCacheKey(7, 'logoLight'),
        sha256.convert(validLight).toString(),
      ),
      validLight,
    );
    expect(artFiles(), hasLength(2));
    results.add({
      'id': 'corrupt_image_decode_fallback',
      'status': 'pass',
      'generation': 8,
      'artworkStored': false,
      'previousCachePreserved': true,
      'cachedFiles': artFiles().length,
    });

    // 3. Valid image at approved URL with a mismatched signed digest is refused.
    await pull('feature_hash_mismatch_art', 9);
    await Future<void>.delayed(const Duration(milliseconds: 200));
    state = container.read(m3ConfigControllerProvider);
    expect(state.artwork['logoLight'], isNull);
    expect(state.artwork['logoDark'], isNull);
    expect(
      requests.any((r) => r.contains('/madar-web/r07-logo-hash-mismatch.png')),
      isTrue,
    );
    expect(
      await cache.readArtwork(m3ArtworkCacheKey(9, 'logoLight'), 'a' * 64),
      isNull,
    );
    // Generation 7 is two generations behind now and was pruned safely.
    expect(artFiles(), isEmpty);
    results.add({
      'id': 'hash_mismatch_rejected',
      'status': 'pass',
      'generation': 9,
      'artworkStored': false,
      'cacheFiles': artFiles().length,
    });

    // 4. Safe replacement with the second approved pair and cache pruning.
    await pull('feature_remote_art_v2', 10);
    await waitFor(
      container,
      (s) =>
          s.generation == 10 &&
          s.artwork['logoLight'] != null &&
          s.artwork['logoDark'] != null,
      reason: 'valid v2 artwork',
    );
    state = container.read(m3ConfigControllerProvider);
    expect(state.artwork['logoLight'], v2Light);
    expect(state.artwork['logoDark'], v2Dark);
    expect(state.artwork['logoLight'], isNot(validLight));
    final afterV2 = artFiles();
    expect(afterV2, hasLength(2));
    expect(
      await cache.readArtwork(
        m3ArtworkCacheKey(10, 'logoLight'),
        sha256.convert(v2Light).toString(),
      ),
      v2Light,
    );
    expect(
      await cache.readArtwork(
        m3ArtworkCacheKey(10, 'logoDark'),
        sha256.convert(v2Dark).toString(),
      ),
      v2Dark,
    );
    expect(
      await cache.readArtwork(
        m3ArtworkCacheKey(7, 'logoLight'),
        sha256.convert(validLight).toString(),
      ),
      isNull,
    );
    results.add({
      'id': 'safe_replacement_and_prune',
      'status': 'pass',
      'generation': 10,
      'v2LightBytes': v2Light.length,
      'v2DarkBytes': v2Dark.length,
      'cachedFiles': afterV2.length,
      'oldGenerationPruned': true,
    });

    // 5. Rollback to v1 at a newer generation; dropped connection retries.
    assetFault = 'drop';
    await pull('rollback_art_high', 29);
    await Future<void>.delayed(const Duration(milliseconds: 250));
    state = container.read(m3ConfigControllerProvider);
    expect(state.artwork['logoLight'], isNull);
    expect(state.artwork['logoDark'], isNull);
    assetFault = null;
    await controller.refresh(now: now);
    await waitFor(
      container,
      (s) =>
          s.generation == 29 &&
          s.artwork['logoLight'] != null &&
          s.artwork['logoDark'] != null,
      reason: 'rollback v1 artwork after connection drop',
    );
    state = container.read(m3ConfigControllerProvider);
    expect(state.artwork['logoLight'], validLight);
    expect(state.artwork['logoDark'], validDark);
    expect(state.runtime.home.sections.first.titleEn, 'Welcome');
    results.add({
      'id': 'connection_drop_then_resume_rollback_art',
      'status': 'pass',
      'generation': 29,
      'recoveredWithoutRestart': true,
      'v1Bytes': validLight.length,
    });

    // 6. Service 503 keeps the last known good configuration and artwork.
    configFailure = 503;
    await controller.refresh(now: now);
    state = container.read(m3ConfigControllerProvider);
    expect(state.generation, 29);
    expect(state.runtime.home.sections.first.titleEn, 'Welcome');
    expect(state.artwork['logoLight'], validLight);
    expect(state.artwork['logoDark'], validDark);
    configFailure = 0;
    results.add({
      'id': 'service_503_keeps_lkg',
      'status': 'pass',
      'generation': 29,
      'artworkPreserved': true,
    });

    // 7. Real offline: close the loopback server. LKG survives in memory,
    //    cache pointers restore on restart, and a corrupt cache entry is
    //    ignored rather than shown.
    await serverSub.cancel();
    await server.close(force: true);
    await controller.refresh(now: now);
    state = container.read(m3ConfigControllerProvider);
    expect(state.generation, 29);
    expect(state.artwork['logoLight'], validLight);
    expect(state.artwork['logoDark'], validDark);
    container.dispose();

    final offlineContainer = makeContainer(store, cache);
    addTearDown(offlineContainer.dispose);
    final offlineState = offlineContainer.read(m3ConfigControllerProvider);
    expect(offlineState.source, M3ConfigSource.cache);
    expect(offlineState.generation, 29);
    await waitFor(
      offlineContainer,
      (s) => s.artwork['logoLight'] != null && s.artwork['logoDark'] != null,
      reason: 'offline restart cache artwork',
    );
    expect(
      offlineContainer.read(m3ConfigControllerProvider).artwork['logoLight'],
      validLight,
    );
    expect(
      offlineContainer.read(m3ConfigControllerProvider).artwork['logoDark'],
      validDark,
    );
    offlineContainer.dispose();

    final darkFile = artFiles().firstWhere((file) {
      final key = m3ArtworkCacheKey(29, 'logoDark');
      return file.uri.pathSegments.last ==
          '${sha256.convert(utf8.encode(key))}.bin';
    });
    darkFile.writeAsBytesSync(<int>[1, 2, 3, 4]);
    final damagedContainer = makeContainer(store, cache);
    addTearDown(damagedContainer.dispose);
    final damagedState = damagedContainer.read(m3ConfigControllerProvider);
    expect(damagedState.source, M3ConfigSource.cache);
    expect(damagedState.generation, 29);
    await waitFor(
      damagedContainer,
      (s) => s.artwork['logoLight'] != null,
      reason: 'offline valid slot loads despite corrupt sibling',
    );
    await Future<void>.delayed(const Duration(milliseconds: 100));
    final afterDamaged = damagedContainer.read(m3ConfigControllerProvider);
    expect(afterDamaged.artwork['logoLight'], validLight);
    expect(afterDamaged.artwork['logoDark'], isNull);
    results.add({
      'id': 'offline_restart_and_corrupt_cache',
      'status': 'pass',
      'source': 'cache',
      'generation': 29,
      'artworkRestoredFromDisk': true,
      'corruptSiblingRejected': true,
    });

    final target = Platform.environment['MADAR_R07_IMAGE_RESULTS_JSON'];
    if (target != null && target.isNotEmpty) {
      File(target).writeAsStringSync(
        const JsonEncoder.withIndent(' ').convert({
          'packId': meta['packId'],
          'keyId': meta['keyId'],
          'clientBuild': client.build,
          'results': results,
        }),
      );
    }
  }, timeout: const Timeout(Duration(minutes: 4)));
}
