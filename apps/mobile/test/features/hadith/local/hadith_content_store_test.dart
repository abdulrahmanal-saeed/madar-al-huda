import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/hadith/data/local/hadith_content_store.dart';
import 'package:madar_al_huda/features/hadith/data/packages/hadith_package.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_records.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import 'fixtures.dart';

void main() {
  late Directory folder;
  late DatabaseFactory factory;
  late HadithContentStore store;

  setUp(() async {
    folder = await Directory.systemTemp.createTemp('hadith-content');
    factory = testDatabaseFactory();
    store = await HadithContentStore.open(
      factory,
      '${folder.path}/content.sqlite',
    );
  });

  tearDown(() async {
    await store.close();
    await folder.delete(recursive: true);
  });

  Future<void> install(Map<String, Object?> json, {String sha = 'x'}) =>
      store.install(HadithPackage.parse(json), sha256: sha, bytes: 1);

  test('a fresh database is at the current schema version', () async {
    final db = await factory.openDatabase('${folder.path}/content.sqlite');
    expect(await db.getVersion(), hadithContentSchemaVersion);
    await db.close();
    expect(store.rebuilt, isFalse);
  });

  test(
    'schema v5 folds old Persian search keys without changing stored text',
    () async {
      const id = 'mh:persian-search-fixture';
      const text = 'کلمة فارسیة';
      await install(
        testPackage(
          hadiths: [
            testHadith(id)..['text'] = {'ar': text, 'en': 'Synthetic wording'},
          ],
        ),
      );
      await store.close();
      final path = '${folder.path}/content.sqlite';
      final previous = await factory.openDatabase(path);
      await previous.update('hadith_search', {'body': 'کلمه فارسیه'});
      await previous.setVersion(4);
      await previous.close();
      store = await HadithContentStore.open(factory, path);
      expect(store.rebuilt, isFalse);
      expect((await store.hadith(id))?.text.ar, text);
      expect(
        (await store.search(const HadithQuery('كلمة فارسية')))
            .hits
            .single
            .stableId,
        id,
      );
    },
  );

  test('installs books, chapters and entries with counted totals', () async {
    await install(testPackage(count: 4));
    final books = await store.books();
    expect(books.single.title.ar, 'كتاب اختبار');
    expect(books.single.hadithCount, 4);
    expect(books.single.chapterCount, 1);
    final entries = await store.entries('book-a');
    expect(entries.map((e) => e.number), ['1', '2', '3', '4']);
    expect(entries.first.title.en, 'Test title');
    final record = await store.byLegacyId('9001');
    expect(record?.stableId, 'mh:test-1');
    expect(record?.sources.single.credit.en, 'Test source');
    expect(record?.benefits.single.text.ar, 'فائدة اختبار');
  });

  test('installing the same package twice leaves no duplicates', () async {
    await install(testPackage());
    await install(testPackage());
    expect((await store.entries('book-a')).length, 3);
    final search = await store.search(const HadithQuery('اختبار'));
    expect(search.total, 3);
  });

  test(
    'the same hadith can appear in two books with its own numbers',
    () async {
      await install(
        testPackage(
          hadiths: [testHadith('mh:shared')],
          entries: [
            {
              'id': 'a1',
              'hadithId': 'mh:shared',
              'bookId': 'book-a',
              'number': '12',
            },
          ],
        ),
      );
      await install(
        testPackage(
          id: 'other-book',
          bookId: 'book-b',
          hadiths: [testHadith('mh:shared')],
          entries: [
            {
              'id': 'b1',
              'hadithId': 'mh:shared',
              'bookId': 'book-b',
              'number': '3a',
            },
          ],
        ),
      );
      final record = await store.hadith('mh:shared');
      expect(
        {for (final e in record!.entries) e.bookId: e.number},
        {'book-a': '12', 'book-b': '3a'},
      );
    },
  );

  test('the newest revision of a hadith wins across packages', () async {
    await install(testPackage(hadiths: [testHadith('mh:x', textAr: 'قديم')]));
    await install(
      testPackage(
        id: 'other-book',
        bookId: 'book-b',
        hadiths: [testHadith('mh:x', revision: 2, textAr: 'جديد')],
      ),
    );
    expect((await store.hadith('mh:x'))?.text.ar, 'جديد');
  });

  test('a failed install keeps the previous version intact', () async {
    await install(testPackage());
    // Valid on its own, but a delta for a version that is not installed.
    final delta = testPackage(version: '1.2.0', count: 1)
      ..['package'] = {
        'id': 'test-book',
        'version': '1.2.0',
        'kind': 'delta',
        'baseVersion': '1.1.0',
      };
    await expectLater(install(delta), throwsA(isA<HadithPackageException>()));
    expect((await store.installed('test-book'))?.version, '1.0.0');
    expect((await store.entries('book-a')).length, 3);
  });

  test('a delta updates, adds and deletes on top of its base', () async {
    await install(testPackage());
    await install({
      'schemaVersion': 1,
      'kind': 'hadith_package',
      'package': {
        'id': 'test-book',
        'version': '1.1.0',
        'kind': 'delta',
        'baseVersion': '1.0.0',
      },
      'sources': [testSource()],
      'hadiths': [
        testHadith('mh:test-2', revision: 2, textAr: 'نص محدث'),
        testHadith('mh:test-9'),
      ],
      'entries': [
        {
          'id': 'book-a:9',
          'hadithId': 'mh:test-9',
          'bookId': 'book-a',
          'number': '9',
          'order': 9,
        },
      ],
      'deletes': {
        'hadiths': ['mh:test-3'],
      },
    });
    expect((await store.installed('test-book'))?.version, '1.1.0');
    expect((await store.hadith('mh:test-2'))?.text.ar, 'نص محدث');
    expect(await store.hadith('mh:test-3'), isNull);
    expect((await store.entries('book-a')).map((e) => e.number), [
      '1',
      '2',
      '9',
    ]);
    expect((await store.search(const HadithQuery('محدث'))).total, 1);
  });

  test('a delta that leaves a broken link rolls back', () async {
    await install(testPackage());
    final broken = {
      'schemaVersion': 1,
      'kind': 'hadith_package',
      'package': {
        'id': 'test-book',
        'version': '1.1.0',
        'kind': 'delta',
        'baseVersion': '1.0.0',
      },
      'entries': [
        {
          'id': 'x',
          'hadithId': 'mh:missing',
          'bookId': 'book-a',
          'number': '50',
        },
      ],
    };
    await expectLater(install(broken), throwsA(isA<HadithPackageException>()));
    expect((await store.installed('test-book'))?.version, '1.0.0');
    expect((await store.entries('book-a')).length, 3);
  });

  test('removing a package removes only its rows', () async {
    await install(testPackage());
    await install(
      testPackage(id: 'other-book', bookId: 'book-b', stablePrefix: 'mh:other'),
    );
    await store.remove('test-book');
    expect((await store.books()).map((b) => b.id), ['book-b']);
    expect(await store.hadith('mh:test-1'), isNull);
    expect((await store.search(const HadithQuery('اختبار'))).total, 3);
  });

  group('search', () {
    setUp(() async {
      await install(
        testPackage(
          hadiths: [
            testHadith(
              'mh:a',
              legacyId: '101',
              titleAr: 'الأعمال بالنيات',
              textAr: 'إِنَّمَا الأَعْمَالُ بِالنِّيَّاتِ',
              textEn: 'Actions are judged by intentions',
              gradings: [
                {
                  'grade': {'ar': 'صحيح', 'en': 'Authentic'},
                },
              ],
            ),
            testHadith(
              'mh:b',
              titleAr: 'الرحمة',
              textAr: 'الراحمون يرحمهم الرحمن',
              textEn: 'The merciful are shown mercy',
              gradings: [
                {
                  'grade': {'ar': 'ضعيف', 'en': 'Weak'},
                },
              ],
            ),
          ],
        ),
      );
    });

    test('Arabic without tashkeel and with any hamza form', () async {
      for (final query in ['الاعمال', 'إنما الأعمال', 'النيات', 'اعمال']) {
        final page = await store.search(HadithQuery(query));
        expect(page.hits.map((h) => h.stableId), ['mh:a'], reason: query);
      }
    });

    test('partial words match as prefixes', () async {
      expect(
        (await store.search(const HadithQuery('رحم'))).hits.single.stableId,
        'mh:b',
      );
      expect(
        (await store.search(const HadithQuery('intent'))).hits.single.stableId,
        'mh:a',
      );
    });

    test('English is case-insensitive', () async {
      expect(
        (await store.search(const HadithQuery('MERCY'))).hits.single.stableId,
        'mh:b',
      );
    });

    test('numbers, book filter, grade filter and paging', () async {
      expect(
        (await store.search(const HadithQuery('101'))).hits.single.stableId,
        'mh:a',
      );
      expect(
        (await store.search(const HadithQuery('اختبار', bookId: 'nope'))).total,
        0,
      );
      final weak = await store.search(
        const HadithQuery('راوي', gradeTone: 'weak'),
      );
      expect(weak.hits.map((h) => h.stableId), ['mh:b']);
      final first = await store.search(const HadithQuery('راوي', limit: 1));
      expect(first.total, 2);
      expect(first.hasMore, isTrue);
      final second = await store.search(
        const HadithQuery('راوي', offset: 1, limit: 1),
      );
      expect(second.hits.single.stableId, isNot(first.hits.single.stableId));
    });

    test('title matches rank above explanation matches', () async {
      final page = await store.search(const HadithQuery('الرحمة'));
      expect(page.hits.first.stableId, 'mh:b');
    });

    test('the shown text is never the normalised copy', () async {
      final hit = (await store.search(const HadithQuery('النيات'))).hits.single;
      expect(hit.snippet.ar, 'إِنَّمَا الأَعْمَالُ بِالنِّيَّاتِ');
    });

    test('an empty or symbol-only query finds nothing', () async {
      expect((await store.search(const HadithQuery('  '))).total, 0);
      expect((await store.search(const HadithQuery('"*-'))).total, 0);
    });
  });

  test('book ids in order, related by shared topics, entry previews', () async {
    await install(
      testPackage(
        hadiths: [
          testHadith('mh:a', topics: ['topic-1'], textAr: 'نص الأول'),
          testHadith('mh:b', topics: ['topic-1']),
          testHadith('mh:c'),
        ],
        entries: [
          {
            'id': 'e3',
            'hadithId': 'mh:c',
            'bookId': 'book-a',
            'number': '3',
            'order': 3,
          },
          {
            'id': 'e1',
            'hadithId': 'mh:a',
            'bookId': 'book-a',
            'number': '1',
            'order': 1,
          },
          {
            'id': 'e2',
            'hadithId': 'mh:b',
            'bookId': 'book-a',
            'number': '2',
            'order': 2,
          },
        ],
      ),
    );
    expect(await store.bookHadithIds('book-a'), ['mh:a', 'mh:b', 'mh:c']);
    expect(await store.bookHadithIds('none'), isEmpty);
    expect((await store.related('mh:a')).map((r) => r.stableId), ['mh:b']);
    expect(await store.related('mh:c'), isEmpty);
    final first = (await store.entries('book-a')).first;
    expect(first.preview.ar, 'نص الأول');
  });

  test(
    'a corrupt file is replaced by an empty one, flagged for rebuild',
    () async {
      await store.close();
      final path = '${folder.path}/content.sqlite';
      await File(path).writeAsString('this is not a database' * 100);
      store = await HadithContentStore.open(factory, path);
      expect(store.rebuilt, isTrue);
      expect(await store.books(), isEmpty);
    },
  );
}
