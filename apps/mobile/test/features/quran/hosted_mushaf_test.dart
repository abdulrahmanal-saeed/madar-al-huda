import 'dart:convert';
import 'dart:io';

import 'package:crypto/crypto.dart';
import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/quran/data/chapter_reciters.dart';
import 'package:madar_al_huda/features/quran/data/hosted_mushaf.dart';
import 'package:madar_al_huda/features/quran/data/local_quran_bookmarks.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_cache_io.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_edition.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_source.dart';
import 'package:madar_al_huda/features/quran/data/quran_services.dart';
import 'package:madar_al_huda/features/quran/domain/quran_storage_contracts.dart';

import '../../helpers/hosted_mushaf_support.dart';

// M4-11: an edition added from the dashboard, read by a build made before it existed. SYNTHETIC glyphs throughout: these prove the
// protocol and the bookkeeping, never a real Mushaf (that is mushaf_real_v1_test.dart).

Map<String, Object?> _quran(Iterable<Map<String, Object?>> hosted) => {
  'hosted': hosted.toList(),
};

MushafSource _source(SmallEdition edition) =>
    MushafSource.hosted(HostedMushaf.tryParse(edition.row())!);

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  late MushafEdition standard;
  setUpAll(() async => standard = await MushafEdition.load(rootBundle));

  group('the contract with the dashboard (files built by PHP)', () {
    test('the published row, index and pages are read as they are', () {
      final published = parsePublishedMushafs(hostedFeed());
      final edition = published.hosted.single;
      expect(edition.key, 'trial-print');
      expect(edition.linesPerPage, 15);
      final manifest = MushafManifest.parse(
        hostedFixture('manifest.json'),
        edition,
      );
      expect(
        sha256.convert(hostedFixture('manifest.json')).toString(),
        edition.manifestSha256,
      );
      final divided = standard.withPageStarts(manifest.pageStarts);
      expect(divided.pageStarts, hasLength(edition.pages));
      expect(edition.pages, isNot(mushafPageCount));
      final source = MushafSource.hosted(edition);
      for (final page in [1, 2, edition.pages]) {
        final data = hostedFixture('p$page.json');
        final font = hostedFixture('p$page.ttf');
        expect(sha256.convert(data).toString(), manifest.data(page).sha256);
        expect(sha256.convert(font).toString(), manifest.font(page).sha256);
        expect(isValidMushafFont(font), isTrue);
        final parsed = parseMushafPage(
          jsonDecode(utf8.decode(data)) as Map<String, dynamic>,
          source,
          page,
        );
        expect(parsed.glyphs.keys, [
          for (final v in divided.page(page - 1))
            '${v.ref.surah}:${v.ref.ayah}',
        ]);
        expect(parsed.lines, isNotEmpty);
      }
      expect(
        parseMushafPage(
          jsonDecode(utf8.decode(hostedFixture('p1.json')))
              as Map<String, dynamic>,
          source,
          1,
        ).lines.first.type,
        MushafLineType.surah,
      );
    });

    test('a stopped edition is known, not offered', () {
      final published = parsePublishedMushafs(hostedFeed(stopped: true));
      expect(published.hosted, isEmpty);
      expect(published.stoppedHosted.single.key, 'trial-print');
    });

    test('files are only ever asked for at the app\'s own fixed address', () {
      final edition = parsePublishedMushafs(hostedFeed()).hosted.single;
      for (final url in [
        edition.manifestUrl(),
        edition.fileUrl(3, font: true),
        edition.fileUrl(3, font: false),
      ]) {
        expect(url.host, 'quran.abdulrahmanalsaeed.com');
        expect(url.path, '/admin/');
        expect(url.scheme, 'https');
      }
      expect(edition.fileUrl(3, font: true).queryParameters, {
        'feed': 'quran-edition-file',
        'key': 'trial-print',
        'version': '1',
        'page': '3',
        'kind': 'font',
      });
    });
  });

  test('damaged, foreign and newer rows are not offered', () {
    final good = SmallEdition().row();
    expect(HostedMushaf.tryParse(good), isNotNull);
    for (final change in <Map<String, Object?>>[
      {'protocol': 'font-lines-v1'},
      {'readerLevel': 3},
      {'key': '../madinah'},
      {'key': 'Bad Key'},
      {'manifest': 'short'},
      {'pages': 0},
      {'pages': 5000},
      {'version': 0},
      {'linesPerPage': 40},
      {'name': 'text'},
      {
        'name': {'ar': 'بلا إنجليزي'},
      },
      {'license': null},
      {'bytes': '12'},
    ]) {
      expect(
        HostedMushaf.tryParse({...good, ...change}),
        isNull,
        reason: '$change',
      );
    }
    for (final raw in [null, 'x', const <Object>[], 3]) {
      expect(HostedMushaf.tryParse(raw), isNull);
      expect(parsePublishedMushafs(raw).hosted, isEmpty);
    }
  });

  test('an edition cannot take the name or folder of an installed one', () {
    final source = _source(SmallEdition(key: 'madinah'));
    expect(source.name, 'x.madinah');
    expect(source.folder, 'x.madinah.1');
    expect(source, isNot(MushafSource.madinah));
  });

  test('page starts must be real verses, in order, from the first', () {
    for (final starts in [
      <String>[],
      ['1:2'],
      ['1:1', '1:1'],
      ['1:1', '2:9', '2:3'],
      ['1:1', '2:287'],
      ['1:1', '115:1'],
      ['1:1', 'x'],
      ['1:1', '2'],
    ]) {
      expect(
        () => standard.withPageStarts(starts),
        throwsFormatException,
        reason: '$starts',
      );
    }
  });

  test('the daily plan counts bundled pages whatever edition is read', () {
    expect(standard.standardPagesEndingIn(0), [1]);
    expect(standard.standardPagesEndingIn(603), [604]);
    // One page holding the first three bundled ones, one without any end.
    String at(int page) {
      final ref = standard.verses[standard.standardPageStarts[page]].ref;
      return '${ref.surah}:${ref.ayah}';
    }

    final other = standard.withPageStarts(['1:1', at(3), '2:20', at(4)]);
    expect(other.standardPagesEndingIn(0), [1, 2, 3]);
    expect(other.standardPagesEndingIn(1), isEmpty);
    expect(other.standardPagesEndingIn(2), [4]);
    final all = [
      for (var page = 0; page < other.pageStarts.length; page++)
        ...other.standardPagesEndingIn(page),
    ];
    expect(all, [for (var page = 1; page <= 604; page++) page]);
  });

  test('it appears after the build was made, with nothing installed', () {
    final small = SmallEdition();
    final bench = mushafBench(
      HostedServer([small]),
      store: InMemoryKeyValueStore(),
      cache: memoryCache(),
      quran: null,
    );
    addTearDown(bench.container.dispose);
    expect(bench.container.read(mushafCatalogProvider), [
      MushafSource.tajweed,
      MushafSource.madinah,
    ]);
    bench.container.read(bench.library.notifier).publish({
      'library': {
        'quran': _quran([small.row()]),
      },
    });
    final offered = bench.container.read(mushafCatalogProvider);
    expect(offered.map((s) => s.name), ['tajweed', 'madinah', 'x.small-print']);
    // Publishing never moves a reader: the default stays what it was.
    expect(bench.container.read(mushafSourceProvider), MushafSource.tajweed);
  });

  test('download: interruption, resume of only what is missing, no mixing, offline', () async {
    final small = SmallEdition();
    final other = SmallEdition(key: 'other-print', pages: 5);
    final server = HostedServer([small, other]);
    for (var page = 11; page <= 30; page++) {
      server.faults['p$page.json'] = 'down';
    }
    final cache = memoryCache();
    final bench = mushafBench(
      server,
      store: InMemoryKeyValueStore(),
      cache: cache,
      quran: _quran([small.row(), other.row()]),
    );
    addTearDown(bench.container.dispose);
    final source = _source(small);
    final downloads = bench.container.read(mushafDownloadProvider.notifier);
    await downloads.start(source);
    var state = bench.container.read(mushafDownloadProvider)[source]!;
    expect((state.saved, state.failed, state.running), (10, true, false));

    server.faults.clear();
    server.requests.clear();
    await downloads.start(source);
    state = bench.container.read(mushafDownloadProvider)[source]!;
    expect((state.saved, state.failed), (30, false));
    expect(server.requests, hasLength(40));

    final files = bench.container.read(mushafFilesProvider);
    await downloads.start(_source(other));
    await downloads.remove(source);
    expect(await files.savedPages(source), 0);
    server.offline = true;
    expect(await files.savedPages(_source(other)), 5);
  });

  test('a changed, missing or truncated file is never kept', () async {
    final small = SmallEdition(pages: 4);
    final server = HostedServer([small])
      ..faults.addAll({
        'p1.json': 'changed',
        'p2.ttf': 'changed',
        'p3.ttf': 'missing',
      });
    final cache = memoryCache();
    final bench = mushafBench(
      server,
      store: InMemoryKeyValueStore(),
      cache: cache,
      quran: _quran([small.row()]),
    );
    addTearDown(bench.container.dispose);
    final source = _source(small);
    final files = bench.container.read(mushafFilesProvider);
    for (final page in [1, 2, 3]) {
      expect(await files.save(source, page), isFalse, reason: 'page $page');
    }
    expect(await cache.read('x.small-print.1/p1.json'), isNull);
    expect(await cache.read('x.small-print.1/p2.ttf'), isNull);
    expect(await files.save(source, 4), isTrue);

    // One byte lost on the device is noticed and only that file is fetched.
    server.faults.clear();
    final saved = (await cache.read('x.small-print.1/p4.ttf'))!;
    await cache.write(
      'x.small-print.1/p4.ttf',
      Uint8List.fromList(saved)..[saved.length - 1] ^= 1,
    );
    expect(await files.isComplete(source, 4), isFalse);
    server.requests.clear();
    expect(await files.pageFont(source, 4), saved);
    expect(server.requests, hasLength(1));
  });

  test('an index that is not the published one is refused', () async {
    final small = SmallEdition(pages: 3);
    final server = HostedServer([small])..faults['manifest.json'] = 'changed';
    final bench = mushafBench(
      server,
      store: InMemoryKeyValueStore({
        MushafSourceController.key: 'x.small-print',
      }),
      cache: memoryCache(),
      quran: _quran([small.row()]),
    );
    addTearDown(bench.container.dispose);
    final reading = await bench.container.read(mushafReadingProvider.future);
    // The default opens and says so; the choice is untouched.
    expect(reading.unavailable, isTrue);
    expect(reading.source, MushafSource.tajweed);
    expect(reading.edition.pageStarts, hasLength(604));
    expect(bench.container.read(mushafSourceProvider).name, 'x.small-print');
  });

  test(
    'stopping and returning keep the choice, files, bookmark and place',
    () async {
      final small = SmallEdition(pages: 6);
      final server = HostedServer([small]);
      final store = InMemoryKeyValueStore();
      final cache = memoryCache();
      final bench = mushafBench(
        server,
        store: store,
        cache: cache,
        quran: _quran([small.row()]),
      );
      addTearDown(bench.container.dispose);
      final container = bench.container;
      final source = _source(small);
      await container.read(mushafSourceProvider.notifier).select(source);
      await container.read(mushafDownloadProvider.notifier).start(source);
      final verse = AyahRef(editionId: MushafEdition.id, surah: 2, ayah: 3);
      final mark = await LocalQuranBookmarks(store).add(verse, note: '');
      await LocalReadingPosition(store).saveLastRead(verse);

      container.read(bench.library.notifier).publish({
        'library': {
          'quran': _quran([small.row(available: false)]),
        },
      });
      expect(container.read(mushafSourceProvider), MushafSource.tajweed);
      expect(
        container.read(mushafSourceProvider.notifier).choiceStopped,
        isTrue,
      );
      expect(store.getString(MushafSourceController.key), 'x.small-print');
      expect(await container.read(mushafFilesProvider).savedPages(source), 6);

      // Given back: the same edition, from the device, without a download.
      server.offline = true;
      container.read(bench.library.notifier).publish({
        'library': {
          'quran': _quran([small.row()]),
        },
      });
      expect(container.read(mushafSourceProvider), source);
      expect(
        container.read(mushafSourceProvider.notifier).choiceStopped,
        isFalse,
      );
      final reading = await container.read(mushafReadingProvider.future);
      expect(reading.unavailable, isFalse);
      expect(reading.edition.pageOf(verse), 2);
      final marks = await LocalQuranBookmarks(store).watchAll().first;
      expect(marks.single.id, mark.id);
      expect((await LocalReadingPosition(store).lastRead())!.ref, verse);
    },
  );

  test(
    'a restart without a connection opens the chosen edition at once',
    () async {
      final small = SmallEdition(pages: 6);
      final server = HostedServer([small]);
      final store = InMemoryKeyValueStore();
      final cache = memoryCache();
      final first = mushafBench(
        server,
        store: store,
        cache: cache,
        quran: _quran([small.row()]),
      );
      final source = _source(small);
      await first.container.read(mushafSourceProvider.notifier).select(source);
      await first.container.read(mushafDownloadProvider.notifier).start(source);
      first.container.dispose();

      server.offline = true;
      final again = mushafBench(
        server,
        store: store,
        cache: cache,
        libraryRead: false,
      );
      addTearDown(again.container.dispose);
      expect(again.container.read(mushafSourceProvider), source);
      final reading = await again.container.read(mushafReadingProvider.future);
      expect(reading.edition.pageStarts, hasLength(6));
      final files = again.container.read(mushafFilesProvider);
      expect((await files.pageData(source, 6))['page'], 6);
    },
  );

  test('two presses start one download, and the first shows at once', () async {
    final small = SmallEdition();
    final server = HostedServer([small]);
    final bench = mushafBench(
      server,
      store: InMemoryKeyValueStore(),
      cache: memoryCache(),
      quran: _quran([small.row()]),
    );
    addTearDown(bench.container.dispose);
    final source = _source(small);
    final downloads = bench.container.read(mushafDownloadProvider.notifier);
    final first = downloads.start(source);
    expect(downloads.running(source), isTrue);
    await Future.wait([first, downloads.start(source)]);
    expect(bench.container.read(mushafDownloadProvider)[source]!.saved, 30);
    expect(server.requests.toSet(), hasLength(server.requests.length));
  });

  test(
    'a new version opens only when it is whole; then the old one goes',
    () async {
      final v1 = SmallEdition(pages: 6);
      final v2 = SmallEdition(pages: 7, version: 2);
      final server = HostedServer([v1, v2]);
      final store = InMemoryKeyValueStore();
      final cache = memoryCache();
      final bench = mushafBench(
        server,
        store: store,
        cache: cache,
        quran: _quran([v1.row()]),
      );
      addTearDown(bench.container.dispose);
      final container = bench.container;
      final downloads = container.read(mushafDownloadProvider.notifier);
      await container.read(mushafSourceProvider.notifier).select(_source(v1));
      await downloads.start(_source(v1));

      container.read(bench.library.notifier).publish({
        'library': {
          'quran': _quran([v2.row()]),
        },
      });
      expect(container.read(mushafSourceProvider), _source(v1));
      server.faults['p7.ttf'] = 'changed';
      await downloads.start(_source(v2));
      expect(container.read(mushafSourceProvider), _source(v1));
      expect(await cache.count('x.small-print.1/'), 13);

      server.faults.clear();
      await downloads.start(_source(v2));
      expect(container.read(mushafSourceProvider), _source(v2));
      await pumpEventQueue();
      expect(await cache.count('x.small-print.1/'), 0);
      expect(await cache.count('x.small-print.2/'), 15);
    },
  );

  test('stopping an installed edition: its choice waits, the other opens', () {
    final store = InMemoryKeyValueStore({
      MushafSourceController.key: 'madinah',
    });
    final bench = mushafBench(
      HostedServer(const []),
      store: store,
      cache: memoryCache(),
      quran: {
        'editions': [
          {'key': 'tajweed', 'id': 19, 'available': true},
          {'key': 'madinah', 'id': 1, 'available': false},
        ],
      },
    );
    addTearDown(bench.container.dispose);
    expect(bench.container.read(mushafCatalogProvider), [MushafSource.tajweed]);
    expect(bench.container.read(mushafSourceProvider), MushafSource.tajweed);
    expect(store.getString(MushafSourceController.key), 'madinah');
    bench.container.read(bench.library.notifier).publish({'library': null});
    expect(bench.container.read(mushafSourceProvider), MushafSource.madinah);
    // Even a feed that stops everything leaves something to read.
    bench.container.read(bench.library.notifier).publish({
      'library': {
        'quran': {
          'editions': [
            {'key': 'tajweed', 'available': false},
            {'key': 'madinah', 'available': false},
          ],
        },
      },
    });
    expect(
      bench.container.read(mushafCatalogProvider),
      MushafSource.selectable,
    );
  });

  test('on the device: added editions have their own safe folders', () async {
    final folder = await Directory.systemTemp.createTemp('mushaf-');
    addTearDown(() => folder.delete(recursive: true));
    final cache = FileMushafCache(() async => folder);
    final bytes = Uint8List.fromList([1, 2, 3]);
    for (final name in [
      'tajweed/p1.json',
      'x.qpc-v1.1/p604.ttf',
      'x.qpc-v1.12/p1200.json',
      'x.qpc-v1.1/manifest.json',
    ]) {
      await cache.write(name, bytes);
      expect(await cache.read(name), bytes, reason: name);
    }
    for (final name in [
      '../p1.json',
      'x.../p1.json',
      'x.a/../../p1.json',
      'x.qpc-v1/p1.json',
      'x.qpc-v1.1/other.json',
      'x.QPC.1/p1.json',
    ]) {
      await expectLater(
        cache.write(name, bytes),
        throwsArgumentError,
        reason: name,
      );
    }
    // Version 1 and 12 share a prefix; clearing one leaves the other.
    await cache.clear('x.qpc-v1.1/');
    expect(await cache.count('x.qpc-v1.12/'), 1);
    expect(await cache.count('x.qpc-v1.1/'), 0);
    expect(await cache.count('tajweed/'), 1);
  });

  group('audio sources', () {
    test('the owner\'s order and switches, and nothing unapproved', () {
      expect(parseAudioSources(hostedFeed()['audioSources']), [
        'mp3quran',
        'quran-foundation',
      ]);
      expect(
        parseAudioSources([
          {'key': 'mp3quran', 'enabled': true},
          {'key': 'quran-foundation', 'enabled': false},
        ]),
        ['mp3quran'],
      );
      for (final bad in [
        null,
        'x',
        const <Object>[],
        [
          {'key': 'mp3quran', 'enabled': true},
        ],
        [
          {'key': 'mp3quran', 'enabled': false},
          {'key': 'quran-foundation', 'enabled': false},
        ],
        [
          {'key': 'https://evil.test', 'enabled': true},
          {'key': 'quran-foundation', 'enabled': true},
        ],
      ]) {
        expect(parseAudioSources(bad), AudioSourceKey.all, reason: '$bad');
      }
    });

    test('a reader is offered through the sources in use', () {
      const foundation = [
        QuranResource(159, 'Maher'),
        QuranResource(7, 'Mishari'),
      ];
      ChapterReciter? reader(List<String> sources, String key) =>
          chapterRecitersFor(
            1,
            foundation,
            sources: sources,
          ).where((r) => r.key == key).firstOrNull;
      final usual = reader(AudioSourceKey.all, '159')!;
      expect(usual.foundationId, 159);
      expect(usual.publisherFirst, isFalse);
      expect(usual.publisherStream(1), isNotNull);

      final swapped = reader(const ['mp3quran', 'quran-foundation'], '159')!;
      expect(swapped.publisherFirst, isTrue);
      expect(swapped.foundationId, 159);

      final noFoundation = reader(const ['mp3quran'], '159')!;
      expect(noFoundation.foundationId, isNull);
      expect(reader(const ['mp3quran'], '7'), isNull);

      final noPublisher = reader(const ['quran-foundation'], '159')!;
      expect(noPublisher.publisherStream(1), isNull);
      // What is already saved on the device is still recognised.
      expect(noPublisher.publisherAudio(1), isNotNull);
    });
  });
}
