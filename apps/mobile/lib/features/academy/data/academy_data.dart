/// Providers the Academy screens read: the published catalog, the exam
/// service and the learner's on-device store.
library;

import 'dart:async';

import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;
import 'package:path_provider/path_provider.dart';
import 'package:sqflite/sqflite.dart' as sqflite;

import '../../../core/content/app_settings.dart';
import '../../../core/content/hosted_feed.dart';
import '../../../core/content/managed_library.dart' show libraryFeedUrl;
import '../../../core/content/partitioned_library.dart';
import '../domain/academy_models.dart';
import 'academy_exam_service.dart';
import 'academy_user_store.dart';

/// Reads the Academy's published sections through the partitioned protocol,
/// every part verified by SHA-256 before anything is shown.
PartitionedLibrary academyFeedFor(HostedFeed feed, {Uri? url}) =>
    PartitionedLibrary(
      feed,
      url ?? libraryFeedUrl,
      feedName: 'academy',
      cachePrefix: 'madar-academy',
      maxPathDepth: 3,
    );

/// The published Academy. Not requested at all while the dashboard switch is
/// off; empty when nothing is published or the server cannot be reached and
/// nothing was saved. Never throws.
final academyCatalogProvider = FutureProvider.autoDispose<AcademyCatalog>((
  ref,
) async {
  if (!ref.watch(appSettingsProvider.select((s) => s.academyEnabled))) {
    return AcademyCatalog.empty;
  }
  final feed = ref.watch(hostedFeedProvider);
  return academyFeedFor(feed).load<AcademyCatalog>(
    decode: AcademyCatalog.fromFeed,
    fallback: () async => AcademyCatalog.empty,
  );
});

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
