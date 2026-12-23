import 'dart:async';
import 'dart:convert';
import 'dart:math' as math;
import 'dart:typed_data' show BytesBuilder;

import 'package:crypto/crypto.dart';
import 'package:flutter/foundation.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;

import '../storage/key_value_store.dart';
import '../storage/storage_providers.dart';
import 'm3_asset_validation.dart';
import 'm3_config.dart';
import 'm3_config_cache.dart';
import 'm3_config_cache_base.dart';
import 'm3_crypto.dart';
import 'm3_delta.dart';
import 'm3_design.dart';

class M3FetchResponse {
  const M3FetchResponse({required this.status, this.body = '', this.etag});

  final int status;
  final String body;
  final String? etag;
}

typedef M3ConfigFetcher = Future<M3FetchResponse> Function(
  Uri uri,
  String? etag,
);
typedef M3ArtworkFetcher = Future<Uint8List?> Function(Uri uri);
typedef M3RetryScheduler = Timer Function(Duration delay, void Function() run);

enum M3ConfigSource { bundled, cache, remote, preview }

const m3ConfigCacheKeys = (
  active: 'm3.config.active.v1',
  previous: 'm3.config.previous.v1',
  meta: 'm3.config.meta.v1',
  installId: 'm3.install.id.v1',
);

/// Bounded background refresh policy. Release builds default to an
/// auto-refresh with a low-frequency interval and capped exponential retry;
/// debug/test builds default to manual refresh unless explicitly overridden.
class M3RefreshPolicy {
  const M3RefreshPolicy({
    required this.autoRefresh,
    required this.refreshInterval,
    required this.baseRetryDelay,
    required this.maxRetryDelay,
  });

  factory M3RefreshPolicy.fromEnvironment() {
    final interval = const int.fromEnvironment(
      'MADAR_CONFIG_REFRESH_SECONDS',
      defaultValue: 21600,
    ).clamp(900, 86400);
    final base = const int.fromEnvironment(
      'MADAR_CONFIG_RETRY_SECONDS',
      defaultValue: 30,
    ).clamp(1, 3600);
    final max = const int.fromEnvironment(
      'MADAR_CONFIG_RETRY_MAX_SECONDS',
      defaultValue: 1800,
    ).clamp(base, 21600);
    return M3RefreshPolicy(
      autoRefresh: const bool.fromEnvironment(
        'MADAR_CONFIG_AUTO_REFRESH',
        defaultValue: !kDebugMode && bool.fromEnvironment('MADAR_F1_ENABLED'),
      ),
      refreshInterval: Duration(seconds: interval),
      baseRetryDelay: Duration(seconds: base),
      maxRetryDelay: Duration(seconds: max),
    );
  }

  final bool autoRefresh;
  final Duration refreshInterval;
  final Duration baseRetryDelay;
  final Duration maxRetryDelay;
}

final m3RefreshPolicyProvider = Provider<M3RefreshPolicy>(
  (_) => M3RefreshPolicy.fromEnvironment(),
);

final m3RetrySchedulerProvider = Provider<M3RetryScheduler>((_) => Timer.new);

class M3ConfigState {
  const M3ConfigState({
    required this.runtime,
    required this.source,
    required this.generation,
    required this.installId,
    this.envelopeJson,
    this.lastVerifiedAt,
    this.rejectedReason,
    this.artwork = const {},
    this.busy = false,
  });

  final M3RuntimeConfig runtime;
  final M3ConfigSource source;
  final int generation;
  final String installId;
  final String? envelopeJson;
  final DateTime? lastVerifiedAt;
  final String? rejectedReason;
  final Map<String, Uint8List> artwork;
  final bool busy;

  bool get isPreview => source == M3ConfigSource.preview;

  M3ConfigState copyWith({
    M3RuntimeConfig? runtime,
    M3ConfigSource? source,
    int? generation,
    String? installId,
    String? envelopeJson,
    bool clearEnvelope = false,
    DateTime? lastVerifiedAt,
    String? rejectedReason,
    bool clearRejected = false,
    Map<String, Uint8List>? artwork,
    bool? busy,
  }) => M3ConfigState(
    runtime: runtime ?? this.runtime,
    source: source ?? this.source,
    generation: generation ?? this.generation,
    installId: installId ?? this.installId,
    envelopeJson: clearEnvelope ? null : (envelopeJson ?? this.envelopeJson),
    lastVerifiedAt: lastVerifiedAt ?? this.lastVerifiedAt,
    rejectedReason: clearRejected
        ? null
        : (rejectedReason ?? this.rejectedReason),
    artwork: artwork ?? this.artwork,
    busy: busy ?? this.busy,
  );
}

