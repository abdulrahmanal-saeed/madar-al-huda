/// Providers for local tafsir: the published list, installed copies, the
/// reader engine, download progress and the reader's own preferences.
library;

import 'dart:async';
import 'dart:io';

import 'package:connectivity_plus/connectivity_plus.dart';
import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;
import 'package:path_provider/path_provider.dart';

import '../../../core/storage/storage_providers.dart';
import '../data/tafsir_downloader.dart';
import '../data/tafsir_repository.dart';
import '../data/tafsir_store.dart';
import '../domain/tafsir_models.dart';

/// Where the files live; null on the web, which has no local database.
final tafsirPathsProvider = FutureProvider<TafsirPaths?>((ref) async {
  if (kIsWeb) return null;
  final support = await getApplicationSupportDirectory();
  final paths = TafsirPaths(Directory('${support.path}/tafsir'));
  await paths.ensure();
  return paths;
});

final _tafsirClientProvider = Provider<http.Client>((ref) {
  final client = http.Client();
  ref.onDispose(client.close);
  return client;
});

final tafsirDownloaderProvider = FutureProvider<TafsirDownloader?>((ref) async {
  final paths = await ref.watch(tafsirPathsProvider.future);
  if (paths == null) return null;
  return TafsirDownloader(
    client: ref.watch(_tafsirClientProvider),
    paths: paths,
  );
});

/// Bumped whenever installed data changes, so readers refresh.
final tafsirContentVersionProvider = NotifierProvider<TafsirCounter, int>(
  TafsirCounter.new,
);

class TafsirCounter extends Notifier<int> {
  @override
  int build() => 0;

  void bump() => state++;
}

/// The published list. Falls back to the cached copy when the server cannot
/// be reached, so the download screen still lists what is installed.
final tafsirManifestProvider = FutureProvider.autoDispose<TafsirManifest>((
  ref,
) async {
  final downloader = await ref.watch(tafsirDownloaderProvider.future);
  if (downloader == null) {
    // The web build has no download store; it reads the same published
    // manifest so its online reader lists the books.
    return kIsWeb
        ? _webManifest(ref.watch(_tafsirClientProvider))
        : TafsirManifest.empty;
  }
  try {
    return await downloader.fetchManifest();
  } on Object {
    return downloader.cachedManifest();
  }
});

/// The published manifest, for the web reader that has no local store.
Future<TafsirManifest> _webManifest(http.Client client) async {
  try {
    final response = await client
        .get(
          Uri.https(
            'quran.abdulrahmanalsaeed.com',
            '/tafsir-data/manifest.json',
          ),
          headers: {'Accept': 'application/json'},
        )
        .timeout(const Duration(seconds: 20));
    if (response.statusCode != 200) return TafsirManifest.empty;
    return TafsirManifest.decode(response.bodyBytes);
  } on Object {
    return TafsirManifest.empty;
  }
}

final tafsirInstalledProvider =
    FutureProvider.autoDispose<List<InstalledTafsir>>((ref) async {
      ref.watch(tafsirContentVersionProvider);
      final paths = await ref.watch(tafsirPathsProvider.future);
      if (paths == null) return const [];
      final store = TafsirInstalledStore(paths);
      // Finish an interrupted install (unreferenced directories, an index row
      // whose database vanished) before listing what is readable.
      await store.recover();
      return store.list();
    });

/// The book the reader opens first: the saved choice, else the first book in
/// the interface language, else the first published book.
class TafsirPreference extends Notifier<String?> {
  static const key = 'tafsir.preferred.v1';

  @override
  String? build() {
    final store = ref.watch(keyValueStoreProvider);
    final saved = store.getString(key);
    if (saved != null && saved.isNotEmpty) return saved;
    return null;
  }

  Future<void> select(String? bookId) async {
    final store = ref.read(keyValueStoreProvider);
    if (bookId == null) {
      await store.remove(key);
      state = null;
      return;
    }
    await store.setString(key, bookId);
    state = bookId;
  }

  /// The id to open for [languageCode]: the saved one when it exists,
  /// otherwise the first book in that language, otherwise the first book.
  String? resolve(TafsirManifest manifest, String languageCode) {
    final saved = state;
    final books = manifest.ordered;
    if (saved != null && books.any((book) => book.id == saved)) return saved;
    final preferredLanguage = languageCode == 'en' ? 'en' : 'ar';
    for (final book in books) {
      if (book.language == preferredLanguage) return book.id;
    }
    return books.isEmpty ? null : books.first.id;
  }
}

final tafsirPreferredProvider = NotifierProvider<TafsirPreference, String?>(
  TafsirPreference.new,
);

final tafsirLocalEngineProvider = FutureProvider<LocalTafsirEngine?>((
  ref,
) async {
  // A new installed version, a removal or a rollback recreates the engine, so
  // no database handle or cached verse survives a data change.
  ref.watch(tafsirContentVersionProvider);
  final paths = await ref.watch(tafsirPathsProvider.future);
  if (paths == null) return null;
  final engine = LocalTafsirEngine(paths);
  ref.onDispose(() => unawaited(engine.close()));
  return engine;
});

