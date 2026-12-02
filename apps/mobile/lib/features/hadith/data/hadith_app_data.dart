/// Providers the hadith screens read: installed books, one record, the
/// user's progress, search, downloads and the reading text size.
library;

import 'dart:async';

import 'package:flutter/widgets.dart' show AppLifecycleListener, BuildContext;

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' show RequestAbortedException;

import '../../../core/connectivity/offline_banner.dart';
import '../../../core/storage/storage_providers.dart';
import '../domain/hadith_day.dart';
import '../domain/hadith_records.dart';
import 'hadith_entry_list.dart';
import 'hadith_repository.dart';
import 'local/hadith_content_store.dart';
import 'local/hadith_user_store.dart';
import 'online/hadith_online_source.dart';
import 'packages/hadith_package.dart';
import 'packages/hadith_package_manager.dart'
    show HadithWithdrawnBook, compareHadithVersions;

// ---------------------------------------------------------------- content

/// Bumped when a book is installed, updated or removed, so everything read
/// from installed content refreshes.
final hadithContentVersionProvider = NotifierProvider<_Counter, int>(
  _Counter.new,
);

final hadithBooksProvider = FutureProvider.autoDispose<List<HadithBookInfo>>((
  ref,
) async {
  ref.watch(hadithContentVersionProvider);
  return (await ref.watch(hadithRepositoryProvider.future)).books();
});

/// One row of the Books tab: a published book, whether it can be read
/// online, and what is installed on this device.
final class HadithLibraryBook {
  const HadithLibraryBook({
    required this.id,
    required this.info,
    this.installed,
  });

  final String id;

  /// What the tab shows: the published figures when the server answered,
  /// the installed ones when it did not.
  final HadithBookInfo info;
  final HadithBookInfo? installed;

  bool get isInstalled => installed != null;
}

/// The Books tab's data. [onlineAvailable] is false when the server could
/// not be reached: then only installed books are listed, still readable.
final class HadithLibrary {
  const HadithLibrary({required this.books, required this.onlineAvailable});
  final List<HadithLibraryBook> books;
  final bool onlineAvailable;
}

/// Every eligible book: published books from the server (published hadiths
/// only) together with the installed ones.
final hadithLibraryProvider = FutureProvider.autoDispose<HadithLibrary>((
  ref,
) async {
  ref.watch(hadithContentVersionProvider);
  // Ask the server what is still allowed first: a withdrawn book is removed
  // before the list is built. Offline this simply fails and the installed
  // books are listed as they are.
  try {
    await ref.watch(hadithManifestProvider.future);
  } on Object {
    // Offline: nothing can be withdrawn or updated now.
  }
  final repository = await ref.watch(hadithRepositoryProvider.future);
  final installed = {for (final b in await repository.books()) b.id: b};
  final source = ref.watch(hadithOnlineSourceProvider);
  var onlineAvailable = false;
  final online = <String, HadithOnlineBook>{};
  if (source != null) {
    try {
      for (final b in await source.books()) {
        online[b.info.id] = b;
      }
      onlineAvailable = true;
    } on Object {
      // Offline: the installed books are still listed and readable.
    }
  }
  final books =
      [
        for (final id in {...online.keys, ...installed.keys})
          HadithLibraryBook(
            id: id,
            info: online[id]?.info ?? installed[id]!,
            installed: installed[id],
          ),
      ]..sort((a, b) {
        final order = a.info.sortOrder.compareTo(b.info.sortOrder);
        return order != 0 ? order : a.info.title.ar.compareTo(b.info.title.ar);
      });
  return HadithLibrary(books: books, onlineAvailable: onlineAvailable);
});

final hadithBookProvider = FutureProvider.autoDispose
    .family<HadithBookInfo?, String>((ref, id) async {
      ref.watch(hadithContentVersionProvider);
      return (await ref.watch(hadithRepositoryProvider.future)).book(id);
    });

final hadithChaptersProvider = FutureProvider.autoDispose
    .family<List<HadithChapterInfo>, String>((ref, bookId) async {
      ref.watch(hadithContentVersionProvider);
      return (await ref.watch(hadithRepositoryProvider.future))
          .chapters(bookId);
    });