final m3ConfigCacheProvider = Provider<M3ConfigCache>(
  (_) => createPlatformM3ConfigCache(),
);

final m3PinnedKeysProvider = Provider<M3KeyRegistry>(
  (_) => M3KeyRegistry.fromEnvironment(),
);

final m3ClientContextProvider = Provider<M3ClientContext>(
  (_) => M3ClientContext.current(),
);

final m3ConfigEndpointProvider = Provider<Uri>(
  (_) => Uri.parse(
    const String.fromEnvironment(
      'MADAR_CONFIG_URL',
      defaultValue:
          'https://quran.abdulrahmanalsaeed.com/admin/?feed=m3-config',
    ),
  ),
);

final m3PreviewEndpointProvider = Provider<Uri>(
  (_) => Uri.parse(
    const String.fromEnvironment(
      'MADAR_PREVIEW_URL',
      defaultValue:
          'https://quran.abdulrahmanalsaeed.com/admin/?feed=m3-preview',
    ),
  ),
);

Future<M3FetchResponse> defaultM3ConfigFetch(Uri uri, String? etag) async {
  final client = http.Client();
  try {
    final request = http.Request('GET', uri)
      ..followRedirects = false
      ..headers['Accept'] = 'application/json';
    if (etag != null) {
      request.headers['If-None-Match'] = etag;
      request.headers['X-If-None-Match'] = etag;
    }
    final streamed = await client
        .send(request)
        .timeout(const Duration(seconds: 6));
    final status = streamed.statusCode;
    if (status == 304) {
      await streamed.stream.listen(null).cancel();
      return M3FetchResponse(
        status: 304,
        etag: streamed.headers['etag'] ?? etag,
      );
    }
    if (status != 200) {
      await streamed.stream.listen(null).cancel();
      return M3FetchResponse(status: status);
    }
    final type = streamed.headers['content-type']?.split(';').first.trim();
    if (type != 'application/json' || (streamed.contentLength ?? 0) > 600000) {
      await streamed.stream.listen(null).cancel();
      return const M3FetchResponse(status: 404);
    }
    final bytes = <int>[];
    await for (final chunk in streamed.stream.timeout(
      const Duration(seconds: 6),
    )) {
      if (bytes.length + chunk.length > 600000) {
        return const M3FetchResponse(status: 404);
      }
      bytes.addAll(chunk);
    }
    return M3FetchResponse(
      status: 200,
      body: utf8.decode(bytes),
      etag: streamed.headers['etag'],
    );
  } on Object {
    return const M3FetchResponse(status: 0);
  } finally {
    client.close();
  }
}

final m3ConfigFetcherProvider = Provider<M3ConfigFetcher>(
  (_) => defaultM3ConfigFetch,
);

Future<Uint8List?> m3ReadArtwork(http.Client client, Uri uri) async {
  if (uri.scheme != 'https' ||
      uri.host != 'quran.abdulrahmanalsaeed.com' ||
      uri.port != 443 ||
      uri.userInfo.isNotEmpty) {
    return null;
  }
  final req = http.Request('GET', uri)
    ..followRedirects = false
    ..headers['Accept'] = 'image/*';
  final response = await client.send(req);
  final type = response.headers['content-type']
      ?.split(';')
      .first
      .trim()
      .toLowerCase();
  final expected = uri.path.toLowerCase().endsWith('.png')
      ? 'image/png'
      : uri.path.toLowerCase().endsWith('.webp')
      ? 'image/webp'
      : 'image/jpeg';
  if (response.statusCode != 200 ||
      type != expected ||
      (response.contentLength ?? 0) > m3MaxArtworkBytes) {
    await response.stream.listen(null).cancel();
    return null;
  }
  final bytes = BytesBuilder(copy: false);
  await for (final chunk in response.stream) {
    if (bytes.length + chunk.length > m3MaxArtworkBytes) return null;
    bytes.add(chunk);
  }
  if (bytes.isEmpty ||
      (response.contentLength != null &&
          bytes.length != response.contentLength)) {
    return null;
  }
  return bytes.takeBytes();
}

Future<Uint8List?> defaultM3ArtworkFetch(Uri uri) async {
  final client = http.Client();
  try {
    return await m3ReadArtwork(client, uri).timeout(const Duration(seconds: 8));
  } on Object {
    return null;
  } finally {
    client.close();
  }
}

final m3ArtworkFetcherProvider = Provider<M3ArtworkFetcher>(
  (_) => defaultM3ArtworkFetch,
);

final m3SafeKeyValueStoreProvider = Provider<KeyValueStore?>((ref) {
  try {
    return ref.watch(keyValueStoreProvider);
  } on Object {
    return null;
  }
});

final m3ConfigControllerProvider =
    NotifierProvider<M3ConfigController, M3ConfigState>(M3ConfigController.new);