final tafsirEngineProvider = FutureProvider<TafsirEngine>((ref) async {
  final local = await ref.watch(tafsirLocalEngineProvider.future);
  return TafsirRepository(
    local: local,
    // Only the web build reads online; the phone passes no remote engine.
    remote: kIsWeb
        ? RemoteTafsirEngine(client: ref.watch(_tafsirClientProvider))
        : null,
  );
});

/// One verse's passage. `null` means the book has no text for it.
final tafsirEntryProvider = FutureProvider.autoDispose
    .family<TafsirEntry?, ({String book, String ayah})>((ref, query) async {
      ref.watch(tafsirContentVersionProvider);
      final parsed = TafsirAyah.tryParse(query.ayah);
      if (parsed == null) return null;
      final engine = await ref.watch(tafsirEngineProvider.future);
      return engine.entry(query.book, parsed);
    });

final tafsirSearchProvider = FutureProvider.autoDispose
    .family<TafsirSearchPage, ({String book, String term})>((ref, query) async {
      ref.watch(tafsirContentVersionProvider);
      final term = query.term.trim();
      if (term.length < 2) return TafsirSearchPage.empty;
      final engine = await ref.watch(tafsirEngineProvider.future);
      return engine.search(query.book, term);
    });

typedef TafsirDownloadStatus = ({
  int received,
  int total,
  Object? error,
  bool paused,
});

class TafsirDownloads extends Notifier<Map<String, TafsirDownloadStatus>> {
  static const excludedKey = 'tafsir.autoDownloadExcluded.v1';

  final _running = <String, _DownloadHandle>{};
  final _paused = <String>{};

  @override
  Map<String, TafsirDownloadStatus> build() => const {};

  void _set(String id, TafsirDownloadStatus? status) {
    if (!ref.mounted) return;
    final next = {...state};
    status == null ? next.remove(id) : next[id] = status;
    state = next;
  }

  void _refresh() => ref.read(tafsirContentVersionProvider.notifier).bump();

  Set<String> get _excluded => {
    ...(ref.read(keyValueStoreProvider).getString(excludedKey) ?? '').split(
      ',',
    ),
  }..remove('');

  Future<void> _setExcluded(String id, {required bool exclude}) async {
    final ids = _excluded;
    final changed = exclude ? ids.add(id) : ids.remove(id);
    if (changed) {
      await ref
          .read(keyValueStoreProvider)
          .setString(excludedKey, ids.join(','));
    }
  }

  /// Downloads every published book that is missing or outdated, one at a
  /// time, until [stop] completes (Wi-Fi lost, app backgrounded). A book the
  /// user removed stays off the device until they install it again.
  Future<void> syncAvailable(Completer<void> stop) async {
    if (kIsWeb) return;
    final downloader = await ref.read(tafsirDownloaderProvider.future);
    if (downloader == null || stop.isCompleted) return;
    TafsirManifest manifest;
    try {
      manifest = await downloader.fetchManifest(abortTrigger: stop.future);
    } on Object {
      manifest = await downloader.cachedManifest();
    }
    if (stop.isCompleted) return;
    final installed = {
      for (final entry in await TafsirInstalledStore(downloader.paths).list())
        entry.id: entry,
    };
    final excluded = _excluded;
    for (final book in manifest.ordered) {
      if (stop.isCompleted) return;
      if (excluded.contains(book.id)) continue;
      if (!tafsirNeedsUpdate(installed[book.id], book)) continue;
      // Bridge the shared stop signal to this book's own abort handle, so
      // losing Wi-Fi cancels the request instead of finishing on cellular.
      unawaited(stop.future.then((_) => pause(book.id)));
      await _run(book, manual: false);
    }
  }

  Future<void> install(TafsirBook book) => _run(book, manual: true);

  Future<void> _run(TafsirBook book, {required bool manual}) async {
    if (_running.containsKey(book.id)) return;
    final handle = _DownloadHandle();
    _running[book.id] = handle;
    _paused.remove(book.id);
    _set(book.id, (received: 0, total: book.bytes, error: null, paused: false));
    try {
      final downloader = await ref.read(tafsirDownloaderProvider.future);
      if (downloader == null) {
        throw const TafsirException(
          'no device storage',
          problem: TafsirProblem.unsupported,
        );
      }
      if (await _wifiBlocked()) {
        throw const TafsirException(
          'waiting for Wi-Fi',
          problem: TafsirProblem.network,
        );
      }
      // The old database handle must be closed before the installer moves the
      // folder, otherwise the rename fails and a stale handle keeps serving
      // the previous text.
      final engine = await ref.read(tafsirLocalEngineProvider.future);
      await engine?.invalidate(book.id);
      await downloader.install(
        book,
        onProgress: (received, total) => _set(book.id, (
          received: received,
          total: total,
          error: null,
          paused: false,
        )),
        abortTrigger: handle.abort.future,
      );
      if (!ref.mounted) return;
      if (manual) await _setExcluded(book.id, exclude: false);
      _refresh();
      _set(book.id, null);
    } on http.RequestAbortedException {
      final previous = state[book.id];
      if (_paused.contains(book.id) && previous != null) {
        _set(book.id, (
          received: previous.received,
          total: previous.total,
          error: null,
          paused: true,
        ));
      } else {
        _set(book.id, null);
      }
    } on Object catch (error) {
      _set(book.id, (
        received: state[book.id]?.received ?? 0,
        total: book.bytes,
        error: error,
        paused: false,
      ));
    } finally {
      _running.remove(book.id);
      _paused.remove(book.id);
    }
  }

