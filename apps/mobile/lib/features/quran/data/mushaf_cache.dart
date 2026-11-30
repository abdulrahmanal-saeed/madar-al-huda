import 'dart:typed_data';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'mushaf_cache_memory.dart'
    if (dart.library.io) 'mushaf_cache_io.dart'
    as platform;

/// Mushaf pages (glyph data and page fonts) kept on the device, so a page
/// opened once, or downloaded in full, works without a connection.
abstract interface class MushafCache {
  Future<Uint8List?> read(String name);
  Future<void> write(String name, Uint8List bytes);

  /// How many files start with [prefix], such as `tajweed/`.
  Future<int> count(String prefix);

  /// Bytes used by files that start with [prefix].
  Future<int> size(String prefix);
  Future<void> clear(String prefix);
}

final mushafCacheProvider = Provider<MushafCache>(
  (_) => platform.createMushafCache(),
);