/// Optional in-memory override for isolated widget tests and private previews.
final m3RuntimeOverrideProvider = Provider<M3RuntimeConfig?>((_) => null);

final m3RuntimeConfigProvider = Provider<M3RuntimeConfig>(
  (ref) =>
      ref.watch(m3RuntimeOverrideProvider) ??
      ref.watch(m3ConfigControllerProvider.select((state) => state.runtime)),
);

final m3ConfigStateProvider = Provider<M3ConfigState>(
  (ref) => ref.watch(m3ConfigControllerProvider),
);

Map<String, M3ArtworkRef> m3RemoteReferences(M3RuntimeConfig runtime) {
  final cards = runtime.home.cards;
  return {
    for (final slot in m3ArtworkSlots)
      if (runtime.design.artwork.ref(slot).isRemote)
        slot: runtime.design.artwork.ref(slot),
    if (runtime.home.enabled)
      for (var index = 0; index < cards.length; index++)
        if (cards[index].visible && cards[index].asset.isRemote)
          'card$index': cards[index].asset,
    // Ahead of the season, so that it opens complete without a connection.
    for (final campaign in runtime.campaigns)
      for (final picture in campaign.pictures) ?picture.key: picture.ref,
    for (final layout in runtime.layouts.values)
      for (final block in layout)
        for (final part in block.all) ?part.picture?.key: part.picture!.ref,
    for (final picture in runtime.style.all) ?picture.key: picture.ref,
  };
}

class M3ConfigController extends Notifier<M3ConfigState> {
  bool _refreshing = false;
  String? _etag;
  DateTime? _lastResume;
  bool _resetting = false;
  Future<void>? _committing;
  Future<void>? _restoring;
  bool _loadingPreview = false;
  bool _disposed = false;
  Timer? _backgroundTimer;
  int _retryAttempt = 0;
  int _previewSerial = 0;

  @override
  M3ConfigState build() {
    _disposed = false;
    _etag = null;
    _restoring = null;
    _lastResume = null;
    _refreshing = false;
    ref.watch(m3ConfigEndpointProvider);
    ref.onDispose(_dispose);
    final store = ref.watch(m3SafeKeyValueStoreProvider);
    if (store == null) {
      return M3ConfigState(
        runtime: M3RuntimeConfig.bundled,
        source: M3ConfigSource.bundled,
        generation: 0,
        installId: '',
      );
    }
    final cache = ref.watch(m3ConfigCacheProvider);
    final keys = ref.watch(m3PinnedKeysProvider);
    final context = ref.watch(m3ClientContextProvider);
    final installId = _loadInstallId(store);

    // A preview launch starts from bundled defaults and never overlays the
    // published cache: a private draft cannot leak through the preview.
    final previewToken = Uri.base.queryParameters['m3_preview'];
    if (previewToken != null && previewToken.isNotEmpty) {
      unawaited(Future<void>.microtask(() => _startPreview(previewToken)));
      return M3ConfigState(
        runtime: M3RuntimeConfig.bundled,
        source: M3ConfigSource.bundled,
        generation: 0,
        installId: installId,
      );
    }

    // Explicit legacy builds must not activate a previously installed F1 cache.
    if (const bool.hasEnvironment('MADAR_F1_ENABLED') &&
        !const bool.fromEnvironment('MADAR_F1_ENABLED')) {
      return M3ConfigState(
        runtime: M3RuntimeConfig.bundled,
        source: M3ConfigSource.bundled,
        generation: 0,
        installId: installId,
      );
    }
    final cached = _loadSynchronousCache(store, keys, context, installId);
    if (cached != null) {
      unawaited(
        Future<void>.microtask(
          () => _loadCachedArtwork(cached.runtime, cache, cached.generation),
        ),
      );
      // The file commit can outlive an interrupted preference mirror write.
      _restoring = Future<void>.microtask(
        () => _restoreFromCache(cache, keys, context, installId),
      );
      // A synchronous LKG speeds up startup but must never suppress the
      // background check for a newer signed generation.
      _scheduleBackground(Duration.zero, duringBuild: true);
      return cached;
    }
    // Files are a durability backstop when the preferences mirror is absent.
    _restoring = _restoreFromCache(cache, keys, context, installId);
    _scheduleBackground(Duration.zero, duringBuild: true);
    return M3ConfigState(
      runtime: M3RuntimeConfig.bundled,
      source: M3ConfigSource.bundled,
      generation: 0,
      installId: installId,
    );
  }

  void _dispose() {
    _disposed = true;
    _backgroundTimer?.cancel();
    _backgroundTimer = null;
    _previewSerial++;
  }

