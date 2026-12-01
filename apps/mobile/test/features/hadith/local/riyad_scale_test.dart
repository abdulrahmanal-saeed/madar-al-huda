// A book shaped like Riyad as-Salihin: main-book headings with nested chapters, chapter
// introductions with Quran references, about two thousand hadiths of which some repeat in
// another chapter, Arabic and English text, words and benefits. Installed from a package and
// used with no connection. All text is invented placeholder wording.
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/hadith/data/local/hadith_content_store.dart';
import 'package:madar_al_huda/features/hadith/data/local/hadith_user_store.dart';
import 'package:madar_al_huda/features/hadith/data/packages/hadith_package.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_records.dart';

import 'fixtures.dart';

const _books = 14;
const _chapters = 372;
const _hadiths = 1900;
const _repeats = 120;
const _id = 'riyad-as-salihin';

Map<String, Object?> riyadLikePackage({
  String version = '1.0.0',
  int extra = 0,
}) {
  final chapters = <Map<String, Object?>>[
    for (var b = 1; b <= _books; b++)
      {
        'id': 'riyad-book-$b',
        'bookId': _id,
        'parentId': null,
        'title': {'ar': 'كتاب رقم $b', 'en': 'Book $b'},
        'sortOrder': b,
      },
    for (var c = 1; c <= _chapters; c++)
      {
        'id': 'riyad-ch-$c',
        'bookId': _id,
        'parentId': c <= 10 ? null : 'riyad-book-${(c % _books) + 1}',
        'title': {'ar': '$c ــ باب اختبار $c', 'en': '$c. Chapter on test $c'},
        'intro': {'ar': c % 3 == 0 ? 'مقدمة الباب $c' : '', 'en': ''},
        'quranRefs': c % 3 == 0
            ? [
                {'surah': (c % 114) + 1, 'from': 1, 'to': 1},
              ]
            : <Object?>[],
        'sortOrder': c,
      },
  ];
  final total = _hadiths + extra;
  final hadiths = <Map<String, Object?>>[
    for (var n = 1; n <= total; n++)
      testHadith(
        'mh:riyad-$n',
        textAr: 'وعن راو رقم $n رضي الله عنه: «نص اختبار رقم $n كلمةفريدة$n»',
        textEn:
            'Narrated by narrator $n: “Placeholder text number $n unique$n”',
        titleAr: '',
        titleEn: '',
      ),
  ];
  final entries = <Map<String, Object?>>[
    for (var n = 1; n <= total; n++)
      {
        'id': '$_id:$n',
        'hadithId': 'mh:riyad-$n',
        'bookId': _id,
        'chapterId': 'riyad-ch-${((n - 1) * _chapters ~/ total) + 1}',
        'number': '$n',
        'order': n,
      },
    // The same hadith again in another chapter, under its own number.
    for (var r = 1; r <= _repeats; r++)
      {
        'id': '$_id:${total + r}',
        'hadithId': 'mh:riyad-$r',
        'bookId': _id,
        'chapterId': 'riyad-ch-${(r % _chapters) + 1}',
        'number': '${total + r}',
        'order': total + r,
      },
  ];
  return testPackage(
    id: _id,
    version: version,
    bookId: _id,
    hadiths: hadiths,
    chapters: chapters,
    entries: entries,
  );
}

void main() {
  late Directory folder;
  late HadithContentStore store;
  late HadithUserStore user;

  setUp(() async {
    folder = await Directory.systemTemp.createTemp('riyad-scale');
    final factory = testDatabaseFactory();
    store = await HadithContentStore.open(factory, '${folder.path}/c.sqlite');
    user = await HadithUserStore.open(factory, '${folder.path}/u.sqlite');
  });

  tearDown(() async {
    await store.close();
    await user.close();
    await folder.delete(recursive: true);
  });

  test('a Riyad-sized book installs, browses, searches and updates offline', () async {
    final parse = Stopwatch()..start();
    final package = HadithPackage.parse(riyadLikePackage());
    parse.stop();
    final install = Stopwatch()..start();
    await store.install(package, sha256: 'x', bytes: 1);
    install.stop();

    // Counts: chapters and numbered hadiths (an appearance in another chapter has its own number).
    final book = (await store.books()).single;
    expect(book.chapterCount, _books + _chapters);
    expect(book.hadithCount, _hadiths + _repeats);
    final entries = await store.entries(_id, limit: 3000);
    expect(entries.length, _hadiths + _repeats);
    expect(entries.map((e) => e.order).toList(), [
      for (var i = 1; i <= _hadiths + _repeats; i++) i,
    ]);

    // Nested chapters: parents, order, introductions and Quran references.
    final chapters = await store.chapters(_id);
    final byId = {for (final c in chapters) c.id: c};
    expect(byId['riyad-ch-30']!.parentId, 'riyad-book-${(30 % _books) + 1}');
    expect(byId['riyad-ch-3']!.parentId, isNull);
    expect(byId['riyad-ch-30']!.intro.ar, 'مقدمة الباب 30');
    expect(
      byId['riyad-ch-30']!.quranRefs.single,
      const HadithQuranRef(surah: 31, from: 1),
    );
    expect(byId['riyad-ch-31']!.quranRefs, isEmpty);

    // A chapter's own hadiths, including a repeated one.
    final inChapter = await store.entries(_id, chapterId: 'riyad-ch-2');
    expect(inChapter, isNotEmpty);
    final repeated = await store.hadith('mh:riyad-1');
    expect(repeated!.entries.length, 2);
    expect(repeated.entries.map((e) => e.number).toSet(), {
      '1',
      '${_hadiths + 1}',
    });

    // Search with no connection: Arabic without tashkeel, English, the number, the narrator wording.
    final search = Stopwatch()..start();
    final arabic = await store.search(const HadithQuery('كلمةفريدة777'));
    final english = await store.search(const HadithQuery('unique1500'));
    final number = await store.search(const HadithQuery('1850'));
    final repeatedHit = await store.search(const HadithQuery('كلمةفريدة1'));
    search.stop();
    expect(arabic.hits.first.stableId, 'mh:riyad-777');
    expect(english.hits.first.stableId, 'mh:riyad-1500');
    expect(number.hits.first.stableId, 'mh:riyad-1850');
    expect(repeatedHit.hits.first.stableId, 'mh:riyad-1');

    // The reader's data lives apart and survives an update and a removal of the book.
    await user.setFavorite('mh:riyad-777', value: true);
    await user.setReadingPosition(_id, 'mh:riyad-777', entryId: '$_id:777');
    await user.setMemorization('mh:riyad-1', HadithMemorization.learning);
    await store.install(
      HadithPackage.parse(riyadLikePackage(version: '1.1.0', extra: 20)),
      sha256: 'y',
      bytes: 1,
    );
    expect((await store.books()).single.hadithCount, _hadiths + 20 + _repeats);
    await store.remove(_id);
    expect(await store.books(), isEmpty);
    expect((await user.favorites()).single.stableId, 'mh:riyad-777');
    expect((await user.readingPosition(_id))?.stableId, 'mh:riyad-777');
    expect(
      (await user.progress('mh:riyad-1')).memorization,
      HadithMemorization.learning,
    );

    // ignore: avoid_print
    print(
      'riyad-sized: parse ${parse.elapsedMilliseconds} ms, install '
      '${install.elapsedMilliseconds} ms, 4 searches ${search.elapsedMilliseconds} ms',
    );
    expect(install.elapsed, lessThan(const Duration(seconds: 90)));
    expect(search.elapsed, lessThan(const Duration(seconds: 5)));
  }, timeout: const Timeout(Duration(minutes: 4)));
}
