/// Downloads, verifies and installs tafsir databases from the Madar server.
///
/// Every byte is checked against the SHA-256 and size in the manifest before a
/// version becomes readable, and an update swaps folders atomically: a failure
/// at any step leaves the previous version working.
library;

import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:isolate';
import 'dart:typed_data';

import 'package:crypto/crypto.dart';
import 'package:flutter/services.dart' show MethodChannel;
import 'package:http/http.dart' as http;

import '../domain/tafsir_models.dart';
import 'tafsir_store.dart';

/// The Madar manifest, served from the same host as the rest of the library.
final tafsirManifestUrl = Uri.https('quran.abdulrahmanalsaeed.com', '/admin/', {
  'feed': 'tafsir-manifest',
});

/// A decompression bomb guard.
const tafsirMaxDecodedBytes = 192 * 1024 * 1024;

/// Free space, so a large download never fills the device.
abstract interface class TafsirSpace {
  Future<int?> freeBytes(String path);
}

/// Android answers through `StatFs`; elsewhere the size is unknown and the
/// download proceeds without the preliminary check.
final class DeviceTafsirSpace implements TafsirSpace {
  const DeviceTafsirSpace();

  static const _channel = MethodChannel('madar/storage');

  @override
  Future<int?> freeBytes(String path) async {
    try {
      final value = await _channel.invokeMethod<int>('freeBytes', {
        'path': path,
      });
      return value != null && value > 0 ? value : null;
    } on Object {
      return null;
    }
  }
}

final class TafsirDownloader {
  TafsirDownloader({
    required this.client,
    required this.paths,
    this.space = const DeviceTafsirSpace(),
    Uri? manifestUrl,
    this.timeout = const Duration(seconds: 25),
  }) : manifestUrl = manifestUrl ?? tafsirManifestUrl;

  final http.Client client;
  final TafsirPaths paths;
  final TafsirSpace space;
  final Uri manifestUrl;
  final Duration timeout;

  Future<TafsirManifest> fetchManifest({Future<void>? abortTrigger}) async {
    await paths.ensure();
    final request = http.AbortableRequest(
      'GET',
      manifestUrl,
      abortTrigger: abortTrigger,
    )..followRedirects = false;
    request.headers['Accept'] = 'application/json';
    final response = await client.send(request).timeout(timeout);
    if (response.statusCode == 404) {
      await response.stream.drain<void>();
      return TafsirManifest.empty;
    }
    if (response.statusCode != 200) {
      await response.stream.drain<void>();
      throw TafsirException(
        'manifest status ${response.statusCode}',
        problem: TafsirProblem.server,
      );
    }
    final bytes = BytesBuilder(copy: false);
    await for (final chunk in response.stream.timeout(timeout)) {
      bytes.add(chunk);
      if (bytes.length > TafsirManifest.maxBytes) {
        throw const TafsirException(
          'manifest is too large',
          problem: TafsirProblem.server,
        );
      }
    }
    final manifest = TafsirManifest.decode(bytes.takeBytes());
    try {
      await paths.manifestCache.writeAsString(
        jsonEncode({
          'schema_version': manifest.schemaVersion,
          'dataset_version': manifest.datasetVersion,
          'books': [for (final book in manifest.books) book.toJson()],
        }),
        flush: true,
      );
    } on Object {
      // The cache is a convenience only.
    }
    return manifest;
  }

  /// The last good manifest, for the download screen when offline.
  Future<TafsirManifest> cachedManifest() async {
    if (!await paths.manifestCache.exists()) return TafsirManifest.empty;
    try {
      return TafsirManifest.decode(await paths.manifestCache.readAsBytes());
    } on Object {
      return TafsirManifest.empty;
    }
  }

  File _partFile(TafsirBook book) =>
      File('${paths.downloads.path}/${book.id}-${book.version}.db.gz.part');