  void _scheduleBackground(Duration delay, {bool duringBuild = false}) {
    if (_disposed || !ref.mounted) return;
    final policy = ref.read(m3RefreshPolicyProvider);
    if (!policy.autoRefresh) return;
    if (!duringBuild && state.isPreview) return;
    _backgroundTimer?.cancel();
    final scheduler = ref.read(m3RetrySchedulerProvider);
    _backgroundTimer = scheduler(delay, () {
      _backgroundTimer = null;
      if (_disposed || !ref.mounted || state.isPreview) return;
      unawaited(_runBackgroundRefresh());
    });
  }

  Future<void> _runBackgroundRefresh({DateTime? now}) async {
    final serial = _previewSerial;
    final ok = await _refreshInternal(now: now);
    if (serial != _previewSerial) return;
    if (_disposed || !ref.mounted || state.isPreview) return;
    final policy = ref.read(m3RefreshPolicyProvider);
    if (!policy.autoRefresh) return;
    if (ok) {
      _retryAttempt = 0;
      _scheduleBackground(policy.refreshInterval);
      return;
    }
    _retryAttempt = math.min(_retryAttempt + 1, 16);
    final factor = 1 << math.min(_retryAttempt - 1, 10);
    final baseMs = math.max(policy.baseRetryDelay.inMilliseconds, 1000);
    final capMs = math.max(policy.maxRetryDelay.inMilliseconds, baseMs);
    final delayMs = math.min(baseMs * factor, capMs);
    _scheduleBackground(Duration(milliseconds: delayMs));
  }

  /// Called by the app lifecycle observer when the app becomes visible again.
  /// Deduplicated with any in-flight refresh and never runs for a preview.
  Future<void> onAppResumed({DateTime? now}) async {
    if (_disposed || !ref.mounted || state.isPreview) return;
    if (!ref.read(m3RefreshPolicyProvider).autoRefresh) return;
    if (ref.read(m3SafeKeyValueStoreProvider) == null ||
        _refreshing ||
        _loadingPreview ||
        _resetting) {
      return;
    }
    final at = now ?? DateTime.now();
    if (_lastResume != null &&
        at.difference(_lastResume!).abs() < const Duration(seconds: 30)) {
      return;
    }
    _lastResume = at;
    _backgroundTimer?.cancel();
    _backgroundTimer = null;
    await _runBackgroundRefresh(now: now);
  }

  String _loadInstallId(KeyValueStore store) {
    final existing = store.getString(m3ConfigCacheKeys.installId);
    if (existing != null && RegExp(r'^[a-f0-9]{32}$').hasMatch(existing)) {
      return existing;
    }
    return '';
  }

  /// A random, non-personal local cohort id is created only when remote
  /// configuration is actually checked. Local reminders/bookmarks carry no
  /// identifier and bundled startup writes no new preference.
  Future<String> _ensureInstallId(KeyValueStore store) async {
    if (RegExp(r'^[a-f0-9]{32}$').hasMatch(state.installId)) {
      return state.installId;
    }
    final random = math.Random.secure();
    final id = List<int>.generate(
      16,
      (b) => random.nextInt(256),
    ).map((b) => b.toRadixString(16).padLeft(2, '0')).join();
    try {
      await store.setString(m3ConfigCacheKeys.installId, id);
    } on Object {
      // The in-memory id still makes this session's cohort deterministic.
    }
    if (ref.mounted) {
      state = state.copyWith(installId: id);
    }
    return id;
  }

  DateTime? _metaVerified(String? raw, int generation) {
    if (raw == null) return null;
    try {
      final decoded = jsonDecode(raw);
      if (decoded is Map &&
          decoded['generation'] == generation &&
          decoded['lastVerifiedAt'] is int) {
        return DateTime.fromMillisecondsSinceEpoch(
          decoded['lastVerifiedAt'] as int,
          isUtc: true,
        );
      }
    } on Object {
      // Corrupt metadata falls back to the config's verified generation time.
    }
    return null;
  }

  M3ConfigState? _loadSynchronousCache(
    KeyValueStore store,
    M3KeyRegistry keys,
    M3ClientContext context,
    String installId,
  ) {
    final meta = store.getString(m3ConfigCacheKeys.meta);
    for (final key in [m3ConfigCacheKeys.active, m3ConfigCacheKeys.previous]) {
      final raw = store.getString(key);
      if (raw == null || raw.isEmpty) continue;
      try {
        final verified = M3EnvelopeVerifier.verifyJson(
          raw,
          keys: keys,
          context: context,
          maxGeneration: 0,
        );
        if (!verified.config.rollout.eligible(installId)) continue;
        final generation = verified.config.generation;
        if (meta != null && key == m3ConfigCacheKeys.active) {
          try {
            final data = jsonDecode(meta);
            if (data is Map &&
                data['generation'] == generation &&
                data['feed'] == _feedId() &&
                data['digest'] == _digest(raw)) {
              _etag = _validTag(data['etag']);
            }
          } on FormatException {
            // Missing validators only require an unconditional fetch.
          }
        }
        return M3ConfigState(
          runtime: verified.config,
          source: M3ConfigSource.cache,
          generation: generation,
          envelopeJson: raw,
          lastVerifiedAt: _metaVerified(meta, generation),
          installId: installId,
        );
      } on Object {
        continue;
      }
    }
    return null;
  }

