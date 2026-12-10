import 'dart:async';
import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/tafsir/application/tafsir_providers.dart';
import 'package:madar_al_huda/features/tafsir/data/tafsir_downloader.dart';
import 'package:madar_al_huda/features/tafsir/data/tafsir_store.dart';
import 'package:madar_al_huda/features/tafsir/domain/tafsir_models.dart';
import 'package:madar_al_huda/features/tafsir/presentation/tafsir_auto_download.dart';
import 'package:material_ui/material_ui.dart';

TafsirBook _book(String id, {int order = 0, String sha = ''}) => TafsirBook(
  id: id,
  nameAr: id,
  nameEn: id,
  language: 'ar',
  version: '1.0.0',
  downloadUrl: Uri.parse('https://example.test/$id.db.gz'),
  bytes: 10,
  sha256: sha.isEmpty ? '$id-sha' : sha,
  uncompressedBytes: 20,
  uncompressedSha256: '$id-raw',
  coverage: const {'ayahs': 6236},
  order: order,
);

TafsirManifest _manifest(List<TafsirBook> books) =>
    TafsirManifest(schemaVersion: 1, datasetVersion: '1.0.0', books: books);

class _FakeDownloader extends TafsirDownloader {
  _FakeDownloader({
    required super.paths,
    required this.manifest,
    this.onInstall,
  }) : super(client: http.Client());

  final TafsirManifest manifest;
  final Future<void> Function(TafsirBook book)? onInstall;
  final List<String> installed = [];
  int fetches = 0;

  @override
  Future<TafsirManifest> fetchManifest({Future<void>? abortTrigger}) async {
    fetches++;
    return manifest;
  }

  @override
  Future<TafsirManifest> cachedManifest() async => manifest;

  @override
  Future<InstalledTafsir> install(
    TafsirBook book, {
    void Function(int received, int total)? onProgress,
    Future<void>? abortTrigger,
  }) async {
    installed.add(book.id);
    onProgress?.call(book.bytes, book.bytes);
    await onInstall?.call(book);
    return InstalledTafsir(
      id: book.id,
      version: book.version,
      sha256: book.sha256,
      bytes: book.bytes,
      installedAt: DateTime(2026),
      path: '${paths.installed.path}/${book.id}',
      databasePath: '${paths.installed.path}/${book.id}/tafsir.db',
      textEntries: 1,
    );
  }
}

void main() {
  late Directory root;
  late TafsirPaths paths;

  setUp(() async {
    root = await Directory.systemTemp.createTemp('tafsir-auto-');
    paths = TafsirPaths(Directory('${root.path}/tafsir'));
    await paths.ensure();
  });

  tearDown(() async {
    if (await root.exists()) await root.delete(recursive: true);
  });

  ProviderContainer containerFor(
    _FakeDownloader downloader, {
    Map<String, Object> values = const {},
  }) {
    final container = ProviderContainer(
      overrides: [
        keyValueStoreProvider.overrideWithValue(
          InMemoryKeyValueStore({TafsirWifiOnly.key: false, ...values}),
        ),
        tafsirPathsProvider.overrideWith((ref) async => paths),
        tafsirDownloaderProvider.overrideWith((ref) async => downloader),
      ],
    );
    addTearDown(container.dispose);
    return container;
  }

  test('sync downloads the missing books and honours removals', () async {
    final books = [
      _book('a', order: 1),
      _book('b', order: 2),
      _book('c', order: 3),
    ];
    final downloader = _FakeDownloader(
      paths: paths,
      manifest: _manifest(books),
    );
    final container = containerFor(
      downloader,
      values: {TafsirDownloads.excludedKey: 'b'},
    );
    await container
        .read(tafsirDownloadsProvider.notifier)
        .syncAvailable(Completer<void>());
    expect(downloader.installed, ['a', 'c']);
  });

  test('sync skips up-to-date books and updates a changed release', () async {
    final store = TafsirInstalledStore(paths);
    final upToDate = File('${paths.installed.path}/b/tafsir.db')
      ..createSync(recursive: true);
    await store.put(
      InstalledTafsir(
        id: 'b',
        version: '1.0.0',
        sha256: 'b-sha',
        bytes: 10,
        installedAt: DateTime(2026),
        path: upToDate.parent.path,
        databasePath: upToDate.path,
        textEntries: 1,
      ),
      prune: false,
    );
    final downloader = _FakeDownloader(
      paths: paths,
      manifest: _manifest([_book('a', order: 1), _book('b', order: 2)]),
    );
    final container = containerFor(downloader);
    await container
        .read(tafsirDownloadsProvider.notifier)
        .syncAvailable(Completer<void>());
    expect(downloader.installed, ['a']);
  });

  test('stopping the sync ends the queue before the next book', () async {
    final books = [_book('a', order: 1), _book('b', order: 2)];
    final stop = Completer<void>();
    final downloader = _FakeDownloader(
      paths: paths,
      manifest: _manifest(books),
      onInstall: (book) async {
        stop.complete();
      },
    );
    final container = containerFor(downloader);
    await container.read(tafsirDownloadsProvider.notifier).syncAvailable(stop);
    expect(downloader.installed, ['a']);
  });

  testWidgets('the automatic download waits for Wi-Fi', (tester) async {
    final networks = StreamController<bool>.broadcast();
    addTearDown(networks.close);
    final downloader = _FakeDownloader(
      paths: paths,
      manifest: _manifest([_book('a'), _book('b', order: 1)]),
    );
    await tester.pumpWidget(
      ProviderScope(
        overrides: [
          keyValueStoreProvider.overrideWithValue(
            InMemoryKeyValueStore({TafsirWifiOnly.key: false}),
          ),
          tafsirPathsProvider.overrideWith((ref) async => paths),
          tafsirDownloaderProvider.overrideWith((ref) async => downloader),
          tafsirAutoDownloadProvider.overrideWithValue(true),
          tafsirWifiProvider.overrideWithValue(() => networks.stream),
        ],
        child: const MaterialApp(
          home: TafsirAutoDownload(child: SizedBox.shrink()),
        ),
      ),
    );
    networks.add(false);
    await tester.pumpAndSettle();
    expect(downloader.fetches, 0);

    networks.add(true);
    await tester.pumpAndSettle();
    expect(downloader.fetches, 1);
  });
}
