/// Downloads, verifies, installs and removes hadith data packages.
///
/// Updates arrive as packages from the Madar server, so content changes
/// never need a new APK. Every file is checked against the SHA-256 the
/// manifest or the app names before it is parsed, and every install is a
/// single transaction: a failure at any step keeps the last good version.
/// See docs/hadith/OFFLINE_PACKAGES.md.
library;

import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:isolate';

import 'package:crypto/crypto.dart';
import 'package:flutter/services.dart' show AssetBundle;
import 'package:http/http.dart' as http;

import '../../domain/hadith_records.dart';
import '../local/hadith_content_store.dart';
import 'hadith_package.dart';

/// An installed book removed because the publisher withdrew its version.
final class HadithWithdrawnBook {
  const HadithWithdrawnBook({
    required this.id,
    required this.title,
    this.replacement = false,
  });
  final String id;
  final LocalizedText title;

  /// A newer eligible version is listed and can be downloaded instead.
  final bool replacement;
}

/// The bundled seed list, shipped with the app.
const hadithBundledIndexAsset = 'assets/hadith/packages/index.json';

/// Decoded packages larger than this are refused (a guard against
/// compression bombs).
const hadithMaxDecodedBytes = 256 * 1024 * 1024;

/// Compares two `x.y.z` versions; pre-release suffixes sort before release.
int compareHadithVersions(String a, String b) {
  List<int> core(String v) => [
    for (final part in v.split(RegExp('[-+]')).first.split('.'))
      int.tryParse(part) ?? 0,
  ];
  final x = core(a);
  final y = core(b);
  for (var i = 0; i < 3; i++) {
    final cmp = (i < x.length ? x[i] : 0).compareTo(i < y.length ? y[i] : 0);
    if (cmp != 0) return cmp;
  }
  final aPre = a.contains('-');
  final bPre = b.contains('-');
  if (aPre == bPre) return a.compareTo(b);
  return aPre ? -1 : 1;
}

/// Decodes gzip (or plain) JSON bytes into a validated package. Runs off
/// the UI isolate for large files.
HadithPackage decodeHadithPackage(List<int> bytes) {
  List<int> json = bytes;
  if (bytes.length > 2 && bytes[0] == 0x1f && bytes[1] == 0x8b) {
    final sink = _CappedSink(hadithMaxDecodedBytes);
    gzip.decoder.startChunkedConversion(sink)
      ..add(bytes)
      ..close();
    json = sink.bytes;
  }
  final Object? data;
  try {
    data = jsonDecode(utf8.decode(json));
  } on FormatException catch (error) {
    throw HadithPackageException('not valid JSON: ${error.message}');
  }
  return HadithPackage.parse(data);
}

final class _CappedSink implements Sink<List<int>> {
  _CappedSink(this.limit);
  final int limit;
  final bytes = <int>[];

  @override
  void add(List<int> data) {
    if (bytes.length + data.length > limit) {
      throw const HadithPackageException(
        'package expands beyond the limit',
        problem: HadithPackageProblem.invalid,
      );
    }
    bytes.addAll(data);
  }

  @override
  void close() {}
}

Future<String> _sha256Of(File file) async =>
    (await sha256.bind(file.openRead()).first).toString();

class HadithPackageManager {
  HadithPackageManager({
    required this.client,
    required this.root,
    required this.content,
    required this.manifestUrl,
    this.timeout = const Duration(seconds: 20),
  });

  final http.Client client;

  /// `<app support>/hadith`. Package files live in `packages/`.
  final Directory root;
  final HadithContentStore content;
  final Uri manifestUrl;
  final Duration timeout;

  static const _maxManifestBytes = 1024 * 1024;

  Directory get _store => Directory('${root.path}/packages');
  Directory get _downloads => Directory('${root.path}/downloads');