/// A book's (or chapter's) hadiths, paged: the total up front, entries read
/// 100 at a time as the list scrolls. There is no ceiling on the size.
final hadithEntryListProvider = FutureProvider.autoDispose
    .family<HadithEntryList, ({String bookId, String? chapterId})>((
      ref,
      query,
    ) async {
      ref.watch(hadithContentVersionProvider);
      final repository = await ref.watch(hadithRepositoryProvider.future);
      final total = await repository.entryCount(
        query.bookId,
        chapterId: query.chapterId,
      );
      return HadithEntryList(
        total: total,
        fetch: (offset, limit) => repository.entries(
          query.bookId,
          chapterId: query.chapterId,
          offset: offset,
          limit: limit,
        ),
      );
    });

final hadithRecordProvider = FutureProvider.autoDispose
    .family<HadithRecord?, String>((ref, stableId) async {
      ref.watch(hadithContentVersionProvider);
      return (await ref.watch(hadithRepositoryProvider.future))
          .hadith(stableId);
    });

final hadithRelatedProvider = FutureProvider.autoDispose
    .family<List<({String stableId, LocalizedText title})>, String>(
      (ref, stableId) async =>
          (await ref.watch(hadithRepositoryProvider.future)).related(stableId),
    );

// --------------------------------------------------------------- progress

/// The user's hadith data; null when there is no device database (web).
final hadithProgressStoreProvider = FutureProvider<HadithProgressStore?>(
  (ref) async => (await ref.watch(hadithLocalProvider.future))?.user,
);

/// Bumped after every change so progress readers refresh.
final hadithProgressVersionProvider = NotifierProvider<_Counter, int>(
  _Counter.new,
);

class _Counter extends Notifier<int> {
  @override
  int build() => 0;
  void bump() => state++;
}

final hadithProgressProvider = FutureProvider.autoDispose
    .family<HadithProgress, String>((ref, stableId) async {
      ref.watch(hadithProgressVersionProvider);
      final store = await ref.watch(hadithProgressStoreProvider.future);
      return await store?.progress(stableId) ??
          HadithProgress(stableId: stableId);
    });

final hadithBookProgressProvider = FutureProvider.autoDispose
    .family<({int read, int total}), String>((ref, bookId) async {
      ref.watch(hadithProgressVersionProvider);
      final repository = await ref.watch(hadithRepositoryProvider.future);
      // A book read online has no list of ids on the device yet; its bar
      // appears once it is installed (progress is kept by stable id).
      if (!await repository.isInstalled(bookId)) return (read: 0, total: 0);
      final ids = await repository.bookHadithIds(bookId);
      final store = await ref.watch(hadithProgressStoreProvider.future);
      return (read: await store?.readCount(ids) ?? 0, total: ids.length);
    });

/// Where the book was left, for «continue reading».
final hadithBookPositionProvider = FutureProvider.autoDispose
    .family<HadithReadingPosition?, String>((ref, bookId) async {
      ref.watch(hadithProgressVersionProvider);
      return (await ref.watch(hadithProgressStoreProvider.future))
          ?.readingPosition(bookId);
    });

final hadithLatestPositionProvider =
    FutureProvider.autoDispose<HadithReadingPosition?>((ref) async {
      ref.watch(hadithProgressVersionProvider);
      return (await ref.watch(hadithProgressStoreProvider.future))
          ?.latestReadingPosition();
    });

/// Favorites kept only in the device database (records without a HadeethEnc
/// id). HadeethEnc favorites stay in `hadith.favorites.v1`.
final hadithLocalFavoritesProvider =
    FutureProvider.autoDispose<List<HadithProgress>>((ref) async {
      ref.watch(hadithProgressVersionProvider);
      final store = await ref.watch(hadithProgressStoreProvider.future);
      return [
        for (final item in await store?.favorites() ?? const <HadithProgress>[])
          if (!item.stableId.startsWith('hadeethenc:')) item,
      ];
    });

// ----------------------------------------------------------------- search

typedef HadithSearchRequest = ({
  String text,
  String? bookId,
  String? tone,
  bool favoritesOnly,
  bool narratorOnly,
  int limit,
});

