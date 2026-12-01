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

// Ids by number: identifiers, not content (see docs/content/hadith/nawawi40/build_payload.py).
const _ids = [
  66511, 4563, 66512, 66513, 66514, 66515, 66516, 4211, 66517, 66518, 66519,
  65255, 66520, 4714, 5437, 4709, 66521, 4302, 66522, 66523, 66524, 66525,
  66526, 4810, 4558, 66527, 66540, 66529, 66530, 66510, 4307, 66531, 66532,
  65001, 4706, 4801, 66533, 66534, 4216, 4704, 66535, 5456, //
];

/// Real private files when MADAR_PRIVATE_HADITH_DIR points at them; otherwise
/// synthetic placeholders with the same shape, so CI never needs the content.
({Map<String, Object?> payload, Map<String, Object?> source, bool real})
_inputs() {
  final dir = Platform.environment['MADAR_PRIVATE_HADITH_DIR'];
  if (dir != null &&
      File('$dir/nawawi40.import.json').existsSync() &&
      File('$dir/nawawi40.source.json').existsSync()) {
    Map<String, Object?> read(String name) =>
        jsonDecode(File('$dir/$name').readAsStringSync())
            as Map<String, Object?>;
    return (
      payload: read('nawawi40.import.json'),
      source: read('nawawi40.source.json'),
      real: true,
    );
  }
  return (
    payload: {
      'schemaVersion': 1,
      'items': [
        {
          'kind': 'book',
          'operation': 'upsert',
          'record': {
            'id': 'nawawi-40',
            'title': {'ar': 'الأربعون النووية', 'en': "Al-Nawawi's Forty"},
            'author': {'ar': 'الإمام النووي', 'en': 'Imam al-Nawawi'},
            'sortOrder': 1,
          },
        },
        for (final (i, id) in _ids.indexed)
          {
            'kind': 'hadith',
            'operation': 'upsert',
            'record': {
              'stableId': 'hadeethenc:$id',
              'legacyId': '$id',
              'title': {'ar': 'عنوان اختبار ${i + 1}', 'en': 'Title ${i + 1}'},
              'text': {
                'ar': 'نص اختبار رقم ${i + 1} كلمة${i + 1}',
                'en': 'Placeholder text ${i + 1} item${i + 1}',
              },
              'narrator': {'ar': 'راوي اختبار', 'en': 'Test narrator'},
              'explanation': {
                'ar': 'شرح اختبار ${i + 1}',
                'en': 'Placeholder explanation ${i + 1}',
              },
              'takhrij': {'ar': 'تخريج اختبار', 'en': 'Placeholder takhrij'},
              'sources': {
                'text': 'hadeethenc',
                'translation': 'hadeethenc',
                'explanation': 'hadeethenc',
              },
              'sourceVersion': 'ar 1.8.0 · en 1.25.0',
              'references': <Object?>[],
              'gradings': [
                {
                  'grade': {'ar': 'صحيح', 'en': 'Authentic'},
                  'sourceId': 'hadeethenc',
                },
              ],
              'benefits': <Object?>[],
              'words': <Object?>[],
              'topics': <Object?>[],
              'entries': [
                {
                  'bookId': 'nawawi-40',
                  'chapterId': null,
                  'number': '${i + 1}',
                  'order': i + 1,
                  'edition': '',
                },
              ],
            },
          },
      ],
    },
    source: {
      'id': 'hadeethenc',
      'name': {'ar': 'مصدر اختبار', 'en': 'Synthetic source'},
      'publisher': 'Synthetic',
      'version': 'ar 1.8.0 · en 1.25.0',
      'redistribution': 'allowed',
      'modification': 'forbidden',
      'credit': {'ar': 'مصدر اختبار', 'en': 'Synthetic source'},
    },
    real: false,
  );
}

void main() {
  late List<Map<String, Object?>> records;
  late Map<String, Object?> package;
  var real = false;

  setUpAll(() {
    final inputs = _inputs();
    real = inputs.real;
    final payload = inputs.payload;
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
      'sources': [inputs.source],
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

    // Arabic without tashkeel, and English (the real wording only with the
    // private files; the synthetic words otherwise).
    final arabic = await store.search(
      HadithQuery(real ? 'انما الاعمال بالنيات' : 'نص اختبار رقم 1 كلمة1'),
    );
    expect(arabic.hits.first.stableId, 'hadeethenc:66511');
    final english = await store.search(
      HadithQuery(real ? 'intentions' : 'item1'),
    );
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