  /// The server's package list. A missing feed (404) means no packages are
  /// published yet.
  Future<HadithManifest> fetchManifest({Future<void>? abortTrigger}) async {
    final request =
        http.AbortableRequest('GET', manifestUrl, abortTrigger: abortTrigger)
          ..followRedirects = false
          ..headers['Accept'] = 'application/json';
    final response = await client.send(request).timeout(timeout);
    if (response.statusCode == 404) {
      await response.stream.drain<void>();
      return HadithManifest.empty;
    }
    if (response.statusCode != 200) {
      await response.stream.drain<void>();
      throw HttpException('manifest status ${response.statusCode}');
    }
    final bytes = <int>[];
    await for (final chunk in response.stream.timeout(timeout)) {
      bytes.addAll(chunk);
      if (bytes.length > _maxManifestBytes) {
        throw const HadithPackageException('manifest is too large');
      }
    }
    return HadithManifest.parse(jsonDecode(utf8.decode(bytes)), manifestUrl);
  }

  /// Downloads [entry], resuming a partial file when the server supports
  /// ranges. Returns the verified file. A wrong size or hash deletes the
  /// partial file and throws.
  Future<File> download(
    HadithManifestEntry entry, {
    void Function(int received, int total)? onProgress,
    Future<void>? abortTrigger,
  }) async {
    await _downloads.create(recursive: true);
    final name = '${entry.id}-${entry.version}-${entry.kind}';
    final part = File('${_downloads.path}/$name.part');
    var have = await part.exists() ? await part.length() : 0;
    if (have > entry.bytes) {
      await part.delete();
      have = 0;
    }
    if (have < entry.bytes) {
      final request = http.AbortableRequest(
        'GET',
        entry.url,
        abortTrigger: abortTrigger,
      )..followRedirects = false;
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
        throw HttpException('package status ${response.statusCode}');
      }
      final sink = part.openWrite(mode: mode);
      try {
        await for (final chunk in response.stream.timeout(timeout)) {
          have += chunk.length;
          if (have > entry.bytes) {
            throw const HadithPackageException(
              'package is larger than listed',
              problem: HadithPackageProblem.checksum,
            );
          }
          sink.add(chunk);
          onProgress?.call(have, entry.bytes);
        }
      } finally {
        await sink.flush();
        await sink.close();
      }
    }
    if (await part.length() != entry.bytes) {
      // Incomplete: the partial file stays so the next attempt resumes.
      throw const HadithPackageException(
        'download incomplete',
        problem: HadithPackageProblem.incomplete,
      );
    }
    if (await _sha256Of(part) != entry.sha256) {
      await part.delete();
      throw const HadithPackageException(
        'SHA-256 does not match the manifest',
        problem: HadithPackageProblem.checksum,
      );
    }
    return part;
  }

  /// Installs or updates [entry]. A delta whose base is not installed falls
  /// back to the full package of the same version when [manifest] has one.
  Future<void> update(
    HadithManifestEntry entry, {
    HadithManifest? manifest,
    void Function(int received, int total)? onProgress,
    Future<void>? abortTrigger,
  }) async {
    var target = entry;
    if (entry.isDelta) {
      final installed = await content.installed(entry.id);
      if (installed?.version != entry.baseVersion) {
        final full = manifest?.packages
            .where(
              (p) =>
                  p.id == entry.id && p.version == entry.version && !p.isDelta,
            )
            .firstOrNull;
        if (full == null) {
          throw HadithPackageException(
            '${entry.id}: delta needs ${entry.baseVersion}; no full package',
            problem: HadithPackageProblem.base,
          );
        }
        target = full;
      }
    }
    final file = await download(
      target,
      onProgress: onProgress,
      abortTrigger: abortTrigger,
    );
    await installFile(file, sha256: target.sha256, expected: target);
  }

  /// The file must be the package the list promised: same id and version,
  /// and the hadith count the server counted in it.
  static void _verify(HadithPackage package, HadithManifestEntry? expected) {
    if (expected == null) return;
    if (package.id != expected.id || package.version != expected.version) {
      throw HadithPackageException(
        'file is ${package.id} ${package.version}, listed '
        '${expected.id} ${expected.version}',
        problem: HadithPackageProblem.mismatch,
      );
    }
    if (package.isDelta) return;
    if (expected.hadithCount > 0 &&
        package.hadiths.length != expected.hadithCount) {
      throw HadithPackageException(
        'file holds ${package.hadiths.length} hadiths, listed '
        '${expected.hadithCount}',
        problem: HadithPackageProblem.mismatch,
      );
    }
    if (expected.entryCount > 0 &&
        package.entries.length != expected.entryCount) {
      throw HadithPackageException(
        'file holds ${package.entries.length} entries, listed '
        '${expected.entryCount}',
        problem: HadithPackageProblem.mismatch,
      );
    }
  }

  /// Verifies, parses and installs [file]. On success the file is kept as
  /// the package's last good copy and older copies are removed; on failure
  /// nothing installed changes.
  Future<HadithPackage> installFile(
    File file, {
    required String sha256,
    bool bundled = false,
    HadithManifestEntry? expected,
  }) async {
    if (await _sha256Of(file) != sha256) {
      throw const HadithPackageException(
        'SHA-256 does not match',
        problem: HadithPackageProblem.checksum,
      );
    }
    final bytes = await file.readAsBytes();
    final package = await Isolate.run(() => decodeHadithPackage(bytes));
    _verify(package, expected);
    await content.install(
      package,
      sha256: sha256,
      bytes: bytes.length,
      bundled: bundled,
    );
    await _keep(package, bytes);
    if (file.path.startsWith(_downloads.path)) {
      try {
        await file.delete();
      } on FileSystemException {
        // A leftover download is replaced next time.
      }
    }
    return package;
  }

  /// Installs [bytes] (already in memory, e.g. from app assets).
  Future<HadithPackage> installBytes(
    List<int> bytes, {
    required String sha256,
    bool bundled = false,
  }) async {
    final digest = _digest(bytes);
    if (digest != sha256) {
      throw const HadithPackageException(
        'SHA-256 does not match',
        problem: HadithPackageProblem.checksum,
      );
    }
    final package = await Isolate.run(() => decodeHadithPackage(bytes));
    await content.install(
      package,
      sha256: sha256,
      bytes: bytes.length,
      bundled: bundled,
    );
    await _keep(package, bytes);
    return package;
  }

  static String _digest(List<int> bytes) => sha256.convert(bytes).toString();

  /// Stores the last good copy of a package. A full package replaces every
  /// stored copy; a delta is kept next to the full one it applies to.
  Future<void> _keep(HadithPackage package, List<int> bytes) async {
    final folder = Directory('${_store.path}/${package.id}');
    await folder.create(recursive: true);
    final name = '${package.version}.${package.kind}.pkg';
    final staging = File('${folder.path}/.$name.tmp');
    await staging.writeAsBytes(bytes, flush: true);
    await staging.rename('${folder.path}/$name');
    if (!package.isDelta) {
      await for (final old in folder.list()) {
        if (old is File && old.uri.pathSegments.last != name) {
          await old.delete();
        }
      }
    }
  }

  File get _withdrawnFile => File('${root.path}/withdrawn.json');

  /// Withdrawn package versions, as `id@version`.
  Future<Set<String>> _withdrawnVersions() async {
    try {
      final data = jsonDecode(await _withdrawnFile.readAsString());
      return data is List ? {for (final id in data) '$id'} : {};
    } on Object {
      return {};
    }
  }

  /// The policy for content the publisher withdrew (a hadith unpublished, a
  /// book hidden, a source that stopped allowing redistribution, a scholarly or
  /// language clearance revoked, a link or its evidence no longer publishable). Withdrawal is by BOOK AND VERSION: when
  /// the manifest names the installed version as withdrawn, that package is
  /// removed from the device with its stored files, even if a newer eligible
  /// version exists (it is then offered as the replacement). A different
  /// installed version is left alone. Favorites, progress and reading
  /// positions are kept (they live in `user.sqlite`). Offline nothing can be
  /// known, so an installed book stays readable until the next check.
  Future<List<HadithWithdrawnBook>> applyWithdrawals(
    HadithManifest manifest,
  ) async {
    final withdrawn = await _withdrawnVersions();
    final before = Set<String>.of(withdrawn);
    withdrawn.removeAll({
      for (final p in manifest.packages) '${p.id}@${p.version}',
    });
    final removed = <HadithWithdrawnBook>[];
    for (final item in manifest.withdrawn) {
      withdrawn.add('${item.id}@${item.version}');
      final installed = await content.installed(item.id);
      if (installed == null ||
          (item.version.isNotEmpty && installed.version != item.version)) {
        continue;
      }
      await remove(item.id);
      removed.add(
        HadithWithdrawnBook(
          id: item.id,
          title: installed.title,
          replacement: manifest.packages.any((p) => p.id == item.id),
        ),
      );
    }
    if (withdrawn.length != before.length || !before.containsAll(withdrawn)) {
      try {
        await _withdrawnFile.writeAsString(jsonEncode(withdrawn.toList()));
      } on Object {
        // The list only stops a withdrawn bundled book from coming back.
      }
    }
    return removed;
  }

  /// Removes an installed package that holds no hadiths, with its stored
  /// files, so a book left empty by an earlier faulty package is offered for
  /// download again instead of showing nothing to read. User progress is in
  /// a separate database and is not touched. Returns the ids removed.
  Future<List<String>> purgeEmptyInstalled() async {
    final removed = <String>[];
    for (final package in await content.installedPackages()) {
      if (await content.hadithCountOf(package.id) == 0) {
        await remove(package.id);
        removed.add(package.id);
      }
    }
    return removed;
  }

  /// Removes an optional package and its stored files. User progress is in
  /// a separate database and is not touched.
  Future<void> remove(String packageId) async {
    await content.remove(packageId);
    final folder = Directory('${_store.path}/$packageId');
    if (await folder.exists()) await folder.delete(recursive: true);
  }

  /// Installs the packages shipped in the app's assets when they are not
  /// installed yet, or are newer than an installed bundled copy. A version
  /// downloaded from the server is never replaced by an older bundled one.
  Future<void> installBundled(AssetBundle bundle) async {
    final Object? index;
    try {
      index = jsonDecode(await bundle.loadString(hadithBundledIndexAsset));
    } on Object {
      return;
    }
    if (index is! Map || index['schemaVersion'] != 1) return;
    final packages = index['packages'];
    if (packages is! List) return;
    final withdrawn = await _withdrawnVersions();
    for (final item in packages) {
      if (item is! Map) continue;
      final file = item['file'];
      final sha = item['sha256'];
      final id = item['id'];
      final version = item['version'];
      if (file is! String || sha is! String || id is! String) continue;
      if (version is! String || withdrawn.contains('$id@$version')) continue;
      final installed = await content.installed(id);
      if (installed != null &&
          (compareHadithVersions(installed.version, version) >= 0 ||
              !installed.bundled)) {
        continue;
      }
      try {
        final data = await bundle.load('assets/hadith/packages/$file');
        await installBytes(
          data.buffer.asUint8List(data.offsetInBytes, data.lengthInBytes),
          sha256: sha,
          bundled: true,
        );
      } on Object {
        // A broken bundled file leaves the installed data as it was.
      }
    }
  }

  /// Re-imports every stored package after the content database was
  /// recreated: the full copy first, then its deltas in version order.
  Future<void> rebuildFromStoredFiles() async {
    if (!await _store.exists()) return;
    await for (final folder in _store.list()) {
      if (folder is! Directory) continue;
      final files = [
        await for (final f in folder.list())
          if (f is File && f.path.endsWith('.pkg')) f,
      ];
      String version(File f) =>
          f.uri.pathSegments.last.split('.full.').first.split('.delta.').first;
      final fulls = files.where((f) => f.path.endsWith('.full.pkg')).toList()
        ..sort((a, b) => compareHadithVersions(version(b), version(a)));
      if (fulls.isEmpty) continue;
      final deltas = files.where((f) => f.path.endsWith('.delta.pkg')).toList()
        ..sort((a, b) => compareHadithVersions(version(a), version(b)));
      for (final file in [fulls.first, ...deltas]) {
        try {
          final bytes = await file.readAsBytes();
          final package = await Isolate.run(() => decodeHadithPackage(bytes));
          await content.install(
            package,
            sha256: _digest(bytes),
            bytes: bytes.length,
          );
        } on Object {
          // A stored copy that no longer installs is fetched again later.
        }
      }
    }
  }
}