  Future<void> _restoreFromCache(
    M3ConfigCache cache,
    M3KeyRegistry keys,
    M3ClientContext context,
    String installId,
  ) async {
    try {
      final serial = _previewSerial;
      for (final read in [
        cache.readActiveEnvelope,
        cache.readPreviousEnvelope,
      ]) {
        final raw = await read();
        if (!ref.mounted || serial != _previewSerial) return;
        if (raw == null || raw.isEmpty) continue;
        try {
          final verified = M3EnvelopeVerifier.verifyJson(
            raw,
            keys: keys,
            context: context,
            maxGeneration: 0,
          );
          if (!verified.config.rollout.eligible(installId)) continue;
          if (!ref.mounted ||
              state.source == M3ConfigSource.preview ||
              state.generation >= verified.config.generation) {
            return;
          }
          _etag = null;
          state = M3ConfigState(
            runtime: verified.config,
            source: M3ConfigSource.cache,
            generation: verified.config.generation,
            envelopeJson: raw,
            lastVerifiedAt: state.lastVerifiedAt,
            installId: installId,
            artwork: const {},
          );
          await _loadCachedArtwork(
            verified.config,
            cache,
            verified.config.generation,
          );
          return;
        } on Object {
          continue;
        }
      }
    } on Object {
      // Damaged storage is ignored; bundled defaults remain available.
    }
  }

  Future<void> _loadCachedArtwork(
    M3RuntimeConfig runtime,
    M3ConfigCache cache,
    int generation,
  ) async {
    final artwork = <String, Uint8List>{};
    for (final entry in m3RemoteReferences(runtime).entries) {
      final slot = entry.key;
      final ref = entry.value;
      final expected = ref.sha256!;
      final bytes = await cache.readArtwork(
        m3ArtworkCacheKey(generation, slot),
        expected,
      );
      if (bytes != null &&
          m3ValidateArtworkBytes(
            bytes,
            sha256: expected,
            uri: Uri.tryParse(ref.url!),
          ).ok) {
        artwork[slot] = bytes;
      }
    }
    if (ref.mounted && !state.isPreview && state.generation == generation) {
      state = state.copyWith(
        artwork: Map.unmodifiable({...artwork, ...state.artwork}),
      );
    }
  }

  /// Stages optional remote decoration bytes per generation. Missing or
  /// damaged decoration never blocks the signed config itself: the bundled
  /// fallback stays visible and the next resume/refresh retries the residue.
  Future<void> _syncArtwork(
    M3RuntimeConfig runtime,
    int generation, {
    int previous = 0,
  }) async {
    if (runtime.preview || generation < 1) return;
    final serial = _previewSerial;
    bool current() =>
        ref.mounted &&
        serial == _previewSerial &&
        state.generation == generation &&
        !state.isPreview;
    final cache = ref.read(m3ConfigCacheProvider);
    final fetcher = ref.read(m3ArtworkFetcherProvider);
    final artwork = <String, Uint8List>{};
    for (final entry in m3RemoteReferences(runtime).entries) {
      final slot = entry.key;
      final ref = entry.value;
      final expected = ref.sha256!;
      final key = m3ArtworkCacheKey(generation, slot);
      var bytes = await cache.readArtwork(key, expected);
      if (bytes == null ||
          !m3ValidateArtworkBytes(
            bytes,
            sha256: expected,
            uri: Uri.tryParse(ref.url!),
          ).ok) {
        bytes = null;
        if (!current()) return;
        final prior =
            state.artwork[slot] ??
            // Right after a start the pictures of the release before may still
            // be on disk only. An unchanged picture is never fetched again.
            (previous < 1
                ? null
                : await cache.readArtwork(
                    m3ArtworkCacheKey(previous, slot),
                    expected,
                  ));
        if (!current()) return;
        final fetched =
            prior != null && m3ValidateArtworkBytes(prior, sha256: expected).ok
            ? prior
            : await fetcher(Uri.parse(ref.url!));
        if (!current()) return;
        if (fetched != null &&
            m3ValidateArtworkBytes(
              fetched,
              sha256: expected,
              uri: Uri.parse(ref.url!),
            ).ok) {
          if (await cache.cacheArtwork(key, fetched, expected)) {
            bytes = fetched;
          }
        }
      }
      if (bytes != null) artwork[slot] = bytes;
    }
    if (ref.mounted &&
        !state.isPreview &&
        state.generation == generation &&
        serial == _previewSerial &&
        artwork.length <= m3MaxArtworkSlots) {
      state = state.copyWith(artwork: Map.unmodifiable(artwork));
    }
  }

