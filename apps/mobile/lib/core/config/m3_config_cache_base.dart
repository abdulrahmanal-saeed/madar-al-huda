import 'dart:typed_data';

class M3CacheWriteResult {
  const M3CacheWriteResult({required this.ok, this.error});

  final bool ok;
  final String? error;
}

/// Durable storage boundary for config generations and approved artwork.
/// Implementations must never replace the active pointer before a complete
/// validated generation file is safely on disk.
abstract interface class M3ConfigCache {
  Future<String?> readActiveEnvelope();
  Future<String?> readPreviousEnvelope();
  Future<M3CacheWriteResult> stage({
    required String envelopeJson,
    required int generation,
    required String sha256,
  });
  Future<M3CacheWriteResult> activate({
    required String envelopeJson,
    required int generation,
    required String sha256,
  });
  Future<void> reset();
  Future<Uint8List?> readArtwork(String key, String sha256);
  Future<bool> cacheArtwork(String key, Uint8List bytes, String sha256);
}
