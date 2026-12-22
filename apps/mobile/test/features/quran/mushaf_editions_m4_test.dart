import 'dart:convert';
import 'dart:typed_data';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/quran/data/local_quran_bookmarks.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_cache_memory.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_source.dart';
import 'package:madar_al_huda/features/quran/data/quran_services.dart';
import 'package:madar_al_huda/features/quran/domain/quran_storage_contracts.dart';

// M4-05 (REQ-012, M4-Q1): each edition is checked on its own 1..604 index; a damaged, repeated or foreign page is not "saved";
// an interrupted download resumes only what is missing; editions never mix; and a reopened edition reads without a connection.
//
// What this is NOT: these are SYNTHETIC pages (one verse each) served by a fake service. They prove the reader's bookkeeping and
// validation for every page number of every edition; they do not prove that a real edition's 604 files are whole.

Uint8List _font() {
  final bytes = Uint8List(64);
  final data = ByteData.sublistView(bytes);
  data.setUint32(0, 0x00010000);
  data.setUint16(4, 1);
  bytes.setRange(12, 16, 'head'.codeUnits);
  data.setUint32(20, 28);
  data.setUint32(24, 4);
  return bytes;
}

Map<String, dynamic> _page(
  int edition,
  int page, {
  bool duplicate = false,
  bool empty = false,
}) => {
  'edition': edition,
  'page': page,
  'verses': [
    {
      'key': '1:1',
      'words': [
        [1, empty ? '' : 'ﱁ'],
      ],
    },
    {
      'key': duplicate ? '1:1' : '1:2',
      'words': [
        [1, 'ﱂ'],
      ],
    },
  ],
};

class _Service {
  /// Pages the service answers badly, by edition id and page number.
  final Map<int, Map<int, String>> faults = {};
  int pageRequests = 0;
  int fontRequests = 0;
  bool offline = false;

  http.Client client() => MockClient((request) async {
    if (offline) throw http.ClientException('offline');
    if (request.url.host == 'verses.quran.foundation') {
      fontRequests++;
      return http.Response.bytes(_font(), 200);
    }
    pageRequests++;
    final edition = int.parse(request.url.queryParameters['edition']!);
    final page = int.parse(request.url.queryParameters['page']!);
    final fault = faults[edition]?[page];
    if (fault == 'duplicate') {
      return http.Response.bytes(
        utf8.encode(jsonEncode(_page(edition, page, duplicate: true))),
        200,
      );
    }
    if (fault == 'empty') {
      return http.Response.bytes(
        utf8.encode(jsonEncode(_page(edition, page, empty: true))),
        200,
      );
    }
    if (fault == 'foreign') {
      return http.Response.bytes(
        utf8.encode(jsonEncode(_page(edition + 100, page))),
        200,
      );
    }
    if (fault == 'down') return http.Response('unavailable', 503);
    return http.Response.bytes(
      utf8.encode(jsonEncode(_page(edition, page))),
      200,
    );
  });
}

MushafFiles _files(_Service service, MemoryMushafCache cache) {
  final client = service.client();
  return MushafFiles(
    cache,
    QuranApi(client, 'https://example.test/quran', 'test-public'),
    client,
    delay: (_) async {},
    maxAttempts: 1,
  );
}

Future<int> _saveAll(MushafFiles files, MushafSource source) async {
  var saved = 0;
  for (var page = 1; page <= mushafPageCount; page++) {
    if (await files.save(source, page)) saved++;
  }
  return saved;
}

