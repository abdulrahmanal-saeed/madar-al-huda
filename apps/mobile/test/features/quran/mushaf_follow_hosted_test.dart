import 'dart:convert';

import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_cache.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_edition.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_source.dart';
import 'package:madar_al_huda/features/quran/data/quran_services.dart';
import 'package:madar_al_huda/features/quran/data/verse_timings.dart';
import 'package:madar_al_huda/features/quran/presentation/mushaf_fixed_page.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/hosted_mushaf_support.dart';
import '../../helpers/pump_app.dart';

class _Recited extends RecitedVerseController {
  @override
  RecitedVerse? build() => null;

  // ignore: use_setters_to_change_properties
  void set(RecitedVerse? verse) => state = verse;
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  // SYNTHETIC glyphs: 30 pages, page n starting at 2:n.
  testWidgets(
    'recitation marks and turns the pages of an added edition by its own division',
    (tester) async {
      final small = SmallEdition();
      final server = HostedServer([small]);
      final cache = memoryCache();
      for (final MapEntry(:key, :value) in small.files.entries) {
        await cache.write('x.small-print.1/$key', value);
      }
      server.offline = true;
      final recited = _Recited();
      await pumpMadarApp(
        tester,
        initialLocation: AppRoutes.verse(2, 5),
        store: InMemoryKeyValueStore({
          MushafSourceController.key: 'x.small-print',
        }),
        managedLibrary: {
          'version': 1,
          'library': {
            'quran': {
              'hosted': [small.row()],
            },
          },
        },
        additionalOverrides: [
          recitedVerseProvider.overrideWith(() => recited),
          mushafCacheProvider.overrideWithValue(cache),
          mushafFilesProvider.overrideWith((ref) {
            final client = server.client();
            return MushafFiles(
              cache,
              QuranApi(client, 'https://example.test/quran', 'test'),
              client,
              delay: (_) async {},
              maxAttempts: 1,
            );
          }),
        ],
      );
      await tester.pumpAndSettle();
      MushafFixedPage shown(int page) => tester.widget<MushafFixedPage>(
        find.byWidgetPredicate(
          (w) => w is MushafFixedPage && w.index == page - 1,
        ),
      );
      expect(shown(5).edition.pageStarts, hasLength(30));
      expect(shown(5).page, isNotNull);

      recited.set((surah: 2, ayah: 6));
      await tester.pumpAndSettle();
      expect(shown(6).selected?.ayah, 6);
      recited.set((surah: 2, ayah: 24));
      await tester.pumpAndSettle();
      expect(shown(24).selected?.ayah, 24);
      expect(
        find.byKey(const ValueKey('mushaf-fixed-23')).hitTestable(),
        findsOneWidget,
      );
      // A verse inside the last page, which starts earlier.
      recited.set((surah: 2, ayah: 200));
      await tester.pumpAndSettle();
      expect(shown(30).selected?.ayah, 200);
      expect(tester.takeException(), isNull);
      // The last page font finishes loading before the app closes.
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 200)),
      );
      await tester.pumpAndSettle();
    },
  );

  // The two installed editions through their own way (the Quran service and the publisher's font host), all 604 pages, one after the
  // other on one device. SYNTHETIC words in the service's own shape: what is proven is the way, the count and the separation.
  for (final source in [MushafSource.madinah, MushafSource.tajweed]) {
    test(
      '${source.name}: 604 pages by the unchanged way, on their own',
      () async {
        final standard = await MushafEdition.load(rootBundle);
        final font = hostedFixture('p1.ttf');
        final requested = <Uri>[];
        final client = MockClient((request) async {
          requested.add(request.url);
          if (request.url.host != 'example.test') {
            return http.Response.bytes(font, 200);
          }
          final page = int.parse(request.url.queryParameters['page']!);
          return http.Response.bytes(
            utf8.encode(
              jsonEncode({
                'edition': source.id,
                'page': page,
                'verses': [
                  for (final verse in standard.page(page - 1))
                    {
                      'key': '${verse.ref.surah}:${verse.ref.ayah}',
                      'words': [
                        [1, 'ﭑ'],
                      ],
                    },
                ],
              }),
            ),
            200,
          );
        });
        final cache = memoryCache();
        final other = source == MushafSource.madinah
            ? MushafSource.tajweed
            : MushafSource.madinah;
        await cache.write('${other.folder}/p1.json', Uint8List(3));
        final files = MushafFiles(
          cache,
          QuranApi(client, 'https://example.test/quran', 'test'),
          client,
          delay: (_) async {},
          maxAttempts: 1,
        );
        addTearDown(files.dispose);
        for (var page = 1; page <= mushafPageCount; page++) {
          expect(await files.save(source, page), isTrue, reason: 'page $page');
        }
        expect(await files.savedPages(source), 604);
        expect(requested, hasLength(1208));
        expect(
          requested.where((u) => u.host == 'quran.abdulrahmanalsaeed.com'),
          isEmpty,
        );
        expect(await cache.count('${other.folder}/'), 1);
        expect(source.folder, source.name);
      },
    );
  }
}
