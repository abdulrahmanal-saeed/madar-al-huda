import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:crypto/crypto.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/config/m3_asset_validation.dart';
import 'package:madar_al_huda/core/config/m3_config.dart';
import 'package:madar_al_huda/core/config/m3_config_cache_base.dart';
import 'package:madar_al_huda/core/config/m3_config_cache_io.dart';
import 'package:madar_al_huda/core/config/m3_config_cache_stub.dart';
import 'package:madar_al_huda/core/config/m3_config_controller.dart';
import 'package:madar_al_huda/core/config/m3_crypto.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/core/theme/app_theme.dart';
import 'package:madar_al_huda/core/theme/brand_colors.dart';

/// Signed M3-R07 Dev test-pack checks. These tests need the temporary pack
/// generated for R07 through MADAR_R07_PACK_DIR; the public key and signed
/// envelopes contain no private key material. Every case is evaluated at the
/// pack's fixed creation time (UTC) so the tests stay deterministic.
const _packEndpoint =
    'https://quran.abdulrahmanalsaeed.com/admin/?feed=m3-config';

late String _packDir;
late Map<String, Object?> _meta;
late List<Map<String, Object?>> _cases;
late Map<String, Object?> _publicJwk;
late M3KeyRegistry _keys;
late M3ClientContext _client;
late DateTime _now;
late Uint8List _validLightLogo;
late Uint8List _validDarkLogo;
late Uint8List _validV2LightLogo;
late Uint8List _validV2DarkLogo;
late Uint8List _truncatedLogo;
final List<Map<String, Object?>> _results = [];

Map<String, Object?> _case(String id) =>
    _cases.firstWhere((item) => item['id'] == id);

String _envelopeRaw(String id) =>
    File('$_packDir/${_case(id)['file']}').readAsStringSync();

Uint8List _asset(String rel) => File('$_packDir/$rel').readAsBytesSync();

Map<String, Object?> _assetMeta(String name) =>
    (_meta['assets'] as Map).cast<String, Object?>()[name]!
        as Map<String, Object?>;

Map<String, Uint8List> _artworkByUrl() {
  final raw = (_meta['artworkResponses'] as Map).cast<String, String>();
  return {
    for (final entry in raw.entries)
      entry.key: File('$_packDir/${entry.value}').readAsBytesSync(),
  };
}

