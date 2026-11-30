import 'dart:typed_data';

import 'mushaf_cache.dart';

/// Used where there is no file system (the web): pages last for the session,
/// and the browser's HTTP cache keeps the fonts between visits.
MushafCache createMushafCache() => MemoryMushafCache();

class MemoryMushafCache implements MushafCache {
  final _files = <String, Uint8List>{};

  @override
  Future<Uint8List?> read(String name) async => _files[name];

  @override
  Future<void> write(String name, Uint8List bytes) async =>
      _files[name] = bytes;

  @override
  Future<int> count(String prefix) async =>
      _files.keys.where((name) => name.startsWith(prefix)).length;

  @override
  Future<int> size(String prefix) async => _files.entries
      .where((entry) => entry.key.startsWith(prefix))
      .fold<int>(0, (sum, entry) => sum + entry.value.length);

  @override
  Future<void> clear(String prefix) async =>
      _files.removeWhere((name, _) => name.startsWith(prefix));
}
