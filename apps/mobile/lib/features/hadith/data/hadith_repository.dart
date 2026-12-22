/// One entry point for hadith content: installed packages first, the
/// publisher's online API only for what is not installed yet.
///
/// The online fallback exists for the transition and for the web build,
/// which has no local database. Once a book is installed, reading it needs
/// no connection and no outside service. See docs/hadith/ARCHITECTURE.md.
library;

import 'dart:async';
import 'dart:io';

import 'package:flutter/foundation.dart';
import 'package:flutter/services.dart' show rootBundle;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;
import 'package:path_provider/path_provider.dart';
import 'package:sqflite/sqflite.dart' as sqflite;

import '../../../core/content/managed_library.dart';
import '../../../core/storage/storage_providers.dart';
import '../domain/hadith_records.dart';
import 'hadeeth_enc.dart';
import 'hadith_favorites.dart';
import 'local/hadith_content_store.dart';
import 'local/hadith_user_store.dart';
import 'online/hadith_online_source.dart';
import 'packages/hadith_package_manager.dart';

/// The Madar server's list of published hadith packages.
final hadithManifestUrl = Uri.https('quran.abdulrahmanalsaeed.com', '/admin/', {
  'feed': 'hadith-manifest',
});

/// Where a hadith is read from, in the order the owner published. Only the
/// two sources this build knows; the app's own order when nothing is chosen.
typedef HadithProviders = ({
  HadithProvider first,
  HadithProvider? second,

  /// Whether a copy saved on the device may stand in for the publisher.
  bool saved,
});

enum HadithProvider {
  archive('internal-archive'),
  hadeethEnc('hadeethenc');

  const HadithProvider(this.id);
  final String id;

  static HadithProvider? named(Object? id) =>
      values.where((provider) => provider.id == id).firstOrNull;
}

/// The published choice, or null when there is none this build can follow.
HadithProviders? parseHadithProviders(Map<String, Object?>? feed) {
  if (feed?['library'] case {
    'hadithProvider': final Map<Object?, Object?> raw,
  }) {
    final first = HadithProvider.named(raw['primary']);
    final second = raw['secondary'];
    // Following half of a choice would be a choice nobody made.
    if (first == null ||
        (second != null && HadithProvider.named(second) == null)) {
      return null;
    }
    return (
      first: first,
      second: HadithProvider.named(second),
      saved: raw['useCached'] == true,
    );
  }
  return null;
}

final hadithProvidersProvider = Provider<HadithProviders?>(
  (ref) => ref.watch(
    managedLibraryProvider.select(
      (feed) => parseHadithProviders(feed.asData?.value),
    ),
  ),
);

/// Topics are HadeethEnc's own lists: they are there while it is one of the
/// chosen sources.
final hadithTopicsProvider = Provider<bool>((ref) {
  final chosen = ref.watch(hadithProvidersProvider);
  return chosen == null ||
      chosen.first == HadithProvider.hadeethEnc ||
      chosen.second == HadithProvider.hadeethEnc;
});

abstract interface class HadithRepository {
  Future<List<HadithBookInfo>> books();
  Future<HadithBookInfo?> book(String id);

  /// Whether [bookId] is installed on this device (readable offline).
  Future<bool> isInstalled(String bookId);
  Future<List<HadithChapterInfo>> chapters(String bookId);
  Future<List<HadithEntry>> entries(
    String bookId, {
    String? chapterId,
    int offset = 0,
    int limit = 50,
  });
  Future<HadithRecord?> hadith(String stableId);

  /// How many hadiths a book (or one chapter) lists, for lazy reading of
  /// collections of any size.
  Future<int> entryCount(String bookId, {String? chapterId});

  /// The zero-based position of a hadith in that list, or null.
  Future<int?> entryIndex(String bookId, String stableId, {String? chapterId});

  /// Stable ids of a book's hadiths in the edition's order.
  Future<List<String>> bookHadithIds(String bookId);
  Future<List<({String stableId, LocalizedText title})>> related(
    String stableId,
  );

  /// A hadith by its HadeethEnc id, as the current screens show it.
  Future<HadithDetail> detail({
    required String language,
    required String legacyId,
  });
  Future<HadithSearchPage> search(HadithQuery query);
}

class LocalFirstHadithRepository implements HadithRepository {
  LocalFirstHadithRepository({
    required this.local,
    required this.legacy,
    this.online,
    this.providers,
  });

  /// The owner's published order, or null for the app's own.
  final HadithProviders? providers;

  /// Null on the web, or when the device database could not be opened.
  final HadithContentStore? local;
  final HadeethEnc legacy;

  /// The published feeds, for reading a book that is not installed. Null
  /// when there is no connection layer (tests, or a build without it).
  final HadithOnlineSource? online;

