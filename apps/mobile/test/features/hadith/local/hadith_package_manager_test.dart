import 'dart:convert';
import 'dart:io';

import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/features/hadith/data/local/hadith_content_store.dart';
import 'package:madar_al_huda/features/hadith/data/packages/hadith_package.dart';
import 'package:madar_al_huda/features/hadith/data/packages/hadith_package_manager.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_records.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import 'fixtures.dart';

final _manifestUrl = Uri.parse(
  'https://packages.test/admin/?feed=hadith-manifest',
);

HadithManifestEntry _entry(
  List<int> bytes, {
  String version = '1.0.0',
  String? sha,
  String kind = 'full',
  String? baseVersion,
}) => HadithManifestEntry(
  id: 'test-book',
  version: version,
  kind: kind,
  baseVersion: baseVersion,
  bytes: bytes.length,
  sha256: sha ?? sha256Hex(bytes),
  url: Uri.parse('https://packages.test/p/test-book-$version-$kind.pkg'),
  title: LocalizedText.empty,
);

class _Assets extends CachingAssetBundle {
  _Assets(this.files);
  final Map<String, List<int>> files;

  @override
  Future<ByteData> load(String key) async {
    final bytes = files[key];
    if (bytes == null) throw StateError('missing $key');
    return ByteData.sublistView(Uint8List.fromList(bytes));
  }
}