  Future<void> _syncPreviewArtwork(M3RuntimeConfig runtime, int serial) async {
    final fetcher = ref.read(m3ArtworkFetcherProvider);
    final artwork = <String, Uint8List>{};
    for (final entry in m3RemoteReferences(runtime).entries) {
      final slot = entry.key;
      final ref = entry.value;
      final expected = ref.sha256!;
      final uri = Uri.parse(ref.url!);
      final fetched = await fetcher(uri);
      if (fetched != null &&
          await m3DecodableArtwork(fetched, sha256: expected, uri: uri)) {
        artwork[slot] = fetched;
      }
    }
    if (ref.mounted &&
        !_disposed &&
        serial == _previewSerial &&
        state.isPreview) {
      // Memory only: a preview never writes the published artwork cache.
      state = state.copyWith(artwork: Map.unmodifiable(artwork));
    }
  }

  Uri _configUri() {
    final endpoint = ref.read(m3ConfigEndpointProvider);
    final context = ref.read(m3ClientContextProvider);
    return endpoint.replace(
      queryParameters: {
        ...endpoint.queryParameters,
        'feed': 'm3-config',
        'channel': context.channel,
        'platform': context.platform,
        'renderer': context.renderer,
        'build': '${context.build}',
        'schema': '${context.schemaVersion}',
      },
    );
  }

  /// The same address, naming the release already held so that a server which
  /// knows how may answer with the difference. Others ignore both fields.
  Uri _differenceUri(String base) {
    final uri = _configUri();
    return uri.replace(
      queryParameters: {...uri.queryParameters, 'delta': '1', 'base': base},
    );
  }

  /// Asynchronous refresh. It never blocks startup and any rejection keeps the
  /// last verified local release (or bundled defaults).
  Future<void> refresh({DateTime? now}) async {
    await _refreshInternal(now: now);
  }

  String _digestBytes(Uint8List bytes) => sha256.convert(bytes).toString();
  String _digest(String raw) => sha256.convert(utf8.encode(raw)).toString();
  String _feedId() => _digest(_configUri().toString());
  String? _validTag(Object? tag) =>
      tag is String && RegExp(r'^"[!-~]{1,160}"$').hasMatch(tag) ? tag : null;

  Future<void> _saveMeta(
    KeyValueStore store,
    int generation,
    String raw,
    DateTime at,
    String? tag,
  ) async {
    try {
      await store.setString(
        m3ConfigCacheKeys.meta,
        jsonEncode({
          'generation': generation,
          'lastVerifiedAt': at.millisecondsSinceEpoch,
          'digest': _digest(raw),
          'feed': _feedId(),
          'etag': tag,
        }),
      );
    } on Object {
      // The signed envelope remains usable without conditional requests.
    }
  }

  String? _unusableBase;

  /// A complete release for any 200 answer: the answer itself, or the target
  /// rebuilt from a difference. Null when a difference cannot be used.
  M3FetchResponse? _complete(
    M3FetchResponse response,
    String held,
    M3KeyRegistry keys,
    M3ClientContext context,
    DateTime? now,
  ) {
    if (!response.body.contains('"madar-config-delta"')) return response;
    try {
      final decoded = jsonDecode(response.body);
      if (!M3ConfigDelta.isDelta(decoded)) return response;
      final body = M3ConfigDelta.rebuild(
        (decoded as Map).cast<String, Object?>(),
        baseEnvelope: held,
        baseGeneration: state.generation,
        keys: keys,
        context: context,
        now: now,
      );
      // The target's own signature decides, exactly as for a complete answer.
      M3EnvelopeVerifier.verifyJson(
        body,
        keys: keys,
        context: context,
        maxGeneration: state.generation,
        now: now,
      );
      return M3FetchResponse(status: 200, etag: response.etag, body: body);
    } on Object {
      return null;
    }
  }

