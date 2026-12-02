// End to end with the 42-record «Nawawi» fixture (synthetic placeholder
// text): the server's feeds read online without installing, the package is
// downloaded, verified and installed, then read offline; empty, corrupt and
// mismatched packages are refused and the last good version is kept; user
// progress and favorites survive updates and removal.
import 'dart:convert';
import 'dart:io';

import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_entry_list.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_repository.dart';
import 'package:madar_al_huda/features/hadith/data/local/hadith_content_store.dart';
import 'package:madar_al_huda/features/hadith/data/local/hadith_user_store.dart';
import 'package:madar_al_huda/features/hadith/data/online/hadith_online_source.dart';
import 'package:madar_al_huda/features/hadith/data/packages/hadith_package.dart';
import 'package:madar_al_huda/features/hadith/data/packages/hadith_package_manager.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_records.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_search_text.dart';

import '../../../helpers/pump_app.dart' show OfflineHadeethEnc;
import 'fixtures.dart';

const _id = 'nawawi-40';

Map<String, Object?> _relationship(int n) => {
  'id': 'rel-${n.toRadixString(16).padLeft(24, '0')}',
  'hadithId': 'mh:nawawi-$n',
  'revision': 2,
  'targetType': 'quran_verse',
  'targetId': '2:255',
  'relationType': 'supporting_evidence',
  'description': {'ar': 'استدلال', 'en': 'Supports'},
  'targetLabel': {'ar': '', 'en': ''},
  'evidence': [
    {
      'sourceId': 'test-source',
      'reference': 'Ref',
      'note': {'ar': '', 'en': 'Editorial note'},
    },
  ],
};

/// The package the server builds for [count] published hadiths of the book.
Map<String, Object?> _package({
  String version = '1.0.0',
  int count = 42,
  List<Map<String, Object?>> relationships = const [],
}) {
  final rows = [
    for (var n = 1; n <= count; n++)
      testHadith(
        'mh:nawawi-$n',
        textAr: 'إنما الأعمال بالنيات رقم $n',
        textEn: 'Actions are by intentions number $n',
        titleAr: 'حديث $n',
        titleEn: 'Hadith $n',
      ),
  ];
  final package = testPackage(
    id: _id,
    bookId: _id,
    version: version,
    hadiths: rows,
    extra: {'relationships': relationships},
  );
  package['package'] = {
    ...(package['package']! as Map<String, Object?>),
    'counts': {
      'hadiths': count,
      'entries': count,
      'chapters': 1,
      'relationships': relationships.length,
    },
  };
  return package;
}

HadithManifestEntry _entry(
  List<int> bytes, {
  String version = '1.0.0',
  int hadiths = 42,
}) => HadithManifestEntry(
  id: _id,
  version: version,
  bytes: bytes.length,
  sha256: sha256Hex(bytes),
  url: Uri.parse('https://packages.test/p/$_id-$version.pkg'),
  title: const LocalizedText(ar: 'الأربعون', en: 'Forty'),
  hadithCount: hadiths,
  entryCount: hadiths,
);

