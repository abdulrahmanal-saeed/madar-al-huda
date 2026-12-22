import 'dart:convert';
import 'dart:io';
import 'dart:math' as math;
import 'dart:ui' as ui;

import 'package:crypto/crypto.dart';
import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/content/managed_library.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/quran/data/hosted_mushaf.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_cache.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_cache_io.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_edition.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_source.dart';
import 'package:madar_al_huda/features/quran/data/quran_services.dart';
import 'package:madar_al_huda/features/quran/presentation/mushaf_fixed_page.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/fixed_page_host.dart';

// M4-11, REAL acceptance: the edition built by the dashboard from the owner's own QPC V1 (1405 AH) files. It runs only where those
// files are: MADAR_QPC_V1_STORE is the folder of a built version (manifest.json, p1.json, p1.ttf, ...). Everywhere else it is
// reported as skipped, never as passed. Set MADAR_QPC_V1_SHOTS to a folder to keep pictures of the pages.

final _store = Platform.environment['MADAR_QPC_V1_STORE'];
final _shots = Platform.environment['MADAR_QPC_V1_SHOTS'];
final Object _skip = _store == null
    ? 'NOT_RUN: MADAR_QPC_V1_STORE is not set (needs the real files)'
    : false;

HostedMushaf _edition() {
  final bytes = File('$_store/manifest.json').readAsBytesSync();
  final m = jsonDecode(utf8.decode(bytes)) as Map<String, Object?>;
  return HostedMushaf.tryParse({
    for (final key in [
      'key',
      'version',
      'protocol',
      'readerLevel',
      'name',
      'riwaya',
      'source',
      'license',
      'attribution',
      'pages',
      'linesPerPage',
      'bytes',
    ])
      key: m[key],
    'manifest': sha256.convert(bytes).toString(),
  })!;
}

/// The app's own server, answering from the built folder.
class _Server {
  final requests = <String>[];
  bool offline = false;
  int? failFrom;

  http.Client client() => MockClient((request) async {
    if (offline) throw http.ClientException('offline');
    final q = request.url.queryParameters;
    final page = int.tryParse(q['page'] ?? '');
    if (failFrom != null && page != null && page >= failFrom!) {
      return http.Response('', 503);
    }
    requests.add(request.url.query);
    final name = q['feed'] == 'quran-edition'
        ? 'manifest.json'
        : 'p$page.${q['kind'] == 'font' ? 'ttf' : 'json'}';
    return http.Response.bytes(await File('$_store/$name').readAsBytes(), 200);
  });
}

