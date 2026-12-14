/// The ids the engine uses for library sections added on the dashboard, read
/// from the published library: `<section>/<season>` for a season and
/// `<section>/<episode>` for an episode. The app's own series objects carry
/// `<section>-<season>` and episode numbers, so both directions live here.
library;

import 'related_content.dart';

typedef _Season = ({String section, String kind, Map<Object?, Object?> season});

Iterable<_Season> _seasons(Map<String, Object?>? feed) sync* {
  final appearance = feed?['appearance'];
  final sections = appearance is Map ? appearance['sections'] : null;
  if (sections is! List) return;
  for (final section in sections.whereType<Map<Object?, Object?>>()) {
    final id = section['id'];
    final seasons = section['seasons'];
    if (id is! String || section['kind'] != 'links' || seasons is! List) {
      continue;
    }
    final kind = section['contentType'];
    for (final season in seasons.whereType<Map<Object?, Object?>>()) {
      yield (section: id, kind: kind is String ? kind : '', season: season);
    }
  }
}

bool _prophets(String kind) => kind == 'prophets' || kind == 'prophet_stories';

/// The engine's record for a series page, or null when it has none (the
/// companions are linked episode by episode).
RelatedKey? seriesRelatedKey(Map<String, Object?>? feed, String seriesId) {
  for (final entry in _seasons(feed)) {
    if (seriesId != '${entry.section}-${entry.season['id']}') continue;
    if (entry.kind == 'companions') return null;
    return (
      type: entry.kind == 'seerah'
          ? 'seerah_season'
          : _prophets(entry.kind)
          ? 'prophet_story'
          : 'library_series',
      id: '${entry.section}/${entry.season['id']}',
    );
  }
  return (type: 'prophet_story', id: seriesId);
}

/// The engine's record for one episode of a series.
RelatedKey? episodeRelatedKey(
  Map<String, Object?>? feed,
  String seriesId,
  int number,
) {
  for (final entry in _seasons(feed)) {
    if (seriesId != '${entry.section}-${entry.season['id']}') continue;
    final episodes = entry.season['episodes'];
    if (episodes is! List) return null;
    for (final episode in episodes.whereType<Map<Object?, Object?>>()) {
      final id = episode['id'];
      if (episode['number'] != number || id is! String) continue;
      return (
        type: entry.kind == 'seerah'
            ? 'seerah_episode'
            : entry.kind == 'companions'
            ? 'companion_story'
            : _prophets(entry.kind)
            ? 'prophet_episode'
            : 'library_episode',
        id: '${entry.section}/$id',
      );
    }
    return null;
  }
  return (type: 'prophet_episode', id: '$seriesId/$number');
}

/// Where a library id points: the app's series id and, for an episode, its
/// number. Null when the published library does not have it.
({String section, String seriesId, int? number})? findLibraryItem(
  Map<String, Object?>? feed,
  String id,
) {
  final parts = id.split('/');
  if (parts.length != 2) return null;
  for (final entry in _seasons(feed)) {
    if (entry.section != parts[0]) continue;
    final seriesId = '${entry.section}-${entry.season['id']}';
    if (entry.season['id'] == parts[1]) {
      return (section: entry.section, seriesId: seriesId, number: null);
    }
    final episodes = entry.season['episodes'];
    if (episodes is! List) continue;
    for (final episode in episodes.whereType<Map<Object?, Object?>>()) {
      final number = episode['number'];
      if (episode['id'] == parts[1] && number is int) {
        return (section: entry.section, seriesId: seriesId, number: number);
      }
    }
  }
  return null;
}