ProviderContainer _container({
  required InMemoryKeyValueStore store,
  required M3ConfigCache cache,
  required Future<M3FetchResponse> Function(Uri uri, String? etag) fetcher,
  Future<Uint8List?> Function(Uri uri)? artworkFetcher,
}) => ProviderContainer(
  overrides: [
    keyValueStoreProvider.overrideWithValue(store),
    m3ConfigCacheProvider.overrideWithValue(cache),
    m3PinnedKeysProvider.overrideWithValue(_keys),
    m3ClientContextProvider.overrideWithValue(_client),
    m3ConfigEndpointProvider.overrideWithValue(Uri.parse(_packEndpoint)),
    m3ConfigFetcherProvider.overrideWithValue(fetcher),
    m3ArtworkFetcherProvider.overrideWithValue(
      artworkFetcher ?? (uri) async => null,
    ),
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

Future<void> _waitFor(
  ProviderContainer container,
  bool Function(M3ConfigState state) ready, {
  int attempts = 200,
}) async {
  for (var i = 0; i < attempts; i++) {
    if (ready(container.read(m3ConfigControllerProvider))) return;
    await Future<void>.delayed(const Duration(milliseconds: 20));
  }
  throw StateError('Timed out waiting for controller state');
}

Object? _verifyError(
  String raw, {
  required DateTime at,
  int maxGeneration = 0,
}) {
  try {
    M3EnvelopeVerifier.verifyJson(
      raw,
      keys: _keys,
      context: _client,
      maxGeneration: maxGeneration,
      now: at,
    );
    return null;
  } on Object catch (error) {
    return error;
  }
}

M3VerifiedEnvelope _verifyAt(String raw, DateTime at) =>
    M3EnvelopeVerifier.verifyJson(
      raw,
      keys: _keys,
      context: _client,
      maxGeneration: 0,
      now: at,
    );

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  final packDir = Platform.environment['MADAR_R07_PACK_DIR'];
  if (packDir == null || packDir.isEmpty) {
    test(
      'R07 signed pack checks require MADAR_R07_PACK_DIR',
      () {},
      skip: 'Temporary signed R07 pack is generated outside the repository.',
    );
    return;
  }

  setUpAll(() {
    _packDir = packDir;
    _meta = (jsonDecode(File('$_packDir/cases.json').readAsStringSync()) as Map)
        .cast<String, Object?>();
    _cases = (_meta['cases'] as List)
        .map((item) => (item as Map).cast<String, Object?>())
        .toList();
    _publicJwk = (_meta['publicKeyJwk'] as Map).cast<String, Object?>();
    _keys = M3KeyRegistry.fromJson(jsonEncode([_publicJwk]));
    _client = const M3ClientContext(
      platform: 'android',
      channel: 'dev',
      build: 306,
      schemaVersion: 1,
      renderer: 'flutter',
    );
    _now = DateTime.fromMillisecondsSinceEpoch(
      (_meta['evaluatedAtEpoch'] as int) * 1000,
      isUtc: true,
    );
    _validLightLogo = _asset(
      _assetMeta('r07-logo-light.png')['path'] as String,
    );
    _validDarkLogo = _asset(_assetMeta('r07-logo-dark.png')['path'] as String);
    _validV2LightLogo = _asset(
      _assetMeta('r07-logo-v2-light.png')['path'] as String,
    );
    _validV2DarkLogo = _asset(
      _assetMeta('r07-logo-v2-dark.png')['path'] as String,
    );
    _truncatedLogo = _asset(
      _assetMeta('r07-logo-truncated.png')['path'] as String,
    );
  });

  tearDownAll(() {
    final target = Platform.environment['MADAR_R07_RESULTS_JSON'];
    if (target != null && target.isNotEmpty) {
      File(target).writeAsStringSync(
        const JsonEncoder.withIndent(' ').convert({
          'packId': _meta['packId'],
          'keyId': _meta['keyId'],
          'publicKeyFingerprintSha256': _meta['publicKeyFingerprintSha256'],
          'evaluatedAtEpoch': _meta['evaluatedAtEpoch'],
          'clientBuild': _client.build,
          'results': _results,
        }),
      );
    }
  });

  test(
    'R07 pack metadata, public key pin, key disposal markers and build 306',
    () {
      expect(_meta['packId'], 'madar-m3-r07-dev-pack-v1');
      expect(_meta['privateKeyRetained'], isFalse);
      expect(_meta['privateKeyDisposed'], isTrue);
      expect(_meta['privateKeyTempDirEmpty'], isTrue);
      expect(_meta['channel'], 'dev');
      expect(_meta['platform'], 'android');
      expect(_meta['renderer'], 'flutter');
      expect(_meta['keyId'], 'dev-r07-local-01');
      expect((_meta['clientContext'] as Map)['build'], 306);
      expect(_client.build, 306);
      expect(
        _meta['validUntilEpoch'] as int,
        greaterThan(_now.millisecondsSinceEpoch ~/ 1000 + 364 * 86400),
      );
      expect(_publicJwk.keys.toSet(), {
        'kid',
        'kty',
        'alg',
        'use',
        'n',
        'e',
        'channels',
      });
      expect(_publicJwk['channels'], ['dev']);
      expect(
        _publicJwk.keys.where(
          (key) => const {'d', 'p', 'q', 'dp', 'dq', 'qi', 'oth'}.contains(key),
        ),
        isEmpty,
      );
      expect(_keys.find('dev-r07-local-01'), isNotNull);
      expect(_cases, hasLength(30));
      for (final item in _cases) {
        final file = File('$_packDir/${item['file']}');
        expect(file.existsSync(), isTrue, reason: '${item['id']} file');
        final bytes = file.readAsBytesSync();
        expect(
          sha256.convert(bytes).toString(),
          item['envelopeSha256'],
          reason: '${item['id']} envelope hash',
        );
        final manifest = (item['manifest'] as Map).cast<String, Object?>();
        expect(manifest['keyId'], 'dev-r07-local-01');
        if (item['id'] != 'reject_wrong_channel') {
          expect(manifest['channel'], 'dev');
        }
        if (item['id'] != 'reject_wrong_renderer') {
          expect(manifest['renderer'], 'flutter');
        }
      }
      final walk = Directory(_packDir)
          .listSync(recursive: true)
          .whereType<File>()
          .where((file) => file.lengthSync() < 2000000);
      for (final file in walk) {
        final text = latin1.decode(file.readAsBytesSync(), allowInvalid: true);
        expect(
          text.contains('BEGIN PRIVATE KEY') ||
              text.contains('BEGIN RSA PRIVATE KEY'),
          isFalse,
          reason: 'private key marker in ${file.path}',
        );
      }
      _results.add({
        'id': 'pack_metadata',
        'status': 'pass',
        'caseCount': _cases.length,
        'keyId': _meta['keyId'],
        'publicKeyFingerprintSha256': _meta['publicKeyFingerprintSha256'],
        'privateKeyDisposed': _meta['privateKeyDisposed'],
        'clientBuild': _client.build,
        'validUntilEpoch': _meta['validUntilEpoch'],
      });
    },
  );

  test('R07 signed functional variants, rejections, rollback, network loss and offline keep LKG', () async {
    final store = InMemoryKeyValueStore();
    final cache = MemoryM3ConfigCache();
    M3FetchResponse response = const M3FetchResponse(status: 0);
    final artwork = _artworkByUrl();
    final container = _container(
      store: store,
      cache: cache,
      fetcher: (_, _) async => response,
      artworkFetcher: (uri) async => artwork[uri.toString()],
    );
    addTearDown(container.dispose);
    final controller = container.read(m3ConfigControllerProvider.notifier);

    Future<M3ConfigState> pushCase(String id, {String? raw}) async {
      response = M3FetchResponse(
        status: 200,
        body: raw ?? _envelopeRaw(id),
        etag: '"r07-${_case(id)['generation']}"',
      );
      await controller.refresh(now: _now);
      return container.read(m3ConfigControllerProvider);
    }

    // 1. Control at generation 4.
    var state = await pushCase('control');
    expect(state.source, M3ConfigSource.remote);
    expect(state.generation, 4);
    expect(state.rejectedReason, isNull);
    expect(state.runtime.home.sections.first.titleEn, 'Welcome');
    expect(state.runtime.home.shortcuts.first.labelEn, 'Daily reading');
    expect(store.getString(m3ConfigCacheKeys.active), _envelopeRaw('control'));
    expect(await cache.readActiveEnvelope(), _envelopeRaw('control'));
    _results.add({
      'id': 'control',
      'status': 'pass',
      'generation': state.generation,
      'title': state.runtime.home.sections.first.titleEn,
    });

    // 2. Accepted functional variants, each at a higher generation.
    state = await pushCase('feature_theme');
    expect(state.generation, 5);
    expect(state.runtime.design.enabled, isTrue);
    expect(state.runtime.design.pairId, 'r07-theme-pair');
    expect(state.runtime.design.runtime.tokens.baseTextScale, 1.12);
    expect(state.runtime.design.runtime.tokens.cardRadius, 22);
    final lightTheme = AppTheme.light(design: state.runtime.design.runtime);
    expect(
      lightTheme.colorScheme.primary,
      BrandColors.palettes['ramadan-light']!['primary'],
    );
    _results.add({
      'id': 'feature_theme',
      'status': 'pass',
      'generation': state.generation,
      'pairId': state.runtime.design.pairId,
      'baseTextScale': state.runtime.design.runtime.tokens.baseTextScale,
    });

    state = await pushCase('feature_logo');
    expect(state.generation, 6);
    expect(state.runtime.design.artwork.ref('logoLight').isRemote, isFalse);
    expect(
      state.runtime.design.artwork.ref('logoLight').asset,
      'assets/brand/ramadan-logo-light.png',
    );
    expect(
      state.runtime.design.artwork.ref('logoDark').asset,
      'assets/brand/ramadan-logo-dark.png',
    );
    _results.add({
      'id': 'feature_logo',
      'status': 'pass',
      'generation': state.generation,
    });

    state = await pushCase('feature_remote_art');
    expect(state.generation, 7);
    expect(state.runtime.design.artwork.ref('logoLight').isRemote, isTrue);
    await _waitFor(
      container,
      (current) =>
          current.artwork['logoLight'] != null &&
          current.artwork['logoDark'] != null,
    );
    state = container.read(m3ConfigControllerProvider);
    expect(state.artwork['logoLight'], _validLightLogo);
    expect(state.artwork['logoDark'], _validDarkLogo);
    final lightSha = sha256.convert(_validLightLogo).toString();
    final darkSha = sha256.convert(_validDarkLogo).toString();
    expect(
      await cache.readArtwork(m3ArtworkCacheKey(7, 'logoLight'), lightSha),
      _validLightLogo,
    );
    expect(
      await cache.readArtwork(m3ArtworkCacheKey(7, 'logoDark'), darkSha),
      _validDarkLogo,
    );
    _results.add({
      'id': 'feature_remote_art',
      'status': 'pass',
      'generation': state.generation,
      'logoBytes': state.artwork['logoLight']!.length,
      'logoDarkBytes': state.artwork['logoDark']!.length,
    });

    state = await pushCase('feature_corrupt_art');
    expect(state.generation, 8);
    expect(state.rejectedReason, isNull);
    expect(state.runtime.design.artwork.ref('logoLight').isRemote, isTrue);
    final truncSha = sha256.convert(_truncatedLogo).toString();
    final truncUri = Uri.parse(
      state.runtime.design.artwork.ref('logoLight').url!,
    );
    expect(
      m3ValidateArtworkBytes(
        _truncatedLogo,
        sha256: truncSha,
        uri: truncUri,
      ).ok,
      isTrue,
      reason: 'truncated PNG passes header-only preflight',
    );
    expect(
      await m3DecodableArtwork(_truncatedLogo, sha256: truncSha, uri: truncUri),
      isFalse,
      reason: 'real decoder rejects truncated PNG',
    );
    await Future<void>.delayed(const Duration(milliseconds: 150));
    state = container.read(m3ConfigControllerProvider);
    expect(state.artwork['logoLight'], isNull);
    expect(
      await cache.readArtwork(m3ArtworkCacheKey(8, 'logoLight'), truncSha),
      isNull,
    );
    expect(
      await cache.readArtwork(m3ArtworkCacheKey(7, 'logoLight'), lightSha),
      _validLightLogo,
      reason: 'previous generation artwork stays intact',
    );
    _results.add({
      'id': 'feature_corrupt_art',
      'status': 'pass',
      'generation': state.generation,
      'preflightOk': true,
      'decodeOk': false,
      'artworkStored': state.artwork['logoLight'] != null,
    });

    state = await pushCase('feature_hash_mismatch_art');
    expect(state.generation, 9);
    expect(state.rejectedReason, isNull);
    final mismatchRef = state.runtime.design.artwork.ref('logoLight');
    expect(mismatchRef.sha256, 'a' * 64);
    expect(artwork[mismatchRef.url!], _validLightLogo);
    await Future<void>.delayed(const Duration(milliseconds: 150));
    state = container.read(m3ConfigControllerProvider);
    expect(state.artwork['logoLight'], isNull);
    expect(
      await cache.readArtwork(m3ArtworkCacheKey(9, 'logoLight'), 'a' * 64),
      isNull,
    );
    // Generation 7 is no longer active or previous once generation 9 is
    // committed, so its artwork was safely pruned rather than reused.
    expect(
      await cache.readArtwork(m3ArtworkCacheKey(7, 'logoLight'), lightSha),
      isNull,
    );
    expect(
      await cache.readArtwork(m3ArtworkCacheKey(8, 'logoLight'), truncSha),
      isNull,
    );
    _results.add({
      'id': 'feature_hash_mismatch_art',
      'status': 'pass',
      'generation': state.generation,
      'declaredSha256': mismatchRef.sha256,
      'servedBytes': 102904,
      'artworkStored': state.artwork['logoLight'] != null,
    });

    state = await pushCase('feature_remote_art_v2');
    expect(state.generation, 10);
    expect(state.rejectedReason, isNull);
    await _waitFor(
      container,
      (current) =>
          current.artwork['logoLight'] != null &&
          current.artwork['logoDark'] != null &&
          current.generation == 10,
    );
    state = container.read(m3ConfigControllerProvider);
    final v2LightSha = sha256.convert(_validV2LightLogo).toString();
    final v2DarkSha = sha256.convert(_validV2DarkLogo).toString();
    expect(state.artwork['logoLight'], _validV2LightLogo);
    expect(state.artwork['logoDark'], _validV2DarkLogo);
    expect(
      await cache.readArtwork(m3ArtworkCacheKey(10, 'logoLight'), v2LightSha),
      _validV2LightLogo,
    );
    expect(
      await cache.readArtwork(m3ArtworkCacheKey(10, 'logoDark'), v2DarkSha),
      _validV2DarkLogo,
    );
    _results.add({
      'id': 'feature_remote_art_v2',
      'status': 'pass',
      'generation': state.generation,
      'v2LightBytes': state.artwork['logoLight']!.length,
      'v2DarkBytes': state.artwork['logoDark']!.length,
    });

    state = await pushCase('feature_splash');
    expect(state.generation, 11);
    expect(state.runtime.design.splash.durationMs, 600);
    expect(state.runtime.design.splash.transition, 'none');
    expect(
      state.runtime.design.artwork.ref('splashLight').asset,
      'assets/brand/ramadan-splash-light.png',
    );
    expect(state.runtime.design.loader.style, 'static');
    _results.add({
      'id': 'feature_splash',
      'status': 'pass',
      'generation': state.generation,
    });

    state = await pushCase('feature_home_order');
    expect(state.generation, 12);
    expect(state.runtime.home.sections.first.titleEn, 'R07 Home');
    expect(state.runtime.home.sections[1].titleEn, 'R07 shortcuts');
    expect(state.runtime.home.sections.map((section) => section.id).toList(), [
      'header',
      'quick_access',
      'featured_card',
      'prayer',
      'ramadan',
      'journeys',
      'library_promo',
      'dua_of_day',
      'hadith_day',
      'update_banner',
      'announcement',
      'web_banner',
    ]);
    expect(
      state.runtime.home.shortcuts
          .take(4)
          .map((shortcut) => shortcut.id)
          .toList(),
      ['reading', 'academy', 'qibla', 'radio'],
    );
    _results.add({
      'id': 'feature_home_order',
      'status': 'pass',
      'generation': state.generation,
      'sections': state.runtime.home.sections.map((s) => s.id).toList(),
      'shortcutsFirst4': state.runtime.home.shortcuts
          .take(4)
          .map((s) => s.id)
          .toList(),
    });

    state = await pushCase('feature_flags');
    expect(state.generation, 13);
    expect(state.runtime.features.flags['search'], isFalse);
    expect(state.runtime.features.flags['radio'], isFalse);
    expect(state.runtime.features.flags['quran'], isTrue);
    expect(state.runtime.features.flags['academy'], isTrue);
    _results.add({
      'id': 'feature_flags',
      'status': 'pass',
      'generation': state.generation,
      'flags': state.runtime.features.flags,
    });

    state = await pushCase('feature_maintenance');
    expect(state.generation, 14);
    expect(state.runtime.features.maintenance, hasLength(1));
    const installId = '0123456789abcdef0123456789abcdef';
    expect(
      state.runtime
          .maintenanceFor(
            feature: 'radio',
            path: '/worship/cairo-radio',
            context: _client,
            now: _now,
            installId: installId,
          )
          ?.id,
      'r07-radio-maint',
    );
    expect(
      state.runtime.isRouteAllowed(
        '/worship/cairo-radio',
        context: _client,
        now: _now,
        installId: installId,
      ),
      isFalse,
    );
    const playClient = M3ClientContext(
      platform: 'android',
      channel: 'play',
      build: 306,
    );
    const futureBuild = M3ClientContext(
      platform: 'android',
      channel: 'dev',
      build: 400,
    );
    expect(
      state.runtime.maintenanceFor(
        feature: 'radio',
        path: '/worship/cairo-radio',
        context: playClient,
        now: _now,
        installId: installId,
      ),
      isNull,
    );
    expect(
      state.runtime.maintenanceFor(
        feature: 'radio',
        path: '/worship/cairo-radio',
        context: futureBuild,
        now: _now,
        installId: installId,
      ),
      isNull,
    );
    _results.add({
      'id': 'feature_maintenance',
      'status': 'pass',
      'generation': state.generation,
      'ruleId': 'r07-radio-maint',
      'devBuild306Blocked': true,
      'playChannelBlocked': false,
      'build400Blocked': false,
    });

    final lastFeatureGeneration = state.generation;
    final lastFeatureRuntime = state.runtime;
    final lastFeatureEnvelope = await cache.readActiveEnvelope();

    // 3. Independent rejection cases, each at generation > last accepted.
    for (final item in _cases.where(
      (entry) =>
          entry['outcome'] == 'reject' &&
          entry['role'] == 'reject' &&
          entry['id'] != 'reject_equal_generation',
    )) {
      final id = item['id']! as String;
      final generation = item['generation']! as int;
      expect(generation, greaterThan(lastFeatureGeneration), reason: id);
      final raw = _envelopeRaw(id);
      state = await pushCase(id);
      expect(state.generation, lastFeatureGeneration, reason: id);
      expect(state.runtime, lastFeatureRuntime, reason: id);
      expect(
        state.rejectedReason,
        'invalid_config:${item['expectedErrorClass']}',
        reason: id,
      );
      expect(await cache.readActiveEnvelope(), lastFeatureEnvelope, reason: id);
      expect(
        store.getString(m3ConfigCacheKeys.active),
        lastFeatureEnvelope,
        reason: id,
      );
      final directError = _verifyError(
        raw,
        at: _now,
        maxGeneration: lastFeatureGeneration,
      );
      expect(directError, isNotNull, reason: '$id must be rejected');
      expect(
        directError.toString(),
        contains(item['expectedErrorContains']! as String),
        reason: id,
      );
      expect(
        directError.runtimeType.toString(),
        item['expectedErrorClass'],
        reason: id,
      );
      _results.add({
        'id': id,
        'status': 'pass',
        'generation': generation,
        'lkgGeneration': state.generation,
        'directError': directError.toString(),
        'controllerRejectedReason': state.rejectedReason,
        'lkgPreserved': true,
      });
    }

    // 4. Newer valid control, replay older/equal, higher-generation rollback.
    state = await pushCase('control_next');
    expect(state.generation, 27);
    expect(state.runtime.home.sections.first.titleEn, 'R07 Next');
    expect(state.rejectedReason, isNull);
    final controlNextEnvelope = await cache.readActiveEnvelope();
    _results.add({
      'id': 'control_next',
      'status': 'pass',
      'generation': state.generation,
      'title': state.runtime.home.sections.first.titleEn,
    });

    state = await pushCase('replay_older', raw: _envelopeRaw('control'));
    expect(state.generation, 27);
    expect(state.runtime.home.sections.first.titleEn, 'R07 Next');
    expect(state.rejectedReason, 'invalid_config:FormatException');
    expect(await cache.readActiveEnvelope(), controlNextEnvelope);
    final replayError = _verifyError(
      _envelopeRaw('control'),
      at: _now,
      maxGeneration: 27,
    );
    expect(
      replayError.toString(),
      contains('Configuration replay or lower generation rejected (4 <= 27)'),
    );
    _results.add({
      'id': 'replay_older',
      'status': 'pass',
      'generation': 4,
      'lkgGeneration': state.generation,
      'directError': replayError.toString(),
      'lkgPreserved': true,
    });

    state = await pushCase('reject_equal_generation');
    expect(state.generation, 27);
    expect(state.runtime.home.sections.first.titleEn, 'R07 Next');
    expect(state.rejectedReason, 'invalid_config:FormatException');
    expect(await cache.readActiveEnvelope(), controlNextEnvelope);
    final equalError = _verifyError(
      _envelopeRaw('reject_equal_generation'),
      at: _now,
      maxGeneration: 27,
    );
    expect(
      equalError.toString(),
      contains('Configuration replay or lower generation rejected (27 <= 27)'),
    );
    _results.add({
      'id': 'reject_equal_generation',
      'status': 'pass',
      'generation': 27,
      'lkgGeneration': state.generation,
      'directError': equalError.toString(),
      'lkgPreserved': true,
    });

    state = await pushCase('rollback_high');
    expect(state.generation, 28);
    expect(state.runtime.home.sections.first.titleEn, 'Welcome');
    expect(state.runtime.home.shortcuts.first.labelEn, 'Daily reading');
    expect(state.runtime.design.pairId, 'compiled-default');
    expect(state.runtime.design.artwork.ref('logoLight').isRemote, isFalse);
    expect(state.runtime.features.flags, isEmpty);
    expect(state.runtime.features.maintenance, isEmpty);
    expect(state.rejectedReason, isNull);
    expect(store.getString(m3ConfigCacheKeys.previous), controlNextEnvelope);
    expect(await cache.readActiveEnvelope(), _envelopeRaw('rollback_high'));
    _results.add({
      'id': 'rollback_high',
      'status': 'pass',
      'generation': state.generation,
      'title': state.runtime.home.sections.first.titleEn,
      'previousGeneration': 27,
    });

    // Higher-generation rollback carrying v1 approved remote artwork.
    state = await pushCase('rollback_art_high');
    expect(state.generation, 29);
    expect(state.runtime.design.artwork.ref('logoLight').isRemote, isTrue);
    expect(
      state.runtime.design.artwork.ref('logoLight').url,
      'https://quran.abdulrahmanalsaeed.com/madar-web/r07-logo-light.png',
    );
    await _waitFor(
      container,
      (current) =>
          current.generation == 29 &&
          current.artwork['logoLight'] != null &&
          current.artwork['logoDark'] != null,
    );
    state = container.read(m3ConfigControllerProvider);
    expect(state.artwork['logoLight'], _validLightLogo);
    expect(state.artwork['logoDark'], _validDarkLogo);
    expect(
      await cache.readArtwork(m3ArtworkCacheKey(29, 'logoLight'), lightSha),
      _validLightLogo,
    );
    expect(
      await cache.readArtwork(m3ArtworkCacheKey(29, 'logoDark'), darkSha),
      _validDarkLogo,
    );
    expect(await cache.readActiveEnvelope(), _envelopeRaw('rollback_art_high'));
    _results.add({
      'id': 'rollback_art_high',
      'status': 'pass',
      'generation': state.generation,
      'v1BytesRestored': state.artwork['logoLight']!.length,
      'v1DarkBytesRestored': state.artwork['logoDark']!.length,
    });

    // 5. Network/service failures and offline keep LKG generation 29.
    for (final status in [404, 503]) {
      response = M3FetchResponse(status: status);
      await controller.refresh(now: _now);
      state = container.read(m3ConfigControllerProvider);
      expect(state.generation, 29, reason: 'HTTP $status');
      expect(state.runtime.home.sections.first.titleEn, 'Welcome');
      expect(state.artwork['logoLight'], _validLightLogo);
      expect(
        await cache.readActiveEnvelope(),
        _envelopeRaw('rollback_art_high'),
      );
      _results.add({
        'id': 'service_http_$status',
        'status': 'pass',
        'kind': 'service-network',
        'generation': state.generation,
        'lkgPreserved': true,
      });
    }
    response = const M3FetchResponse(status: 0);
    await controller.refresh(now: _now);
    state = container.read(m3ConfigControllerProvider);
    expect(state.generation, 29);
    expect(state.artwork['logoLight'], _validLightLogo);
    expect(await cache.readActiveEnvelope(), _envelopeRaw('rollback_art_high'));
    _results.add({
      'id': 'full_offline_status0_simulated',
      'status': 'pass',
      'kind': 'full-offline-simulation-only',
      'generation': state.generation,
      'lkgPreserved': true,
      'deviceNetworkSettingChanged': false,
    });

    final offlineContainer = _container(
      store: store,
      cache: cache,
      fetcher: (_, _) async => const M3FetchResponse(status: 0),
    );
    addTearDown(offlineContainer.dispose);
    state = offlineContainer.read(m3ConfigControllerProvider);
    expect(state.source, M3ConfigSource.cache);
    expect(state.generation, 29);
    expect(state.runtime.home.sections.first.titleEn, 'Welcome');
    await offlineContainer
        .read(m3ConfigControllerProvider.notifier)
        .refresh(now: _now);
    state = offlineContainer.read(m3ConfigControllerProvider);
    expect(state.generation, 29);
    expect(state.runtime.home.sections.first.titleEn, 'Welcome');
    await _waitFor(
      offlineContainer,
      (current) =>
          current.artwork['logoLight']?.length == _validLightLogo.length &&
          current.artwork['logoDark']?.length == _validDarkLogo.length,
    );
    expect(
      offlineContainer.read(m3ConfigControllerProvider).artwork['logoLight'],
      _validLightLogo,
    );
    _results.add({
      'id': 'restart_cached_offline_simulation',
      'status': 'pass',
      'source': 'cache',
      'generation': state.generation,
      'title': state.runtime.home.sections.first.titleEn,
      'cachedArtworkReloaded': true,
      'deviceNetworkSettingChanged': false,
    });

    final coldOffline = _container(
      store: InMemoryKeyValueStore(),
      cache: MemoryM3ConfigCache(),
      fetcher: (_, _) async => const M3FetchResponse(status: 0),
    );
    addTearDown(coldOffline.dispose);
    final coldState = coldOffline.read(m3ConfigControllerProvider);
    expect(coldState.source, M3ConfigSource.bundled);
    expect(coldState.generation, 0);
    _results.add({
      'id': 'empty_cache_offline_simulation',
      'status': 'pass',
      'source': 'bundled',
      'generation': 0,
    });
  });

  test('R07 time-safe validity, allowed skew, future issue and expiry boundaries', () {
    final epochSec = _meta['evaluatedAtEpoch'] as int;
    DateTime at(int seconds) => DateTime.fromMillisecondsSinceEpoch(
      (epochSec + seconds) * 1000,
      isUtc: true,
    );

    // Allowed clock skew boundary: issuedAt - now <= 300s accepted.
    final skewAllowed = _verifyAt(_envelopeRaw('boundary_skew_300'), at(0));
    expect(skewAllowed.config.generation, 30);
    final skewAllowedLater = _verifyAt(
      _envelopeRaw('boundary_skew_300'),
      at(1),
    );
    expect(skewAllowedLater.config.generation, 30);
    final skewRejected = _verifyError(
      _envelopeRaw('boundary_skew_301'),
      at: at(0),
    );
    expect(skewRejected, isA<FormatException>());
    expect(
      skewRejected.toString(),
      contains('Configuration is issued in the future'),
    );
    final skewExact = _verifyAt(_envelopeRaw('boundary_skew_301'), at(1));
    expect(skewExact.config.generation, 31);
    final skewLater = _verifyAt(_envelopeRaw('boundary_skew_301'), at(2));
    expect(skewLater.config.generation, 31);
    final skewPastBoundary = _verifyError(
      _envelopeRaw('boundary_skew_301'),
      at: at(-1),
    );
    expect(
      skewPastBoundary.toString(),
      contains('Configuration is issued in the future'),
    );

    // Expiry boundary: accepted at exact expiresAt second, rejected +1s.
    final expiryEdge = _verifyAt(_envelopeRaw('boundary_expiry_edge'), at(0));
    expect(expiryEdge.config.generation, 32);
    final beforeExpiry = _verifyAt(
      _envelopeRaw('boundary_expiry_edge'),
      at(86400 - 1),
    );
    expect(beforeExpiry.config.generation, 32);
    final exactExpiry = _verifyAt(
      _envelopeRaw('boundary_expiry_edge'),
      at(86400),
    );
    expect(exactExpiry.config.generation, 32);
    final afterExpiry = _verifyError(
      _envelopeRaw('boundary_expiry_edge'),
      at: at(86400 + 1),
    );
    expect(afterExpiry, isA<FormatException>());
    expect(afterExpiry.toString(), contains('Configuration has expired'));

    // Expired and future-issued fixtures remain invalid throughout the window.
    for (final offset in [0, 1, 86400, 30 * 86400]) {
      final expired = _verifyError(
        _envelopeRaw('reject_expired'),
        at: at(offset),
      );
      expect(expired.toString(), contains('Configuration has expired'));
      final future = _verifyError(
        _envelopeRaw('reject_future_issued'),
        at: at(offset),
      );
      expect(
        future.toString(),
        contains('Configuration is issued in the future'),
      );
    }
    final futureStill = _verifyError(
      _envelopeRaw('reject_future_issued'),
      at: at(300 * 86400),
    );
    expect(
      futureStill.toString(),
      contains('Configuration is issued in the future'),
    );
    const fiveYears = 5 * 365 * 86400;
    final futureTooEarly = _verifyError(
      _envelopeRaw('reject_future_issued'),
      at: at(fiveYears - 301),
    );
    expect(
      futureTooEarly.toString(),
      contains('Configuration is issued in the future'),
    );
    final futureExactBoundary = _verifyAt(
      _envelopeRaw('reject_future_issued'),
      at(fiveYears - 300),
    );
    expect(futureExactBoundary.config.generation, 25);

    // Valid signed fixtures stay valid for the entire 365-day test window.
    final controlEarly = _verifyAt(_envelopeRaw('control'), at(0));
    expect(controlEarly.config.generation, 4);
    final controlWindow = _verifyAt(_envelopeRaw('control'), at(364 * 86400));
    expect(controlWindow.config.generation, 4);
    final controlExactExpiry = _verifyAt(
      _envelopeRaw('control'),
      at(365 * 86400),
    );
    expect(controlExactExpiry.config.generation, 4);
    final controlExpired = _verifyError(
      _envelopeRaw('control'),
      at: at(365 * 86400 + 1),
    );
    expect(controlExpired.toString(), contains('Configuration has expired'));
    final latestFeature = _verifyAt(
      _envelopeRaw('feature_remote_art_v2'),
      at(30 * 86400),
    );
    expect(latestFeature.config.generation, 10);

    _results.add({
      'id': 'time_boundaries',
      'status': 'pass',
      'evaluatedAtEpoch': epochSec,
      'skew300Accepted': true,
      'skew301RejectedAtEpoch': true,
      'skew301AcceptedAtPlus1s': true,
      'expiryEdgeAcceptedAtExactSecond': true,
      'expiryEdgeRejectedAfterOneSecond': true,
      'expiredRejectedThroughoutWindow': true,
      'futureIssuedRejectedThroughoutWindow': true,
      'controlAcceptedThroughDay364AndExactExpiry': true,
      'validUntilEpoch': _meta['validUntilEpoch'],
    });
  });

  test('R07 file cache safely replaces artwork, prunes old files and rejects corrupt cache bytes', () async {
    final clean = Directory.systemTemp.createTempSync('madar-r07-live-');
    addTearDown(() => clean.deleteSync(recursive: true));
    final liveCache = FileM3ConfigCache(() async => clean);
    final liveStore = InMemoryKeyValueStore();
    final artwork = _artworkByUrl();
    M3FetchResponse liveResponse = const M3FetchResponse(status: 0);
    final live = _container(
      store: liveStore,
      cache: liveCache,
      fetcher: (_, _) async => liveResponse,
      artworkFetcher: (uri) async => artwork[uri.toString()],
    );
    addTearDown(live.dispose);
    final liveCtl = live.read(m3ConfigControllerProvider.notifier);
    Future<void> send(String id, int generation) async {
      liveResponse = M3FetchResponse(
        status: 200,
        body: _envelopeRaw(id),
        etag: '"r07-$generation"',
      );
      await liveCtl.refresh(now: _now);
    }

    final lightSha = sha256.convert(_validLightLogo).toString();
    final darkSha = sha256.convert(_validDarkLogo).toString();
    final v2LightSha = sha256.convert(_validV2LightLogo).toString();
    final v2DarkSha = sha256.convert(_validV2DarkLogo).toString();

    await send('feature_remote_art', 7);
    await _waitFor(
      live,
      (s) =>
          s.generation == 7 &&
          s.artwork['logoLight'] != null &&
          s.artwork['logoDark'] != null,
    );
    expect(
      await liveCache.readArtwork(m3ArtworkCacheKey(7, 'logoLight'), lightSha),
      _validLightLogo,
    );
    expect(
      await liveCache.readArtwork(m3ArtworkCacheKey(7, 'logoDark'), darkSha),
      _validDarkLogo,
    );
    final artDir = Directory('${clean.path}/m3-config/art');
    expect(artDir.listSync().whereType<File>().length, 2);

    // A corrupt-art generation in between must not add cache bytes, then a
    // newer valid generation replaces the pair and prunes superseded files.
    await send('feature_corrupt_art', 8);
    await Future<void>.delayed(const Duration(milliseconds: 150));
    expect(artDir.listSync().whereType<File>().length, 2);
    expect(live.read(m3ConfigControllerProvider).artwork['logoLight'], isNull);

    await send('feature_remote_art_v2', 10);
    await _waitFor(
      live,
      (s) =>
          s.generation == 10 &&
          s.artwork['logoLight'] != null &&
          s.artwork['logoDark'] != null,
    );
    expect(
      await liveCache.readArtwork(
        m3ArtworkCacheKey(10, 'logoLight'),
        v2LightSha,
      ),
      _validV2LightLogo,
    );
    expect(
      await liveCache.readArtwork(m3ArtworkCacheKey(10, 'logoDark'), v2DarkSha),
      _validV2DarkLogo,
    );
    final activeFiles = artDir
        .listSync()
        .whereType<File>()
        .map((f) => f.uri.pathSegments.last)
        .toSet();
    // Only the active generation's two artwork files remain; superseded
    // generation 7 artwork was pruned safely after activation.
    expect(activeFiles, hasLength(2));
    String artFileName(String key) => '${sha256.convert(utf8.encode(key))}.bin';
    expect(
      activeFiles,
      contains(artFileName(m3ArtworkCacheKey(10, 'logoLight'))),
    );
    expect(
      activeFiles,
      contains(artFileName(m3ArtworkCacheKey(10, 'logoDark'))),
    );
    expect(
      await liveCache.readArtwork(m3ArtworkCacheKey(7, 'logoLight'), lightSha),
      isNull,
    );

    // Corrupt on-disk cache bytes are refused on read; valid cache stays.
    final darkFile = File(
      '${artDir.path}/${artFileName(m3ArtworkCacheKey(10, 'logoDark'))}',
    );
    expect(darkFile.existsSync(), isTrue);
    darkFile.writeAsBytesSync(<int>[1, 2, 3, 4]);
    expect(
      await liveCache.readArtwork(m3ArtworkCacheKey(10, 'logoDark'), v2DarkSha),
      isNull,
    );
    expect(
      await liveCache.readArtwork(
        m3ArtworkCacheKey(10, 'logoLight'),
        v2LightSha,
      ),
      _validV2LightLogo,
    );
    _results.add({
      'id': 'file_cache_replace_prune_corrupt',
      'status': 'pass',
      'v1Files': 2,
      'v2FilesAfterPrune': activeFiles.length,
      'corruptCacheRejected': true,
    });
  });
}