void main() {
  late MushafSource source;
  setUpAll(() {
    if (_store != null) source = MushafSource.hosted(_edition());
  });

  test('all 604 real pages: whole, in order, and one line grid', () async {
    final manifest = MushafManifest.parse(
      File('$_store/manifest.json').readAsBytesSync(),
      source.hosted!,
    );
    TestWidgetsFlutterBinding.ensureInitialized();
    final edition = (await MushafEdition.load(rootBundle))
        .withPageStarts(manifest.pageStarts);
    expect(edition.pageStarts, hasLength(604));
    var verses = 0;
    for (var page = 1; page <= 604; page++) {
      final data = parseMushafPage(
        jsonDecode(File('$_store/p$page.json').readAsStringSync())
            as Map<String, dynamic>,
        source,
        page,
      );
      // The page holds exactly the verses the index gives it, in order.
      expect(data.glyphs.keys, [
        for (final v in edition.page(page - 1)) '${v.ref.surah}:${v.ref.ayah}',
      ], reason: 'page $page');
      verses += data.glyphs.length;
      if (page > 2) expect(data.lines, hasLength(15), reason: 'page $page');
    }
    expect(verses, 6236);
    // The installed editions' division, compared: reported, not assumed.
    final moved = [
      for (var i = 0; i < 604; i++)
        if (edition.pageStarts[i] != edition.standardPageStarts[i]) i + 1,
    ];
    // ignore: avoid_print
    print(
      'pages that start at another verse than the bundled division: '
      '${moved.length} $moved',
    );
  }, skip: _skip);

  test(
    'download of all 604 pages: interruption, resume, hashes, offline',
    () async {
      final folder = await Directory.systemTemp.createTemp('qpc-v1-');
      addTearDown(() => folder.delete(recursive: true));
      final server = _Server()..failFrom = 301;
      final container = ProviderContainer(
        overrides: [
          keyValueStoreProvider.overrideWithValue(InMemoryKeyValueStore()),
          mushafCacheProvider.overrideWithValue(
            FileMushafCache(() async => folder),
          ),
          managedLibraryProvider.overrideWith((_) => null),
          mushafFilesProvider.overrideWith((ref) {
            final client = server.client();
            return MushafFiles(
              ref.watch(mushafCacheProvider),
              QuranApi(client, 'https://example.test', 'key'),
              client,
              delay: (_) async {},
              maxAttempts: 1,
            );
          }),
        ],
      );
      addTearDown(container.dispose);
      final downloads = container.read(mushafDownloadProvider.notifier);
      await downloads.start(source);
      final first = container.read(mushafDownloadProvider)[source]!;
      expect(first.saved, 300);
      expect(first.failed, isTrue);

      server
        ..failFrom = null
        ..requests.clear();
      await downloads.start(source);
      expect(container.read(mushafDownloadProvider)[source]!.saved, 604);
      // Only what was missing was asked for again: 304 pages, two files each.
      expect(server.requests, hasLength(608));

      // One changed byte is found, and only that file is fetched again.
      final font = File('${folder.path}/mushaf-v1/x.qpc-v1.1/p77.ttf');
      final bytes = await font.readAsBytes();
      bytes[bytes.length - 9] ^= 1;
      await font.writeAsBytes(bytes);
      final files = container.read(mushafFilesProvider);
      expect(await files.isComplete(source, 77), isFalse);
      server.requests.clear();
      expect(await files.save(source, 77), isTrue);
      expect(server.requests, hasLength(1));

      server.offline = true;
      expect(await files.savedPages(source), 604);
    },
    skip: _skip,
    timeout: const Timeout(Duration(minutes: 5)),
  );

  testWidgets('real pages fit a phone whole, day and night', (tester) async {
    final manifest = MushafManifest.parse(
      File('$_store/manifest.json').readAsBytesSync(),
      source.hosted!,
    );
    final edition = (await tester.runAsync(
      () => MushafEdition.load(rootBundle),
    ))!.withPageStarts(manifest.pageStarts);
    await tester.runAsync(
      () =>
          (FontLoader('AmiriQuran')..addFont(
                rootBundle.load('assets/fonts/amiri_quran/AmiriQuran.ttf'),
              ))
              .load(),
    );
    tester.view.devicePixelRatio = 1;
    addTearDown(tester.view.reset);
    for (final (page, size, dark, bare) in [
      (1, const Size(360, 640), false, false),
      (2, const Size(360, 640), false, false),
      (3, const Size(360, 640), false, false),
      (77, const Size(360, 640), true, false),
      (300, const Size(320, 480), false, false),
      (604, const Size(360, 640), false, false),
      (50, const Size(780, 330), false, false),
      // What the reader leaves on the owner's phone (360 x 780) between its
      // bar, the notice, the player and the tabs.
      (1, const Size(360, 497), false, true),
      (3, const Size(360, 497), true, true),
      (77, const Size(360, 497), false, true),
      (300, const Size(360, 497), true, true),
      (604, const Size(360, 497), false, true),
    ]) {
      final data = parseMushafPage(
        jsonDecode(File('$_store/p$page.json').readAsStringSync())
            as Map<String, dynamic>,
        source,
        page,
      );
      final family = 'real-$page${bare ? '-bare' : ''}';
      await tester.runAsync(() async {
        final loader = FontLoader(family)
          ..addFont(
            Future.value(
              ByteData.sublistView(
                File('$_store/p$page.ttf').readAsBytesSync(),
              ),
            ),
          );
        await loader.load();
      });
      tester.view.physicalSize = size;
      await tester.pumpWidget(
        fixedPageHost(
          dark: dark,
          child: MushafFixedPage(
            key: ValueKey(family),
            bare: bare,
            edition: edition,
            index: page - 1,
            source: source,
            page: (
              fonts: (light: family, dark: null),
              glyphs: data.glyphs,
              lines: data.lines,
            ),
            loading: false,
            family: family,
            colors: dark
                ? (
                    paper: const Color(0xFF101418),
                    ink: const Color(0xFFEDEDED),
                    border: const Color(0xFF555555),
                    banner: const Color(0xFF223344),
                  )
                : (
                    paper: const Color(0xFFFFFDF6),
                    ink: const Color(0xFF111111),
                    border: const Color(0xFFC9B68A),
                    banner: const Color(0xFFEDE6D3),
                  ),
            highlight: const Color(0x552E7D6B),
            selected: null,
            onVerse: (_) {},
            onChooseVerse: () {},
          ),
        ),
      );
      await tester.pump();
      expect(tester.takeException(), isNull, reason: 'page $page');
      final screen = Offset.zero & size;
      for (final text in tester.widgetList<RichText>(find.byType(RichText))) {
        final rect = tester.getRect(find.byWidget(text));
        expect(
          screen.contains(rect.topLeft) &&
              screen.contains(rect.bottomRight - const Offset(.01, .01)),
          isTrue,
          reason: 'page $page $rect',
        );
      }
      if (bare && page > 2) {
        // As wide as in full screen: a thin margin on each side, no more.
        final widest = tester
            .widgetList<RichText>(find.byType(RichText))
            .map((t) => tester.getSize(find.byWidget(t)).width)
            .reduce(math.max);
        expect(widest, greaterThan(size.width * .87), reason: 'page $page');
      }
      if (_shots case final folder?) {
        await tester.runAsync(() async {
          final boundary = tester.renderObject<RenderRepaintBoundary>(
            find.byKey(const ValueKey('fixed-shot')),
          );
          final image = await boundary.toImage(pixelRatio: 2.5);
          final png = await image.toByteData(format: ui.ImageByteFormat.png);
          await Directory(folder).create(recursive: true);
          await File(
            '$folder/page-$page-${size.width.toInt()}x${size.height.toInt()}.png',
          ).writeAsBytes(png!.buffer.asUint8List());
        });
      }
    }
  }, skip: _store == null);
}
