/// Protocol 3 delivery for the published Academy.
///
/// Protocol 2 shipped the whole academy in one snapshot: every lesson, quiz,
/// card, activity and exam was downloaded at startup and the snapshot had a
/// hard 16 MiB ceiling. This loader reads the light manifest, then one page of
/// lesson summaries per track, then one file per lesson — and keeps a file per
/// lesson with its revision, so a second start (or a later update) only asks
/// for what changed. A failed or interrupted update leaves the previous files
/// untouched: the last complete lesson is what the learner keeps.
///
/// Nothing here downloads audio or video; media stays behind its own button.
library;

import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:path_provider/path_provider.dart';

import 'hosted_feed.dart';

final academyV3SyncProvider = Provider<AcademyV3Sync>((ref) {
  final feed = ref.watch(hostedFeedProvider);
  return AcademyV3Sync(feed, getApplicationSupportDirectory);
});

class AcademyV3Sync {
  AcademyV3Sync(this._feed, this._directory);

  final HostedFeed _feed;
  final Future<Directory> Function() _directory;

  static const schema = 3;
  static const pageSize = 50;
  static const _lessonCachePrefix = 'madar-academy-v3-lesson-';
  static const _indexName = 'madar-academy-v3-index.json';
  static const _catalogName = 'madar-academy-v3-catalog.json';
  static const _concurrency = 4;
  static const _attempts = 3;