  /// Stops a download but keeps the partial file, so Resume continues it.
  void pause(String id) {
    final handle = _running[id];
    if (handle == null) return;
    _paused.add(id);
    handle.abort.complete();
  }

  Future<void> cancel(String id) async {
    _paused.remove(id);
    _running[id]?.abort.complete();
    final downloader = await ref.read(tafsirDownloaderProvider.future);
    if (downloader != null && await downloader.paths.downloads.exists()) {
      await for (final file in downloader.paths.downloads.list()) {
        if (file is File && file.uri.pathSegments.last.startsWith('$id-')) {
          await file.delete();
        }
      }
    }
    _set(id, null);
  }

  Future<void> remove(String id) async {
    // A deliberate removal must survive the next automatic sync: keep the id
    // excluded until the user installs the book again.
    await _setExcluded(id, exclude: true);
    final engine = await ref.read(tafsirLocalEngineProvider.future);
    await engine?.invalidate(id);
    final downloader = await ref.read(tafsirDownloaderProvider.future);
    await downloader?.remove(id);
    _refresh();
  }

  Future<bool> _wifiBlocked() async {
    if (!ref.read(tafsirWifiOnlyProvider)) return false;
    try {
      final result = await Connectivity().checkConnectivity();
      if (result.isEmpty) return false;
      return !result.any(
        (item) =>
            item == ConnectivityResult.wifi ||
            item == ConnectivityResult.ethernet,
      );
    } on Object {
      return false;
    }
  }
}

final tafsirDownloadsProvider =
    NotifierProvider<TafsirDownloads, Map<String, TafsirDownloadStatus>>(
      TafsirDownloads.new,
    );

class _DownloadHandle {
  final abort = Completer<void>();
}

/// Download only over Wi-Fi, on by default for multi-megabyte databases.
class TafsirWifiOnly extends Notifier<bool> {
  static const key = 'tafsir.wifiOnly.v1';

  @override
  bool build() => ref.watch(keyValueStoreProvider).getBool(key) ?? true;

  Future<void> set(bool value) async {
    await ref.read(keyValueStoreProvider).setBool(key, value: value);
    state = value;
  }
}

final tafsirWifiOnlyProvider = NotifierProvider<TafsirWifiOnly, bool>(
  TafsirWifiOnly.new,
);

/// The tafsir reading text size, 0.8 – 1.8 times the base.
class TafsirTextScale extends Notifier<double> {
  static const key = 'tafsir.textScale.v1';
  static const min = 0.8;
  static const max = 1.8;

  @override
  double build() {
    final saved = double.tryParse(
      ref.watch(keyValueStoreProvider).getString(key) ?? '',
    );
    return saved == null ? 1 : saved.clamp(min, max);
  }

  Future<void> set(double value) async {
    final next = value.clamp(min, max);
    state = next;
    await ref
        .read(keyValueStoreProvider)
        .setString(key, next.toStringAsFixed(2));
  }
}

final tafsirTextScaleProvider = NotifierProvider<TafsirTextScale, double>(
  TafsirTextScale.new,
);

/// The last verse read in tafsir, per the interface, for «continue reading».
class TafsirLastRead extends Notifier<({String book, String ayah})?> {
  static const key = 'tafsir.lastRead.v1';

  @override
  ({String book, String ayah})? build() {
    final raw = ref.watch(keyValueStoreProvider).getString(key);
    if (raw == null) return null;
    final parts = raw.split('|');
    if (parts.length != 2 || TafsirAyah.tryParse(parts[1]) == null) return null;
    return (book: parts[0], ayah: parts[1]);
  }

  Future<void> remember(String book, String ayah) async {
    if (TafsirAyah.tryParse(ayah) == null) return;
    await ref.read(keyValueStoreProvider).setString(key, '$book|$ayah');
    state = (book: book, ayah: ayah);
  }
}

final tafsirLastReadProvider =
    NotifierProvider<TafsirLastRead, ({String book, String ayah})?>(
      TafsirLastRead.new,
    );

/// One book's metadata, from the manifest, keyed by id.
final tafsirBookProvider = Provider.family<TafsirBook?, String>((ref, id) {
  final manifest = ref.watch(tafsirManifestProvider).asData?.value;
  return manifest?.book(id);
});
