import 'dart:io';
import 'dart:typed_data';

import 'package:path_provider/path_provider.dart';

import 'mushaf_cache.dart';

MushafCache createMushafCache() =>
    FileMushafCache(getApplicationSupportDirectory);

/// Files under `mushaf-v1/` in app-private storage. Writes go through a
/// temporary file, so a page is either complete or absent.
class FileMushafCache implements MushafCache {
  FileMushafCache(this._support);

  final Future<Directory> Function() _support;
  Future<Directory>? _root;

  Future<Directory> _directory() => _root ??= () async {
    final root = Directory('${(await _support()).path}/mushaf-v1');
    await root.create(recursive: true);
    return root;
  }();

  static bool _safe(String name) => RegExp(
    r'^([a-z]+|x\.[a-z][a-z0-9-]{2,40}\.\d{1,4})/(p\d{1,4}\.(ttf|json)|manifest\.json)$',
  ).hasMatch(name);

  Future<File> _file(String name) async {
    if (!_safe(name)) throw ArgumentError.value(name, 'name');
    return File('${(await _directory()).path}/$name');
  }

  @override
  Future<Uint8List?> read(String name) async {
    try {
      final file = await _file(name);
      return await file.exists() ? await file.readAsBytes() : null;
    } on Exception {
      return null;
    }
  }

  @override
  Future<void> write(String name, Uint8List bytes) async {
    final file = await _file(name);
    await file.parent.create(recursive: true);
    final temporary = File('${file.path}.part');
    await temporary.writeAsBytes(bytes, flush: true);
    await temporary.rename(file.path);
  }

  /// Files under [prefix]; none when storage is unavailable.
  Future<List<File>> _files(String prefix) async {
    try {
      return await _list(prefix);
    } on Object {
      return const [];
    }
  }

  Future<List<File>> _list(String prefix) async {
    final folder = Directory(
      '${(await _directory()).path}/${prefix.split('/').first}',
    );
    if (!await folder.exists()) return const [];
    final root = (await _directory()).path;
    return [
      await for (final entity in folder.list())
        if (entity is File &&
            !entity.path.endsWith('.part') &&
            entity.path
                .substring(root.length + 1)
                .replaceAll(r'\', '/')
                .startsWith(prefix))
          entity,
    ];
  }

  @override
  Future<int> count(String prefix) async => (await _files(prefix)).length;

  @override
  Future<int> size(String prefix) async {
    var total = 0;
    for (final file in await _files(prefix)) {
      total += await file.length();
    }
    return total;
  }

  @override
  Future<void> clear(String prefix) async {
    for (final file in await _files(prefix)) {
      await file.delete();
    }
  }
}
