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

/// Downloads, verifies and installs a book. Not `final` so tests can supply a
/// fake through [TafsirDownloader] without a network or disk.
class TafsirDownloader {
  TafsirDownloader({
    required this.client,
    required this.paths,
    this.space = const DeviceTafsirSpace(),
    Uri? manifestUrl,
    this.timeout = const Duration(seconds: 25),
    TafsirInstalledStore? installedStore,
  }) : manifestUrl = manifestUrl ?? tafsirManifestUrl,
       installedStore = installedStore ?? TafsirInstalledStore(paths);

  final http.Client client;
  final TafsirPaths paths;
  final TafsirSpace space;
  final Uri manifestUrl;
  final Duration timeout;
  final TafsirInstalledStore installedStore;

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
    // A complete copy of the same release needs no download or replacement.
    final existing = await installedStore.find(book.id);
    if (existing != null &&
        existing.version == book.version &&
        existing.releaseIdentity ==
            '${book.sha256}:${book.overridesSha256 ?? 'none'}' &&
        await File(existing.databasePath).exists() &&
        (existing.overridesPath == null ||
            await File(existing.overridesPath!).exists())) {
      return existing;
    }
    final file = await download(
      book,
      onProgress: onProgress,
      abortTrigger: abortTrigger,
    );
    final folder = Directory('${paths.installed.path}/${book.id}');
    await folder.create(recursive: true);
    final staging = Directory(
      '${folder.path}/.install-${DateTime.now().microsecondsSinceEpoch}',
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
      // A declared overrides file is part of the release: if it cannot be
      // fetched and verified, the install fails and the previous copy stays.
      String? overridesInStaging;
      if (book.overridesUrl != null) {
        overridesInStaging = '${staging.path}/edits.json';
        await _fetchOverrides(book, overridesInStaging);
      }
      await _verifyDatabase(db);
      final textEntries = await _countTexts(db.path);
      final finalFolder = '${folder.path}/${tafsirInstallDirName(book)}';
      final finalOverrides = overridesInStaging == null
          ? null
          : '$finalFolder/edits.json';
      final meta = <String, Object?>{
        'id': book.id,
        'version': book.version,
        'sha256': book.sha256,
        'overrides_sha256': book.overridesSha256 ?? '',
        'bytes': result.bytes,
        'installed_at': DateTime.now().toUtc().toIso8601String(),
        'path': folder.path,
        'database': '$finalFolder/tafsir.db',
        'text_entries': textEntries,
        // The staging folder is renamed below, so persist the final path.
        'overrides': ?finalOverrides,
      };
      await File('${staging.path}/meta.json')
          .writeAsString(jsonEncode(meta), flush: true);
      final target = Directory(finalFolder);
      // No index points here (the identity early-return above covers the
      // active copy): a leftover from a killed install can be discarded.
      if (await target.exists()) await target.delete(recursive: true);
      await staging.rename(target.path);
      final entry = InstalledTafsir(
        id: book.id,
        version: book.version,
        sha256: book.sha256,
        overridesSha256: book.overridesSha256 ?? '',
        bytes: result.bytes,
        installedAt: DateTime.now(),
        path: target.path,
        databasePath: '${target.path}/tafsir.db',
        textEntries: textEntries,
        overridesPath: finalOverrides,
      );
      try {
        // The index is the commit point; older directories are removed only
        // after it is written. A failure here leaves the old copy untouched.
        await installedStore.put(entry);
      } on Object {
        if (await target.exists()) await target.delete(recursive: true);
        rethrow;
      }
      try {
        await file.delete();
      } on FileSystemException {
        // A leftover partial file is replaced next time.
      }
      return entry;
    } finally {
      if (await staging.exists()) await staging.delete(recursive: true);
    }
  }

  /// Fetches the declared overrides file and proves it belongs to this exact
  /// release. Any failure is fatal: installing without the file the manifest
  /// declares would show different text than the website.
  Future<void> _fetchOverrides(TafsirBook book, String target) async {
    final expected = book.overridesSha256;
    if (expected == null || expected.isEmpty) {
      throw const TafsirException(
        'manifest declares overrides without a digest',
        problem: TafsirProblem.server,
      );
    }
    final response = await client
        .get(book.overridesUrl!, headers: {'Accept': 'application/json'})
        .timeout(timeout);
    if (response.statusCode != 200) {
      throw TafsirException(
        'overrides status ${response.statusCode}',
        problem: TafsirProblem.server,
      );
    }
    if (response.bodyBytes.length > 8 * 1024 * 1024) {
      throw const TafsirException(
        'overrides file is too large',
        problem: TafsirProblem.server,
      );
    }
    if (sha256.convert(response.bodyBytes).toString() != expected) {
      throw const TafsirException(
        'overrides checksum does not match the manifest',
        problem: TafsirProblem.checksum,
      );
    }
    final Object? decoded;
    try {
      decoded = jsonDecode(utf8.decode(response.bodyBytes));
    } on FormatException {
      throw const TafsirException(
        'overrides file is not valid JSON',
        problem: TafsirProblem.corrupt,
      );
    }
    if (decoded is! Map ||
        decoded['base_sha256'] != book.uncompressedSha256 ||
        decoded['edits'] is! List) {
      throw const TafsirException(
        'overrides file does not belong to this database',
        problem: TafsirProblem.mismatch,
      );
    }
    for (final edit in decoded['edits'] as List) {
      if (edit is! Map ||
          edit['ayah_key'] is! String ||
          edit['text'] is! String ||
          TafsirAyah.tryParse(edit['ayah_key'] as String) == null) {
        throw const TafsirException(
          'overrides file has an invalid edit',
          problem: TafsirProblem.corrupt,
        );
      }
    }
    await File(target).writeAsBytes(response.bodyBytes, flush: true);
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

  Future<void> remove(String id) => installedStore.remove(id);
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