  /// Downloads the compressed artifact, resuming a partial file when the
  /// server supports ranges. Returns the verified file.
  Future<File> download(
    TafsirBook book, {
    void Function(int received, int total)? onProgress,
    Future<void>? abortTrigger,
  }) async {
    await paths.ensure();
    final part = _partFile(book);
    var have = await part.exists() ? await part.length() : 0;
    if (have > book.bytes) {
      await part.delete();
      have = 0;
    }
    if (have < book.bytes) {
      final request =
          http.AbortableRequest(
              'GET',
              book.downloadUrl,
              abortTrigger: abortTrigger,
            )
            ..followRedirects = false
            ..headers['Accept-Encoding'] = 'identity';
      if (have > 0) request.headers['Range'] = 'bytes=$have-';
      final response = await client.send(request).timeout(timeout);
      final FileMode mode;
      if (have > 0 &&
          response.statusCode == 206 &&
          (response.headers['content-range'] ?? '').startsWith(
            'bytes $have-',
          )) {
        mode = FileMode.append;
      } else if (response.statusCode == 200) {
        have = 0;
        mode = FileMode.write;
      } else {
        await response.stream.drain<void>();
        if (response.statusCode == 416) await part.delete();
        throw TafsirException(
          'download status ${response.statusCode}',
          problem: TafsirProblem.server,
        );
      }
      final sink = part.openWrite(mode: mode);
      try {
        await for (final chunk in response.stream.timeout(timeout)) {
          have += chunk.length;
          if (have > book.bytes) {
            throw const TafsirException(
              'download is larger than the manifest says',
              problem: TafsirProblem.checksum,
            );
          }
          sink.add(chunk);
          onProgress?.call(have, book.bytes);
        }
      } on http.RequestAbortedException {
        rethrow;
      } finally {
        await sink.flush();
        await sink.close();
      }
    }
    if (await part.length() != book.bytes) {
      throw const TafsirException(
        'download incomplete',
        problem: TafsirProblem.network,
      );
    }
    final digest = await Isolate.run(() => _fileSha256(part.path));
    if (digest != book.sha256) {
      await part.delete();
      throw const TafsirException(
        'SHA-256 does not match the manifest',
        problem: TafsirProblem.checksum,
      );
    }
    return part;
  }

  /// Downloads, verifies and installs [book]. The previous version keeps
  /// working until the new one is complete.
  Future<InstalledTafsir> install(
    TafsirBook book, {
    void Function(int received, int total)? onProgress,
    Future<void>? abortTrigger,
  }) async {
    final free = await space.freeBytes(paths.root.path);
    // Keep a little headroom so the device is never filled to the last byte.
    if (free != null && free < book.uncompressedBytes + 8 * 1024 * 1024) {
      throw const TafsirException(
        'not enough free space',
        problem: TafsirProblem.space,
      );
    }
    final file = await download(
      book,
      onProgress: onProgress,
      abortTrigger: abortTrigger,
    );
    final folder = Directory('${paths.installed.path}/${book.id}');
    await folder.create(recursive: true);
    final staging = Directory(
      '${folder.path}/.${book.version}.tmp-${DateTime.now().microsecondsSinceEpoch}',
    );
    await staging.create(recursive: true);
    try {
      final db = File('${staging.path}/tafsir.db');
      final result = await Isolate.run(
        () => _decompress(
          file.path,
          db.path,
          book.uncompressedBytes,
          book.uncompressedSha256,
        ),
      );
      if (result.mismatch != null) {
        throw TafsirException(
          result.mismatch!,
          problem: TafsirProblem.checksum,
        );
      }
      String? overridesPath;
      if (book.overridesUrl != null) {
        try {
          final overrides = await _fetchOverrides(book, staging.path);
          if (overrides != null) overridesPath = overrides;
        } on Object {
          // The published text works without the owner's edits; retry later.
        }
      }
      await _verifyDatabase(db);
      final textEntries = await _countTexts(db.path);
      final meta = <String, Object?>{
        'id': book.id,
        'version': book.version,
        'bytes': result.bytes,
        'installed_at': DateTime.now().toUtc().toIso8601String(),
        'path': folder.path,
        'database': '${folder.path}/${book.version}/tafsir.db',
        'text_entries': textEntries,
        'overrides': ?overridesPath,
      };
      await File('${staging.path}/meta.json')
          .writeAsString(jsonEncode(meta), flush: true);
      final target = Directory('${folder.path}/${book.version}');
      final previous = Directory('${folder.path}/.${book.version}.old');
      if (await previous.exists()) await previous.delete(recursive: true);
      if (await target.exists()) await target.rename(previous.path);
      try {
        await staging.rename(target.path);
      } on Object {
        if (await previous.exists() && !await target.exists()) {
          await previous.rename(target.path);
        }
        rethrow;
      }
      if (await previous.exists()) await previous.delete(recursive: true);
      try {
        await file.delete();
      } on FileSystemException {
        // A leftover partial file is replaced next time.
      }
      final entry = InstalledTafsir(
        id: book.id,
        version: book.version,
        sha256: book.sha256,
        bytes: result.bytes,
        installedAt: DateTime.now(),
        path: target.path,
        databasePath: '${target.path}/tafsir.db',
        textEntries: textEntries,
        overridesPath: overridesPath,
      );
      final store = TafsirInstalledStore(paths);
      await store.put(entry);
      await store.prune(book.id, book.version);
      return entry;
    } finally {
      if (await staging.exists()) await staging.delete(recursive: true);
    }
  }

