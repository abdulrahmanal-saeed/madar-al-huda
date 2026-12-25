import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:path_provider/path_provider.dart';

import '../../../core/content/hosted_feed.dart';
import '../domain/lesson_markup.dart';
import 'remote_journeys.dart';

/// How much of one journey is kept on the phone for reading offline.
class JourneyReadingState {
  const JourneyReadingState({this.saved = 0, this.total = 0, this.bytes = 0});

  final int saved;
  final int total;
  final int bytes;

  bool get complete => total > 0 && saved >= total;
}

/// Keeps a released journey's lessons, and a story's pictures, on the phone.
/// The lessons are the same copies the session page reads, so a saved lesson
/// is still refreshed when the phone is online.
class JourneyReading {
  JourneyReading(this._feed, this._directory);

  final HostedFeed _feed;
  final Future<Directory> Function() _directory;

  static const _together = 4;
  static const _pictureLimit = 2 * 1024 * 1024;

  File _lesson(Directory base, String journey, String session) =>
      File('${base.path}/${journeySessionCacheName(journey, session)}.json');

  Directory _folder(Directory base, String journey) =>
      Directory('${base.path}/journey-reading/$journey');

  File _list(Directory base, String journey) =>
      File('${_folder(base, journey).path}/saved.json');

  Future<Set<String>> _saved(Directory base, String journey) async {
    try {
      final list = jsonDecode(await _list(base, journey).readAsString());
      return {...(list as List).whereType<String>()};
    } on Object {
      return {};
    }
  }

  Future<JourneyReadingState> state(
    String journey,
    List<String> sessions,
  ) async {
    final base = await _directory();
    final listed = await _saved(base, journey);
    var saved = 0;
    var bytes = 0;
    for (final session in sessions) {
      if (!listed.contains(session)) continue;
      final file = _lesson(base, journey, session);
      if (!await file.exists()) continue;
      saved++;
      bytes += await file.length();
    }
    if (saved > 0) {
      for (final file in (await pictures(journey)).values) {
        bytes += await File.fromUri(file).length();
      }
    }
    return JourneyReadingState(
      saved: saved,
      total: sessions.length,
      bytes: bytes,
    );
  }

  /// The pictures of [journey] already on the phone, by file name.
  Future<Map<String, Uri>> pictures(String journey) async {
    final folder = _folder(await _directory(), journey);
    if (!await folder.exists()) return const {};
    return {
      await for (final entry in folder.list())
        if (entry is File)
          if (entry.uri.pathSegments.last case final name
              when journeyPicture(journey, name) != null)
            name: entry.uri,
    };
  }

  /// Saves every session not saved yet, a few at a time, and returns how
  /// many could not be saved. What is saved stays when it is stopped.
  Future<int> download(
    String journey,
    List<String> sessions, {
    required void Function(int saved) onSaved,
    required bool Function() stopped,
  }) async {
    final base = await _directory();
    await _folder(base, journey).create(recursive: true);
    final wanted = sessions.toSet();
    final saved = (await _saved(base, journey))
      ..removeWhere(
        (id) =>
            !wanted.contains(id) || !_lesson(base, journey, id).existsSync(),
      );
    final waiting = [
      for (final id in sessions)
        if (!saved.contains(id)) id,
    ];
    var next = 0;
    var failedInARow = 0;
    var writing = Future<void>.value();
    Future<void> keep() => writing = writing.then(
      (_) => _list(base, journey).writeAsString(jsonEncode([...saved])),
    );
    Future<void> worker() async {
      // Several failures in a row mean there is no connection.
      while (!stopped() && next < waiting.length && failedInARow < 5) {
        final id = waiting[next++];
        if (await _one(base, journey, id)) {
          failedInARow = 0;
          saved.add(id);
          onSaved(saved.length);
          if (saved.length % 20 == 0) await keep();
        } else {
          failedInARow++;
        }
      }
    }

    onSaved(saved.length);
    try {
      await Future.wait([for (var i = 0; i < _together; i++) worker()]);
    } finally {
      await keep();
    }
    return stopped() ? 0 : wanted.length - saved.length;
  }

  Future<bool> _one(Directory base, String journey, String session) async {
    try {
      final content = await _feed.load<JourneySessionContent?>(
        url: journeySessionUrl(journey, session),
        cacheName: journeySessionCacheName(journey, session),
        preferCache: true,
        decode: (raw) => JourneySessionContent.parse(
          raw,
          journeyId: journey,
          sessionId: session,
        ),
        fallback: () async => null,
      );
      if (content == null || !await _lesson(base, journey, session).exists()) {
        return false;
      }
      for (final document in content.documents) {
        if (document.kind != 'story') continue;
        final story = LessonDocument.parse(document.text, story: true);
        for (final picture
            in story?.blocks.whereType<LessonPicture>() ??
                const <LessonPicture>[]) {
          if (!await _picture(base, journey, picture.file)) return false;
        }
      }
      return true;
    } on Object {
      return false;
    }
  }

