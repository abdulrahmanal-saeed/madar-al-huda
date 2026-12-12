/// Providers the Academy screens read: the published catalog, the exam
/// service and the learner's on-device store.
library;

import 'dart:async';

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
import 'academy_reader.dart';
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

final academyReaderProvider = Provider<AcademyReader>(
  (ref) => AcademyReader(
    ref.watch(hostedFeedProvider),
    ref.watch(academyCacheProvider),
    libraryFeedUrl,
  ),
);

/// One ordered index per session, with a manual retry for failed requests.
final academyCatalogProvider = FutureProvider.autoDispose<AcademyCatalog>((
  ref,
) async {
  if (!ref.watch(appSettingsProvider.select((s) => s.academyEnabled))) {
    return AcademyCatalog.empty;
  }
  final reader = ref.watch(academyReaderProvider);
  final legacy = kIsWeb ? null : ref.read(academyV3SyncProvider);
  AcademyCatalog catalog;
  try {
    catalog = await reader.outline();
  } on Object {
    // An upgrading phone can still use its previous full offline snapshot.
    if (legacy == null || await reader.cache.read('outline') != null) rethrow;
    final previous = await legacy.saved(libraryFeedUrl);
    if (previous == null) rethrow;
    catalog = AcademyCatalog.fromFeed(previous);
  }
  if (ref.mounted) {
    ref.keepAlive();
    unawaited(_dropWithdrawnCards(ref, catalog));
  }
  return catalog;
}, retry: (_, _) => null);

/// Full lesson and its own keys. The shared index stays small even on a long
/// reading session. Concurrent views of one lesson share the same request.
final academyLessonCatalogProvider = FutureProvider.autoDispose
    .family<AcademyCatalog, String>((ref, id) async {
      final reader = ref.watch(academyReaderProvider);
      final index = await ref.watch(academyCatalogProvider.future);
      return reader.lesson(index, id);
    }, retry: (_, _) => null);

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