  /// Reads every published lesson through protocol 3 and returns the catalogue
  /// in the shape `AcademyCatalog.fromFeed` already understands, or null when
  /// the server does not speak protocol 3 (an older deployment).
  ///
  /// The index remembers the manifest, the track listing and the published
  /// revision of every lesson file, so a run with no change downloads nothing
  /// and a run without a network still assembles what is on disk.
  Future<Map<String, Object?>?> assemble(Uri base) async {
    final index = await _readIndex(base);
    // Published revisions read from the track pages of this run: a lesson whose
    // published revision moved is fetched again even when its file exists.
    final expected = <String, int>{};
    final savedManifest = index['manifest'];
    final manifest = await _fetch(base, 'academy-manifest', {
      'v': '$schema',
    }, index['manifestEtag'] as String?);
    if (manifest == null && savedManifest != null) {
      final previous = await saved(base);
      if (previous?['complete'] == true) return previous;
    }
    final Map<Object?, Object?>? data = manifest != null
        ? manifest['data'] as Map<Object?, Object?>?
        : (savedManifest is Map<Object?, Object?> ? savedManifest : null);
    if (data == null) return null;
    if (data['schema'] != schema) return null;
    final manifestEtag =
        manifest?['etag'] as String? ?? index['manifestEtag'] as String?;

    final savedTracks = index['tracks'];
    final trackIds = <String, Map<String, List<String>>>{};
    final planned = <String, Object?>{};
    planned.addAll(
      (data['planned'] as Map<Object?, Object?>? ?? const {}).map(
        (key, value) => MapEntry('$key', value),
      ),
    );

    var complete = true;
    final levelList = (data['levels'] as List? ?? const []);
    for (final level in levelList.whereType<Map<Object?, Object?>>()) {
      final code = level['code'];
      if (code is! String) continue;
      final perTrack = <String, List<String>>{};
      trackIds[code] = perTrack;
      for (final track
          in (level['tracks'] as List<Object?>? ?? const [])
              .whereType<Map<Object?, Object?>>()) {
        final trackCode = track['code'];
        if (trackCode is! String) continue;
        final ids = <String>[];
        final revisions = <String, int>{};
        var page = 0;
        var pages = 1;
        var served = true;
        while (page < pages && page < 1000) {
          final response = await _fetchTrack(base, {
            'level': code,
            'track': trackCode,
            'page': '$page',
            'size': '$pageSize',
          });
          final body = response?['data'];
          if (body is! Map ||
              body['level'] != code ||
              body['track'] != trackCode ||
              body['page'] != page) {
            served = false;
            break;
          }
          pages = body['pages'] is int ? body['pages'] as int : 1;
          for (final item
              in (body['items'] as List<Object?>? ?? const [])
                  .whereType<Map<Object?, Object?>>()) {
            final id = item['id'];
            if (id is! String) continue;
            ids.add(id);
            final revision = item['revision'];
            if (revision is int) {
              revisions[id] = revision;
            }
          }
          page++;
        }
        final advertised = track['lessons'];
        if (advertised is int && ids.length != advertised) served = false;
        if (ids.toSet().length != ids.length || revisions.length != ids.length) {
          served = false;
        }
        if (!served) {
          complete = false;
          final cached = (savedTracks is Map<Object?, Object?>
              ? savedTracks[code]
              : null);
          final cachedIds = (cached is Map<Object?, Object?>
              ? cached[trackCode]
              : null);
          if (cachedIds is List) {
            perTrack[trackCode] = [
              for (final id in cachedIds)
                if (id is String) id,
            ];
          }
          continue;
        }
        perTrack[trackCode] = ids;
        expected.addAll(revisions);
      }
    }
    if (trackIds.values.every((tracks) => tracks.isEmpty)) return null;

    final seen = <String, Map<String, Object?>>{};
    final missing = <String>[];
    for (final perTrack in trackIds.values) {
      for (final ids in perTrack.values) {
        for (final id in ids) {
          final cached = await _readLesson(base, id, expected[id], index);
          if (cached != null) {
            seen[id] = cached;
          } else {
            missing.add(id);
          }
        }
      }
    }

    final fetched = <String, Map<String, Object?>>{};
    final queue = missing.toList();
    final failed = <String>{};
    while (queue.isNotEmpty) {
      final batch = queue.take(_concurrency).toList();
      queue.removeRange(0, batch.length);
      await Future.wait(
        batch.map((id) async {
          final entry = await _fetchLesson(base, id, expected[id]);
          if (entry == null) {
            failed.add(id);
          } else {
            fetched[id] = entry;
          }
        }),
      );
    }
    if (failed.isNotEmpty) complete = false;
    final counts = data['counts'];
    if (counts is Map && counts['lessons'] is int) {
      if (seen.length + fetched.length != counts['lessons']) complete = false;
    }

    final lessonsOut = <String, Map<String, Map<String, Object?>>>{};
    final keysOut = <String, Map<String, Map<String, Object?>>>{};
    for (final perTrack in trackIds.values) {
      for (final ids in perTrack.values) {
        for (final id in ids) {
          final entry = fetched[id] ?? seen[id];
          if (entry == null) continue;
          final level = entry['level'];
          final track = entry['track'];
          if (level is! String || track is! String || entry['lesson'] is! Map) {
            complete = false;
            continue;
          }
          final body = Map<String, Object?>.from(entry);
          final entryKeys = body.remove('quizKeys');
          body.remove('level');
          body.remove('track');
          body.remove('schema');
          body.remove('protocol');
          body.remove('id');
          lessonsOut
                  .putIfAbsent(level, () => <String, Map<String, Object?>>{})
                  .putIfAbsent(track, () => <String, Object?>{})[id] =
              body;
          if (entryKeys is Map) {
            final target = keysOut
                .putIfAbsent(level, () => <String, Map<String, Object?>>{})
                .putIfAbsent(track, () => <String, Object?>{});
            for (final key in entryKeys.entries) {
              if (key.key is String) target['${key.key}'] = key.value;
            }
          }
        }
      }
    }

    final exams = <String, Object?>{};
    for (final exam
        in (data['exams'] as List<Object?>? ?? const [])
            .whereType<Map<Object?, Object?>>()) {
      final id = exam['id'];
      if (id is String) exams[id] = Map<String, Object?>.from(exam);
    }

    final catalog = <String, Object?>{
      'complete': complete,
      'catalog': {'schema': 3, 'levels': trackIds, 'planned': planned},
      'exams': exams,
      'lessons': lessonsOut,
      'quizKeys': keysOut,
    };

    // Only a complete pass replaces the index and the saved catalogue; an
    // interrupted one keeps every file it already validated and retries later.
    if (complete) {
      await _writeIndex(base, {
        'url': base.toString(),
        'contentVersion': data['contentVersion'],
        'manifestEtag': manifestEtag,
        'manifest': data,
        'tracks': trackIds,
        'lessons': {
          for (final entry in {...seen, ...fetched}.entries)
            entry.key: entry.value['revision'],
        },
      });
      await _writeFile(_catalogName, {
        'url': base.toString(),
        'version': data['contentVersion'],
        'body': jsonEncode(catalog),
      });
    }
    // Never replace a complete catalogue in the UI with a partial response.
    // Fresh installs may show available lessons while retrying the missing ones.
    if (!complete) {
      final previous = await saved(base);
      if (previous != null) return {...previous, 'complete': false};
    }
    return catalog;
  }

  /// The catalogue saved by the last complete pass, for reading without a network.
  Future<Map<String, Object?>?> saved(Uri base) async {
    final file = await _file(_catalogName);
    if (!await file.exists()) return null;
    try {
      final cache = jsonDecode(await file.readAsString());
      if (cache is! Map || cache['url'] != base.toString()) return null;
      final body = jsonDecode(cache['body'] as String);
      return body is Map ? Map<String, Object?>.from(body) : null;
    } on Object {
      return null;
    }
  }

  /// Bytes the saved Academy occupies (lesson files, index and catalogue).
  Future<int> sizeBytes() async {
    final directory = await _directory();
    if (!await directory.exists()) return 0;
    var total = 0;
    await for (final entry in directory.list(followLinks: false)) {
      final name = entry.uri.pathSegments.last;
      if (entry is File &&
          (name.startsWith(_lessonCachePrefix) ||
              name == _indexName ||
              name == _catalogName)) {
        total += await entry.length();
      }
    }
    return total;
  }