  /// Pictures being fetched now, so two stories that share one wait for the
  /// same download.
  final _fetching = <String, Future<bool>>{};

  Future<bool> _picture(Directory base, String journey, String name) {
    final path = '${_folder(base, journey).path}/$name';
    return _fetching[path] ??= _fetchPicture(journey, name, path).whenComplete(
      () {
        _fetching.remove(path);
      },
    );
  }

  Future<bool> _fetchPicture(String journey, String name, String path) async {
    final url = journeyPicture(journey, name);
    if (url == null) return true;
    final file = File(path);
    if (await file.exists()) return true;
    final bytes = await _feed.fetchPicture(url, max: _pictureLimit);
    if (bytes == null) return false;
    final part = File('$path.part');
    await part.writeAsBytes(bytes, flush: true);
    await part.rename(path);
    return true;
  }

  Future<void> remove(String journey, List<String> sessions) async {
    final base = await _directory();
    for (final session in sessions) {
      final file = _lesson(base, journey, session);
      if (await file.exists()) await file.delete();
    }
    final folder = _folder(base, journey);
    if (await folder.exists()) await folder.delete(recursive: true);
  }
}

final journeyReadingProvider = Provider<JourneyReading>(
  (ref) => JourneyReading(
    ref.watch(hostedFeedProvider),
    getApplicationSupportDirectory,
  ),
);

/// The released journeys the owner allows to be kept offline; none on the
/// web, which keeps no files.
final offlineJourneysProvider = FutureProvider<List<RemoteJourney>>((
  ref,
) async {
  if (kIsWeb) return const [];
  final journeys = await ref.watch(remoteJourneysProvider.future);
  return [
    for (final journey in journeys)
      if (journey.offline) journey,
  ];
});

List<String> _sessionsOf(RemoteJourney journey) => [
  for (final session in journey.definition.sessions) session.id,
];

/// What is saved of one journey, or null when it cannot be saved.
final journeyReadingStateProvider = FutureProvider.autoDispose
    .family<JourneyReadingState?, String>((ref, id) async {
      final journeys = await ref.watch(offlineJourneysProvider.future);
      final journey = journeys.where((journey) => journey.id == id).firstOrNull;
      if (journey == null) return null;
      return ref.watch(journeyReadingProvider).state(id, _sessionsOf(journey));
    });

/// The saved pictures of one journey, so a story shows them offline.
final journeySavedPicturesProvider = FutureProvider.autoDispose
    .family<Map<String, Uri>, String>(
      (ref, id) => kIsWeb
          ? Future.value(const {})
          : ref.watch(journeyReadingProvider).pictures(id),
    );

/// A journey download in this run of the app.
class JourneyDownload {
  const JourneyDownload({
    required this.saved,
    required this.total,
    this.running = true,
    this.failed = 0,
  });

  final int saved;
  final int total;
  final bool running;
  final int failed;
}

/// Downloads go on when the page that started them is left.
class JourneyDownloads extends Notifier<Map<String, JourneyDownload>> {
  final _stopping = <String>{};

  @override
  Map<String, JourneyDownload> build() => const {};

  void stop(String id) => _stopping.add(id);

  Future<void> start(String id) async {
    if (state[id]?.running == true) return;
    _stopping.remove(id);
    final journeys = await ref.read(offlineJourneysProvider.future);
    final journey = journeys.where((journey) => journey.id == id).firstOrNull;
    if (journey == null) return;
    final sessions = _sessionsOf(journey);
    void show(int saved, {bool running = true, int failed = 0}) => state = {
      ...state,
      id: JourneyDownload(
        saved: saved,
        total: sessions.length,
        running: running,
        failed: failed,
      ),
    };
    var saved = 0;
    show(saved);
    var failed = sessions.length;
    try {
      failed = await ref
          .read(journeyReadingProvider)
          .download(
            id,
            sessions,
            onSaved: (count) => show(saved = count),
            stopped: () => _stopping.contains(id),
          );
    } on Object {
      failed = sessions.length - saved;
    }
    show(saved, running: false, failed: failed);
    ref.invalidate(journeyReadingStateProvider(id));
    ref.invalidate(journeySavedPicturesProvider(id));
  }

  Future<void> remove(String id) async {
    final journeys = await ref.read(offlineJourneysProvider.future);
    final journey = journeys.where((journey) => journey.id == id).firstOrNull;
    if (journey == null) return;
    await ref.read(journeyReadingProvider).remove(id, _sessionsOf(journey));
    state = {...state}..remove(id);
    ref.invalidate(journeyReadingStateProvider(id));
    ref.invalidate(journeySavedPicturesProvider(id));
  }
}

final journeyDownloadsProvider =
    NotifierProvider<JourneyDownloads, Map<String, JourneyDownload>>(
      JourneyDownloads.new,
    );
