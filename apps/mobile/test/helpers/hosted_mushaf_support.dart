import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:crypto/crypto.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/content/managed_library.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/quran/data/hosted_mushaf.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_cache.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_cache_memory.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_source.dart';
import 'package:madar_al_huda/features/quran/data/quran_services.dart';

const _fixtures = 'test/fixtures/hosted_mushaf';

Uint8List hostedFixture(String name) =>
    File('$_fixtures/$name').readAsBytesSync();

/// The `library.quran` the dashboard published in the PHP test.
Map<String, Object?> hostedFeed({bool stopped = false}) => jsonDecode(
  utf8.decode(hostedFixture(stopped ? 'quran-stopped.json' : 'quran.json')),
) as Map<String, Object?>;

/// The synthetic edition the dashboard published in the PHP test.
HostedMushaf parseHosted() => parsePublishedMushafs(hostedFeed()).hosted.single;

/// A small SYNTHETIC edition for bookkeeping tests: [pages] pages, each
/// starting at its own verse of Al-Baqarah after the first. It says nothing
/// about a real Mushaf.
class SmallEdition {
  SmallEdition({
    this.key = 'small-print',
    this.version = 1,
    this.pages = 30,
    this.readerLevel = 2,
  }) {
    final font = hostedFixture('p1.ttf');
    final rows = <List<Object>>[];
    for (var page = 1; page <= pages; page++) {
      final verse = page == 1 ? '1:1' : '2:$page';
      final json = Uint8List.fromList(
        utf8.encode(
          jsonEncode({
            'protocol': 'page-glyph-v1',
            'edition': key,
            'page': page,
            'lines': [
              {
                'n': 1,
                't': 'text',
                'c': false,
                'w': [
                  [verse, 'ﭑ'],
                  [verse, 'ﭒ$version'],
                ],
              },
            ],
          }),
        ),
      );
      // Every page has its own font bytes (padding after the tables).
      final ttf = Uint8List.fromList([...font, version, page, 0, 0]);
      files['p$page.json'] = json;
      files['p$page.ttf'] = ttf;
      rows.add([
        sha256.convert(json).toString(),
        json.length,
        sha256.convert(ttf).toString(),
        ttf.length,
      ]);
    }
    files['manifest.json'] = Uint8List.fromList(
      utf8.encode(
        jsonEncode({
          'protocol': 'page-glyph-v1',
          'key': key,
          'version': version,
          'readerLevel': readerLevel,
          'pages': pages,
          'pageStarts': [
            for (var page = 1; page <= pages; page++)
              page == 1 ? '1:1' : '2:$page',
          ],
          'files': rows,
        }),
      ),
    );
  }

  final String key;
  final int version;
  final int pages;
  final int readerLevel;
  final Map<String, Uint8List> files = {};

  Map<String, Object?> row({bool available = true}) => {
    'key': key,
    'version': version,
    'manifest': sha256.convert(files['manifest.json']!).toString(),
    'available': available,
    'protocol': 'page-glyph-v1',
    'readerLevel': readerLevel,
    'name': {'ar': 'طبعة صغيرة', 'en': 'Small print'},
    'riwaya': 'hafs',
    'source': 'qul',
    'license': 'Synthetic',
    'attribution': {'ar': 'صناعي', 'en': 'Synthetic'},
    'pages': pages,
    'linesPerPage': 15,
    'bytes': files.values.fold<int>(0, (sum, bytes) => sum + bytes.length),
  };
}

/// The app's own server for added editions, with the failures it can have.
class HostedServer {
  HostedServer(Iterable<SmallEdition> editions)
    : editions = {for (final e in editions) '${e.key}/${e.version}': e};

  final Map<String, SmallEdition> editions;
  final requests = <Uri>[];
  bool offline = false;

  /// File name → what is wrong with it: `missing`, `changed` or `down`.
  final faults = <String, String>{};

  http.Client client() => MockClient((request) async {
    if (offline) throw http.ClientException('offline');
    requests.add(request.url);
    final q = request.url.queryParameters;
    final edition = editions['${q['key']}/${q['version']}'];
    final name = q['feed'] == 'quran-edition'
        ? 'manifest.json'
        : 'p${q['page']}.${q['kind'] == 'font' ? 'ttf' : 'json'}';
    final bytes = edition?.files[name];
    return switch (faults[name]) {
      _ when bytes == null => http.Response('{}', 404),
      'missing' => http.Response('{}', 404),
      'down' => http.Response('{}', 503),
      'changed' => http.Response.bytes(
        Uint8List.fromList(bytes)..[bytes.length - 1] ^= 1,
        200,
      ),
      _ => http.Response.bytes(bytes, 200),
    };
  });
}

/// The published library, changed by a test as the owner would.
class PublishedLibrary extends Notifier<Map<String, Object?>?> {
  PublishedLibrary(this.initial);
  final Map<String, Object?>? initial;
  @override
  Map<String, Object?>? build() => initial;
  void publish(Map<String, Object?>? value) => state = value;
}

typedef MushafBench = ({
  ProviderContainer container,
  NotifierProvider<PublishedLibrary, Map<String, Object?>?> library,
});

/// One start of the app: same [store] and [cache] means the same phone.
MushafBench mushafBench(
  HostedServer server, {
  required InMemoryKeyValueStore store,
  required MushafCache cache,
  Map<String, Object?>? quran,
  bool libraryRead = true,
}) {
  final library = NotifierProvider<PublishedLibrary, Map<String, Object?>?>(
    () => PublishedLibrary(
      libraryRead
          ? {
              'library': {'quran': quran},
            }
          : null,
    ),
  );
  final container = ProviderContainer(
    overrides: [
      keyValueStoreProvider.overrideWithValue(store),
      mushafCacheProvider.overrideWithValue(cache),
      managedLibraryProvider.overrideWith((ref) => ref.watch(library)),
      mushafFilesProvider.overrideWith((ref) {
        final client = server.client();
        final files = MushafFiles(
          ref.watch(mushafCacheProvider),
          QuranApi(client, 'https://example.test/quran', 'test'),
          client,
          delay: (_) async {},
          maxAttempts: 1,
        );
        ref.onDispose(files.dispose);
        return files;
      }),
    ],
  );
  return (container: container, library: library);
}

MemoryMushafCache memoryCache() => MemoryMushafCache();
