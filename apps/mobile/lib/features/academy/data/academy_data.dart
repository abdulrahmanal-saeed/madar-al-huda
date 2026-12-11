/// Providers the Academy screens read: the published catalog, the exam
/// service and the learner's on-device store.
library;

import 'dart:async';
import 'dart:convert';

import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;
import 'package:path_provider/path_provider.dart';
import 'package:sqflite/sqflite.dart' as sqflite;

import '../../../core/content/academy_v3.dart';
import '../../../core/content/app_settings.dart';
import '../../../core/content/hosted_feed.dart';
import '../../../core/content/managed_library.dart' show libraryFeedUrl;
import '../../../core/content/partitioned_library.dart';
import '../domain/academy_models.dart';
import 'academy_cache.dart';
import 'academy_exam_service.dart';
import 'academy_user_store.dart';

/// Reads the Academy's published sections through the partitioned protocol,
/// every part verified by SHA-256 before anything is shown.
PartitionedLibrary academyFeedFor(
  HostedFeed feed, {
  Uri? url,
  AcademyCache? cache,
}) => PartitionedLibrary(
  feed,
  url ?? libraryFeedUrl,
  feedName: 'academy',
  cachePrefix: 'madar-academy',
  maxPathDepth: 3,
  // Parts of older snapshots are dropped once a new one is complete.
  onCommitted: cache == null
      ? null
      : (names) async {
          await cache.pruneParts(names);
        },
);

/// The published Academy. Not requested at all while the dashboard switch is
/// off; empty when nothing is published or the server cannot be reached and
/// nothing was saved. Never throws.
///
/// The copy saved on the device opens at once and is brought up to date in
/// the background; the screens refresh only when that update changed
/// something. Once loaded it stays for the session, so going back to the tab
/// does not ask the server again.
final academyCatalogProvider = FutureProvider.autoDispose<AcademyCatalog>((
  ref,
) async {
  if (!ref.watch(appSettingsProvider.select((s) => s.academyEnabled))) {
    return AcademyCatalog.empty;
  }
  ref.keepAlive();
  final feed = ref.watch(hostedFeedProvider);
  final cache = ref.read(academyCacheProvider);
  final sync = ref.read(academyV3SyncProvider);
  final saved = await sync.saved(libraryFeedUrl);
  if (saved != null) {
    final catalog = AcademyCatalog.fromFeed(saved);
    if (!catalog.isEmpty) {
      unawaited(_updateInBackground(ref, sync, saved));
      return catalog;
    }
  }
  // Nothing saved yet. Protocol 3 first: a small manifest, one page per track
  // and one file per lesson, so an update asks only for the lessons that
  // changed. A server that does not know protocol 3 still answers protocol 2
  // (the shipped clients).
  var catalog = AcademyCatalog.empty;
  final assembled = await sync.assemble(libraryFeedUrl);
  if (assembled != null) catalog = AcademyCatalog.fromFeed(assembled);
  if (catalog.isEmpty) {
    catalog = await academyFeedFor(feed, cache: cache).load<AcademyCatalog>(
      decode: AcademyCatalog.fromFeed,
      fallback: () async => AcademyCatalog.empty,
    );
  }
  if (ref.mounted) await _dropWithdrawnCards(ref, catalog);
  return catalog;
});

/// Brings the saved Academy up to date and reloads the screens only when the
/// update saved a different copy than the one [shown]. An interrupted update
/// saves nothing, so it never reloads in a loop.
Future<void> _updateInBackground(
  Ref ref,
  AcademyV3Sync sync,
  Map<String, Object?> shown,
) async {
  try {
    await sync.assemble(libraryFeedUrl);
    final now = await sync.saved(libraryFeedUrl);
    if (!ref.mounted || now == null) return;
    if (jsonEncode(now) == jsonEncode(shown)) {
      await _dropWithdrawnCards(ref, AcademyCatalog.fromFeed(now));
      return;
    }
    ref.invalidateSelf();
  } on Object {
    // The saved copy stays on screen.
  }
}

/// Lessons that were withdrawn stop being reviewed; their progress stays so a
/// republished lesson resumes. An empty catalog may only mean "offline and
/// nothing saved", so it never removes anything.
Future<void> _dropWithdrawnCards(Ref ref, AcademyCatalog catalog) async {
  if (catalog.isEmpty) return;
  try {
    final store = await ref.read(academyUserStoreProvider.future);
    await store?.removeCardsOutside(catalog.lessons.keys.toSet());
  } on Object {
    // Housekeeping only.
  }
}

final academyExamServiceProvider = Provider<AcademyExamService>((ref) {
  final client = http.Client();
  ref.onDispose(client.close);
  return AcademyExamService(client, libraryFeedUrl);
});

/// The learner's store. Null on the web or when the device database cannot
/// be opened: reading still works, progress is simply not kept.
final academyUserStoreProvider = FutureProvider<AcademyUserStore?>((ref) async {
  if (kIsWeb) return null;
  try {
    final support = await getApplicationSupportDirectory();
    final store = await AcademyUserStore.open(
      sqflite.databaseFactory,
      '${support.path}/academy_user.db',
    );
    ref.onDispose(() => unawaited(store.close()));
    return store;
  } on Object {
    return null;
  }
});

/// Bumped after every change so progress readers refresh.
final academyProgressVersionProvider =
    NotifierProvider<AcademyProgressVersion, int>(AcademyProgressVersion.new);

class AcademyProgressVersion extends Notifier<int> {
  @override
  int build() => 0;
  void bump() => state++;
}

final academyLessonProgressProvider =
    FutureProvider.autoDispose<Map<String, AcademyLessonProgress>>((ref) async {
      ref.watch(academyProgressVersionProvider);
      final store = await ref.watch(academyUserStoreProvider.future);
      return await store?.allLessonProgress() ?? {};
    });