  Future<String?> _fetchOverrides(TafsirBook book, String folder) async {
    final response = await client
        .get(book.overridesUrl!, headers: {'Accept': 'application/json'})
        .timeout(timeout);
    if (response.statusCode == 404) return null;
    if (response.statusCode != 200) {
      throw TafsirException(
        'overrides status ${response.statusCode}',
        problem: TafsirProblem.server,
      );
    }
    final expected = book.overridesSha256;
    if (expected != null &&
        sha256.convert(response.bodyBytes).toString() != expected) {
      throw const TafsirException(
        'overrides checksum',
        problem: TafsirProblem.checksum,
      );
    }
    final path = '$folder/edits.json';
    await File(path).writeAsBytes(response.bodyBytes, flush: true);
    return path;
  }

  Future<void> _verifyDatabase(File db) async {
    final database = await TafsirDatabase.open(
      InstalledTafsir(
        id: '',
        version: '',
        bytes: 0,
        installedAt: DateTime.now(),
        path: db.parent.path,
        databasePath: db.path,
        textEntries: 0,
      ),
    );
    try {
      if (await database.integrity() != 'ok') {
        throw const TafsirException(
          'database integrity check failed',
          problem: TafsirProblem.corrupt,
        );
      }
    } finally {
      await database.close();
    }
  }

  Future<int> _countTexts(String path) async {
    final database = await TafsirDatabase.open(
      InstalledTafsir(
        id: '',
        version: '',
        bytes: 0,
        installedAt: DateTime.now(),
        path: File(path).parent.path,
        databasePath: path,
        textEntries: 0,
      ),
    );
    try {
      return await database.textEntries();
    } finally {
      await database.close();
    }
  }

  Future<void> remove(String id) => TafsirInstalledStore(paths).remove(id);
}

Future<String> _fileSha256(String path) async =>
    (await sha256.bind(File(path).openRead()).first).toString();

final class _Decompressed {
  const _Decompressed({required this.bytes, this.mismatch});

  final int bytes;
  final String? mismatch;
}

/// Runs off the UI isolate: gunzip to [target], count bytes, hash and compare.
_Decompressed _decompress(
  String source,
  String target,
  int expectedBytes,
  String expectedSha,
) {
  final output = File(target).openSync(mode: FileMode.write);
  final capture = _DigestCapture();
  final hashSink = sha256.startChunkedConversion(capture);
  final fanout = _FanoutSink(output, hashSink);
  var failed = false;
  try {
    final input = File(source).openSync();
    try {
      final sink = gzip.decoder.startChunkedConversion(fanout);
      final buffer = Uint8List(1024 * 1024);
      while (true) {
        final read = input.readIntoSync(buffer);
        if (read <= 0) break;
        if (fanout.total + read > tafsirMaxDecodedBytes) {
          failed = true;
          break;
        }
        sink.add(Uint8List.sublistView(buffer, 0, read));
      }
      sink.close();
    } finally {
      input.closeSync();
    }
  } on FormatException {
    return _Decompressed(
      bytes: fanout.total,
      mismatch: 'not a valid gzip file',
    );
  } finally {
    output.flushSync();
    output.closeSync();
  }
  if (failed) {
    return _Decompressed(
      bytes: fanout.total,
      mismatch: 'expands beyond the limit',
    );
  }
  if (fanout.total != expectedBytes) {
    return _Decompressed(
      bytes: fanout.total,
      mismatch: 'decompressed size ${fanout.total} != $expectedBytes',
    );
  }
  if (capture.value != expectedSha) {
    return _Decompressed(
      bytes: fanout.total,
      mismatch: 'decompressed SHA-256 mismatch',
    );
  }
  return _Decompressed(bytes: fanout.total);
}

/// Writes every decompressed byte to the file and to the SHA-256 together.
final class _FanoutSink implements Sink<List<int>> {
  _FanoutSink(this.file, this.hash);

  final RandomAccessFile file;
  final Sink<List<int>> hash;
  int total = 0;

  @override
  void add(List<int> data) {
    total += data.length;
    file.writeFromSync(data);
    hash.add(data);
  }

  @override
  void close() => hash.close();
}

final class _DigestCapture implements Sink<Digest> {
  Digest? _value;

  String get value => _value?.toString() ?? '';

  @override
  void add(Digest data) => _value = data;

  @override
  void close() {}
}