final hadithSearchProvider = FutureProvider.autoDispose
    .family<HadithSearchPage, HadithSearchRequest>((ref, request) async {
      ref.watch(hadithContentVersionProvider);
      final repository = await ref.watch(hadithRepositoryProvider.future);
      if (!request.favoritesOnly) {
        return repository.search(
          HadithQuery(
            request.text,
            bookId: request.bookId,
            gradeTone: request.tone,
            narratorOnly: request.narratorOnly,
            limit: request.limit,
          ),
        );
      }
      // Favorites are filtered after ranking, over the whole ranked window.
      final store = await ref.watch(hadithProgressStoreProvider.future);
      final favorites = {
        for (final f in await store?.favorites() ?? const <HadithProgress>[])
          f.stableId,
      };
      final all = await repository.search(
        HadithQuery(
          request.text,
          bookId: request.bookId,
          gradeTone: request.tone,
          narratorOnly: request.narratorOnly,
          limit: HadithContentStore.searchWindow,
        ),
      );
      final hits = [
        for (final hit in all.hits)
          if (favorites.contains(hit.stableId)) hit,
      ];
      return HadithSearchPage(
        hits: hits.take(request.limit).toList(),
        total: hits.length,
        offset: 0,
      );
    });

// -------------------------------------------------------------- downloads

/// Package listing, install and removal, apart from the screens so tests
/// can supply their own.
abstract interface class HadithPackages {
  Future<HadithManifest> manifest({Future<void>? abortTrigger});
  Future<List<InstalledHadithPackage>> installed();
  Future<void> install(
    HadithManifestEntry entry,
    HadithManifest manifest, {
    void Function(int received, int total)? onProgress,
    Future<void>? abortTrigger,
  });
  Future<void> remove(String packageId);

  /// Removes installed package versions the server withdrew.
  Future<List<HadithWithdrawnBook>> applyWithdrawals(HadithManifest manifest);
}

final class DeviceHadithPackages implements HadithPackages {
  const DeviceHadithPackages(this._local);
  final HadithLocal _local;

  @override
  Future<HadithManifest> manifest({Future<void>? abortTrigger}) =>
      _local.packages.fetchManifest(abortTrigger: abortTrigger);

  @override
  Future<List<InstalledHadithPackage>> installed() =>
      _local.content.installedPackages();

  @override
  Future<void> install(
    HadithManifestEntry entry,
    HadithManifest manifest, {
    void Function(int received, int total)? onProgress,
    Future<void>? abortTrigger,
  }) => _local.packages.update(
    entry,
    manifest: manifest,
    onProgress: onProgress,
    abortTrigger: abortTrigger,
  );

  @override
  Future<void> remove(String packageId) => _local.packages.remove(packageId);

  @override
  Future<List<HadithWithdrawnBook>> applyWithdrawals(HadithManifest manifest) =>
      _local.packages.applyWithdrawals(manifest);
}

/// Null without a device database.
final hadithPackagesProvider = FutureProvider<HadithPackages?>((ref) async {
  final local = await ref.watch(hadithLocalProvider.future);
  return local == null ? null : DeviceHadithPackages(local);
});

final hadithInstalledPackagesProvider =
    FutureProvider.autoDispose<List<InstalledHadithPackage>>((ref) async {
      ref.watch(hadithContentVersionProvider);
      return await (await ref.watch(hadithPackagesProvider.future))
              ?.installed() ??
          [];
    });

/// The server's list. Throws when it cannot be reached.
final hadithManifestProvider = FutureProvider.autoDispose<HadithManifest>((
  ref,
) async {
  final packages = await ref.watch(hadithPackagesProvider.future);
  return _loadHadithManifest(ref, packages);
});