  @override
  Future<List<HadithBookInfo>> books() async => await local?.books() ?? [];

  /// An installed book is always read from the device; only a book that is
  /// not installed is read online. A book's installed copy and the online
  /// copy are never mixed in one list.
  @override
  Future<HadithBookInfo?> book(String id) async {
    if (await local?.book(id) case final installed?) return installed;
    return (await online?.book(id))?.book;
  }

  Future<bool> _installed(String bookId) async =>
      await local?.book(bookId) != null;

  @override
  Future<bool> isInstalled(String bookId) => _installed(bookId);

  @override
  Future<List<HadithChapterInfo>> chapters(String bookId) async {
    if (await _installed(bookId)) return await local!.chapters(bookId);
    return (await online?.book(bookId))?.chapters ?? [];
  }

  @override
  Future<List<HadithEntry>> entries(
    String bookId, {
    String? chapterId,
    int offset = 0,
    int limit = 50,
  }) async {
    if (await _installed(bookId)) {
      return await local!.entries(
        bookId,
        chapterId: chapterId,
        offset: offset,
        limit: limit,
      );
    }
    final source = online;
    if (source == null) return [];
    final found = <HadithEntry>[];
    var next = offset;
    while (found.length < limit) {
      final page = await source.entries(
        bookId,
        chapterId: chapterId,
        offset: next,
        limit: limit - found.length,
      );
      if (page.entries.isEmpty) break;
      found.addAll(page.entries);
      next += page.entries.length;
      if (next >= page.total) break;
    }
    return found;
  }

  /// An installed record first; a published one that is not installed is
  /// read online. Nothing else is ever returned.
  @override
  Future<HadithRecord?> hadith(String stableId) async {
    if (await local?.hadith(stableId) case final installed?) return installed;
    return online?.record(stableId);
  }

  @override
  Future<int> entryCount(String bookId, {String? chapterId}) async {
    if (await _installed(bookId)) {
      return local!.entryCount(bookId, chapterId: chapterId);
    }
    final page = await online?.entries(bookId, chapterId: chapterId, limit: 1);
    return page?.total ?? 0;
  }

  @override
  Future<int?> entryIndex(
    String bookId,
    String stableId, {
    String? chapterId,
  }) async {
    if (await _installed(bookId)) {
      return local!.entryIndex(bookId, stableId, chapterId: chapterId);
    }
    return (await online?.position(
      bookId,
      stableId,
      chapterId: chapterId,
    ))?.index;
  }

  /// Every hadith id of a book, in order. Only used for installed books (read
  /// on the device); a book read online is never listed this way, it is paged.
  @override
  Future<List<String>> bookHadithIds(String bookId) async =>
      await _installed(bookId) ? await local!.bookHadithIds(bookId) : [];

  @override
  Future<List<({String stableId, LocalizedText title})>> related(
    String stableId,
  ) async => await local?.related(stableId) ?? [];

  @override
  Future<HadithDetail> detail({
    required String language,
    required String legacyId,
  }) async {
    Future<HadithDetail?> archive() async {
      try {
        if (await local?.byLegacyId(legacyId) case final record?) {
          return hadithDetailFromRecord(record, language);
        }
      } on Object {
        // A local read error falls back to the next source.
      }
      return null;
    }

    final chosen = providers;
    if (chosen == null) {
      return await archive() ??
          await fetchHadeethEncDetail(legacy, language: language, id: legacyId);
    }
    // The order the owner saw in the dashboard's preview: the first source
    // that answers, then a saved copy if allowed, then the archive.
    Object? failure;
    for (final source in [chosen.first, ?chosen.second]) {
      if (source == HadithProvider.archive) {
        if (await archive() case final found?) return found;
        continue;
      }
      try {
        return await fetchHadeethEncLive(
          legacy,
          language: language,
          id: legacyId,
        );
      } on Object catch (error) {
        failure = error;
      }
    }
    if (chosen.saved && failure is! HadithWithdrawn) {
      final saved = await savedHadeethEncDetail(
        legacy,
        language: language,
        id: legacyId,
      );
      if (saved != null) return saved;
    }
    if (await archive() case final found?) return found;
    throw failure ?? StateError('No hadith source has $legacyId');
  }

  /// Searches the published books online when there is a connection (the
  /// whole library, installed or not) and the installed books otherwise, so
  /// search works in airplane mode. A search inside an installed book, or by
  /// grade tone, stays on the device.
  @override
  Future<HadithSearchPage> search(HadithQuery query) async {
    final installedBook =
        query.bookId != null && await _installed(query.bookId!);
    final source = online;
    if (source != null && !installedBook && query.gradeTone == null) {
      try {
        return await source.search(query);
      } on Object {
        // Offline or the server is down: the installed books answer below.
      }
    }
    return await local?.search(query) ?? HadithSearchPage.empty;
  }
}

