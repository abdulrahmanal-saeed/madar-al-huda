// Nested chapters, chapter introductions and Quran references through the package
// parser and the content store, including the upgrade of an older content database.
// All text is synthetic placeholder wording.
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/hadith/data/local/hadith_content_store.dart';
import 'package:madar_al_huda/features/hadith/data/packages/hadith_package.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_records.dart';
import 'package:madar_al_huda/features/hadith/domain/quran_verse_counts.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import 'fixtures.dart';

Map<String, Object?> chapter(
  String id, {
  String? parent,
  int order = 1,
  Object? refs,
  String intro = '',
}) => {
  'id': id,
  'bookId': 'book-a',
  'parentId': parent,
  'title': {'ar': 'باب $id', 'en': 'Chapter $id'},
  'intro': {'ar': intro, 'en': ''},
  'sortOrder': order,
  'quranRefs': ?refs,
};

Map<String, Object?> withChapters(List<Map<String, Object?>> chapters) =>
    testPackage(
      chapters: chapters,
      entries: [
        {
          'id': 'book-a:1',
          'hadithId': 'mh:test-1',
          'bookId': 'book-a',
          'chapterId': chapters.last['id'],
          'number': '1',
          'order': 1,
        },
      ],
      count: 1,
    );

void main() {
  group('package parsing', () {
    test('a chapter keeps its verse ranges', () {
      final parsed = HadithPackage.parse(
        withChapters([
          chapter(
            'c1',
            intro: 'مقدمة',
            refs: [
              {'surah': 2, 'from': 255, 'to': 255},
              {'surah': 1, 'from': 1, 'to': 7},
            ],
          ),
        ]),
      );
      final c = parsed.chapters.single;
      expect(c.intro.ar, 'مقدمة');
      expect(c.quranRefs, const [
        HadithQuranRef(surah: 2, from: 255),
        HadithQuranRef(surah: 1, from: 1, to: 7),
      ]);
    });

    test('a package from before the field existed still installs', () {
      final parsed = HadithPackage.parse(withChapters([chapter('c1')]));
      expect(parsed.chapters.single.quranRefs, isEmpty);
    });

    test(
      'the last verse of a surah is accepted, and the table is the Quran',
      () {
        expect(verseCounts.length, 114);
        expect(verseCounts.fold<int>(0, (a, b) => a + b), 6236);
        for (final (surah, last) in [(1, 7), (2, 286), (9, 129), (114, 6)]) {
          final parsed = HadithPackage.parse(
            withChapters([
              chapter(
                'c1',
                refs: [
                  {'surah': surah, 'from': last, 'to': last},
                ],
              ),
            ]),
          );
          expect(parsed.chapters.single.quranRefs.single.to, last);
        }
      },
    );

    test('an end that is missing means a single verse', () {
      final parsed = HadithPackage.parse(
        withChapters([
          chapter(
            'c1',
            refs: [
              {'surah': 3, 'from': 18},
            ],
          ),
        ]),
      );
      expect(parsed.chapters.single.quranRefs.single.to, 18);
    });

    test('impossible ranges are refused', () {
      for (final bad in [
        [
          {'surah': 0, 'from': 1},
        ],
        [
          {'surah': 115, 'from': 1},
        ],
        [
          {'surah': 2, 'from': 0},
        ],
        [
          {'surah': 2, 'from': 10, 'to': 9},
        ],
        [
          {'surah': '2', 'from': 1},
        ],
        [
          for (var i = 0; i < 51; i++) {'surah': 2, 'from': i + 1},
        ],
        // A verse beyond the end of the surah.
        [
          {'surah': 1, 'from': 8},
        ],
        [
          {'surah': 1, 'from': 1, 'to': 8},
        ],
        [
          {'surah': 114, 'from': 7},
        ],
        [
          {'surah': 2, 'from': 287},
        ],
        'not a list',
      ]) {
        expect(
          () => HadithPackage.parse(withChapters([chapter('c1', refs: bad)])),
          throwsA(isA<HadithPackageException>()),
          reason: '$bad',
        );
      }
    });
  });

  group('content store', () {
    late Directory folder;
    late HadithContentStore store;

    setUp(() async {
      folder = await Directory.systemTemp.createTemp('hadith-chapters');
      store = await HadithContentStore.open(
        testDatabaseFactory(),
        '${folder.path}/content.sqlite',
      );
    });

    tearDown(() async {
      await store.close();
      await folder.delete(recursive: true);
    });

    test(
      'nested chapters, their order, introductions and verses are kept',
      () async {
        await store.install(
          HadithPackage.parse(
            withChapters([
              chapter('b1', order: 1),
              chapter('c2', parent: 'b1', order: 2),
              chapter(
                'c1',
                parent: 'b1',
                order: 1,
                refs: [
                  {'surah': 98, 'from': 5, 'to': 5},
                ],
                intro: 'مقدمة الباب',
              ),
              chapter('c1a', parent: 'c1', order: 1),
            ]),
          ),
          sha256: 'x',
          bytes: 1,
        );
        final chapters = await store.chapters('book-a');
        expect(chapters.map((c) => c.id), ['b1', 'c1', 'c1a', 'c2']);
        final c1 = chapters.firstWhere((c) => c.id == 'c1');
        expect(c1.parentId, 'b1');
        expect(c1.intro.ar, 'مقدمة الباب');
        expect(c1.quranRefs, const [HadithQuranRef(surah: 98, from: 5)]);
        expect(chapters.firstWhere((c) => c.id == 'c2').quranRefs, isEmpty);
        expect(chapters.firstWhere((c) => c.id == 'c1a').parentId, 'c1');
      },
    );

    test(
      'an older content database is upgraded without losing chapters',
      () async {
        final path = '${folder.path}/older.sqlite';
        final factory = testDatabaseFactory();
        // A database exactly as version 1 created it, with a chapter in it.
        final old = await factory.openDatabase(
          path,
          options: OpenDatabaseOptions(
            version: 1,
            onCreate: (db, _) async {
              await hadithContentMigrations.first(db);
              await db.insert('hadith_chapters', {
                'package_id': 'book-a',
                'id': 'c1',
                'book_id': 'book-a',
                'title_ar': 'باب قديم',
                'title_en': 'Old chapter',
                'intro_ar': 'مقدمة قديمة',
                'sort_order': 1,
              });
            },
          ),
        );
        await old.close();
        final upgraded = await HadithContentStore.open(factory, path);
        addTearDown(upgraded.close);
        final chapters = await upgraded.chapters('book-a');
        expect(chapters.single.title.en, 'Old chapter');
        expect(chapters.single.intro.ar, 'مقدمة قديمة');
        expect(chapters.single.quranRefs, isEmpty);
      },
    );
  });
}