Future<HadithManifest> _loadHadithManifest(
  Ref ref,
  HadithPackages? packages, {
  Future<void>? abortTrigger,
}) async {
  if (packages == null) return HadithManifest.empty;
  final manifest = await packages.manifest(abortTrigger: abortTrigger);
  // Content the publisher withdrew is removed from this device (see
  // HadithPackageManager.applyWithdrawals); the reader is told once.
  final removed = await packages.applyWithdrawals(manifest);
  if (removed.isNotEmpty) {
    unawaited(
      Future.microtask(() {
        if (!ref.mounted) return;
        ref.read(hadithContentVersionProvider.notifier).bump();
        ref.read(hadithWithdrawalNoticeProvider.notifier).add(removed);
      }),
    );
  }
  return manifest;
}

/// Latest package for each book, with a delta only when its base is installed.
Map<String, HadithManifestEntry> hadithDownloadChoices(
  HadithManifest? manifest,
  Map<String, InstalledHadithPackage> installed,
) {
  final listed = <String, HadithManifestEntry>{};
  for (final entry in manifest?.packages ?? const <HadithManifestEntry>[]) {
    if (entry.isDelta && installed[entry.id]?.version != entry.baseVersion) {
      continue;
    }
    final previous = listed[entry.id];
    if (previous == null ||
        compareHadithVersions(previous.version, entry.version) < 0 ||
        (previous.version == entry.version && entry.isDelta)) {
      listed[entry.id] = entry;
    }
  }
  return listed;
}

/// Titles of books removed because the publisher withdrew them, until the
/// reader dismisses the notice.
class HadithWithdrawalNotice extends Notifier<List<HadithWithdrawnBook>> {
  @override
  List<HadithWithdrawnBook> build() => const [];

  void add(List<HadithWithdrawnBook> books) => state = [...state, ...books];
  void dismiss() => state = const [];
}

final hadithWithdrawalNoticeProvider =
    NotifierProvider<HadithWithdrawalNotice, List<HadithWithdrawnBook>>(
      HadithWithdrawalNotice.new,
    );

typedef HadithDownloadStatus = ({int received, int total, Object? error});

class HadithDownloads extends Notifier<Map<String, HadithDownloadStatus>> {
  static const excludedKey = 'hadith.autoDownloadExcluded.v1';
  final _installations = <String, Future<void>>{};
  final _removing = <String>{};

  @override
  Map<String, HadithDownloadStatus> build() => const {};

  void _set(String id, HadithDownloadStatus? status) {
    if (!ref.mounted) return;
    final next = {...state};
    status == null ? next.remove(id) : next[id] = status;
    state = next;
  }

  void _refresh() => ref.read(hadithContentVersionProvider.notifier).bump();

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

  /// Prepare missing books and updates. An explicitly removed book stays off
  /// the device until it is installed again from the Download Center.
  Future<void> syncAvailable(Completer<void> stop) async {
    final packages = await ref.read(hadithPackagesProvider.future);
    if (packages == null || stop.isCompleted) return;
    final manifest = await _loadHadithManifest(
      ref,
      packages,
      abortTrigger: stop.future,
    );
    if (stop.isCompleted) return;
    final installed = {for (final p in await packages.installed()) p.id: p};
    for (final entry in hadithDownloadChoices(manifest, installed).values) {
      if (stop.isCompleted) return;
      final current = installed[entry.id];
      if (!_excluded.contains(entry.id) &&
          entry.minSchema <= hadithPackageSchemaVersion &&
          (current == null ||
              compareHadithVersions(current.version, entry.version) < 0)) {
        await install(entry, manifest, abortTrigger: stop.future);
      }
    }
  }

  Future<void> install(
    HadithManifestEntry entry,
    HadithManifest manifest, {
    Future<void>? abortTrigger,
  }) async {
    if (_removing.contains(entry.id) || _installations.containsKey(entry.id)) {
      return;
    }
    final work = _install(entry, manifest, abortTrigger);
    _installations[entry.id] = work;
    try {
      await work;
    } finally {
      unawaited(_installations.remove(entry.id));
    }
  }

