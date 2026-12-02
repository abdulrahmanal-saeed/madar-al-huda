import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/hadith/data/packages/hadith_package.dart';
import 'package:madar_al_huda/features/hadith/data/packages/hadith_package_manager.dart';

import 'fixtures.dart';

void main() {
  void rejects(Map<String, Object?> json, String reason) => expect(
    () => HadithPackage.parse(json),
    throwsA(
      isA<HadithPackageException>().having(
        (e) => e.message,
        'message',
        contains(reason),
      ),
    ),
  );

  test('a valid package parses with all its parts', () {
    final package = HadithPackage.parse(testPackage());
    expect(package.id, 'test-book');
    expect(package.hadiths, hasLength(3));
    expect(package.entries.map((e) => e.number), ['1', '2', '3']);
    expect(package.hadiths.first.benefits.single.text.ar, 'فائدة اختبار');
    expect(package.hadiths.first.references.single.number, '7');
  });

  group('licence and review gates', () {
    test('a source not cleared for redistribution is refused', () {
      rejects(
        testPackage(sources: [testSource(redistribution: 'unknown')]),
        'not cleared for redistribution',
      );
      rejects(
        testPackage(sources: [testSource(redistribution: 'restricted')]),
        'not cleared for redistribution',
      );
    });

    test('an unpublished record is refused', () {
      for (final status in [
        'draft',
        'pending_review',
        'approved',
        'rejected',
      ]) {
        rejects(
          testPackage(hadiths: [testHadith('mh:a', status: status)]),
          'is not published',
        );
      }
    });

    test('a field pointing at an unlisted source is refused', () {
      final hadith = testHadith('mh:a')
        ..['sources'] = {'text': 'somewhere-else'};
      rejects(testPackage(hadiths: [hadith]), 'unknown source');
    });
  });

  group('structure', () {
    test('accepts server entry IDs built from a human-readable edition', () {
      final entry = <String, Object?>{
        'id': 'book-a:Test publisher: Collection name:1',
        'hadithId': 'mh:a',
        'bookId': 'book-a',
        'number': '1',
        'edition': 'Test publisher: Collection name',
      };
      final json = testPackage(hadiths: [testHadith('mh:a')], entries: [entry]);
      expect(HadithPackage.parse(json).entries.single.id, entry['id']);

      entry['id'] = 'book-a:Different collection:1';
      rejects(json, 'entries[0].id: invalid id');
    });

    test('a newer schema is refused, keeping what is installed', () {
      rejects(testPackage()..['schemaVersion'] = 2, 'newer than this app');
    });

    test('duplicate stable ids and legacy ids are refused', () {
      rejects(
        testPackage(hadiths: [testHadith('mh:a'), testHadith('mh:a')]),
        'duplicate',
      );
      rejects(
        testPackage(
          hadiths: [
            testHadith('mh:a', legacyId: '1'),
            testHadith('mh:b', legacyId: '1'),
          ],
        ),
        'legacyId: duplicate',
      );
    });

    test('a number may not repeat in the same book and edition', () {
      rejects(
        testPackage(
          hadiths: [testHadith('mh:a'), testHadith('mh:b')],
          entries: [
            {'id': 'e1', 'hadithId': 'mh:a', 'bookId': 'book-a', 'number': '1'},
            {'id': 'e2', 'hadithId': 'mh:b', 'bookId': 'book-a', 'number': '1'},
          ],
        ),
        'repeats in its book',
      );
    });

    test('links must resolve', () {
      rejects(
        testPackage(
          entries: [
            {
              'id': 'e1',
              'hadithId': 'mh:none',
              'bookId': 'book-a',
              'number': '1',
            },
          ],
        ),
        'unknown hadith',
      );
      rejects(
        testPackage(
          hadiths: [
            testHadith('mh:a', topics: ['missing']),
          ],
        ),
        'unknown topic',
      );
    });

    test('a hadith needs text, and ids must be well formed', () {
      rejects(
        testPackage(
          hadiths: [testHadith('mh:a', textAr: '', textEn: '')],
        ),
        'text: required',
      );
      rejects(testPackage(hadiths: [testHadith('no-namespace')]), 'stableId');
    });

    test('only a delta may delete', () {
      rejects(
        testPackage(
          extra: {
            'deletes': {
              'hadiths': ['mh:test-1'],
            },
          },
        ),
        'only a delta',
      );
    });

    test('gzip and plain JSON decode the same; garbage is refused', () {
      final json = testPackage();
      expect(decodeHadithPackage(gzipJson(json)).id, 'test-book');
      expect(
        () => decodeHadithPackage([0x1f, 0x8b, 1, 2, 3]),
        throwsA(anything),
      );
      expect(
        () => decodeHadithPackage('not json'.codeUnits),
        throwsA(isA<HadithPackageException>()),
      );
    });
  });

  group('manifest', () {
    final base = Uri.parse('https://example.org/admin/?feed=hadith-manifest');
    Map<String, Object?> entry({String url = '/admin/p/x.pkg'}) => {
      'id': 'test-book',
      'version': '1.0.0',
      'bytes': 10,
      'sha256': 'a' * 64,
      'url': url,
      'titles': {'ar': 'حزمة', 'en': 'Package'},
    };

    test('lists packages with their sizes', () {
      final manifest = HadithManifest.parse({
        'schemaVersion': 1,
        'kind': 'hadith_packages',
        'packages': [entry()],
      }, base);
      expect(manifest.packages.single.bytes, 10);
      expect(
        manifest.packages.single.url.toString(),
        'https://example.org/admin/p/x.pkg',
      );
    });

    test('package files must stay on the manifest host over https', () {
      for (final url in ['http://example.org/x', 'https://other.example/x']) {
        expect(
          () => HadithManifest.parse({
            'schemaVersion': 1,
            'kind': 'hadith_packages',
            'packages': [entry(url: url)],
          }, base),
          throwsA(isA<HadithPackageException>()),
        );
      }
    });
  });

  test('versions compare numerically', () {
    expect(compareHadithVersions('1.10.0', '1.9.0'), greaterThan(0));
    expect(compareHadithVersions('1.0.0', '1.0.0'), 0);
    expect(compareHadithVersions('1.0.0-rc.1', '1.0.0'), lessThan(0));
  });
}
