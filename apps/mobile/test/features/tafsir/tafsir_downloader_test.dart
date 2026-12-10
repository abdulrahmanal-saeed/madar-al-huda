import 'dart:async';
import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:crypto/crypto.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:madar_al_huda/features/tafsir/data/tafsir_downloader.dart';
import 'package:madar_al_huda/features/tafsir/data/tafsir_repository.dart';
import 'package:madar_al_huda/features/tafsir/data/tafsir_store.dart';
import 'package:madar_al_huda/features/tafsir/domain/tafsir_models.dart';
import 'package:sqflite/sqflite.dart' as sqflite;
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

late DatabaseFactory factory;

Future<String> buildDatabase(Directory folder, {String suffix = ''}) async {
  final path = '${folder.path}/source$suffix.db';
  final db = await factory.openDatabase(
    path,
    options: OpenDatabaseOptions(
      version: 1,
      onCreate: (db, _) async {
        await db.execute(
          'CREATE TABLE tafsir (ayah_key TEXT, group_ayah_key TEXT, '
          'from_ayah TEXT, to_ayah TEXT, ayah_keys TEXT, text TEXT)',
        );
        for (var ayah = 1; ayah <= 3; ayah++) {
          await db.insert('tafsir', {
            'ayah_key': '1:$ayah',
            'group_ayah_key': '1:$ayah',
            'from_ayah': '1:$ayah',
            'to_ayah': '1:$ayah',
            'ayah_keys': '1:$ayah',
            'text': '<p>آية $ayah $suffix</p>',
          });
        }
      },
    ),
  );
  await db.close();
  return path;
}

final class _Server {
  _Server(this.payload);

  final Uint8List payload;
  late HttpServer _server;
  bool ranges = true;
  int requests = 0;
  int? failAfterBytes;
  List<String?> rangeHeaders = [];

  Future<Uri> start() async {
    _server = await HttpServer.bind(InternetAddress.loopbackIPv4, 0);
    _server.listen((request) async {
      requests++;
      final range = request.headers.value(HttpHeaders.rangeHeader);
      rangeHeaders.add(range);
      var start = 0;
      var status = HttpStatus.ok;
      if (ranges && range != null && range.startsWith('bytes=')) {
        final value = int.tryParse(range.substring(6).split('-').first);
        if (value != null && value < payload.length) {
          start = value;
          status = HttpStatus.partialContent;
          request.response.headers.set(
            HttpHeaders.contentRangeHeader,
            'bytes $start-${payload.length - 1}/${payload.length}',
          );
        }
      }
      final body = Uint8List.sublistView(payload, start);
      request.response.statusCode = status;
      request.response.headers.contentType = ContentType('application', 'gzip');
      if (failAfterBytes != null && failAfterBytes! < body.length) {
        // A short but valid response body: the client must notice that fewer
        // bytes arrived than the manifest promised.
        final short = Uint8List.sublistView(body, 0, failAfterBytes!);
        request.response.headers.contentLength = short.length;
        request.response.add(short);
        await request.response.close();
        return;
      }
      request.response.headers.contentLength = body.length;
      request.response.add(body);
      await request.response.close();
    });
    return Uri.parse('http://127.0.0.1:${_server.port}/tafsir.db.gz');
  }

  Future<void> stop() => _server.close(force: true);
}

TafsirBook bookFor(
  Uri url,
  Uint8List compressed,
  Uint8List raw, {
  String id = 'ar-ibn-kathir',
  String version = '1.0.0',
  int? declaredBytes,
  String? sha,
  Uri? overridesUrl,
  String? overridesSha,
}) => TafsirBook(
  id: id,
  nameAr: 'تفسير اختبار',
  nameEn: 'Test Tafsir',
  language: 'ar',
  version: version,
  downloadUrl: url,
  bytes: declaredBytes ?? compressed.length,
  sha256: sha ?? sha256.convert(compressed).toString(),
  uncompressedBytes: raw.length,
  uncompressedSha256: sha256.convert(raw).toString(),
  overridesUrl: overridesUrl,
  overridesSha256: overridesSha,
  coverage: const {'ayahs': 3},
);