void main() {
  test(
    'the reader draws 604 pages and offers exactly the two installed editions',
    () {
      expect(mushafPageCount, 604);
      expect(MushafSource.selectable, [
        MushafSource.tajweed,
        MushafSource.madinah,
      ]);
      // Stable identity: the ids and folders the dashboard also keeps fixed.
      expect(
        [
          MushafSource.tajweed.id,
          MushafSource.madinah.id,
          MushafSource.tanzil.id,
        ],
        [19, 1, 0],
      );
      expect(
        [
          MushafSource.tajweed.folder,
          MushafSource.madinah.folder,
          MushafSource.tanzil.folder,
        ],
        ['tajweed', 'madinah', 'tanzil'],
      );
    },
  );

  test(
    'Madinah and Tajweed each complete 1..604 on their own (synthetic pages)',
    () async {
      final service = _Service();
      final cache = MemoryMushafCache();
      final files = _files(service, cache);
      for (final source in MushafSource.selectable) {
        expect(
          await files.savedPages(source),
          0,
          reason: '${source.name} starts empty',
        );
        expect(await _saveAll(files, source), 604);
        expect(await files.savedPages(source), 604, reason: source.name);
      }
      expect(service.pageRequests, 1208);
      // Removing one edition leaves the other whole.
      await files.remove(MushafSource.madinah);
      expect(await files.savedPages(MushafSource.madinah), 0);
      expect(await files.savedPages(MushafSource.tajweed), 604);
    },
  );

  test(
    'a repeated verse, an empty glyph and a foreign page are not saved',
    () async {
      final service = _Service()
        ..faults[1] = {10: 'duplicate', 20: 'empty', 30: 'foreign'};
      final files = _files(service, MemoryMushafCache());
      for (final page in [10, 20, 30]) {
        expect(
          await files.save(MushafSource.madinah, page),
          isFalse,
          reason: 'page $page',
        );
      }
      expect(await files.save(MushafSource.madinah, 11), isTrue);
      expect(await files.savedPages(MushafSource.madinah), 1);
      expect(await files.isComplete(MushafSource.madinah, 10), isFalse);
    },
  );

  test('an interrupted download keeps what is whole and resumes only what is missing', () async {
    final service = _Service();
    for (var page = 301; page <= 604; page++) {
      service.faults.putIfAbsent(19, () => {})[page] = 'down';
    }
    final cache = MemoryMushafCache();
    final files = _files(service, cache);
    expect(await _saveAll(files, MushafSource.tajweed), 300);
    expect(await files.savedPages(MushafSource.tajweed), 300);

    // The service recovers: only the missing 304 pages are requested again.
    service.faults.clear();
    service.pageRequests = 0;
    service.fontRequests = 0;
    var saved = 0;
    for (var page = 1; page <= mushafPageCount; page++) {
      if (await files.isComplete(MushafSource.tajweed, page)) {
        saved++;
        continue;
      }
      if (await files.save(MushafSource.tajweed, page)) saved++;
    }
    expect(saved, 604);
    expect(service.pageRequests, 304);
    expect(service.fontRequests, 304);
    expect(await files.savedPages(MushafSource.tajweed), 604);
  });

  test('a damaged saved page is downloaded again, never trusted', () async {
    final service = _Service();
    final cache = MemoryMushafCache();
    final files = _files(service, cache);
    expect(await files.save(MushafSource.madinah, 5), isTrue);
    await cache.write(
      MushafFiles.fontName(MushafSource.madinah, 5),
      Uint8List.fromList(List.filled(64, 7)),
    );
    expect(await files.isComplete(MushafSource.madinah, 5), isFalse);
    expect(await files.savedPages(MushafSource.madinah), 0);
    expect(await files.save(MushafSource.madinah, 5), isTrue);
    expect(await files.isComplete(MushafSource.madinah, 5), isTrue);
  });

  test(
    'editions never mix: another edition\'s page in this folder is refused',
    () async {
      final service = _Service();
      final cache = MemoryMushafCache();
      final files = _files(service, cache);
      // A Tajweed page copied into Madinah's folder (wrong edition identity).
      await cache.write(
        MushafFiles.dataName(MushafSource.madinah, 7),
        Uint8List.fromList(
          utf8.encode(jsonEncode(_page(MushafSource.tajweed.id, 7))),
        ),
      );
      await cache.write(MushafFiles.fontName(MushafSource.madinah, 7), _font());
      expect(await files.isComplete(MushafSource.madinah, 7), isFalse);
      // Opening it downloads the right page and replaces the foreign one.
      final data = await files.pageData(MushafSource.madinah, 7);
      expect(data['edition'], MushafSource.madinah.id);
      expect(await files.isComplete(MushafSource.madinah, 7), isTrue);
    },
  );

  test('a reopened edition reads without a connection, and an unopened page is honestly missing', () async {
    final service = _Service();
    final cache = MemoryMushafCache();
    final files = _files(service, cache);
    expect(await _saveAll(files, MushafSource.madinah), 604);
    service.offline = true;
    final offline = _files(service, cache);
    expect(await offline.savedPages(MushafSource.madinah), 604);
    for (final page in [1, 302, 604]) {
      final data = await offline.pageData(MushafSource.madinah, page);
      expect(parseQcfGlyphs(data, MushafSource.madinah, page).keys, [
        '1:1',
        '1:2',
      ]);
      expect(await offline.pageFont(MushafSource.madinah, page), hasLength(64));
    }
    // Tajweed was never saved: it cannot be read offline, and Madinah is unaffected by that.
    expect(await offline.save(MushafSource.tajweed, 1), isFalse);
    expect(await offline.savedPages(MushafSource.madinah), 604);
  });

  test('the page count is the reader\'s, not an assumption: page 605 is not a page', () async {
    final service = _Service();
    final files = _files(service, MemoryMushafCache());
    expect(await files.savedPages(MushafSource.tajweed), 0);
    final data = await files.pageData(MushafSource.tajweed, 604);
    expect(
      () => parseQcfGlyphs(data, MushafSource.tajweed, 605),
      throwsFormatException,
    );
  });

  group('a third compatible edition (Tanzil stands in: installed, not offered)', () {
    test(
      'it saves and reads on its own, offline, beside the two offered editions',
      () async {
        final service = _Service();
        final cache = MemoryMushafCache();
        final files = _files(service, cache);
        expect(MushafSource.selectable.contains(MushafSource.tanzil), isFalse);
        expect(await _saveAll(files, MushafSource.tanzil), 604);
        expect(await _saveAll(files, MushafSource.tajweed), 604);
        service.offline = true;
        final offline = _files(service, cache);
        expect(await offline.savedPages(MushafSource.tanzil), 604);
        expect(
          parseQcfGlyphs(
            await offline.pageData(MushafSource.tanzil, 9),
            MushafSource.tanzil,
            9,
          ).keys,
          ['1:1', '1:2'],
        );
        // Rolling the third edition back removes only its own files.
        await offline.remove(MushafSource.tanzil);
        expect(await offline.savedPages(MushafSource.tanzil), 0);
        expect(await offline.savedPages(MushafSource.tajweed), 604);
      },
    );

    test('rolling back to the offered editions keeps bookmarks and the last position', () async {
      final store = InMemoryKeyValueStore({
        MushafSourceController.key: 'tanzil',
      });
      final container = ProviderContainer(
        overrides: [keyValueStoreProvider.overrideWithValue(store)],
      );
      addTearDown(container.dispose);
      // A choice of an edition that is no longer offered opens the default.
      expect(container.read(mushafSourceProvider), MushafSource.tajweed);

      final bookmarks = LocalQuranBookmarks(store);
      final ref = AyahRef(editionId: 'tanzil-uthmani-1.1', surah: 2, ayah: 255);
      final added = await bookmarks.add(ref, note: 'note');
      await LocalReadingPosition(store).saveLastRead(ref);

      await container
          .read(mushafSourceProvider.notifier)
          .select(MushafSource.madinah);
      expect(container.read(mushafSourceProvider), MushafSource.madinah);
      final all = await bookmarks.watchAll().first;
      expect(all.map((b) => b.id), contains(added.id));
      expect((await LocalReadingPosition(store).lastRead())!.ref.ayah, 255);
    });
  });
}