  Future<void> _install(
    HadithManifestEntry entry,
    HadithManifest manifest,
    Future<void>? abortTrigger,
  ) async {
    _set(entry.id, (received: 0, total: entry.bytes, error: null));
    try {
      final packages = await ref.read(hadithPackagesProvider.future);
      if (packages == null) throw StateError('No device database');
      await packages.install(
        entry,
        manifest,
        onProgress: (received, total) =>
            _set(entry.id, (received: received, total: total, error: null)),
        abortTrigger: abortTrigger,
      );
      if (!ref.mounted) return;
      _refresh();
      if (abortTrigger == null) await _setExcluded(entry.id, exclude: false);
      _set(entry.id, null);
    } on RequestAbortedException {
      _set(entry.id, null);
    } on Object catch (error) {
      _set(entry.id, (received: 0, total: entry.bytes, error: error));
    }
  }

  Future<void> remove(String packageId) async {
    if (!_removing.add(packageId)) return;
    try {
      await _installations[packageId];
      final packages = await ref.read(hadithPackagesProvider.future);
      await _setExcluded(packageId, exclude: true);
      await packages?.remove(packageId);
      _refresh();
    } finally {
      _removing.remove(packageId);
    }
  }
}

final hadithDownloadsProvider =
    NotifierProvider<HadithDownloads, Map<String, HadithDownloadStatus>>(
      HadithDownloads.new,
    );

// ---------------------------------------------------------- library preferences

final hadithGridProvider = NotifierProvider<HadithGridPreference, bool>(
  HadithGridPreference.new,
);

class HadithGridPreference extends Notifier<bool> {
  static const key = 'hadith.grid.v1';

  @override
  bool build() => ref.watch(keyValueStoreProvider).getBool(key) ?? false;

  Future<void> set(bool grid) async {
    await ref.read(keyValueStoreProvider).setBool(key, value: grid);
    state = grid;
  }
}

final hadithGoalProvider = NotifierProvider<HadithGoalPreference, int>(
  HadithGoalPreference.new,
);

class HadithGoalPreference extends Notifier<int> {
  static const key = 'hadith.dailyGoal.v1';
  static const options = [1, 3, 5, 10, 20, 30];

  @override
  int build() {
    final saved = int.tryParse(
      ref.watch(keyValueStoreProvider).getString(key) ?? '',
    );
    return options.contains(saved) ? saved! : 5;
  }

  Future<void> set(int goal) async {
    if (!options.contains(goal)) return;
    await ref.read(keyValueStoreProvider).setString(key, '$goal');
    state = goal;
  }
}

/// Counts first-read completions today, capped at the chosen target.
final hadithDailyGoalCountProvider = FutureProvider.autoDispose<int>((
  ref,
) async {
  ref.watch(hadithProgressVersionProvider);
  final today = ref.watch(hadithTodayProvider);
  final goal = ref.watch(hadithGoalProvider);
  final store = await ref.watch(hadithProgressStoreProvider.future);
  if (store == null) return 0;
  final recent = await store.readList(limit: goal);
  return recent
      .where((p) {
        final at = p.lastReadAt?.toLocal();
        return at != null &&
            at.year == today.year &&
            at.month == today.month &&
            at.day == today.day;
      })
      .length
      .clamp(0, goal);
});

// ------------------------------------------------------------- text size

/// The reading text size, 0.8 – 1.8 times the default.
class HadithTextScale extends Notifier<double> {
  static const key = 'hadith.textScale.v1';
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

final hadithTextScaleProvider = NotifierProvider<HadithTextScale, double>(
  HadithTextScale.new,
);

// ------------------------------------------------------------------ learning

/// The card and reminder use the same pool: the published catalogue when
/// reachable, or the books on the device when offline.
final hadithDayCandidatesProvider = FutureProvider.autoDispose<List<String>>((
  ref,
) async {
  ref.watch(hadithContentVersionProvider);
  ref.watch(hadithTodayProvider);
  final offline = ref.watch(
    offlineProvider.select((state) => state.asData?.value ?? false),
  );
  final online = ref.watch(hadithOnlineSourceProvider);
  if (online != null && !offline) {
    try {
      final ids = await online.dailyIds();
      if (ref.mounted) ref.keepAlive();
      return ids;
    } on Object {
      // Installed books still work if the feed is unavailable.
    }
  }
  if (!ref.mounted) return const [];
  final repository = await ref.watch(hadithRepositoryProvider.future);
  final ids = <String>{};
  for (final book in await repository.books()) {
    ids.addAll(await repository.bookHadithIds(book.id));
  }
  return ids.toList()..sort();
});

/// The clock the learning features use. Tests replace it.
final hadithClockProvider = Provider<DateTime Function()>(
  (ref) => DateTime.now,
);

/// Today's calendar date on this device, as local midnight. It changes by
/// itself at midnight while the app stays open, and is checked again when the
/// app comes back to the front (a long sleep, or a new time zone), so the
/// hadith of the day, the review count and the learning page all move to the
/// new day together.
final hadithTodayProvider = NotifierProvider<HadithToday, DateTime>(
  HadithToday.new,
);

class HadithToday extends Notifier<DateTime> {
  Timer? _timer;