  Future<bool> _refreshInternal({DateTime? now}) async {
    if (_disposed ||
        _refreshing ||
        _resetting ||
        _loadingPreview ||
        state.busy ||
        state.isPreview) {
      return false;
    }
    final store = ref.read(m3SafeKeyValueStoreProvider);
    if (store == null) return false;
    final serial = _previewSerial;
    bool current() => ref.mounted && !_disposed && serial == _previewSerial;
    _refreshing = true;
    state = state.copyWith(busy: true);
    try {
      if (_restoring != null) await _restoring;
      if (!current()) return false;
      final keys = ref.read(m3PinnedKeysProvider);
      final context = ref.read(m3ClientContextProvider);
      final cache = ref.read(m3ConfigCacheProvider);
      final fetcher = ref.read(m3ConfigFetcherProvider);
      final sent = _etag;
      final raw = state.envelopeJson;
      final held = state.generation > 0 ? M3ConfigDelta.baseOf(raw) : null;
      final base = held == _unusableBase ? null : held;
      var response = await fetcher(
        base == null ? _configUri() : _differenceUri(base),
        sent,
      );
      if (!current()) return false;
      if (response.status == 200 && base != null) {
        final complete = _complete(response, raw!, keys, context, now);
        if (complete == null) {
          // The difference could not be used. The complete signed release is
          // asked for at once; the release on screen has not been touched. Until
          // another release is held, no difference from this one is asked again.
          _unusableBase = base;
          response = await fetcher(_configUri(), null);
          if (!current()) return false;
        } else {
          response = complete;
        }
      }
      final unchanged =
          response.status == 200 &&
          M3ConfigDelta.sameRelease(response.body, raw);
      if (response.status == 304 || unchanged) {
        final tag = _validTag(response.etag);
        if (raw == null ||
            state.generation < 1 ||
            (response.status == 304 &&
                (sent == null || (response.etag != null && sent != tag)))) {
          _etag = null;
          return false;
        }
        // Never lower the replay floor for a different document. Revalidate
        // the exact local bytes, including expiry, pin and build eligibility.
        final verified = M3EnvelopeVerifier.verifyJson(
          raw,
          keys: keys,
          context: context,
          maxGeneration: 0,
          allowPreview: false,
          now: now,
        );
        if (verified.config.generation != state.generation ||
            !verified.config.rollout.eligible(state.installId)) {
          return false;
        }
        final at = (now ?? DateTime.now()).toUtc();
        _etag = response.status == 304 ? sent : tag;
        await _saveMeta(store, state.generation, raw, at, _etag);
        if (!current()) return false;
        state = state.copyWith(
          busy: false,
          lastVerifiedAt: at,
          clearRejected: true,
        );
        unawaited(_syncArtwork(state.runtime, state.generation));
        return true;
      }
      if (response.status != 200) {
        state = state.copyWith(busy: false);
        return false;
      }
      final M3VerifiedEnvelope verified;
      try {
        verified = M3EnvelopeVerifier.verifyJson(
          response.body,
          keys: keys,
          context: context,
          maxGeneration: state.generation,
          allowPreview: false,
          now: now,
        );
      } on Object catch (error) {
        state = state.copyWith(
          busy: false,
          rejectedReason: 'invalid_config:${error.runtimeType}',
        );
        return false;
      }
      final installId = await _ensureInstallId(store);
      if (!current()) return false;
      if (!verified.config.rollout.eligible(installId)) {
        if (ref.mounted) {
          state = state.copyWith(busy: false, rejectedReason: 'rollout_cohort');
        }
        return false;
      }
      final envelopeSha = sha256.convert(utf8.encode(response.body)).toString();
      final generation = verified.config.generation;
      // Stage and atomically activate the durable generation first. If the
      // disk is full or interrupted, the old pointer and LKG stay untouched.
      final committed = Completer<void>();
      _committing = committed.future;
      try {
        final cached = await cache.activate(
          envelopeJson: response.body,
          generation: generation,
          sha256: envelopeSha,
        );
        if (!cached.ok) {
          if (ref.mounted) {
            state = state.copyWith(
              busy: false,
              rejectedReason: 'storage_${cached.error ?? 'failed'}',
            );
          }
          return false;
        }
        final verifiedAt = (now ?? DateTime.now()).toUtc();
        try {
          if (state.envelopeJson != null && state.generation > 0) {
            await store.setString(
              m3ConfigCacheKeys.previous,
              state.envelopeJson!,
            );
          }
          await store.setString(m3ConfigCacheKeys.active, response.body);
          await _saveMeta(
            store,
            generation,
            response.body,
            verifiedAt,
            _validTag(response.etag),
          );
        } on Object {
          // File cache is atomic; in-memory activation still improves this
          // session while the next launch safely uses bundled defaults.
        }
        if (!current()) return false;
        final references = m3RemoteReferences(verified.config);
        final previous = state.generation;
        _etag = _validTag(response.etag);
        state = state.copyWith(
          runtime: verified.config,
          source: M3ConfigSource.remote,
          generation: generation,
          envelopeJson: response.body,
          lastVerifiedAt: verifiedAt,
          clearRejected: true,
          busy: false,
          artwork: {
            for (final entry in state.artwork.entries)
              if (references[entry.key]?.sha256 == _digestBytes(entry.value))
                entry.key: entry.value,
          },
        );
        unawaited(
          _syncArtwork(verified.config, generation, previous: previous),
        );
        return true;
      } finally {
        committed.complete();
        _committing = null;
      }
    } on Object catch (error) {
      if (current()) {
        _etag = null;
        state = state.copyWith(
          rejectedReason: 'refresh_failed:${error.runtimeType}',
        );
      }
      return false;
    } finally {
      if (current()) {
        _refreshing = false;
        if (state.busy) state = state.copyWith(busy: false);
      }
    }
  }

