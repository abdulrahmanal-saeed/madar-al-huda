// Several books installed side by side, with hadiths that belong to more than
// one of them (as Nawawi's Forty and later collections will). All text is
// synthetic placeholder wording.
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/hadith/data/local/hadith_content_store.dart';
import 'package:madar_al_huda/features/hadith/data/local/hadith_user_store.dart';
import 'package:madar_al_huda/features/hadith/data/packages/hadith_package.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_records.dart';

import 'fixtures.dart';

void main() {
  late Directory folder;
  late HadithContentStore store;
  late HadithUserStore user;

  setUp(() async {
    folder = await Directory.systemTemp.createTemp('hadith-multibook');
    final factory = testDatabaseFactory();
    store = await HadithContentStore.open(
      factory,
      '${folder.path}/content.sqlite',
    );
    user = await HadithUserStore.open(factory, '${folder.path}/user.sqlite');
  });

  tearDown(() async {
    await store.close();
    await user.close();
    await folder.delete(recursive: true);
  });

  Future<void> install(Map<String, Object?> json) async =>
      store.install(HadithPackage.parse(json), sha256: 'x', bytes: 1);

  Map<String, Object?> shared([String text = 'نص مشترك بين كتابين']) =>
      testHadith('hadeethenc:77', legacyId: '77', textAr: text);

  /// Book [id] with its own hadiths and the shared one.
  Map<String, Object?> book(
    String id, {
    String version = '1.0.0',
    int own = 3,
    Map<String, Object?>? sharedHadith,
  }) => testPackage(
    id: id,
    version: version,
    bookId: id,
    hadiths: [
      ?sharedHadith,
      for (var i = 1; i <= own; i++)
        testHadith('mh:$id-$i', textAr: 'نص خاص بكتاب $id رقم $i'),
    ],
  );

  Future<List<String>> bookIdsOf(String stableId) async =>
      [for (final e in (await store.hadith(stableId))!.entries) e.bookId]
        ..sort();

  group('a hadith in several books', () {
    test('is one record, listed in each book, found once', () async {
      await install(book('book-a', sharedHadith: shared()));
      await install(book('book-b', sharedHadith: shared()));
      expect(await bookIdsOf('hadeethenc:77'), ['book-a', 'book-b']);
      final counts = {for (final b in await store.books()) b.id: b.hadithCount};
      expect(counts, {'book-a': 4, 'book-b': 4});
      expect((await store.entries('book-a')).length, 4);
      expect((await store.entries('book-b')).length, 4);
      final found = await store.search(const HadithQuery('مشترك'));
      expect(found.total, 1);
      expect(found.hits.single.stableId, 'hadeethenc:77');
    });

    test('installing another book keeps every earlier link', () async {
      await install(book('nawawi', sharedHadith: shared()));
      await install(book('riyad', sharedHadith: shared()));
      await install(book('umdah', sharedHadith: shared()));
      expect(await bookIdsOf('hadeethenc:77'), ['nawawi', 'riyad', 'umdah']);
      // Nothing of the first book was lost.
      expect((await store.entries('nawawi')).map((e) => e.number), [
        '1',
        '2',
        '3',
        '4',
      ]);
      expect((await store.books()).map((b) => b.id).toSet(), {
        'nawawi',
        'riyad',
        'umdah',
      });
    });

    test(
      'updating one book leaves the other book and its links alone',
      () async {
        await install(book('book-a', sharedHadith: shared()));
        await install(book('book-b', sharedHadith: shared()));
        // Book A gets a new version without the shared hadith's old wording.
        await install(
          book(
            'book-a',
            version: '1.1.0',
            sharedHadith: testHadith(
              'hadeethenc:77',
              legacyId: '77',
              revision: 2,
              textAr: 'نص مشترك بعد التحديث',
            ),
          ),
        );
        expect(await bookIdsOf('hadeethenc:77'), ['book-a', 'book-b']);
        expect((await store.entries('book-b')).length, 4);
        expect(
          (await store.hadith('hadeethenc:77'))?.text.ar,
          'نص مشترك بعد التحديث',
        );
      },
    );

    test('removing a book removes only its own links', () async {
      await install(book('book-a', sharedHadith: shared()));
      await install(book('book-b', sharedHadith: shared()));
      await store.remove('book-b');
      expect(await bookIdsOf('hadeethenc:77'), ['book-a']);
      expect((await store.books()).single.id, 'book-a');
      expect(await store.hadith('mh:book-b-1'), isNull);
      expect((await store.search(const HadithQuery('مشترك'))).total, 1);
    });

    test('installing the same books again creates no duplicates', () async {
      for (var round = 0; round < 3; round++) {
        await install(book('book-a', sharedHadith: shared()));
        await install(book('book-b', sharedHadith: shared()));
      }
      expect(await bookIdsOf('hadeethenc:77'), ['book-a', 'book-b']);
      expect((await store.search(const HadithQuery('مشترك'))).total, 1);
      expect((await store.search(const HadithQuery('كتاب'))).total, 7);
    });

    test('different narrations stay different records', () async {
      // Same opening, different narration: never merged.
      await install(
        testPackage(
          id: 'book-a',
          bookId: 'book-a',
          hadiths: [
            testHadith('mh:one', textAr: 'قال النبي كلاما أول ثم أتم بشكل'),
            testHadith('mh:two', textAr: 'قال النبي كلاما أول ثم أتم بغيره'),
          ],
        ),
      );
      expect((await store.search(const HadithQuery('قال النبي'))).total, 2);
      expect(
        (await store.hadith('mh:one'))?.text.ar,
        isNot((await store.hadith('mh:two'))?.text.ar),
      );
    });
  });

  group('review and licence gates still apply to every book', () {
    test(
      'a book with an unreviewed hadith is refused and the others stay',
      () async {
        await install(book('book-a', sharedHadith: shared()));
        final draft = book(
          'book-b',
          sharedHadith: testHadith(
            'hadeethenc:77',
            legacyId: '77',
            status: 'draft',
          ),
        );
        await expectLater(install(draft), throwsA(isA<Object>()));
        expect(await bookIdsOf('hadeethenc:77'), ['book-a']);
        expect((await store.books()).map((b) => b.id), ['book-a']);
      },
    );

    test('a source that is not cleared is refused for any book', () async {
      await install(book('book-a'));
      final blocked = testPackage(
        id: 'book-b',
        bookId: 'book-b',
        sources: [testSource(redistribution: 'forbidden')],
      );
      await expectLater(install(blocked), throwsA(isA<Object>()));
      expect((await store.books()).map((b) => b.id), ['book-a']);
    });
  });

  group('the reader\'s own data', () {
    test('favorites, bookmarks, reading and memorization survive every install, update and removal', () async {
      await install(book('book-a', sharedHadith: shared()));
      await user.setFavorite('hadeethenc:77', value: true);
      await user.setBookmarked('hadeethenc:77', value: true);
      await user.setRead('hadeethenc:77', HadithReadStatus.read);
      await user.setMemorization('hadeethenc:77', HadithMemorization.learning);
      await user.setReadingPosition(
        'book-a',
        'hadeethenc:77',
        entryId: 'book-a:1',
      );
      final before = await user.progress('hadeethenc:77');

      await install(book('book-b', sharedHadith: shared()));
      await install(book('book-a', version: '2.0.0', sharedHadith: shared()));
      await store.remove('book-b');
      await store.remove('book-a');

      final after = await user.progress('hadeethenc:77');
      expect(after.favorite, isTrue);
      expect(after.bookmarked, isTrue);
      expect(after.read, HadithReadStatus.read);
      expect(after.memorization, HadithMemorization.learning);
      expect(after.reviewAt, before.reviewAt);
      expect((await user.readingPosition('book-a'))?.stableId, 'hadeethenc:77');
      expect((await user.favorites()).map((p) => p.stableId), [
        'hadeethenc:77',
      ]);
    });
  });

  group('thousands of hadiths across books', () {
    test('five overlapping books install, search and page quickly', () async {
      const books = ['b1', 'b2', 'b3', 'b4', 'b5'];
      const own = 1500;
      const overlap = 400;
      const words = [
        'صلاة',
        'صيام',
        'زكاة',
        'حج',
        'صدقة',
        'رحمة',
        'علم',
        'صبر',
      ];
      Map<String, Object?> pack(int index) {
        final id = books[index];
        return testPackage(
          id: id,
          bookId: id,
          hadiths: [
            // The same 400 hadiths are in every book.
            for (var i = 0; i < overlap; i++)
              testHadith(
                'hadeethenc:${500000 + i}',
                legacyId: '${500000 + i}',
                textAr: 'نص مشترك عن ${words[i % words.length]} رقم $i',
              ),
            for (var i = 0; i < own; i++)
              testHadith(
                'mh:$id-$i',
                textAr: 'نص $id عن ${words[(i + index) % words.length]} رقم $i',
              ),
          ],
        );
      }

      final clock = Stopwatch()..start();
      for (var i = 0; i < books.length; i++) {
        await install(pack(i));
      }
      final installed = clock.elapsedMilliseconds;
      clock.reset();
      final everywhere = await store.search(const HadithQuery('مشترك'));
      final mine = await store.search(const HadithQuery('b3'));
      final page = await store.entries('b5', offset: 1000, limit: 50);
      final searched = clock.elapsedMilliseconds;
      // ignore: avoid_print
      print(
        'multibook: ${books.length} books, ${(own + overlap) * books.length} '
        'rows, install $installed ms, searches and page $searched ms',
      );
      // A shared hadith is one record however many books hold it.
      expect(everywhere.total, overlap);
      // Counting stops at the search window; the book is bigger than that.
      expect(mine.total, HadithContentStore.searchWindow);
      expect(page, hasLength(50));
      expect((await store.books()).map((b) => b.hadithCount).toSet(), {
        own + overlap,
      });
      expect(await bookIdsOf('hadeethenc:500007'), books);
      expect(installed, lessThan(180000));
      expect(searched, lessThan(10000));
    }, timeout: const Timeout(Duration(minutes: 5)));
  });
}
