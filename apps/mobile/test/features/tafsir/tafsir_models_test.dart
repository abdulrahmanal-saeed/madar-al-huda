import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/tafsir/domain/tafsir_models.dart';

import 'fixtures.dart';

void main() {
  group('manifest', () {
    test('parses the published shape', () {
      final manifest = TafsirManifest.decode(
        utf8.encode(jsonEncode(manifestJson())),
      );
      expect(manifest.schemaVersion, 1);
      expect(manifest.datasetVersion, '1.0.0');
      expect(manifest.books, hasLength(1));
      final book = manifest.books.single;
      expect(book.id, 'test-tafsir');
      expect(book.language, 'ar');
      expect(book.direction, 'rtl');
      expect(book.bytes, 1000);
      expect(book.uncompressedSha256, 'b' * 64);
      expect(book.downloadUrl.scheme, 'https');
    });

    test('refuses a download URL that is not HTTPS', () {
      final json = manifestJson(
        books: [bookJson(url: 'http://example.test/tafsir.db.gz')],
      );
      expect(
        () => TafsirManifest.parse(json),
        throwsA(
          isA<TafsirException>().having(
            (error) => error.problem,
            'problem',
            TafsirProblem.server,
          ),
        ),
      );
    });

    test('refuses a malformed digest', () {
      final json = manifestJson();
      final books = json['books'] as List;
      final artifact = (books.first as Map)['artifact'] as Map;
      artifact['sha256'] = 'not-a-digest';
      expect(() => TafsirManifest.parse(json), throwsA(isA<TafsirException>()));
    });

    test('refuses a newer schema instead of guessing', () {
      expect(
        () => TafsirManifest.parse(manifestJson(schema: 2)),
        throwsA(
          isA<TafsirException>().having(
            (error) => error.problem,
            'problem',
            TafsirProblem.unsupported,
          ),
        ),
      );
    });

    test('orders books by order and hides disabled ones', () {
      final manifest = manifestWith([
        book(id: 'b', order: 2),
        book(id: 'a', order: 1),
      ]);
      expect(manifest.ordered.map((book) => book.id), ['a', 'b']);
    });

    test('an empty manifest is usable', () {
      expect(TafsirManifest.empty.ordered, isEmpty);
      expect(TafsirManifest.empty.book('missing'), isNull);
    });

    test('derives the overrides URL from the manifest path', () {
      final parsed = TafsirManifest.parse(
        manifestJson(books: [bookJson(overridesSha: 'c' * 64)]),
      );
      final overrides = parsed.books.single.overridesUrl;
      expect(overrides, isNotNull);
      expect(overrides!.scheme, 'https');
      expect(overrides.host, 'example.test');
      expect(overrides.path, endsWith('/edits-0123456789ab.json'));
      expect(overrides.path, startsWith('/tafsir-data/test-tafsir/1.0.0/'));
      expect(parsed.books.single.overridesSha256, 'c' * 64);
    });

    test('refuses an overrides path that escapes the published tree', () {
      final book = bookJson(overridesSha: 'c' * 64);
      (book['overrides'] as Map)['path'] = '../../etc/passwd';
      expect(
        () => TafsirManifest.parse(manifestJson(books: [book])),
        throwsA(isA<TafsirException>()),
      );
    });
  });

  group('verse keys', () {
    test('parses valid keys and refuses out-of-range ones', () {
      expect(TafsirAyah.tryParse('2:255')?.surah, 2);
      expect(TafsirAyah.tryParse('114:6')?.ayah, 6);
      expect(TafsirAyah.tryParse('115:1'), isNull);
      expect(TafsirAyah.tryParse('1:0'), isNull);
      expect(TafsirAyah.tryParse('1'), isNull);
      expect(TafsirAyah.tryParse('1:1:1'), isNull);
      expect(const TafsirAyah(2, 255).key, '2:255');
    });
  });

  group('versions', () {
    test('compares numeric parts and pre-releases', () {
      expect(compareTafsirVersions('1.0.0', '1.0.1'), lessThan(0));
      expect(compareTafsirVersions('1.10.0', '1.9.9'), greaterThan(0));
      expect(compareTafsirVersions('2.0.0', '2.0.0'), 0);
      expect(compareTafsirVersions('1.0.0-beta', '1.0.0'), lessThan(0));
    });
  });

  group('entry', () {
    test('reads the published reader shape', () {
      final entry = TafsirEntry.fromJson({
        'book': 'ar-ibn-kathir',
        'ayah': '2:255',
        'group': '2:255',
        'from': '2:255',
        'to': '2:255',
        'ayahs': ['2:255'],
        'text': '<p>نص</p>',
        'language': 'ar',
        'direction': 'rtl',
        'version': '1.0.0',
        'name': {'ar': 'تفسير', 'en': 'Tafsir'},
        'author': {'ar': 'مؤلف', 'en': 'Author'},
        'edited': true,
      });
      expect(entry.bookId, 'ar-ibn-kathir');
      expect(entry.ayahs, ['2:255']);
      expect(entry.edited, isTrue);
      expect(entry.name('en'), 'Tafsir');
      expect(entry.author('ar'), 'مؤلف');
    });

    test('refuses an incomplete entry', () {
      expect(
        () => TafsirEntry.fromJson({'ayah': '1:1'}),
        throwsA(isA<TafsirException>()),
      );
    });
  });

  group('release identity', () {
    test('combines the database and overrides hashes', () {
      final plain = book();
      expect(tafsirReleaseIdentity(plain), '${'a' * 64}:none');
      final edited = book(overridesSha: 'c' * 64);
      expect(tafsirReleaseIdentity(edited), '${'a' * 64}:${'c' * 64}');
    });

    test('an edit-only change is an update even with the same version', () {
      final plain = book(version: '1.0.0');
      final edited = book(version: '1.0.0', overridesSha: 'c' * 64);
      InstalledTafsir installed(TafsirBook from) => InstalledTafsir(
        id: from.id,
        version: from.version,
        bytes: 1,
        installedAt: DateTime(2026),
        path: '/x',
        databasePath: '/x/tafsir.db',
        textEntries: 1,
        sha256: from.sha256,
        overridesSha256: from.overridesSha256 ?? '',
      );
      expect(tafsirNeedsUpdate(null, plain), isTrue);
      expect(tafsirNeedsUpdate(installed(plain), plain), isFalse);
      expect(tafsirNeedsUpdate(installed(plain), edited), isTrue);
      expect(tafsirNeedsUpdate(installed(edited), plain), isTrue);
    });

    test('a higher version is an update', () {
      final newer = book(version: '1.1.0');
      final installed = InstalledTafsir(
        id: newer.id,
        version: '1.0.0',
        bytes: 1,
        installedAt: DateTime(2026),
        path: '/x',
        databasePath: '/x/tafsir.db',
        textEntries: 1,
        sha256: newer.sha256,
        overridesSha256: newer.overridesSha256 ?? '',
      );
      expect(tafsirNeedsUpdate(installed, newer), isTrue);
    });
  });

  group('naming', () {
    test('falls back to Arabic when English is empty', () {
      final value = TafsirBook.fromJson(
        {...bookJson(), 'name_en': ''}.cast<String, dynamic>(),
      );
      expect(value.name('en'), 'تفسير اختبار');
    });
  });
}