/// Shows an installed record in the current reader. Fields the record does
/// not have in [language] stay empty and hidden, never filled in.
HadithDetail hadithDetailFromRecord(HadithRecord record, String language) {
  final arabic = language == 'ar';
  final text = arabic ? record.text.ar : record.text.en;
  final grading = record.gradings.firstOrNull;
  final references = [
    for (final r in record.references)
      [
        r.book.pick(language),
        r.number,
        if (r.volume.isNotEmpty) r.volume,
        if (r.page.isNotEmpty) r.page,
      ].where((part) => part.isNotEmpty).join(' '),
  ].where((line) => line.isNotEmpty).join('\n');
  return HadithDetail(
    id: record.legacyId ?? record.stableId,
    title: record.title.pick(language),
    // Untranslated records show the Arabic text alone.
    text: text.isNotEmpty ? text : record.text.ar,
    intro: record.intro.exactly(language),
    arabicText: record.text.ar.isEmpty ? null : record.text.ar,
    explanation: record.explanation.exactly(language),
    hints: [
      for (final b in record.benefits)
        if (b.text.exactly(language) case final t when t.isNotEmpty) t,
    ],
    words: [
      for (final w in record.words)
        if (w.meaning.exactly(language) case final m when m.isNotEmpty)
          (word: w.word, meaning: m),
    ],
    grade: grading?.grade.pick(language) ?? '',
    attribution: record.takhrij.pick(language),
    reference: references.isEmpty ? null : references,
  );
}

/// The device's hadith stores, opened once per app run.
final class HadithLocal {
  const HadithLocal({
    required this.content,
    required this.user,
    required this.packages,
  });

  final HadithContentStore content;
  final HadithUserStore user;
  final HadithPackageManager packages;

  Future<void> close() async {
    await content.close();
    await user.close();
  }
}

/// Opens (or repairs) the local stores, installs bundled packages and
/// syncs legacy favorites. Null on the web or if the device database is
/// unavailable, in which case the section keeps working online.
final hadithLocalProvider = FutureProvider<HadithLocal?>((ref) async {
  if (kIsWeb) return null;
  final legacyFavorites = ref
      .read(keyValueStoreProvider)
      .getString(HadithFavorites.key);
  final client = http.Client();
  ref.onDispose(client.close);
  try {
    final support = await getApplicationSupportDirectory();
    final local = await openHadithLocal(
      factory: sqflite.databaseFactory,
      root: Directory('${support.path}/hadith'),
      client: client,
      legacyFavorites: legacyFavorites,
    );
    ref.onDispose(() => unawaited(local.close()));
    unawaited(local.packages.installBundled(rootBundle).catchError((_) {}));
    return local;
  } on Object {
    return null;
  }
});

/// Opens the stores under [root]. Exposed for tests.
Future<HadithLocal> openHadithLocal({
  required sqflite.DatabaseFactory factory,
  required Directory root,
  required http.Client client,
  String? legacyFavorites,
  Uri? manifestUrl,
}) async {
  await root.create(recursive: true);
  final content = await HadithContentStore.open(
    factory,
    '${root.path}/content.sqlite',
  );
  final user = await HadithUserStore.open(factory, '${root.path}/user.sqlite');
  final packages = HadithPackageManager(
    client: client,
    root: root,
    content: content,
    manifestUrl: manifestUrl ?? hadithManifestUrl,
  );
  if (content.rebuilt) await packages.rebuildFromStoredFiles();
  // A package that installed with no hadiths (built by an earlier server)
  // is removed, so the book is offered for download again.
  await packages.purgeEmptyInstalled();
  await user.syncLegacyFavorites(HadithFavorites.parse(legacyFavorites));
  return HadithLocal(content: content, user: user, packages: packages);
}

/// The published feeds, shared by the repository and the Books tab. Tests
/// and builds without a connection layer override it with null.
final hadithOnlineSourceProvider = Provider<HadithOnlineSource?>((ref) {
  final client = http.Client();
  ref.onDispose(client.close);
  return HadithOnlineSource(client: client);
});

final hadithRepositoryProvider = FutureProvider<HadithRepository>((ref) async {
  final local = await ref.watch(hadithLocalProvider.future);
  return LocalFirstHadithRepository(
    local: local?.content,
    legacy: ref.watch(hadeethEncProvider),
    online: ref.watch(hadithOnlineSourceProvider),
    providers: ref.watch(hadithProvidersProvider),
  );
});