  Future<void> resetLocal() async {
    if (_resetting) return;
    _resetting = true;
    _refreshing = false;
    _lastResume = null;
    try {
      await _resetLocal();
    } finally {
      _resetting = false;
    }
  }

  Future<void> _resetLocal() async {
    _backgroundTimer?.cancel();
    _backgroundTimer = null;
    _retryAttempt = 0;
    _previewSerial++;
    if (state.isPreview) {
      // A private preview resets only its in-memory projection.
      if (ref.mounted) {
        state = M3ConfigState(
          runtime: M3RuntimeConfig.bundled,
          source: M3ConfigSource.bundled,
          generation: 0,
          installId: state.installId,
        );
      }
      return;
    }
    if (_committing != null) await _committing;
    if (!ref.mounted) return;
    await ref.read(m3ConfigCacheProvider).reset();
    final store = ref.read(m3SafeKeyValueStoreProvider);
    if (store != null) {
      for (final key in [
        m3ConfigCacheKeys.active,
        m3ConfigCacheKeys.previous,
        m3ConfigCacheKeys.meta,
      ]) {
        try {
          await store.remove(key);
        } on Object {
          // Resetting in memory below still returns the app to bundled defaults.
        }
      }
    }
    _etag = null;
    if (ref.mounted) {
      state = M3ConfigState(
        runtime: M3RuntimeConfig.bundled,
        source: M3ConfigSource.bundled,
        generation: 0,
        installId: state.installId,
      );
    }
  }

  Future<void> _startPreview(String token) async {
    if (_loadingPreview) return;
    _loadingPreview = true;
    _backgroundTimer?.cancel();
    _backgroundTimer = null;
    try {
      await loadPreview(token);
    } finally {
      _loadingPreview = false;
    }
  }

  /// Loads a private draft envelope into memory only. It is never written to
  /// preferences or the generation cache, and its artwork is memory-only.
  Future<void> loadPreview(String token, {DateTime? now}) async {
    _backgroundTimer?.cancel();
    _backgroundTimer = null;
    _retryAttempt = 0;
    _refreshing = false;
    final serial = ++_previewSerial;
    if (token.isEmpty || !RegExp(r'^[a-f0-9]{48}$').hasMatch(token)) {
      if (ref.mounted) {
        state = M3ConfigState(
          runtime: M3RuntimeConfig.bundled,
          source: M3ConfigSource.bundled,
          generation: 0,
          installId: state.installId,
          rejectedReason: 'preview_denied',
        );
      }
      return;
    }
    final endpoint = ref.read(m3PreviewEndpointProvider);
    final uri = endpoint.replace(
      queryParameters: {
        ...endpoint.queryParameters,
        'feed': 'm3-preview',
        'token': token,
      },
    );
    final response = await ref.read(m3ConfigFetcherProvider)(uri, null);
    if (!ref.mounted || _disposed || serial != _previewSerial) return;
    if (response.status != 200) {
      state = M3ConfigState(
        runtime: M3RuntimeConfig.bundled,
        source: M3ConfigSource.bundled,
        generation: 0,
        installId: state.installId,
        rejectedReason: 'preview_denied',
      );
      return;
    }
    try {
      final verified = M3EnvelopeVerifier.verifyJson(
        response.body,
        keys: ref.read(m3PinnedKeysProvider),
        context: ref.read(m3ClientContextProvider),
        maxGeneration: 0,
        allowPreview: true,
        now: now,
      );
      state = M3ConfigState(
        runtime: verified.config,
        source: M3ConfigSource.preview,
        generation: 0,
        installId: state.installId,
        envelopeJson: null,
        lastVerifiedAt: (now ?? DateTime.now()).toUtc(),
        artwork: const {},
      );
      unawaited(_syncPreviewArtwork(verified.config, serial));
    } on Object catch (error) {
      state = M3ConfigState(
        runtime: M3RuntimeConfig.bundled,
        source: M3ConfigSource.bundled,
        generation: 0,
        installId: state.installId,
        rejectedReason: 'preview_invalid:${error.runtimeType}',
      );
    }
  }
}
