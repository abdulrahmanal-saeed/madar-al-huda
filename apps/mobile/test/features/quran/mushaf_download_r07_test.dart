import 'dart:convert';
import 'dart:typed_data';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_cache_memory.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_source.dart';
import 'package:madar_al_huda/features/quran/data/quran_services.dart';

Map<String, dynamic> _page(int page, {int? edition}) => {
  'edition': edition ?? MushafSource.tajweed.id,
  'page': page,
  'verses': [
    {
      'key': '1:1',
      'words': [
        [1, 'ﱁ'],
      ],
    },
  ],
};

Uint8List _font({int tables = 1, int tableLength = 4}) {
  final bytes = Uint8List(64);
  final data = ByteData.sublistView(bytes);
  data.setUint32(0, 0x00010000);
  data.setUint16(4, tables);
  if (tables >= 1) {
    bytes.setRange(12, 16, 'head'.codeUnits);
    data.setUint32(20, 28);
    data.setUint32(24, tableLength);
  }
  return bytes;
}

bool _isPageRequest(http.BaseRequest request) =>
    request.url.host == 'example.test';

int _pageOf(http.BaseRequest request) =>
    int.parse(request.url.queryParameters['page'] ?? '0');

void main() {
  test('R07 font validator rejects truncated, corrupt and non-font bytes', () {
    expect(isValidMushafFont(_font()), isTrue);
    expect(isValidMushafFont(Uint8List(0)), isFalse);
    expect(isValidMushafFont(Uint8List.fromList(List.filled(64, 7))), isFalse);
    expect(isValidMushafFont(_font(tables: 0)), isFalse);
    final truncated = Uint8List.sublistView(_font(), 0, 24);
    expect(isValidMushafFont(truncated), isFalse);
    final badTable = _font()..[20] = 0xFF;
    expect(isValidMushafFont(badTable), isFalse);
    expect(isValidMushafFont(_font(tableLength: 999)), isFalse);
    expect(isValidMushafFont(Uint8List(1024 * 1024 + 1)), isFalse);
  });

  test('R07 Retry-After parsing supports seconds and HTTP dates', () {
    expect(parseRetryAfterHeader('2'), const Duration(seconds: 2));
    expect(parseRetryAfterHeader('0'), Duration.zero);
    expect(parseRetryAfterHeader(null), isNull);
    expect(parseRetryAfterHeader('bad'), isNull);
    // A date in the past is already due and becomes a zero delay.
    expect(
      parseRetryAfterHeader('Wed, 21 Oct 2015 07:28:00 GMT'),
      Duration.zero,
    );
  });

  test(
    'R07 429 honors Retry-After then succeeds; exhausted 429 stays incomplete',
    () async {
      final waits = <Duration>[];
      var pageRequests = 0;
      final cache = MemoryMushafCache();
      final client = MockClient((request) async {
        if (_isPageRequest(request)) {
          pageRequests++;
          if (pageRequests == 1) {
            return http.Response(
              'slow down',
              429,
              headers: {'retry-after': '2'},
            );
          }
          return http.Response.bytes(
            utf8.encode(jsonEncode(_page(_pageOf(request)))),
            200,
          );
        }
        return http.Response.bytes(_font(), 200);
      });
      final files = MushafFiles(
        cache,
        QuranApi(client, 'https://example.test/quran', 'test-public'),
        client,
        delay: (duration) async => waits.add(duration),
      );
      expect(await files.save(MushafSource.tajweed, 1), isTrue);
      expect(waits, [const Duration(seconds: 2)]);
      expect(pageRequests, 2);
      expect(await files.savedPages(MushafSource.tajweed), 1);

      final exhaustedWaits = <Duration>[];
      var attempts = 0;
      final always429 = MockClient((request) async {
        attempts++;
        return http.Response('slow down', 429, headers: {'retry-after': '0'});
      });
      final failed = MushafFiles(
        MemoryMushafCache(),
        QuranApi(always429, 'https://example.test/quran', 'test-public'),
        always429,
        delay: (duration) async => exhaustedWaits.add(duration),
        maxAttempts: 3,
      );
      expect(await failed.save(MushafSource.tajweed, 1), isFalse);
      expect(attempts, 3);
      expect(exhaustedWaits, [Duration.zero, Duration.zero]);
      expect(await failed.savedPages(MushafSource.tajweed), 0);
    },
  );

  test('R07 503 retries, connection drop repairs only missing file, corrupt cache is incomplete', () async {
    final waits = <Duration>[];
    var apiRequests = 0;
    var fontRequests = 0;
    final cache = MemoryMushafCache();
    final client = MockClient((request) async {
      if (_isPageRequest(request)) {
        apiRequests++;
        if (apiRequests == 1) return http.Response('unavailable', 503);
        return http.Response.bytes(
          utf8.encode(jsonEncode(_page(_pageOf(request)))),
          200,
        );
      }
      fontRequests++;
      if (fontRequests == 1) throw http.ClientException('connection closed');
      return http.Response.bytes(_font(), 200);
    });
    final files = MushafFiles(
      cache,
      QuranApi(client, 'https://example.test/quran', 'test-public'),
      client,
      delay: (duration) async => waits.add(duration),
    );
    expect(await files.save(MushafSource.tajweed, 2), isTrue);
    expect(waits, [
      const Duration(milliseconds: 250),
      const Duration(milliseconds: 250),
    ]);
    expect(apiRequests, 2);
    expect(fontRequests, 2);
    expect(await files.savedPages(MushafSource.tajweed), 1);

    // Only the font is corrupted; no JSON request is repeated on repair.
    await cache.write(
      MushafFiles.fontName(MushafSource.tajweed, 2),
      Uint8List.fromList(const [1, 2, 3]),
    );
    expect(await files.savedPages(MushafSource.tajweed), 0);
    var retryFontRequests = 0;
    var retryPageRequests = 0;
    final repair = MockClient((request) async {
      if (_isPageRequest(request)) {
        retryPageRequests++;
        return http.Response('', 500);
      }
      retryFontRequests++;
      return http.Response.bytes(_font(), 200);
    });
    final repaired = MushafFiles(
      cache,
      QuranApi(repair, 'https://example.test/quran', 'test-public'),
      repair,
      delay: (_) async {},
    );
    expect(await repaired.save(MushafSource.tajweed, 2), isTrue);
    expect(retryPageRequests, 0, reason: 'cached page JSON is still valid');
    expect(retryFontRequests, 1);
    expect(await repaired.savedPages(MushafSource.tajweed), 1);

    // Corrupt cached JSON is not counted and is re-fetched; missing font file
    // alone also stays incomplete until its font exists.
    await cache.write(
      MushafFiles.dataName(MushafSource.tajweed, 3),
      Uint8List.fromList(utf8.encode('{broken')),
    );
    await cache.write(
      MushafFiles.dataName(MushafSource.tajweed, 4),
      Uint8List.fromList(utf8.encode(jsonEncode(_page(4)))),
    );
    expect(await repaired.savedPages(MushafSource.tajweed), 1);
    var fixPage = 0;
    var fixFont = 0;
    final fixClient = MockClient((request) async {
      if (_isPageRequest(request)) {
        fixPage++;
        return http.Response.bytes(
          utf8.encode(jsonEncode(_page(_pageOf(request)))),
          200,
        );
      }
      fixFont++;
      return http.Response.bytes(_font(), 200);
    });
    final fix = MushafFiles(
      cache,
      QuranApi(fixClient, 'https://example.test/quran', 'test-public'),
      fixClient,
      delay: (_) async {},
    );
    expect(await fix.save(MushafSource.tajweed, 4), isTrue);
    expect(fixPage, 0, reason: 'valid JSON on page 4 is reused');
    expect(fixFont, 1);
    expect(await fix.save(MushafSource.tajweed, 3), isTrue);
    expect(fixPage, 1);
    expect(fixFont, 2);
    expect(await fix.savedPages(MushafSource.tajweed), 3);
  });

  test(
    'R07 downloader completes 604 pages, skips valid pages and resumes cleanly',
    () async {
      final cache = MemoryMushafCache();
      var pageRequests = 0;
      var fontRequests = 0;
      final requestedPages = <int>[];
      final client = MockClient((request) async {
        if (_isPageRequest(request)) {
          pageRequests++;
          final page = _pageOf(request);
          requestedPages.add(page);
          return http.Response.bytes(utf8.encode(jsonEncode(_page(page))), 200);
        }
        fontRequests++;
        return http.Response.bytes(_font(), 200);
      });
      void seedPage(int page) {
        cache.write(
          MushafFiles.dataName(MushafSource.tajweed, page),
          Uint8List.fromList(utf8.encode(jsonEncode(_page(page)))),
        );
        cache.write(MushafFiles.fontName(MushafSource.tajweed, page), _font());
      }

      seedPage(1);
      seedPage(2);
      final files = MushafFiles(
        cache,
        QuranApi(client, 'https://example.test/quran', 'test-public'),
        client,
        delay: (_) async {},
      );
      final container = ProviderContainer(
        overrides: [mushafFilesProvider.overrideWithValue(files)],
      );
      addTearDown(container.dispose);
      final downloads = container.read(mushafDownloadProvider.notifier);
      await downloads.refresh(MushafSource.tajweed);
      expect(
        container.read(mushafDownloadProvider)[MushafSource.tajweed]?.saved,
        2,
      );

      await downloads.start(MushafSource.tajweed);
      final completed = container.read(
        mushafDownloadProvider,
      )[MushafSource.tajweed];
      expect(completed?.saved, mushafPageCount);
      expect(completed?.running, isFalse);
      expect(completed?.failed, isFalse);
      expect(pageRequests, mushafPageCount - 2);
      expect(fontRequests, mushafPageCount - 2);
      expect(requestedPages, isNot(contains(1)));
      expect(requestedPages, isNot(contains(2)));
      // Healthy complete pages are never downloaded again.
      await downloads.start(MushafSource.tajweed);
      expect(pageRequests, mushafPageCount - 2);
      expect(fontRequests, mushafPageCount - 2);
      expect(completed?.saved, mushafPageCount);

      // Stop after a few requests, then resume without re-downloading completed pages.
      final resumeCache = MemoryMushafCache();
      final firstRunPages = <int>[];
      final secondRunPages = <int>[];
      var run = 1;
      late ProviderContainer resumeContainer;
      final resumeClient = MockClient((request) async {
        if (_isPageRequest(request)) {
          final page = _pageOf(request);
          (run == 1 ? firstRunPages : secondRunPages).add(page);
          if (run == 1 && firstRunPages.length >= 2) {
            resumeContainer
                .read(mushafDownloadProvider.notifier)
                .stop(MushafSource.tajweed);
          }
          return http.Response.bytes(utf8.encode(jsonEncode(_page(page))), 200);
        }
        return http.Response.bytes(_font(), 200);
      });
      final resumeFiles = MushafFiles(
        resumeCache,
        QuranApi(resumeClient, 'https://example.test/quran', 'test-public'),
        resumeClient,
        delay: (_) async {},
      );
      resumeContainer = ProviderContainer(
        overrides: [mushafFilesProvider.overrideWithValue(resumeFiles)],
      );
      addTearDown(resumeContainer.dispose);
      final resumed = resumeContainer.read(mushafDownloadProvider.notifier);
      await resumed.start(MushafSource.tajweed);
      final afterStop = resumeContainer.read(
        mushafDownloadProvider,
      )[MushafSource.tajweed];
      expect(afterStop?.saved, lessThan(mushafPageCount));
      expect(afterStop?.running, isFalse);
      final alreadyComplete = <int>{
        for (var p = 1; p <= mushafPageCount; p++)
          if (await resumeFiles.isComplete(MushafSource.tajweed, p)) p,
      };
      expect(alreadyComplete, isNotEmpty);
      run = 2;
      await resumed.start(MushafSource.tajweed);
      final finalState = resumeContainer.read(
        mushafDownloadProvider,
      )[MushafSource.tajweed];
      expect(finalState?.saved, mushafPageCount);
      expect(secondRunPages, isNotEmpty);
      expect(
        secondRunPages.toSet().intersection(alreadyComplete),
        isEmpty,
        reason: 'resume must skip pages that were already complete and valid',
      );
    },
  );

  test('the background download leaves a stopped edition alone', () async {
    var requests = 0;
    final client = MockClient((_) async {
      requests++;
      return http.Response('service unavailable', 503);
    });
    final container = ProviderContainer(
      overrides: [
        mushafFilesProvider.overrideWithValue(
          MushafFiles(
            MemoryMushafCache(),
            QuranApi(client, 'https://example.test/quran', 'test-public'),
            client,
            delay: (_) async {},
          ),
        ),
      ],
    );
    addTearDown(container.dispose);
    final downloads = container.read(mushafDownloadProvider.notifier);
    const source = MushafSource.tajweed;
    await downloads.start(source, automatic: true);
    expect(downloads.automatic(source), isTrue);
    expect(requests, isPositive);

    // Losing Wi-Fi only pauses it.
    downloads.pause(source);
    requests = 0;
    await downloads.start(source, automatic: true);
    expect(requests, isPositive);

    downloads.stop(source);
    requests = 0;
    await downloads.start(source, automatic: true);
    expect(requests, 0);

    // The user can always start it again, and then it is theirs.
    await downloads.start(source);
    expect(requests, isPositive);
    expect(downloads.automatic(source), isFalse);
  });

  test('R07 persistent 503 stops safely and other Quran services keep their behaviour', () async {
    var requests = 0;
    final client = MockClient((request) async {
      requests++;
      return http.Response('service unavailable', 503);
    });
    final cache = MemoryMushafCache();
    final files = MushafFiles(
      cache,
      QuranApi(client, 'https://example.test/quran', 'test-public'),
      client,
      delay: (_) async {},
    );
    final container = ProviderContainer(
      overrides: [mushafFilesProvider.overrideWithValue(files)],
    );
    addTearDown(container.dispose);
    final downloads = container.read(mushafDownloadProvider.notifier);
    await downloads.start(MushafSource.tajweed);
    final state = container.read(mushafDownloadProvider)[MushafSource.tajweed];
    expect(state?.saved, 0);
    expect(state?.running, isFalse);
    expect(state?.failed, isTrue);
    expect(requests, greaterThan(0));
    expect(await files.savedPages(MushafSource.tajweed), 0);

    // Other Quran API calls keep the existing single-attempt error behaviour.
    var catalogRequests = 0;
    final other = MockClient((request) async {
      catalogRequests++;
      return http.Response('service unavailable', 503);
    });
    final api = QuranApi(other, 'https://example.test/quran', 'test-public');
    await expectLater(api.catalog('en'), throwsStateError);
    expect(catalogRequests, 1);
    await expectLater(
      api.mushafPage(MushafSource.tajweed.id, 1),
      throwsA(isA<MushafHttpException>()),
    );
  });
}