final class _FixedSpace implements TafsirSpace {
  const _FixedSpace(this.free);
  final int? free;

  @override
  Future<int?> freeBytes(String path) async => free;
}

Uint8List editsFor(
  Uint8List raw,
  String text, {
  String bookId = 'ar-ibn-kathir',
  String? baseSha,
}) => Uint8List.fromList(
  utf8.encode(
    jsonEncode({
      'schema_version': 1,
      'book_id': bookId,
      'base_sha256': baseSha ?? sha256.convert(raw).toString(),
      'edits': [
        {'ayah_key': '1:1', 'text': text, 'note': 'test'},
      ],
    }),
  ),
);

Future<({Uri url, Future<void> Function() close})> startServer(
  int status,
  List<int> body,
) async {
  final server = await HttpServer.bind(InternetAddress.loopbackIPv4, 0);
  server.listen((request) async {
    request.response.statusCode = status;
    request.response.headers.contentType = ContentType(
      'application',
      'json',
      charset: 'utf-8',
    );
    request.response.add(body);
    await request.response.close();
  });
  return (
    url: Uri.parse('http://127.0.0.1:${server.port}/edits.json'),
    close: () => server.close(force: true),
  );
}

void main() {
  late Directory root;
  late TafsirPaths paths;
  late Uint8List raw;
  late Uint8List compressed;
  late _Server server;
  late Uri url;
  late http.Client client;

  setUpAll(() {
    sqfliteFfiInit();
    factory = databaseFactoryFfiNoIsolate;
    sqflite.databaseFactory = factory;
  });

  setUp(() async {
    root = await Directory.systemTemp.createTemp('tafsir-download-');
    paths = TafsirPaths(Directory('${root.path}/tafsir'));
    await paths.ensure();
    final db = await buildDatabase(root);
    raw = await File(db).readAsBytes();
    compressed = Uint8List.fromList(gzip.encode(raw));
    server = _Server(compressed);
    url = await server.start();
    client = http.Client();
  });

  tearDown(() async {
    client.close();
    await server.stop();
    if (await root.exists()) await root.delete(recursive: true);
  });

  test('downloads, verifies and installs a complete database', () async {
    final downloader = TafsirDownloader(
      client: client,
      paths: paths,
      space: const _FixedSpace(1024 * 1024 * 1024),
    );
    final book = bookFor(url, compressed, raw);
    final progress = <int>[];
    final installed = await downloader.install(
      book,
      onProgress: (received, total) => progress.add(received),
    );
    expect(installed.id, 'ar-ibn-kathir');
    expect(installed.version, '1.0.0');
    expect(await File(installed.databasePath).length(), raw.length);
    expect(await TafsirInstalledStore(paths).list(), hasLength(1));
    expect(installed.sha256, book.sha256);
    expect(progress, isNotEmpty);
    expect(progress.last, compressed.length);
    // The partial download is cleaned up.
    expect(await paths.downloads.list().toList(), isEmpty);
    expect(server.requests, 1);
  });

  test(
    'a wrong checksum installs nothing and keeps the previous version',
    () async {
      final downloader = TafsirDownloader(
        client: client,
        paths: paths,
        space: const _FixedSpace(1024 * 1024 * 1024),
      );
      await downloader.install(bookFor(url, compressed, raw));
      final bad = bookFor(
        url,
        compressed,
        raw,
        version: '1.0.1',
        sha: 'f' * 64,
      );
      await expectLater(
        downloader.install(bad),
        throwsA(
          isA<TafsirException>().having(
            (error) => error.problem,
            'problem',
            TafsirProblem.checksum,
          ),
        ),
      );
      final installed = await TafsirInstalledStore(paths).list();
      expect(installed, hasLength(1));
      expect(installed.single.version, '1.0.0');
      expect(await File(installed.single.databasePath).exists(), isTrue);
    },
  );

  test('refuses to start without enough free space', () async {
    final downloader = TafsirDownloader(
      client: client,
      paths: paths,
      space: const _FixedSpace(1024),
    );
    await expectLater(
      downloader.install(bookFor(url, compressed, raw)),
      throwsA(
        isA<TafsirException>().having(
          (error) => error.problem,
          'problem',
          TafsirProblem.space,
        ),
      ),
    );
    expect(server.requests, 0);
    expect(await TafsirInstalledStore(paths).list(), isEmpty);
  });

  test('resumes a partial download with a range request', () async {
    final book = bookFor(url, compressed, raw);
    final part = File(
      '${paths.downloads.path}/${book.id}-${book.version}.db.gz.part',
    );
    final half = compressed.length ~/ 2;
    await part.writeAsBytes(compressed.sublist(0, half));
    final downloader = TafsirDownloader(
      client: client,
      paths: paths,
      space: const _FixedSpace(1024 * 1024 * 1024),
    );
    await downloader.install(book);
    expect(server.rangeHeaders, contains('bytes=$half-'));
    final installed = await TafsirInstalledStore(paths).list();
    expect(installed.single.version, '1.0.0');
    expect(await File(installed.single.databasePath).length(), raw.length);
  });

  test('an interrupted download leaves the partial file for a retry', () async {
    server.failAfterBytes = 64;
    final downloader = TafsirDownloader(
      client: client,
      paths: paths,
      space: const _FixedSpace(1024 * 1024 * 1024),
    );
    await expectLater(
      downloader.install(bookFor(url, compressed, raw)),
      throwsA(isA<Object>()),
    );
    final part = File('${paths.downloads.path}/ar-ibn-kathir-1.0.0.db.gz.part');
    expect(await part.exists(), isTrue);
    expect(await TafsirInstalledStore(paths).list(), isEmpty);

    // Retry without the fault: it resumes and succeeds.
    server.failAfterBytes = null;
    await downloader.install(bookFor(url, compressed, raw));
    expect(await TafsirInstalledStore(paths).list(), hasLength(1));
  });

  test('cancelling keeps the device untouched', () async {
    final downloader = TafsirDownloader(
      client: client,
      paths: paths,
      space: const _FixedSpace(1024 * 1024 * 1024),
    );
    final abort = Completer<void>();
    abort.complete();
    await expectLater(
      downloader.install(
        bookFor(url, compressed, raw),
        abortTrigger: abort.future,
      ),
      throwsA(isA<http.RequestAbortedException>()),
    );
    expect(await TafsirInstalledStore(paths).list(), isEmpty);
  });

  test('a new artifact for the same version replaces the local copy', () async {
    final downloader = TafsirDownloader(
      client: client,
      paths: paths,
      space: const _FixedSpace(1024 * 1024 * 1024),
    );
    await downloader.install(bookFor(url, compressed, raw));
    final first = (await TafsirInstalledStore(paths).list()).single;

    // The publisher replaced the dataset but kept the version string: the
    // content hash differs, so this is a new artifact.
    final secondRaw = await buildDatabase(root, suffix: 'second');
    final secondBytes = await File(secondRaw).readAsBytes();
    final secondCompressed = Uint8List.fromList(gzip.encode(secondBytes));
    final secondServer = _Server(secondCompressed);
    final secondUrl = await secondServer.start();
    addTearDown(secondServer.stop);
    final secondBook = bookFor(secondUrl, secondCompressed, secondBytes);
    expect(secondBook.sha256, isNot(first.sha256));
    await downloader.install(secondBook);
    final second = (await TafsirInstalledStore(paths).list()).single;
    expect(second.sha256, secondBook.sha256);
    expect(second.version, '1.0.0');
    final installedBytes = await File(second.databasePath).readAsBytes();
    expect(installedBytes.length, secondBytes.length);
  });

  test(
    'a declared overrides file lands at its final path and is read',
    () async {
      final edits = editsFor(raw, '<p>نص معدل</p>');
      final editsServer = await startServer(200, edits);
      addTearDown(editsServer.close);
      final book = bookFor(
        url,
        compressed,
        raw,
        overridesUrl: editsServer.url,
        overridesSha: sha256.convert(edits).toString(),
      );
      final downloader = TafsirDownloader(
        client: client,
        paths: paths,
        space: const _FixedSpace(1024 * 1024 * 1024),
      );
      final installed = await downloader.install(book);
      // The persisted path must be the installed folder, not the staging one.
      expect(installed.overridesPath, '${installed.path}/edits.json');
      expect(await File(installed.overridesPath!).exists(), isTrue);
      expect(installed.overridesSha256, sha256.convert(edits).toString());
      final meta = jsonDecode(
        await File('${installed.path}/meta.json').readAsString(),
      ) as Map<String, dynamic>;
      expect(meta['overrides'], '${installed.path}/edits.json');
      // And the reader really sees the published edit.
      final database = await TafsirDatabase.open(installed);
      final entry = await database.entry(
        'ar-ibn-kathir',
        const TafsirAyah(1, 1),
      );
      expect(entry, isNotNull);
      expect(entry!.edited, isTrue);
      expect(entry.text, contains('نص معدل'));
      await database.close();
    },
  );

  test('an edit-only release updates the identity and the text', () async {
    final downloader = TafsirDownloader(
      client: client,
      paths: paths,
      space: const _FixedSpace(1024 * 1024 * 1024),
    );
    await downloader.install(bookFor(url, compressed, raw));
    final first = (await TafsirInstalledStore(paths).list()).single;
    expect(first.overridesSha256, '');

    final edits = editsFor(raw, '<p>تعديل ثانٍ</p>');
    final editsServer = await startServer(200, edits);
    addTearDown(editsServer.close);
    final updated = bookFor(
      url,
      compressed,
      raw,
      overridesUrl: editsServer.url,
      overridesSha: sha256.convert(edits).toString(),
    );
    expect(updated.sha256, first.sha256, reason: 'the database did not change');
    await downloader.install(updated);
    final second = (await TafsirInstalledStore(paths).list()).single;
    expect(second.sha256, first.sha256);
    expect(second.overridesSha256, isNot(first.overridesSha256));

    final engine = LocalTafsirEngine(paths);
    // No invalidate call: the identity change must be detected.
    final entry = await engine.entry('ar-ibn-kathir', const TafsirAyah(1, 1));
    expect(entry!.text, contains('تعديل ثانٍ'));
    await engine.close();
  });

  test('removing the overrides restores the original text', () async {
    final downloader = TafsirDownloader(
      client: client,
      paths: paths,
      space: const _FixedSpace(1024 * 1024 * 1024),
    );
    final edits = editsFor(raw, '<p>معدل</p>');
    final editsServer = await startServer(200, edits);
    addTearDown(editsServer.close);
    await downloader.install(
      bookFor(
        url,
        compressed,
        raw,
        overridesUrl: editsServer.url,
        overridesSha: sha256.convert(edits).toString(),
      ),
    );
    expect(
      (await TafsirInstalledStore(paths).list()).single.overridesSha256,
      isNotEmpty,
    );
    await downloader.install(bookFor(url, compressed, raw));
    final plain = (await TafsirInstalledStore(paths).list()).single;
    expect(plain.overridesSha256, '');
    expect(plain.overridesPath, isNull);
    expect(await File('${plain.path}/edits.json').exists(), isFalse);
    final engine = LocalTafsirEngine(paths);
    expect(
      (await engine.entry('ar-ibn-kathir', const TafsirAyah(1, 1)))!.edited,
      isFalse,
    );
    await engine.close();
  });

  test(
    'a broken overrides file blocks the install and keeps the old copy',
    () async {
      final downloader = TafsirDownloader(
        client: client,
        paths: paths,
        space: const _FixedSpace(1024 * 1024 * 1024),
      );
      await downloader.install(bookFor(url, compressed, raw));
      final first = (await TafsirInstalledStore(paths).list()).single;

      Future<void> expectBlocked(Uri editsUrl, String sha) async {
        await expectLater(
          downloader.install(
            bookFor(
              url,
              compressed,
              raw,
              overridesUrl: editsUrl,
              overridesSha: sha,
            ),
          ),
          throwsA(isA<TafsirException>()),
        );
        final installed = (await TafsirInstalledStore(paths).list()).single;
        expect(installed.sha256, first.sha256);
        expect(installed.overridesSha256, '');
        final database = await TafsirDatabase.open(installed);
        final entry = await database.entry(
          'ar-ibn-kathir',
          const TafsirAyah(1, 1),
        );
        expect(entry!.edited, isFalse);
        await database.close();
      }

      final server500 = await startServer(500, utf8.encode('down'));
      addTearDown(server500.close);
      await expectBlocked(server500.url, 'f' * 64);

      final server404 = await startServer(404, utf8.encode('missing'));
      addTearDown(server404.close);
      await expectBlocked(server404.url, 'f' * 64);

      final good = editsFor(raw, '<p>معدل</p>');
      final wrongSha = await startServer(200, good);
      addTearDown(wrongSha.close);
      await expectBlocked(wrongSha.url, '0' * 64);

      final notJson = await startServer(200, utf8.encode('not json'));
      addTearDown(notJson.close);
      await expectBlocked(
        notJson.url,
        sha256.convert(utf8.encode('not json')).toString(),
      );

      final wrongBase = editsFor(raw, '<p>معدل</p>', baseSha: '1' * 64);
      final wrongBaseServer = await startServer(200, wrongBase);
      addTearDown(wrongBaseServer.close);
      await expectBlocked(
        wrongBaseServer.url,
        sha256.convert(wrongBase).toString(),
      );
    },
  );

  test('an update replaces the version and prunes the old folder', () async {
    final downloader = TafsirDownloader(
      client: client,
      paths: paths,
      space: const _FixedSpace(1024 * 1024 * 1024),
    );
    await downloader.install(bookFor(url, compressed, raw));
    await downloader.install(bookFor(url, compressed, raw, version: '1.1.0'));
    final installed = await TafsirInstalledStore(paths).list();
    expect(installed, hasLength(1));
    expect(installed.single.version, '1.1.0');
    final folder = Directory('${paths.installed.path}/ar-ibn-kathir');
    final names = [
      for (final entity in await folder.list().toList())
        entity.uri.pathSegments.lastWhere((segment) => segment.isNotEmpty),
    ];
    expect(names, hasLength(1));
    expect(names.single, startsWith('1.1.0-'));
  });

  test(
    'a failed index commit keeps the old copy and removes the new one',
    () async {
      var failCommit = false;
      final store = TafsirInstalledStore(
        paths,
        beforeCommit: () async {
          if (failCommit) throw StateError('injected index failure');
        },
      );
      final downloader = TafsirDownloader(
        client: client,
        paths: paths,
        space: const _FixedSpace(1024 * 1024 * 1024),
        installedStore: store,
      );
      await downloader.install(bookFor(url, compressed, raw));
      final first = (await store.list()).single;

      final secondRaw = await buildDatabase(root, suffix: 'second');
      final secondBytes = await File(secondRaw).readAsBytes();
      final secondCompressed = Uint8List.fromList(gzip.encode(secondBytes));
      final secondServer = _Server(secondCompressed);
      final secondUrl = await secondServer.start();
      addTearDown(secondServer.stop);
      failCommit = true;
      await expectLater(
        downloader.install(bookFor(secondUrl, secondCompressed, secondBytes)),
        throwsA(isA<StateError>()),
      );
      failCommit = false;

      // The index still points at the first copy, which is still readable.
      final afterFailure = (await store.list()).single;
      expect(afterFailure.sha256, first.sha256);
      expect(await File(first.databasePath).exists(), isTrue);
      final engine = LocalTafsirEngine(paths);
      expect(
        (await engine.entry('ar-ibn-kathir', const TafsirAyah(1, 1)))!.text,
        contains('آية 1'),
      );
      await engine.close();
      // The half-installed new folder was discarded.
      final names = [
        for (final entity in await Directory(
          '${paths.installed.path}/ar-ibn-kathir',
        ).list().toList())
          entity.uri.pathSegments.lastWhere((segment) => segment.isNotEmpty),
      ];
      expect(names, hasLength(1));
      expect(names.single, contains(first.sha256.substring(0, 12)));

      // The retry commits the new copy and prunes the old folder.
      await downloader.install(
        bookFor(secondUrl, secondCompressed, secondBytes),
      );
      final updated = (await store.list()).single;
      expect(updated.sha256, isNot(first.sha256));
      expect(await File(updated.databasePath).exists(), isTrue);
      expect(await File(first.databasePath).exists(), isFalse);
    },
  );

  test('recover removes orphans and dead index rows after a restart', () async {
    final downloader = TafsirDownloader(
      client: client,
      paths: paths,
      space: const _FixedSpace(1024 * 1024 * 1024),
    );
    await downloader.install(bookFor(url, compressed, raw));
    final store = TafsirInstalledStore(paths);
    final installed = (await store.list()).single;

    // A directory left by an install killed before the index commit.
    final orphan = Directory(
      '${paths.installed.path}/ar-ibn-kathir/9.9.9-deadbeefde01-none',
    );
    await orphan.create(recursive: true);
    await File('${orphan.path}/tafsir.db').writeAsString('partial');

    // An index row whose database disappeared.
    await store.put(
      InstalledTafsir(
        id: 'ghost-book',
        version: '1.0.0',
        bytes: 1,
        installedAt: DateTime(2026),
        path: '${paths.installed.path}/ghost-book/1.0.0-x-none',
        databasePath: '${paths.installed.path}/ghost-book/missing.db',
        textEntries: 0,
      ),
      prune: false,
    );

    await store.recover();
    expect(await orphan.exists(), isFalse);
    final entries = await store.list();
    expect(entries.map((entry) => entry.id), ['ar-ibn-kathir']);
    expect(entries.single.databasePath, installed.databasePath);
    final index = jsonDecode(await paths.index.readAsString()) as Map;
    final ids = [
      for (final item in index['installed'] as List) (item as Map)['id'],
    ];
    expect(ids, ['ar-ibn-kathir']);
  });

  test('concurrent index updates keep both books', () async {
    final store = TafsirInstalledStore(paths);
    final a = File('${root.path}/a.db')..writeAsStringSync('a');
    final b = File('${root.path}/b.db')..writeAsStringSync('b');
    InstalledTafsir entry(String id, File db) => InstalledTafsir(
      id: id,
      version: '1.0.0',
      bytes: 1,
      installedAt: DateTime(2026),
      path: db.parent.path,
      databasePath: db.path,
      textEntries: 0,
    );
    await Future.wait([
      store.put(entry('book-a', a), prune: false),
      store.put(entry('book-b', b), prune: false),
    ]);
    final ids = (await store.list()).map((entry) => entry.id).toSet();
    expect(ids, {'book-a', 'book-b'});
  });

  test('a corrupt gzip is refused after the hash check passes', () async {
    // Point the book at bytes whose compressed hash matches but that do not
    // decompress: the checksum cannot save us, the decoder must.
    final broken = Uint8List.fromList(
      List<int>.generate(64, (index) => index % 251),
    );
    final brokenServer = _Server(broken);
    final brokenUrl = await brokenServer.start();
    addTearDown(brokenServer.stop);
    final downloader = TafsirDownloader(
      client: client,
      paths: paths,
      space: const _FixedSpace(1024 * 1024 * 1024),
    );
    await expectLater(
      downloader.install(bookFor(brokenUrl, broken, raw)),
      throwsA(
        isA<TafsirException>().having(
          (error) => error.problem,
          'problem',
          TafsirProblem.checksum,
        ),
      ),
    );
    expect(await TafsirInstalledStore(paths).list(), isEmpty);
  });

  test('the manifest reader refuses a plain HTTP download URL', () {
    expect(
      () => TafsirManifest.parse({
        'schema_version': 1,
        'books': [
          {
            'id': 'ar-ibn-kathir',
            'version': '1.0.0',
            'download_url': 'http://example.test/x.db.gz',
            'artifact': {
              'bytes': 1,
              'sha256': 'a' * 64,
              'uncompressed_bytes': 1,
              'uncompressed_sha256': 'b' * 64,
            },
          },
        ],
      }),
      throwsA(isA<TafsirException>()),
    );
  });
}
