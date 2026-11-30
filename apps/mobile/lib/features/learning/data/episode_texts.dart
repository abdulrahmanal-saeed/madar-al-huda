import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/content/hosted_feed.dart';
import '../../../core/content/managed_library.dart';
import 'learning_catalog.dart';

/// The written text of one episode, published from the dashboard.
class EpisodeText {
  const EpisodeText({required this.ar, required this.en});

  final String ar;

  /// Empty when there is no English version; Arabic is shown instead.
  final String en;

  String inLanguage(String language) =>
      language == 'en' && en.trim().isNotEmpty ? en : ar;
}

/// Key of an episode in the text index: the series id and episode number.
String episodeTextKey(String series, int episode) => '$series:$episode';

Uri _feed(Map<String, String> query) =>
    libraryFeedUrl.replace(queryParameters: query);

/// Published episode texts: "series:episode" → version. Empty when the
/// server has none or cannot be reached and nothing is cached.
final episodeTextIndexProvider =
    FutureProvider.autoDispose<Map<String, String>>((ref) {
      final refresh = Timer(const Duration(minutes: 5), ref.invalidateSelf);
      ref.onDispose(refresh.cancel);
      return ref
          .watch(hostedFeedProvider)
          .load(
            url: _feed({'feed': 'episode-texts'}),
            cacheName: 'episode-texts-index-v1',
            decode: parseEpisodeTextIndex,
            fallback: () async => const {},
          );
    });

Map<String, String> parseEpisodeTextIndex(Object? data) {
  if (data is! Map || data['version'] != 1 || data['texts'] is! Map) {
    throw const FormatException('Invalid episode text index');
  }
  return {
    for (final entry in (data['texts'] as Map).entries)
      if (entry.key is String &&
          RegExp(r'^[a-z0-9][a-z0-9-]{0,120}:\d{1,6}$')
              .hasMatch(entry.key as String) &&
          entry.value is String)
        entry.key as String: entry.value as String,
  };
}

/// Whether [episode] of [series] has a published text.
bool hasEpisodeText(
  Map<String, String> index,
  LearningSeries series,
  LessonEpisode episode,
) => index.containsKey(episodeTextKey(series.id, episode.number));

/// One episode's text, kept on the device after the first read.
final episodeTextProvider = FutureProvider.autoDispose
    .family<EpisodeText?, ({String series, int episode})>((ref, key) async {
      final index = await ref.watch(episodeTextIndexProvider.future);
      final version = index[episodeTextKey(key.series, key.episode)];
      if (version == null) return null;
      return ref
          .watch(hostedFeedProvider)
          .load<EpisodeText?>(
            url: _feed({
              'feed': 'episode-text',
              'series': key.series,
              'episode': '${key.episode}',
            }),
            cacheName: 'episode-text-${key.series}-${key.episode}',
            decode: (data) => parseEpisodeText(data, key.series, key.episode),
            fallback: () async => null,
          );
    });

EpisodeText parseEpisodeText(Object? data, String series, int episode) {
  if (data is! Map ||
      data['series'] != series ||
      data['episode'] != episode ||
      data['ar'] is! String ||
      (data['ar'] as String).trim().isEmpty) {
    throw const FormatException('Invalid episode text');
  }
  final en = data['en'];
  return EpisodeText(ar: data['ar'] as String, en: en is String ? en : '');
}
