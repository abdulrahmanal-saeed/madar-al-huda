// The server's package builder (hosting/admin/hadith-package.php) writes
// test/fixtures/hadith_server_package.json from synthetic placeholder
// records, and hosting/tests/hadith_package_test.php fails if its output
// drifts. Parsing and installing the same file here keeps the server and the
// app agreeing on the format.
import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/hadith/data/local/hadith_content_store.dart';
import 'package:madar_al_huda/features/hadith/data/packages/hadith_package.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_records.dart';

import 'fixtures.dart';

void main() {
  late Object? json;

  setUpAll(() {
    json = jsonDecode(
      File('test/fixtures/hadith_server_package.json').readAsStringSync(),
    );
  });

  test('the app accepts the package the server builds', () {
    final package = HadithPackage.parse(json);
    expect(package.id, 'test-book');
    expect(package.version, '1.0.0');
    expect(package.hadiths.map((h) => h.stableId), [
      'hadeethenc:9001',
      'mh:test-2',
    ]);
    expect(package.hadiths.first.legacyId, '9001');
    expect(package.entries.map((e) => e.number), ['1', '2']);
    expect(package.sources.single.redistribution, 'allowed');
  });

  test('it installs, opens by its old id and is searchable', () async {
    final folder = await Directory.systemTemp.createTemp('hadith-server');
    addTearDown(() => folder.delete(recursive: true));
    final store = await HadithContentStore.open(
      testDatabaseFactory(),
      '${folder.path}/content.sqlite',
    );
    addTearDown(store.close);
    await store.install(HadithPackage.parse(json), sha256: 'x', bytes: 1);

    final record = await store.byLegacyId('9001');
    expect(record?.gradings.single.grade.ar, 'درجة اختبار');
    expect(record?.gradings.single.scholar.ar, 'عالم اختبار');
    expect(record?.sources.single.credit.en, 'Test source');
    expect(record?.topics.single.title.en, 'Topic');
    expect((await store.books()).single.hadithCount, 2);
    expect(
      (await store.search(const HadithQuery('الثاني'))).total +
          (await store.search(const HadithQuery('second'))).total,
      greaterThan(0),
    );
  });

  test('the manifest shape the server sends parses', () {
    final manifest = HadithManifest.parse(
      {
        'schemaVersion': 1,
        'kind': 'hadith_packages',
        'packages': [
          {
            'id': 'test-book',
            'version': '1.0.0',
            'kind': 'full',
            'bytes': 1200,
            'sha256': 'a' * 64,
            'url': '/admin/?feed=hadith-package&id=test-book&version=1.0.0',
            'minSchema': 1,
            'hadithCount': 2,
            'titles': {'ar': 'كتاب اختبار', 'en': 'Test book'},
          },
        ],
      },
      Uri.parse(
        'https://quran.abdulrahmanalsaeed.com/admin/?feed=hadith-manifest',
      ),
    );
    expect(
      manifest.packages.single.url.toString(),
      'https://quran.abdulrahmanalsaeed.com/admin/?feed=hadith-package&id=test-book&version=1.0.0',
    );
    expect(manifest.packages.single.title.en, 'Test book');
  });
}
