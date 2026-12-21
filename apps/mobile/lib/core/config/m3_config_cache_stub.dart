import 'dart:convert';
import 'dart:typed_data';

import 'package:crypto/crypto.dart';

import 'm3_asset_validation.dart';
import 'm3_config_cache_base.dart';

M3ConfigCache createPlatformM3ConfigCache() => MemoryM3ConfigCache();

/// In-memory implementation for tests and web (web seeds from KeyValueStore).
class MemoryM3ConfigCache implements M3ConfigCache {
  final Map<int, String> generations = {};
  String? activeGenerationFile;
  int? activeGeneration;
  String? previousGenerationFile;
  int? previousGeneration;
  final Map<String, Uint8List> artwork = {};
  bool failNextWrite = false;
  int writes = 0;

  String _sha(String value) => sha256.convert(utf8.encode(value)).toString();

  /// Kept for callers that import the stub directly; delegates to the shared
  /// validator's hash helper.
  String sha256HexBytes(List<int> bytes) => sha256.convert(bytes).toString();

  @override
  Future<String?> readActiveEnvelope() async {
    final file = activeGenerationFile;
    return file == null ? null : generations[activeGeneration];
  }

  @override
  Future<String?> readPreviousEnvelope() async {
    final file = previousGenerationFile;
    return file == null ? null : generations[previousGeneration];
  }

  @override
  Future<M3CacheWriteResult> stage({
    required String envelopeJson,
    required int generation,
    required String sha256,
  }) async {
    writes++;
    if (failNextWrite) {
      failNextWrite = false;
      return const M3CacheWriteResult(ok: false, error: 'disk_full');
    }
    if (envelopeJson.length > 600000 ||
        generation < 1 ||
        _sha(envelopeJson) != sha256) {
      return const M3CacheWriteResult(ok: false, error: 'invalid');
    }
    generations[generation] = envelopeJson;
    return const M3CacheWriteResult(ok: true);
  }

  @override
  Future<M3CacheWriteResult> activate({
    required String envelopeJson,
    required int generation,
    required String sha256,
  }) async {
    final staged = await stage(
      envelopeJson: envelopeJson,
      generation: generation,
      sha256: sha256,
    );
    if (!staged.ok) return staged;
    if (activeGeneration != null) {
      previousGeneration = activeGeneration;
      previousGenerationFile = activeGenerationFile;
    }
    activeGeneration = generation;
    activeGenerationFile = 'gen-$generation.json';
    generations.removeWhere(
      (g, _) => g != activeGeneration && g != previousGeneration,
    );
    artwork.removeWhere(
      (key, _) =>
          !key.startsWith('art:g$generation:') &&
          !key.startsWith('art:g$previousGeneration:'),
    );
    return const M3CacheWriteResult(ok: true);
  }

  @override
  Future<void> reset() async {
    generations.clear();
    activeGeneration = null;
    activeGenerationFile = null;
    previousGeneration = null;
    previousGenerationFile = null;
    artwork.clear();
  }

  @override
  Future<Uint8List?> readArtwork(String key, String sha256) async {
    final bytes = artwork[key];
    if (bytes == null || !await m3DecodableArtwork(bytes, sha256: sha256)) {
      return null;
    }
    return bytes;
  }

  @override
  Future<bool> cacheArtwork(String key, Uint8List bytes, String sha256) async {
    writes++;
    if (failNextWrite) {
      failNextWrite = false;
      return false;
    }
    if (!await m3DecodableArtwork(bytes, sha256: sha256)) return false;
    if (!artwork.containsKey(key) && artwork.length >= m3MaxCacheFiles) {
      return false;
    }
    artwork[key] = Uint8List.fromList(bytes);
    return true;
  }
}