void main() {
  late Directory folder;
  late DatabaseFactory factory;
  late HadithContentStore content;
  late List<http.BaseRequest> requests;

  setUp(() async {
    folder = await Directory.systemTemp.createTemp('hadith-packages');
    factory = testDatabaseFactory();
    content = await HadithContentStore.open(
      factory,
      '${folder.path}/content.sqlite',
    );
    requests = [];
  });

  tearDown(() async {
    await content.close();
    await folder.delete(recursive: true);
  });

  HadithPackageManager manager(
    Future<http.StreamedResponse> Function(http.BaseRequest) handler,
  ) => HadithPackageManager(
    client: MockClient.streaming((request, body) {
      requests.add(request);
      return handler(request);
    }),
    root: folder,
    content: content,
    manifestUrl: _manifestUrl,
  );

  http.StreamedResponse ok(
    List<int> bytes, {
    int status = 200,
    Map<String, String>? headers,
  }) => http.StreamedResponse(
    Stream.value(bytes),
    status,
    headers: headers ?? {},
  );

  test('a missing manifest feed means no packages yet', () async {
    final m = manager((_) async => ok(utf8.encode('{}'), status: 404));
    expect((await m.fetchManifest()).packages, isEmpty);
  });

  test('downloads, verifies and installs, keeping the file', () async {
    final bytes = gzipJson(testPackage());
    final m = manager((_) async => ok(bytes));
    var progress = 0;
    await m.update(_entry(bytes), onProgress: (got, total) => progress = got);
    expect(progress, bytes.length);
    expect((await content.installed('test-book'))?.sha256, sha256Hex(bytes));
    expect((await content.entries('book-a')).length, 3);
    expect(
      File('${folder.path}/packages/test-book/1.0.0.full.pkg').existsSync(),
      isTrue,
    );
  });

  test('a hash mismatch is refused and the old version stays', () async {
    final good = gzipJson(testPackage());
    await manager((_) async => ok(good)).update(_entry(good));
    final tampered = gzipJson(testPackage(version: '1.1.0', count: 1));
    final m = manager((_) async => ok(tampered));
    await expectLater(
      m.update(_entry(tampered, version: '1.1.0', sha: 'b' * 64)),
      throwsA(isA<HadithPackageException>()),
    );
    expect((await content.installed('test-book'))?.version, '1.0.0');
    expect((await content.entries('book-a')).length, 3);
  });

  test('a corrupt file with the right hash is refused safely', () async {
    final good = gzipJson(testPackage());
    await manager((_) async => ok(good)).update(_entry(good));
    final corrupt = [0x1f, 0x8b, 8, 0, 1, 2, 3, 4, 5];
    await expectLater(
      manager((_) async => ok(corrupt))
          .update(_entry(corrupt, version: '2.0.0')),
      throwsA(anything),
    );
    expect((await content.installed('test-book'))?.version, '1.0.0');
  });

  test('an interrupted download resumes with a range request', () async {
    final bytes = gzipJson(testPackage());
    final half = bytes.length ~/ 2;
    var calls = 0;
    final m = manager((request) async {
      calls++;
      if (calls == 1) {
        // The connection drops after the first half.
        Stream<List<int>> dropped() async* {
          yield bytes.sublist(0, half);
          throw const SocketException('lost');
        }

        return http.StreamedResponse(dropped(), 200);
      }
      expect(request.headers['Range'], 'bytes=$half-');
      return ok(
        bytes.sublist(half),
        status: 206,
        headers: {
          'content-range': 'bytes $half-${bytes.length - 1}/${bytes.length}',
        },
      );
    });
    await expectLater(m.update(_entry(bytes)), throwsA(anything));
    expect(await content.installed('test-book'), isNull);
    await m.update(_entry(bytes));
    expect(calls, 2);
    expect((await content.installed('test-book'))?.version, '1.0.0');
  });

  test('a server that ignores the range starts the file again', () async {
    final bytes = gzipJson(testPackage());
    final part = File('${folder.path}/downloads/test-book-1.0.0-full.part');
    await part.create(recursive: true);
    await part.writeAsBytes([1, 2, 3]);
    await manager((_) async => ok(bytes)).update(_entry(bytes));
    expect((await content.installed('test-book'))?.version, '1.0.0');
  });

  test('a delta without its base falls back to the full package', () async {
    final full = gzipJson(testPackage(version: '1.1.0'));
    final delta = gzipJson({'unused': true});
    final fullEntry = _entry(full, version: '1.1.0');
    final deltaEntry = _entry(
      delta,
      version: '1.1.0',
      kind: 'delta',
      baseVersion: '1.0.0',
    );
    final m = manager((request) async {
      expect(request.url, fullEntry.url);
      return ok(full);
    });
    await m.update(
      deltaEntry,
      manifest: HadithManifest([deltaEntry, fullEntry]),
    );
    expect((await content.installed('test-book'))?.version, '1.1.0');
  });

  test('removing a package deletes its rows and files', () async {
    final bytes = gzipJson(testPackage());
    final m = manager((_) async => ok(bytes));
    await m.update(_entry(bytes));
    await m.remove('test-book');
    expect(await content.installed('test-book'), isNull);
    expect(
      Directory('${folder.path}/packages/test-book').existsSync(),
      isFalse,
    );
  });

  test('a lost database is rebuilt from the stored files', () async {
    final bytes = gzipJson(testPackage());
    await manager((_) async => ok(bytes)).update(_entry(bytes));
    await content.close();
    await File('${folder.path}/content.sqlite').writeAsString('garbage' * 50);
    content = await HadithContentStore.open(
      factory,
      '${folder.path}/content.sqlite',
    );
    expect(content.rebuilt, isTrue);
    await manager((_) async => throw StateError('offline'))
        .rebuildFromStoredFiles();
    expect((await content.entries('book-a')).length, 3);
  });

  group('bundled packages', () {
    test('an empty bundled list installs nothing', () async {
      final assets = _Assets({
        hadithBundledIndexAsset: utf8.encode(
          File(hadithBundledIndexAsset).readAsStringSync(),
        ),
      });
      await manager((_) async => throw StateError('no network'))
          .installBundled(assets);
      expect(await content.installedPackages(), isEmpty);
    });

    test('installs a listed file offline and never downgrades', () async {
      final bytes = gzipJson(testPackage());
      Map<String, Object?> index(String version, List<int> file) => {
        'schemaVersion': 1,
        'packages': [
          {
            'id': 'test-book',
            'version': version,
            'file': 'test.pkg',
            'sha256': sha256Hex(file),
          },
        ],
      };
      final offline = manager((_) async => throw StateError('no network'));
      await offline.installBundled(
        _Assets({
          hadithBundledIndexAsset: utf8.encode(
            jsonEncode(index('1.0.0', bytes)),
          ),
          'assets/hadith/packages/test.pkg': bytes,
        }),
      );
      final installed = await content.installed('test-book');
      expect(installed?.bundled, isTrue);

      // A newer copy from the server is not replaced by the bundled one.
      final newer = gzipJson(testPackage(version: '2.0.0'));
      await manager((_) async => ok(newer))
          .update(_entry(newer, version: '2.0.0'));
      await offline.installBundled(
        _Assets({
          hadithBundledIndexAsset: utf8.encode(
            jsonEncode(index('1.5.0', bytes)),
          ),
          'assets/hadith/packages/test.pkg': bytes,
        }),
      );
      expect((await content.installed('test-book'))?.version, '2.0.0');
    });

    test('a bundled file with a wrong hash is skipped', () async {
      final bytes = gzipJson(testPackage());
      await manager((_) async => throw StateError('no network')).installBundled(
        _Assets({
          hadithBundledIndexAsset: utf8.encode(
            jsonEncode({
              'schemaVersion': 1,
              'packages': [
                {
                  'id': 'test-book',
                  'version': '1.0.0',
                  'file': 'test.pkg',
                  'sha256': 'c' * 64,
                },
              ],
            }),
          ),
          'assets/hadith/packages/test.pkg': bytes,
        }),
      );
      expect(await content.installedPackages(), isEmpty);
    });
  });
}