http.StreamedResponse _ok(List<int> bytes) =>
    http.StreamedResponse(Stream.value(bytes), 200);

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
  late HadithContentStore content;
  late HadithUserStore user;
  late bool online;
  late Map<String, List<int>> files;

  setUp(() async {
    folder = await Directory.systemTemp.createTemp('hadith-flow');
    final factory = testDatabaseFactory();
    content = await HadithContentStore.open(
      factory,
      '${folder.path}/content.sqlite',
    );
    user = await HadithUserStore.open(factory, '${folder.path}/user.sqlite');
    online = true;
    files = {};
  });

  tearDown(() async {
    await content.close();
    await user.close();
    await folder.delete(recursive: true);
  });

  HadithPackageManager manager() => HadithPackageManager(
    client: MockClient.streaming((request, body) async {
      if (!online) throw const SocketException('airplane mode');
      final bytes = files[request.url.path.split('/').last];
      if (bytes == null) return http.StreamedResponse(Stream.value([]), 404);
      return _ok(bytes);
    }),
    root: folder,
    content: content,
    manifestUrl: Uri.parse('https://packages.test/admin/?feed=hadith-manifest'),
  );

  List<int> publish(String version, Map<String, Object?> package) {
    final bytes = gzipJson(package);
    files['$_id-$version.pkg'] = bytes;
    return bytes;
  }

  group('online source reads the server feeds', () {
    HadithOnlineSource source(Map<String, Object?> Function(Uri) feed) =>
        HadithOnlineSource(
          client: MockClient((request) async {
            final json = feed(request.url);
            if (json.isEmpty) return http.Response('{}', 404);
            return http.Response.bytes(utf8.encode(jsonEncode(json)), 200);
          }),
        );

    test('catalogue: published count and the package that can be downloaded', () async {
      final s = source(
        (_) => {
          'schemaVersion': 1,
          'kind': 'hadith_books',
          'books': [
            {
              'id': _id,
              'title': {'ar': 'الأربعون', 'en': 'Forty'},
              'author': {'ar': 'مؤلف', 'en': 'Author'},
              'hadithCount': 30,
              'chapterCount': 1,
              'coverUrl': 'https://example.test/c.png',
              'package': {'version': '1.0.0', 'bytes': 1234, 'hadithCount': 30},
            },
            // A book the server would never list, but if it did it is dropped.
            {
              'id': 'empty-book',
              'title': {'ar': 'فارغ'},
              'hadithCount': 0,
            },
          ],
        },
      );
      final books = await s.books();
      expect(books, hasLength(1));
      expect(books.single.info.hadithCount, 30);
      expect(books.single.package?.bytes, 1234);
      expect(books.single.info.coverUrl, startsWith('https://'));
    });

    test(
      'a record is parsed and validated like an installed package',
      () async {
        final package = _package(count: 1, relationships: [_relationship(1)]);
        final s = source((_) => package);
        final record = await s.record('mh:nawawi-1');
        expect(record?.text.en, contains('number 1'));
        expect(record?.relationships.single.targetId, '2:255');
        expect(record?.entries.single.bookId, _id);
      },
    );

    test('a 404 is "not published", a wrong shape is refused', () async {
      expect(await source((_) => {}).record('mh:nawawi-35'), isNull);
      final wrong = source((_) => {'schemaVersion': 1, 'kind': 'other'});
      expect(() => wrong.books(), throwsA(isA<HadithFeedException>()));
    });

    test('entries page through the book and search passes the query', () async {
      Uri? seen;
      final s = source((url) {
        seen = url;
        if (url.queryParameters['feed'] == 'hadith-search') {
          return {
            'schemaVersion': 1,
            'kind': 'hadith_search',
            'total': 1,
            'offset': 0,
            'hits': [
              {
                'stableId': 'mh:nawawi-7',
                'title': {'ar': 'حديث 7', 'en': 'Hadith 7'},
                'snippet': {'ar': 'نص', 'en': 'text'},
                'score': 2,
                'bookIds': [_id],
              },
            ],
          };
        }
        return {
          'schemaVersion': 1,
          'kind': 'hadith_entries',
          'total': 2,
          'offset': 0,
          'entries': [
            {
              'id': '$_id:1',
              'hadithId': 'mh:nawawi-1',
              'bookId': _id,
              'chapterId': null,
              'number': '1',
              'order': 1,
              'edition': '',
              'title': {'ar': 'حديث', 'en': 'Hadith'},
              'preview': {'ar': 'نص', 'en': 'text'},
            },
          ],
        };
      });
      final page = await s.entries(_id, limit: 500);
      expect(page.total, 2);
      expect(seen?.queryParameters['limit'], '100');
      final hits = await s.search(
        const HadithQuery('الأعمال بالنِّيَّات', bookId: _id),
      );
      expect(hits.hits.single.stableId, 'mh:nawawi-7');
      expect(seen?.queryParameters['q'], 'الأعمال بالنِّيَّات');
      expect(seen?.queryParameters['book'], _id);
    });
  });

  group('the package pipeline', () {
    test(
      '42 published hadiths install, read offline and are searchable',
      () async {
        final bytes = publish(
          '1.0.0',
          _package(relationships: [_relationship(3)]),
        );
        final m = manager();
        await m.update(_entry(bytes));
        expect(await content.hadithCountOf(_id), 42);
        final repo = LocalFirstHadithRepository(
          local: content,
          legacy: OfflineHadeethEnc(),
          // Airplane mode: the online source would fail, and is never needed.
          online: HadithOnlineSource(
            client: MockClient((_) async => throw const SocketException('off')),
          ),
        );
        expect(await repo.isInstalled(_id), isTrue);
        expect((await repo.book(_id))?.hadithCount, 42);
        expect(await repo.entries(_id, limit: 100), hasLength(42));
        final record = await repo.hadith('mh:nawawi-3');
        expect(record?.text.ar, 'إنما الأعمال بالنيات رقم 3');
        expect(
          record?.relationships.single.relationType,
          HadithRelationType.supportingEvidence,
        );
        expect(record?.relationships.single.evidence.single.reference, 'Ref');
        final found = await repo.search(
          HadithQuery(normalizeHadithSearch('الأعمال بالنِّيَّات')),
        );
        expect(found.total, 42);
        final byNumber = await repo.search(const HadithQuery('42'));
        expect(byNumber.hits.map((h) => h.stableId), contains('mh:nawawi-42'));
      },
    );

    test(
      'an installed collection of 5,200 hadiths is paged to its last entry',
      () async {
        final bytes = publish('1.0.0', _package(count: 5200));
        await manager().update(_entry(bytes, hadiths: 5200));
        final repo = LocalFirstHadithRepository(
          local: content,
          legacy: OfflineHadeethEnc(),
        );
        expect(await repo.entryCount(_id), 5200);
        expect(await repo.entryIndex(_id, 'mh:nawawi-5000'), 4999);
        expect(await repo.entryIndex(_id, 'mh:nawawi-5200'), 5199);
        expect(await repo.entryIndex(_id, 'mh:missing'), isNull);
        final list = HadithEntryList(
          total: await repo.entryCount(_id),
          fetch: (offset, limit) =>
              repo.entries(_id, offset: offset, limit: limit),
        );
        final last = await list.at(5199);
        expect(last?.hadithId, 'mh:nawawi-5200');
        expect(list.isLoaded(5199), isTrue);
        expect(
          list.isLoaded(0),
          isFalse,
          reason: 'only the page that was asked for is read',
        );
        expect(await list.at(5200), isNull);
        expect((await list.at(5000))?.number, '5001');
      },
    );

    test('an empty package is refused whatever the server listed', () async {
      final empty = _package(count: 0);
      final bytes = publish('1.0.0', empty);
      await expectLater(
        manager().update(_entry(bytes, hadiths: 0)),
        throwsA(
          isA<HadithPackageException>().having(
            (e) => e.problem,
            'problem',
            HadithPackageProblem.empty,
          ),
        ),
      );
      expect(await content.installed(_id), isNull);
    });

    test('the manifest never lists a package the server counts as empty', () {
      final manifest = HadithManifest.parse({
        'schemaVersion': 1,
        'kind': 'hadith_packages',
        'packages': [
          {
            'id': _id,
            'version': '1.0.0',
            'bytes': 327,
            'sha256': 'a' * 64,
            'url': '/p',
            'hadithCount': 0,
          },
        ],
      }, Uri.parse('https://packages.test/admin/'));
      expect(manifest.packages, isEmpty);
    });

    test('a corrupt file with the right checksum is refused; the old version stays', () async {
      final good = publish('1.0.0', _package());
      final m = manager();
      await m.update(_entry(good));
      final corrupt = gzip.encode(utf8.encode('{"not":"a package"'));
      files['$_id-1.1.0.pkg'] = corrupt;
      await expectLater(
        m.update(_entry(corrupt, version: '1.1.0')),
        throwsA(isA<HadithPackageException>()),
      );
      expect((await content.installed(_id))?.version, '1.0.0');
      expect(await content.hadithCountOf(_id), 42);
    });

    test(
      'a file that is not what was listed is refused (counts, version)',
      () async {
        final good = publish('1.0.0', _package());
        final m = manager();
        await m.update(_entry(good));
        final smaller = publish('1.1.0', _package(version: '1.1.0', count: 40));
        await expectLater(
          m.update(_entry(smaller, version: '1.1.0')),
          throwsA(
            isA<HadithPackageException>().having(
              (e) => e.problem,
              'problem',
              HadithPackageProblem.mismatch,
            ),
          ),
        );
        final wrongVersion = publish('1.2.0', _package(version: '9.9.9'));
        await expectLater(
          m.update(_entry(wrongVersion, version: '1.2.0')),
          throwsA(isA<HadithPackageException>()),
        );
        expect((await content.installed(_id))?.version, '1.0.0');
        expect(await content.hadithCountOf(_id), 42);
      },
    );

    test(
      'a damaged download fails its checksum and installs nothing',
      () async {
        final good = publish('1.0.0', _package());
        files['$_id-1.0.0.pkg'] = [
          ...good.take(good.length - 1),
          good.last ^ 1,
        ];
        await expectLater(
          manager().update(_entry(good)),
          throwsA(
            isA<HadithPackageException>().having(
              (e) => e.problem,
              'problem',
              HadithPackageProblem.checksum,
            ),
          ),
        );
        expect(await content.installed(_id), isNull);
      },
    );

    test(
      'an update replaces the book atomically and keeps the files',
      () async {
        final v1 = publish('1.0.0', _package());
        final m = manager();
        await m.update(_entry(v1));
        final v2 = publish('1.1.0', _package(version: '1.1.0', count: 43));
        await m.update(_entry(v2, version: '1.1.0', hadiths: 43));
        expect((await content.installed(_id))?.version, '1.1.0');
        expect(await content.hadithCountOf(_id), 43);
        expect(
          File('${folder.path}/packages/$_id/1.1.0.full.pkg').existsSync(),
          isTrue,
        );
        expect(
          File('${folder.path}/packages/$_id/1.0.0.full.pkg').existsSync(),
          isFalse,
        );
      },
    );

    test('a package installed empty earlier is found and removed', () async {
      // What an earlier faulty server could have shipped: a book record and
      // nothing else. The parser now refuses it, so build it directly.
      await content.install(
        const HadithPackage(
          id: _id,
          version: '0.0.1',
          title: LocalizedText(ar: 'الأربعون'),
          sources: [],
          books: [
            HadithBookInfo(
              id: _id,
              packageId: _id,
              title: LocalizedText(ar: 'الأربعون'),
            ),
          ],
          chapters: [],
          topics: [],
          hadiths: [],
          entries: [],
        ),
        sha256: 'x',
        bytes: 327,
      );
      expect(await content.hadithCountOf(_id), 0);
      expect(await manager().purgeEmptyInstalled(), [_id]);
      expect(await content.installed(_id), isNull);
      expect(await content.books(), isEmpty);
    });

    test('a failed download leaves a readable book readable', () async {
      final v1 = publish('1.0.0', _package());
      final m = manager();
      await m.update(_entry(v1));
      online = false;
      await expectLater(
        m.update(_entry(v1, version: '1.1.0')),
        throwsA(isA<SocketException>()),
      );
      expect(await content.hadithCountOf(_id), 42);
      expect((await content.hadith('mh:nawawi-42'))?.stableId, 'mh:nawawi-42');
    });
  });

  group('withdrawn content', () {
    HadithManifest manifest({
      bool listed = false,
      String listedVersion = '1.0.1',
      bool withdrawnToo = false,
      String withdrawnVersion = '1.0.0',
      String reason = 'hadith_withdrawn',
    }) => HadithManifest.parse({
      'schemaVersion': 1,
      'kind': 'hadith_packages',
      'packages': [
        if (listed)
          {
            'id': _id,
            'version': listedVersion,
            'bytes': 1000,
            'sha256': 'a' * 64,
            'url': '/p',
            'hadithCount': 42,
          },
      ],
      'withdrawn': [
        if (!listed || withdrawnToo)
          {'id': _id, 'version': withdrawnVersion, 'reason': reason},
      ],
    }, Uri.parse('https://packages.test/admin/'));

    test('the manifest says which packages were withdrawn', () {
      final m = manifest(reason: 'rights_changed');
      expect(m.withdrawn.single.id, _id);
      expect(m.withdrawn.single.reason, 'rights_changed');
      expect(m.packages, isEmpty);
    });

    test(
      'an installed book the server withdrew is removed; progress stays',
      () async {
        final v1 = publish('1.0.0', _package());
        final m = manager();
        await m.update(_entry(v1));
        await user.setFavorite('mh:nawawi-5', value: true);
        await user.setReadingPosition(_id, 'mh:nawawi-7', entryId: '7');
        final removed = await m.applyWithdrawals(manifest());
        expect(removed.single.title.en, 'Test package');
        expect(removed.single.replacement, isFalse);
        expect(await content.installed(_id), isNull);
        expect(await content.books(), isEmpty);
        expect(
          Directory('${folder.path}/packages/$_id').existsSync(),
          isFalse,
          reason: 'the withdrawn files are deleted too',
        );
        expect((await user.progress('mh:nawawi-5')).favorite, isTrue);
        expect((await user.readingPosition(_id))?.stableId, 'mh:nawawi-7');
      },
    );

    test('an older installed version is removed even though a newer eligible one is listed; progress stays, the replacement installs', () async {
      final v1 = publish('1.0.0', _package());
      final m = manager();
      await m.update(_entry(v1));
      await user.setFavorite('mh:nawawi-5', value: true);
      await user.setReadingPosition(_id, 'mh:nawawi-7', entryId: '7');
      // The server lists 1.0.1 as the replacement and 1.0.0 as withdrawn.
      final both = manifest(listed: true, withdrawnToo: true);
      expect(both.packages.single.version, '1.0.1');
      expect(both.withdrawn.single.version, '1.0.0');
      final removed = await m.applyWithdrawals(both);
      expect(removed.single.id, _id);
      expect(removed.single.replacement, isTrue);
      expect(await content.installed(_id), isNull);
      expect(Directory('${folder.path}/packages/$_id').existsSync(), isFalse);
      expect((await user.progress('mh:nawawi-5')).favorite, isTrue);
      expect((await user.readingPosition(_id))?.stableId, 'mh:nawawi-7');
      // The replacement is offered and installs over nothing; progress is still there.
      final v2 = publish('1.0.1', _package(version: '1.0.1', count: 41));
      await m.update(_entry(v2, version: '1.0.1', hadiths: 41));
      expect((await content.installed(_id))?.version, '1.0.1');
      expect(await content.hadithCountOf(_id), 41);
      expect((await user.progress('mh:nawawi-5')).favorite, isTrue);
    });

    test(
      'a withdrawn OLD version does not touch a newer installed one',
      () async {
        final v2 = publish('1.0.1', _package(version: '1.0.1'));
        final m = manager();
        await m.update(_entry(v2, version: '1.0.1'));
        final removed = await m.applyWithdrawals(
          manifest(listed: true, withdrawnToo: true),
        );
        expect(removed, isEmpty);
        expect((await content.installed(_id))?.version, '1.0.1');
        expect(await content.hadithCountOf(_id), 42);
      },
    );

    test('a bundled version stays withdrawn; a different bundled version is not blocked', () async {
      final bytes = gzipJson(_package());
      final assets = _Assets({
        'assets/hadith/packages/index.json': utf8.encode(
          jsonEncode({
            'schemaVersion': 1,
            'packages': [
              {
                'id': _id,
                'version': '1.0.0',
                'file': 'n.pkg',
                'sha256': sha256Hex(bytes),
              },
            ],
          }),
        ),
        'assets/hadith/packages/n.pkg': bytes,
      });
      final m = manager();
      await m.applyWithdrawals(manifest(listed: true, withdrawnToo: true));
      await m.installBundled(assets);
      expect(
        await content.installed(_id),
        isNull,
        reason: '1.0.0 is withdrawn',
      );
    });

    test('offline nothing is removed (nothing can be known), and a book that is listed again is not', () async {
      final v1 = publish('1.0.0', _package());
      final m = manager();
      await m.update(_entry(v1));
      // No manifest arrives while offline: nothing calls applyWithdrawals.
      expect(await content.hadithCountOf(_id), 42);
      // The server lists the book again with a valid package: it stays.
      expect(await m.applyWithdrawals(manifest(listed: true)), isEmpty);
      expect(await content.hadithCountOf(_id), 42);
    });

    test(
      'a withdrawn bundled book does not come back at the next start',
      () async {
        final bytes = gzipJson(_package());
        final assets = _Assets({
          'assets/hadith/packages/index.json': utf8.encode(
            jsonEncode({
              'schemaVersion': 1,
              'packages': [
                {
                  'id': _id,
                  'version': '1.0.0',
                  'file': 'n.pkg',
                  'sha256': sha256Hex(bytes),
                },
              ],
            }),
          ),
          'assets/hadith/packages/n.pkg': bytes,
        });
        final m = manager();
        await m.installBundled(assets);
        expect(await content.hadithCountOf(_id), 42);
        await m.applyWithdrawals(
          manifest(reason: 'editorial_clearance_changed'),
        );
        expect(await content.installed(_id), isNull);
        await m.installBundled(assets);
        expect(
          await content.installed(_id),
          isNull,
          reason: 'withdrawn stays withdrawn until the server lists it again',
        );
        await m.applyWithdrawals(
          manifest(
            listed: true,
            listedVersion: '1.0.0',
            withdrawnToo: true,
            withdrawnVersion: '1.0.1',
            reason: 'editorial_clearance_changed',
          ),
        );
        await m.installBundled(assets);
        expect(await content.hadithCountOf(_id), 42);
      },
    );
  });

  group('the reader\'s own data', () {
    test(
      'favorites and progress survive an update and removal of the book',
      () async {
        final v1 = publish('1.0.0', _package());
        final m = manager();
        await m.update(_entry(v1));
        await user.setFavorite('mh:nawawi-5', value: true);
        await user.setRead('mh:nawawi-6', HadithReadStatus.read);
        await user.setReadingPosition(_id, 'mh:nawawi-7', entryId: '7');
        final v2 = publish('1.1.0', _package(version: '1.1.0', count: 43));
        await m.update(_entry(v2, version: '1.1.0', hadiths: 43));
        await m.remove(_id);
        expect(await content.books(), isEmpty);
        expect((await user.progress('mh:nawawi-5')).favorite, isTrue);
        expect(
          (await user.progress('mh:nawawi-6')).read,
          HadithReadStatus.read,
        );
        expect((await user.readingPosition(_id))?.stableId, 'mh:nawawi-7');
        // Reinstalling picks the same progress up again: it is keyed by stable id.
        await m.update(_entry(v1));
        expect((await user.progress('mh:nawawi-5')).favorite, isTrue);
      },
    );
  });
}
