import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:math';
import 'dart:typed_data';

import 'package:crypto/crypto.dart';
import 'package:path_provider/path_provider.dart';

import 'm3_asset_validation.dart';
import 'm3_config_cache_base.dart';
import 'm3_design.dart';

M3ConfigCache createPlatformM3ConfigCache() =>
    FileM3ConfigCache(getApplicationSupportDirectory);

String _sha256Text(String value) =>
    sha256.convert(utf8.encode(value)).toString();

String _sha256Bytes(List<int> bytes) => sha256.convert(bytes).toString();

/// File-backed atomic generation store under application support. Envelopes
/// are immutable generation files; only small pointers change atomically.
class FileM3ConfigCache implements M3ConfigCache {
  FileM3ConfigCache(this._directory);

  final Future<Directory> Function() _directory;
  static const _maxEnvelopeBytes = 600000;
  static const _maxArtworkBytes = 2 * 1024 * 1024;
  final Random _random = Random.secure();

  Future<Directory> _root() async {
    final base = await _directory();
    final dir = Directory('${base.path}/m3-config');
    if (!await dir.exists()) await dir.create(recursive: true);
    return dir;
  }

  File _genFile(Directory root, int generation) =>
      File('${root.path}/gen-$generation.json');

  File _artFile(Directory root, String key) =>
      File('${root.path}/art/${_sha256Text(key)}.bin');

  Future<bool> _atomicWrite(File target, List<int> bytes) async {
    final temp = File(
      '${target.path}.tmp-${DateTime.now().microsecondsSinceEpoch}-${_random.nextInt(1 << 32)}',
    );
    try {
      await target.parent.create(recursive: true);
      await temp.writeAsBytes(bytes, flush: true);
      await temp.rename(target.path);
      return true;
    } on FileSystemException {
      try {
        if (await temp.exists()) await temp.delete();
      } on FileSystemException {
        // Best effort cleanup only; the old target is untouched.
      }
      return false;
    }
  }

  Future<Map<String, Object?>?> _readPointer(
    Directory root,
    String name,
  ) async {
    try {
      final file = File('${root.path}/$name');
      if (!await file.exists() || await file.length() > 1024) return null;
      final decoded = jsonDecode(await file.readAsString());
      if (decoded is! Map) return null;
      final generation = decoded['generation'];
      final sha = decoded['sha256'];
      final fileName = decoded['file'];
      if (generation is! int ||
          generation < 1 ||
          sha is! String ||
          !RegExp(r'^[0-9a-f]{64}$').hasMatch(sha) ||
          fileName is! String ||
          fileName != 'gen-$generation.json') {
        return null;
      }
      return {'generation': generation, 'sha256': sha, 'file': fileName};
    } on Object {
      return null;
    }
  }

  Future<String?> _readGeneration(
    Directory root,
    int generation,
    String sha,
  ) async {
    try {
      final file = _genFile(root, generation);
      if (!await file.exists() || await file.length() > _maxEnvelopeBytes) {
        return null;
      }
      final bytes = await file.readAsBytes();
      if (_sha256Bytes(bytes) != sha) return null;
      return utf8.decode(bytes);
    } on Object {
      return null;
    }
  }

  Future<String?> _readPointerEnvelope(
    Directory root,
    String pointerName,
  ) async {
    final pointer = await _readPointer(root, pointerName);
    if (pointer == null) return null;
    return _readGeneration(
      root,
      pointer['generation']! as int,
      pointer['sha256']! as String,
    );
  }

  @override
  Future<String?> readActiveEnvelope() async {
    try {
      final root = await _root();
      // Only a completed atomic pointer swap publishes a generation. A staged
      // file left behind by an interrupted activation is never scanned back.
      return await _readPointerEnvelope(root, 'active.json') ??
          await _readPointerEnvelope(root, 'previous.json');
    } on Object {
      return null;
    }
  }

  @override
  Future<String?> readPreviousEnvelope() async {
    try {
      final root = await _root();
      return await _readPointerEnvelope(root, 'previous.json');
    } on Object {
      return null;
    }
  }

