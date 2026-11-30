// The real draft import of «الأربعون النووية» (docs/content/hadith/nawawi40),
// shaped into a package the way the server's builder does, then parsed and
// installed by the app's own code. Proves the content is accepted as it is,
// reads offline, and can be found by search.
import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/hadith/data/local/hadith_content_store.dart';
import 'package:madar_al_huda/features/hadith/data/packages/hadith_package.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_grade.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_records.dart';

import 'fixtures.dart';

const _dir = '../../docs/content/hadith/nawawi40';

Map<String, Object?> _read(String name) =>
    jsonDecode(File('$_dir/$name').readAsStringSync()) as Map<String, Object?>;

void main() {
  late List<Map<String, Object?>> records;
  late Map<String, Object?> package;

  setUpAll(() {
    final payload = _read('nawawi40.import.json');
    final items = (payload['items']! as List).cast<Map<String, Object?>>();
    final book = Map<String, Object?>.of(
      items.first['record']! as Map<String, Object?>,
    )..removeWhere((k, _) => k == 'expectedCount' || k == 'visibility');
    records = [
      for (final item in items.skip(1)) item['record']! as Map<String, Object?>,
    ];
    package = {
      'schemaVersion': 1,
      'kind': 'hadith_package',
      'package': {
        'id': 'nawawi-40',
        'version': '1.0.0',
        'titles': book['title'],
      },
      'sources': [_read('nawawi40.source.json')],
      'books': [book],
      'hadiths': [
        for (final r in records)
          {...r, 'revision': 1, 'reviewStatus': 'published'},
      ],
      'entries': [
        for (final r in records)
          for (final e in (r['entries']! as List).cast<Map<String, Object?>>())
            {...e, 'id': 'nawawi-40:${e['number']}', 'hadithId': r['stableId']},
      ],
    };
  });

  test('the app accepts all 42 hadiths as imported', () {
    final parsed = HadithPackage.parse(package);
    expect(parsed.hadiths, hasLength(42));
    expect(parsed.entries.map((e) => e.number), [
      for (var i = 1; i <= 42; i++) '$i',
    ]);
    expect(parsed.sources.single.redistribution, 'allowed');
    expect(parsed.sources.single.version, 'ar 1.8.0 · en 1.25.0');
  });

  test('installed, it reads and searches with no connection', () async {
    final folder = await Directory.systemTemp.createTemp('nawawi');
    addTearDown(() => folder.delete(recursive: true));
    final store = await HadithContentStore.open(
      testDatabaseFactory(),
      '${folder.path}/content.sqlite',
    );
    addTearDown(store.close);
    await store.install(HadithPackage.parse(package), sha256: 'x', bytes: 1);

    final book = (await store.books()).single;
    expect(book.hadithCount, 42);
    expect(book.title.ar, 'الأربعون النووية');
    final entries = await store.entries('nawawi-40', limit: 100);
    expect(entries.map((e) => e.number), [for (var i = 1; i <= 42; i++) '$i']);

    // The first hadith, by its old HadeethEnc id, word for word.
    final first = await store.byLegacyId('66511');
    expect(first?.text.ar, (records.first['text']! as Map)['ar']);
    expect(first?.gradings.single.grade.ar, 'صحيح');
    expect(
      readHadithGrade(first!.gradings.single.grade.en).level,
      HadithGradeLevel.sahih,
    );
    expect(first.sources.single.id, 'hadeethenc');

    // Arabic without tashkeel, and English.
    final arabic = await store.search(
      const HadithQuery('انما الاعمال بالنيات'),
    );
    expect(arabic.hits.first.stableId, 'hadeethenc:66511');
    final english = await store.search(const HadithQuery('intentions'));
    expect(english.total, greaterThan(0));

    // Every hadith has its Arabic text, translation, explanation and grade.
    for (final entry in entries) {
      final record = await store.hadith(entry.hadithId);
      expect(record!.text.ar, isNotEmpty, reason: entry.hadithId);
      expect(record.text.en, isNotEmpty, reason: entry.hadithId);
      expect(record.explanation.ar, isNotEmpty, reason: entry.hadithId);
      expect(record.gradings, isNotEmpty, reason: entry.hadithId);
      expect(record.takhrij.ar, isNotEmpty, reason: entry.hadithId);
    }
  });
}