  @override
  DateTime build() {
    final clock = ref.watch(hadithClockProvider);
    final lifecycle = AppLifecycleListener(onResume: refresh);
    ref.onDispose(() {
      lifecycle.dispose();
      _timer?.cancel();
    });
    final now = clock();
    _arm(now);
    return hadithCalendarDay(now);
  }

  /// Looks at the clock again. Safe to call at any time.
  void refresh() {
    final now = ref.read(hadithClockProvider)();
    _arm(now);
    final today = hadithCalendarDay(now);
    if (today != state) state = today;
  }

  void _arm(DateTime now) {
    _timer?.cancel();
    _timer = Timer(hadithUntilNextDay(now), refresh);
  }
}

/// The id of today's hadith, or null when no book is readable.
final hadithOfTheDayProvider = FutureProvider.autoDispose<String?>((ref) async {
  final today = ref.watch(hadithTodayProvider);
  final ids = await ref.watch(hadithDayCandidatesProvider.future);
  return hadithOfTheDay(today, ids);
});

/// The user's reading and memorization at a glance.
class HadithLearning {
  const HadithLearning({
    required this.due,
    required this.planned,
    required this.learning,
    required this.memorized,
    required this.read,
  });

  /// Learning or memorized hadiths whose review is due today.
  final List<HadithProgress> due;
  final List<HadithProgress> planned;
  final List<HadithProgress> learning;
  final List<HadithProgress> memorized;

  /// Hadiths marked read, newest first.
  final List<HadithProgress> read;

  bool get isEmpty =>
      due.isEmpty &&
      planned.isEmpty &&
      learning.isEmpty &&
      memorized.isEmpty &&
      read.isEmpty;
}

final hadithLearningProvider = FutureProvider.autoDispose<HadithLearning>((
  ref,
) async {
  ref.watch(hadithProgressVersionProvider);
  final store = await ref.watch(hadithProgressStoreProvider.future);
  if (store == null) {
    return const HadithLearning(
      due: [],
      planned: [],
      learning: [],
      memorized: [],
      read: [],
    );
  }
  final now = ref.watch(hadithTodayProvider);
  return HadithLearning(
    due: await store.dueForReview(now),
    planned: await store.memorizationList({HadithMemorization.planned}),
    learning: await store.memorizationList({HadithMemorization.learning}),
    memorized: await store.memorizationList({HadithMemorization.memorized}),
    read: await store.readList(limit: 100),
  );
});

/// How many reviews are due today, for the badge on the home page.
final hadithDueCountProvider = FutureProvider.autoDispose<int>((ref) async {
  ref.watch(hadithProgressVersionProvider);
  final store = await ref.watch(hadithProgressStoreProvider.future);
  return (await store?.dueForReview(ref.watch(hadithTodayProvider)))?.length ??
      0;
});

// ------------------------------------------------------------ cross-section

/// A way to open a page about a narrator in another section.
typedef HadithNarratorLink = ({String label, void Function(BuildContext) open});

/// Resolves a record's `narratorId` to a page elsewhere in the app, or null.
///
/// Nothing registers one yet: the app has no companions section with stable
/// ids, and names are never matched by guesswork. When that section exists it
/// overrides this provider; the hadith page then shows the link, and shows
/// nothing for ids it cannot resolve.
final hadithNarratorLinkProvider = Provider.family<HadithNarratorLink?, String>(
  (ref, narratorId) => null,
);
