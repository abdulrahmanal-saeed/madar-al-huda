import 'dart:async';

import 'package:flutter/widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import 'hosted_feed.dart';
import 'partitioned_library.dart';

final libraryFeedUrl = Uri.https('quran.abdulrahmanalsaeed.com', '/admin/', {
  'feed': 'library',
});

/// The published library feed, fetched once and shared by every screen that
/// reads it (adhkar, duas, reciters, fiqh, articles and lessons).
///
/// It is refreshed when the app returns to the foreground and every
/// [_refreshEvery] while it stays open, instead of polling on a short timer.
/// The request carries the saved ETag, so an unchanged feed costs a 304.
final managedLibraryProvider =
    FutureProvider.autoDispose<Map<String, Object?>?>((ref) {
      final loadedAt = DateTime.now();
      final timer = Timer(_refreshEvery, ref.invalidateSelf);
      ref.onDispose(timer.cancel);
      final lifecycle = AppLifecycleListener(
        onResume: () {
          if (DateTime.now().difference(loadedAt) >= _minResumeGap) {
            ref.invalidateSelf();
          }
        },
      );
      ref.onDispose(lifecycle.dispose);
      final feed = ref.watch(hostedFeedProvider);
      Map<String, Object?> decode(Object? value) {
        if (value is! Map<String, Object?> || value['version'] != 1) {
          throw const FormatException('Invalid managed library payload');
        }
        if (!ManagedFeedVersion.accepts(value)) {
          throw const FormatException('Library needs a newer app');
        }
        return value;
      }

      // A browser or fresh install has no cached partitions. Read the
      // bounded single snapshot before waiting on dozens of cold fragments.
      // Keep incremental updates and offline fallback for existing devices.
      Future<Map<String, Object?>?> load() async {
        final hasParts = await feed.hasCache('madar-library-v2');
        Future<Map<String, Object?>?> empty() async => null;
        Future<Map<String, Object?>?> single() =>
            feed.load<Map<String, Object?>?>(
              url: libraryFeedUrl,
              cacheName: 'madar-library-v1',
              decode: decode,
              fallback: empty,
            );
        if (!hasParts) {
          final snapshot = await single();
          if (snapshot != null) return snapshot;
        }
        return PartitionedLibrary(
          feed,
          libraryFeedUrl,
        ).load<Map<String, Object?>?>(
          decode: decode,
          fallback: hasParts ? single : empty,
        );
      }

      return load();
    });

/// The Quran settings of a published [feed]. They sit with the library, not
/// beside it as the reciters do.
Map<String, Object?> publishedQuran(Map<String, Object?>? feed) =>
    switch (feed?['library']) {
      {'quran': final Map<String, Object?> quran} => quran,
      _ => const {},
    };

/// Which library feeds this build can read.
abstract final class ManagedFeedVersion {
  /// The newest feed shape this build understands (FEED_SCHEMA_VERSION on
  /// the server).
  static const schema = 2;

  /// This build's number, set by the release build; 0 in local builds,
  /// which then accept any minimum.
  static const build = int.fromEnvironment('MADAR_BUILD');

  static bool accepts(Map<String, Object?> feed, {int build = build}) {
    final schemaVersion = feed['schemaVersion'];
    if (schemaVersion is int && schemaVersion > schema) return false;
    final minimum = feed['minAppVersion'];
    return build == 0 || minimum is! int || minimum <= build;
  }
}

const _refreshEvery = Duration(minutes: 15);
const _minResumeGap = Duration(minutes: 1);
