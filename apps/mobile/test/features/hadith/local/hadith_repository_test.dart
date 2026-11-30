import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_repository.dart';
import 'package:madar_al_huda/features/hadith/data/local/hadith_content_store.dart';
import 'package:madar_al_huda/features/hadith/data/packages/hadith_package.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_records.dart';

import '../../../helpers/pump_app.dart' show OfflineHadeethEnc;
import 'fixtures.dart';

void main() {
  late Directory folder;
  late HadithContentStore content;
  late LocalFirstHadithRepository repository;

  setUp(() async {
    folder = await Directory.systemTemp.createTemp('hadith-repo');
    content = await HadithContentStore.open(
      testDatabaseFactory(),
      '${folder.path}/content.sqlite',
    );
    await content.install(
      HadithPackage.parse(
        testPackage(
          hadiths: [
            testHadith(
              'hadeethenc:5913',
              legacyId: '5913',
              gradings: [
                {
                  'grade': {'ar': 'صحيح', 'en': 'Authentic'},
                },
              ],
            ),
          ],
        ),
      ),
      sha256: 'x',
      bytes: 1,
    );
    // The publisher's API is unreachable: everything must come from disk.
    repository = LocalFirstHadithRepository(
      local: content,
      legacy: OfflineHadeethEnc(),
    );
  });

  tearDown(() async {
    await content.close();
    await folder.delete(recursive: true);
  });

  test('an installed hadith opens with no connection, by its old id', () async {
    final arabic = await repository.detail(language: 'ar', legacyId: '5913');
    expect(arabic.id, '5913');
    expect(arabic.text, 'نص اختبار');
    expect(arabic.grade, 'صحيح');
    expect(arabic.attribution, 'تخريج اختبار');
    expect(arabic.reference, 'كتاب مرجع 7');
    expect(arabic.explanation, 'شرح اختبار');
    expect(arabic.hints, ['فائدة اختبار']);
    expect(arabic.words.single.meaning, 'معنى');
  });

  test('missing translations stay hidden instead of being filled in', () async {
    final english = await repository.detail(language: 'en', legacyId: '5913');
    expect(english.text, 'Test text');
    expect(english.arabicText, 'نص اختبار');
    // The package has no English explanation or word meaning.
    expect(english.explanation, isEmpty);
    expect(english.words, isEmpty);
    expect(english.hints, ['Test benefit']);
  });

  test('a hadith that is not installed still uses the online path', () async {
    await expectLater(
      repository.detail(language: 'ar', legacyId: '1'),
      throwsA(isA<StateError>()),
    );
  });

  test('books, entries and search come from the device', () async {
    expect((await repository.books()).single.hadithCount, 1);
    expect((await repository.entries('book-a')).single.number, '1');
    expect(
      (await repository.search(const HadithQuery('اختبار')))
          .hits
          .single
          .stableId,
      'hadeethenc:5913',
    );
  });

  test('without a local store everything is empty, not fabricated', () async {
    final online = LocalFirstHadithRepository(
      local: null,
      legacy: OfflineHadeethEnc(),
    );
    expect(await online.books(), isEmpty);
    expect((await online.search(const HadithQuery('x'))).total, 0);
  });
}
