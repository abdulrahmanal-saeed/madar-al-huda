// A package update that adds an explanation from a new source to an existing hadith keeps its
// stable id, so the reader's favourite, memorisation and reading position all survive.
// All text is synthetic placeholder wording.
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
    folder = await Directory.systemTemp.createTemp('source-update');
    final factory = testDatabaseFactory();
    store = await HadithContentStore.open(factory, '${folder.path}/c.sqlite');
    user = await HadithUserStore.open(factory, '${folder.path}/u.sqlite');
  });

  tearDown(() async {
    await store.close();
    await user.close();
    await folder.delete(recursive: true);
  });

  test(
    'a new explanation source keeps the stable id and the reader\'s data',
    () async {
      // Version 1: the hadith has no explanation at all.
      final v1 = testHadith('mh:test-1', legacyId: null);
      (v1['explanation']! as Map<String, Object?>)
        ..['ar'] = ''
        ..['en'] = '';
      (v1['sources']! as Map<String, Object?>).remove('explanation');
      await store.install(
        HadithPackage.parse(testPackage(hadiths: [v1])),
        sha256: 'a',
        bytes: 1,
      );
      await user.setFavorite('mh:test-1', value: true);
      await user.setReadingPosition('book-a', 'mh:test-1', entryId: 'book-a:1');
      await user.setMemorization('mh:test-1', HadithMemorization.learning);
      expect((await store.hadith('mh:test-1'))!.explanation.ar, isEmpty);

      // Version 2: the SAME stable id, now with an explanation from another source.
      final v2 = testHadith('mh:test-1', legacyId: '9001', revision: 2);
      (v2['explanation']! as Map<String, Object?>)['ar'] = 'شرح من مصدر جديد';
      (v2['sources']! as Map<String, Object?>)['explanation'] = 'other-source';
      await store.install(
        HadithPackage.parse(
          testPackage(
            version: '1.1.0',
            hadiths: [v2],
            sources: [
              testSource(),
              testSource(id: 'other-source'),
            ],
          ),
        ),
        sha256: 'b',
        bytes: 1,
      );

      final after = (await store.hadith('mh:test-1'))!;
      expect(after.stableId, 'mh:test-1');
      expect(after.explanation.ar, 'شرح من مصدر جديد');
      expect(after.legacyId, '9001');
      expect(after.sources.map((s) => s.id), contains('other-source'));
      expect((await store.byLegacyId('9001'))!.stableId, 'mh:test-1');

      // Nothing the reader did was lost.
      expect((await user.favorites()).single.stableId, 'mh:test-1');
      expect((await user.readingPosition('book-a'))?.stableId, 'mh:test-1');
      expect(
        (await user.progress('mh:test-1')).memorization,
        HadithMemorization.learning,
      );
    },
  );
}
