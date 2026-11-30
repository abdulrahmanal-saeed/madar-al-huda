// Scale check with 20,000 synthetic records (placeholders, not hadith text).
// Records the timings in the test log; docs/hadith/QA_REPORT.md lists the
// measured numbers. Bounds are generous so slow CI machines do not flake.
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/hadith/data/local/hadith_content_store.dart';
import 'package:madar_al_huda/features/hadith/data/packages/hadith_package.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_records.dart';

import 'fixtures.dart';

void main() {
  test('20,000 records install and search within bounds', () async {
    const count = 20000;
    const words = ['صلاة', 'صيام', 'زكاة', 'حج', 'صدقة', 'رحمة', 'علم', 'صبر'];
    final folder = await Directory.systemTemp.createTemp('hadith-scale');
    addTearDown(() => folder.delete(recursive: true));
    final store = await HadithContentStore.open(
      testDatabaseFactory(),
      '${folder.path}/content.sqlite',
    );
    addTearDown(store.close);

    final parse = Stopwatch()..start();
    final package = HadithPackage.parse(
      testPackage(
        hadiths: [
          for (var i = 0; i < count; i++)
            testHadith(
              'mh:scale-$i',
              legacyId: '${100000 + i}',
              titleAr: 'باب ${words[i % words.length]} رقم $i',
              textAr:
                  'نص اختبار عن ${words[i % words.length]} و${words[(i + 3) % words.length]} رقم $i',
              textEn: 'Placeholder text $i about item ${i % 97}',
            ),
        ],
      ),
    );
    parse.stop();

    final install = Stopwatch()..start();
    await store.install(package, sha256: 'x', bytes: 1);
    install.stop();

    final search = Stopwatch()..start();
    final arabic = await store.search(const HadithQuery('صلا'));
    final english = await store.search(const HadithQuery('placeholder 1234'));
    final number = await store.search(const HadithQuery('101234'));
    search.stop();

    final page = Stopwatch()..start();
    final entries = await store.entries('book-a', offset: 15000, limit: 50);
    final record = await store.byLegacyId('119999');
    page.stop();

    // ignore: avoid_print
    print(
      'hadith scale: parse ${parse.elapsedMilliseconds} ms, '
      'install ${install.elapsedMilliseconds} ms, '
      '3 searches ${search.elapsedMilliseconds} ms, '
      'page + record ${page.elapsedMilliseconds} ms',
    );

    expect(arabic.total, HadithContentStore.searchWindow);
    expect(arabic.hits, hasLength(20));
    expect(english.hits.first.stableId, 'mh:scale-1234');
    expect(number.hits.single.stableId, 'mh:scale-1234');
    expect(entries.first.number, '15001');
    expect(record?.stableId, 'mh:scale-19999');
    expect(install.elapsed, lessThan(const Duration(minutes: 3)));
    expect(search.elapsed, lessThan(const Duration(seconds: 10)));
    expect(page.elapsed, lessThan(const Duration(seconds: 2)));
  }, timeout: const Timeout(Duration(minutes: 5)));
}