  @override
  Future<M3CacheWriteResult> stage({
    required String envelopeJson,
    required int generation,
    required String sha256,
  }) async {
    if (envelopeJson.isEmpty ||
        utf8.encode(envelopeJson).length > _maxEnvelopeBytes ||
        generation < 1 ||
        _sha256Text(envelopeJson) != sha256) {
      return const M3CacheWriteResult(ok: false, error: 'invalid');
    }
    try {
      final root = await _root();
      final ok = await _atomicWrite(
        _genFile(root, generation),
        utf8.encode(envelopeJson),
      );
      return M3CacheWriteResult(ok: ok, error: ok ? null : 'storage_full');
    } on Object {
      return const M3CacheWriteResult(ok: false, error: 'storage_full');
    }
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
    Directory? root;
    try {
      root = await _root();
      final oldPointerFile = File('${root.path}/active.json');
      Map<String, Object?>? oldPointer;
      if (await oldPointerFile.exists()) {
        oldPointer = await _readPointer(root, 'active.json');
        if (oldPointer != null &&
            await _readPointerEnvelope(root, 'active.json') == null) {
          oldPointer = null;
        }
        if (oldPointer != null) {
          final oldBytes = await oldPointerFile.readAsBytes();
          if (!await _atomicWrite(
            File('${root.path}/previous.json'),
            oldBytes,
          )) {
            return const M3CacheWriteResult(ok: false, error: 'storage_full');
          }
        }
      }
      final pointer = jsonEncode({
        'generation': generation,
        'sha256': sha256,
        'file': 'gen-$generation.json',
      });
      final activeOk = await _atomicWrite(oldPointerFile, utf8.encode(pointer));
      if (!activeOk) {
        return const M3CacheWriteResult(ok: false, error: 'storage_full');
      }
      final previous =
          oldPointer?['generation'] as int? ??
          (await _readPointer(root, 'previous.json'))?['generation'] as int?;
      await _prune(root, generation, previous);
      return const M3CacheWriteResult(ok: true);
    } on Object {
      return const M3CacheWriteResult(ok: false, error: 'storage_full');
    }
  }

  /// Every picture digest a kept release names.
  Future<Set<String>> _digests(Directory root, int generation) async {
    final file = _genFile(root, generation);
    if (!await file.exists()) return const {};
    return {
      for (final match in RegExp(
        r'"sha256"\s*:\s*"([0-9a-f]{64})"',
      ).allMatches(await file.readAsString()))
        match.group(1)!,
    };
  }

  Future<void> _prune(Directory root, int active, int? previous) async {
    try {
      final keep = {active, ?previous};
      final artDir = Directory('${root.path}/art');
      if (await artDir.exists()) {
        final referenced = {
          for (final g in keep)
            for (final slot in [
              ...m3ArtworkSlots,
              for (var i = 0; i < m3MaxCardSlots; i++) 'card$i',
            ])
              _artFile(root, m3ArtworkCacheKey(g, slot)).uri.pathSegments.last,
          for (final g in keep)
            for (final sha in await _digests(root, g))
              _artFile(
                root,
                m3ArtworkCacheKey(g, m3CampaignArtworkKey(sha)),
              ).uri.pathSegments.last,
        };
        await for (final item in artDir.list(followLinks: false)) {
          final name = item.uri.pathSegments.last;
          if (item is File &&
              RegExp(r'^[0-9a-f]{64}\.bin$').hasMatch(name) &&
              !referenced.contains(name)) {
            await item.delete();
          }
        }
      }
      // Do not race an active writer. Only reap abandoned day-old temporaries.
      for (final dir in [root, artDir]) {
        if (!await dir.exists()) continue;
        await for (final file in dir.list(followLinks: false)) {
          if (file is File &&
              RegExp(r'\.tmp-\d+-\d+$').hasMatch(file.uri.pathSegments.last) &&
              DateTime.now().difference(await file.lastModified()) >
                  const Duration(days: 1)) {
            await file.delete();
          }
        }
      }
      final entries = await root.list().toList();
      final generations = <int>[];
      for (final entry in entries) {
        if (entry is! File) continue;
        final match = RegExp(r'gen-([0-9]+)\.json$').firstMatch(entry.path);
        if (match != null) generations.add(int.parse(match.group(1)!));
      }
      generations.sort((a, b) => b.compareTo(a));
      for (var i = 0; i < generations.length; i++) {
        final generation = generations[i];
        if (keep.contains(generation)) continue;
        if (i < 3 && generations.length <= 4) continue;
        await _genFile(root, generation).delete();
      }
    } on Object {
      // Pruning is best effort; old generations never affect activation.
    }
  }

  @override
  Future<void> reset() async {
    try {
      final root = await _root();
      if (await root.exists()) await root.delete(recursive: true);
    } on Object {
      // A reset that cannot remove files still falls back to bundled defaults
      // in memory; individual damaged files are ignored on read.
    }
  }

  @override
  Future<Uint8List?> readArtwork(String key, String sha256) async {
    try {
      final root = await _root();
      final file = _artFile(root, key);
      if (!await file.exists()) return null;
      if (await file.length() > _maxArtworkBytes) return null;
      final bytes = await file.readAsBytes();
      if (!await m3DecodableArtwork(bytes, sha256: sha256)) return null;
      return bytes;
    } on Object {
      return null;
    }
  }

  @override
  Future<bool> cacheArtwork(String key, Uint8List bytes, String sha256) async {
    if (!await m3DecodableArtwork(bytes, sha256: sha256)) {
      return false;
    }
    try {
      final root = await _root();
      final target = _artFile(root, key);
      if (!await target.exists() && await target.parent.exists()) {
        final count = await target.parent
            .list(followLinks: false)
            .where((e) => e.path.endsWith('.bin'))
            .length;
        if (count >= m3MaxCacheFiles) return false;
      }
      final ok = await _atomicWrite(target, bytes);
      return ok;
    } on Object {
      return false;
    }
  }
}