  /// Removes the saved lessons and their index. Learner progress lives in
  /// another database and is not touched.
  Future<int> clear() async {
    final directory = await _directory();
    if (!await directory.exists()) return 0;
    var removed = 0;
    await for (final entry in directory.list(followLinks: false)) {
      final name = entry.uri.pathSegments.last;
      if (entry is File &&
          (name.startsWith(_lessonCachePrefix) ||
              name == _indexName ||
              name == _catalogName)) {
        try {
          await entry.delete();
          removed++;
        } on FileSystemException {
          // Left for the next attempt.
        }
      }
    }
    return removed;
  }

  Future<File> _file(String name) async =>
      File('${(await _directory()).path}/$name');

  Future<Map<String, Object?>> _readIndex(Uri base) async {
    final file = await _file(_indexName);
    if (!await file.exists()) return const {};
    try {
      final raw = jsonDecode(await file.readAsString());
      if (raw is! Map || raw['url'] != base.toString()) return const {};
      return Map<String, Object?>.from(raw);
    } on Object {
      return const {};
    }
  }

  Future<void> _writeIndex(Uri base, Map<String, Object?> index) async {
    try {
      await _writeFile(_indexName, index);
    } on FileSystemException {
      // The next pass rebuilds it.
    }
  }

  Future<Map<String, Object?>?> _readLesson(
    Uri base,
    String id,
    int? expectedRevision,
    Map<String, Object?> index,
  ) async {
    final revisions = index['lessons'];
    // A verified lesson file can be reused after an interrupted first sync,
    // even before there is a complete index. The track revision is authoritative.
    final revision = expectedRevision ??
        (revisions is Map ? revisions[id] : null);
    if (revision is! int) return null;
    final file = await _file('$_lessonCachePrefix$id.json');
    if (!await file.exists()) return null;
    try {
      final raw = jsonDecode(await file.readAsString());
      if (raw is! Map || raw['url'] != base.toString()) return null;
      if (raw['revision'] != revision) return null;
      final body = jsonDecode(raw['body'] as String);
      if (body is! Map) return null;
      final entry = Map<String, Object?>.from(body);
      if (entry['revision'] != revision ||
          entry['id'] != id ||
          entry['lesson'] is! Map) {
        return null;
      }
      return entry;
    } on Object {
      return null;
    }
  }

  Future<Map<String, Object?>?> _fetchTrack(
    Uri base,
    Map<String, String> query,
  ) async {
    for (var attempt = 0; attempt < _attempts; attempt++) {
      final response = await _fetch(base, 'academy-track', query, null);
      if (response != null) return response;
      await Future<void>.delayed(Duration(milliseconds: 300 * (attempt + 1)));
    }
    return null;
  }

  Future<Map<String, Object?>?> _fetchLesson(
    Uri base,
    String id,
    int? expectedRevision,
  ) async {
    for (var attempt = 0; attempt < _attempts; attempt++) {
      final response = await _fetch(base, 'academy-lesson', {'id': id}, null);
      final data = response?['data'];
      if (data is Map &&
          data['id'] == id &&
          data['lesson'] is Map &&
          data['revision'] is int &&
          (expectedRevision == null || data['revision'] == expectedRevision)) {
        final entry = Map<String, Object?>.from(data);
        final revision = entry['revision'];
        if (revision is int) {
          try {
            await _writeFile('$_lessonCachePrefix$id.json', {
              'url': base.toString(),
              'revision': revision,
              'body': jsonEncode(entry),
            });
          } on FileSystemException {
            // A lesson still works from memory when the disk is full.
          }
        }
        return entry;
      }
      if (response != null && response['fatal'] == true) return null;
      await Future<void>.delayed(Duration(milliseconds: 300 * (attempt + 1)));
    }
    return null;
  }

  /// One JSON document: `{data, etag}`; null when the server answered 304 or
  /// the request failed. `fatal` marks a refusal that a retry cannot fix.
  Future<Map<String, Object?>?> _fetch(
    Uri base,
    String feed,
    Map<String, String> query,
    String? etag,
  ) async {
    final url = base.replace(queryParameters: {'feed': feed, ...query});
    try {
      final response = await _feed.fetchJson(url, etag);
      if (response == null) return null;
      final body = jsonDecode(response.body);
      if (body is! Map || body['error'] != null) {
        return (body is Map && body['code'] == 'NOT_FOUND')
            ? const {'fatal': true}
            : null;
      }
      return {'data': body, 'etag': response.etag};
    } on Object {
      return null;
    }
  }

  Future<void> _writeFile(String name, Map<String, Object?> payload) async {
    final file = await _file(name);
    Directory? staging;
    try {
      staging = await file.parent.createTemp('academy-v3-');
      final pending = File('${staging.path}/content.json');
      await pending.writeAsString(jsonEncode(payload), flush: true);
      await pending.rename(file.path);
    } finally {
      try {
        await staging?.delete(recursive: true);
      } on FileSystemException {
        // Ignored: the temporary folder is harmless.
      }
    }
  }
}
