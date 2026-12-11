import 'package:connectivity_plus/connectivity_plus.dart';
import 'package:flutter/widgets.dart' show AppLifecycleListener;
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../domain/journey_content.dart';
import 'journey_offline_stub.dart'
    if (dart.library.io) 'journey_offline_io.dart'
    as platform;
import 'journey_repository.dart';

abstract interface class JourneyOffline {
  bool get available;
  Future<String?> read(int order);
  Future<void> save(int order, String json);
  Future<void> remove(int order);

  /// Restarts the offline window of a saved unit, and of its saved licensed
  /// media, after the server has just confirmed the same approved revision.
  Future<void> confirm(int order, String json, Iterable<JourneyMedia> media);
  Future<Uri?> mediaFile(JourneyMedia media);
  Future<void> saveMedia(JourneyMedia media);
  Future<void> removeMedia(JourneyMedia media);
}

final journeyOfflineProvider = Provider<JourneyOffline>(
  platform.createJourneyOffline,
);

final _journeyConnectionProvider = StreamProvider.autoDispose<bool>((
  ref,
) async* {
  final connectivity = Connectivity();
  bool online(List<ConnectivityResult> networks) =>
      networks.any((network) => network != ConnectivityResult.none);
  yield online(await connectivity.checkConnectivity());
  yield* connectivity.onConnectivityChanged.map(online).distinct();
});

final journeyContentProvider = FutureProvider.autoDispose
    .family<
      ({JourneyUnitContent content, String json, bool saved, bool offline})?,
      JourneyQuery
    >((ref, query) async {
      final repository = ref.watch(journeyRepositoryProvider);
      final storage = ref.watch(journeyOfflineProvider);
      // A private server is never backed by offline storage.
      if (!repository.configured ||
          repository.mode == JourneyVisibility.privateStaging) {
        final loaded = await repository.read(query);
        if (loaded == null) return null;
        return (
          content: loaded.content,
          json: loaded.json,
          saved: false,
          offline: false,
        );
      }
      if (storage.available) {
        final lifecycle = AppLifecycleListener(onResume: ref.invalidateSelf);
        ref.onDispose(lifecycle.dispose);
        ref.listen(_journeyConnectionProvider, (previous, next) {
          if (previous?.asData?.value == false && next.asData?.value == true) {
            ref.invalidateSelf();
          }
        });
      }
      final previous = await storage.read(query.order);
      final loaded = await _checkRelease(repository, query, previous);
      if (loaded == null || !loaded.content.canDownload) {
        if (previous != null) await storage.remove(query.order);
        return loaded;
      }
      if (loaded.offline || previous == null) return loaded;
      if (previous == loaded.json) {
        await storage.confirm(query.order, loaded.json, loaded.content.media);
        return loaded;
      }
      // A new licensed revision replaces any older snapshot with the user's existing download.
      await storage.save(query.order, loaded.json);
      return (
        content: loaded.content,
        json: loaded.json,
        saved: true,
        offline: false,
      );
    });

Future<({JourneyUnitContent content, String json, bool saved, bool offline})?>
_checkRelease(
  JourneyRepository repository,
  JourneyQuery query,
  String? saved,
) async {
  try {
    final loaded = await repository.read(query);
    if (loaded == null) return null; // Withdrawn, missing or an unknown unit.
    return (
      content: loaded.content,
      json: loaded.json,
      saved: loaded.content.canDownload && saved == loaded.json,
      offline: false,
    );
  } on FormatException {
    return null; // Invalid or unapproved server metadata revokes offline eligibility.
  } on Exception {
    if (saved == null) rethrow;
    final content = JourneyUnitContent.decode(
      saved,
      order: query.order,
      verses: query.verses,
      expected: JourneyVisibility.published,
    );
    return content.canDownload
        ? (content: content, json: saved, saved: true, offline: true)
        : null;
  }
}
