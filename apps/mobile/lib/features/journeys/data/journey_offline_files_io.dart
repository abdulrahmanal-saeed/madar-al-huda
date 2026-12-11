import 'dart:convert';
import 'dart:io';

import 'package:crypto/crypto.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;
import 'package:path_provider/path_provider.dart';

import 'journey_offline_files.dart';

JourneyOfflineFiles createJourneyOfflineFiles(Ref ref) {
  final client = http.Client();
  ref.onDispose(client.close);
  return JourneyDeviceStorage(getApplicationSupportDirectory, client);
}

/// The Tafsir Journey's id; its files predate the shared folder and stay
/// where its own screen reads them.
const _tafsirId = 'quran-tafsir';

/// Session documents under `journeys-offline-v1/sessions/<journey>/`, media
/// in `journeys-offline-v1/media/` by digest, and a manifest of which
/// session uses which media. The Tafsir Journey's own folder
/// (`tafsir-journey-v1`) is read for media it already saved, counted in the
/// storage total, and removed only when the learner removes that journey.
class JourneyDeviceStorage implements JourneyOfflineFiles {
  JourneyDeviceStorage(this.directory, this.client, {DateTime Function()? now})
    : clock = now ?? DateTime.now;

  final Future<Directory> Function() directory;
  final http.Client client;
  final DateTime Function() clock;
  static const offlineWindow = Duration(days: 7);
  static const _timeout = Duration(seconds: 30);
  static const _maxSessionBytes = 512 * 1024;

  Future<void> _queue = Future.value();
  final _downloads = <String, Future<void>>{};
  final _verified = <String, (int, DateTime)>{};

  @override
  bool get available => true;

  Future<Directory> _root() async =>
      Directory('${(await directory()).path}/journeys-offline-v1');
  Future<Directory> _legacy() async =>
      Directory('${(await directory()).path}/tafsir-journey-v1');

  Future<File> _session(String journeyId, String sessionId) async {
    if (!isOfflineSessionId(journeyId) || !isOfflineSessionId(sessionId)) {
      throw ArgumentError('Invalid journey or session id');
    }
    return File('${(await _root()).path}/sessions/$journeyId/$sessionId.json');
  }

  Future<File> _poolMedia(String fileName) async =>
      File('${(await _root()).path}/media/$fileName');
  Future<File> _legacyMedia(String fileName) async =>
      File('${(await _legacy()).path}/media/$fileName');

  /// Journey id → session id → media file names.
  Future<Map<String, Map<String, List<String>>>> _manifest() async {
    final file = File('${(await _root()).path}/manifest.json');
    try {
      if (!await file.exists()) return {};
      final data = jsonDecode(await file.readAsString());
      if (data is! Map || data['version'] != 1 || data['journeys'] is! Map) {
        return {};
      }
      return {
        for (final MapEntry(:key, :value) in (data['journeys'] as Map).entries)
          if (key is String && value is Map)
            key: {
              for (final MapEntry(key: session, value: media) in value.entries)
                if (session is String && media is List)
                  session: [...media.whereType<String>()],
            },
      };
    } on Object {
      return {};
    }
  }

  Future<void> _writeManifest(Map<String, Map<String, List<String>>> m) async {
    final root = await _root();
    await root.create(recursive: true);
    final target = File('${root.path}/manifest.json');
    final staged = File('${target.path}.part');
    await staged.writeAsString(
      jsonEncode({'version': 1, 'journeys': m}),
      flush: true,
    );
    await staged.rename(target.path);
  }

  /// Runs manifest changes one after another.
  Future<T> _serial<T>(Future<T> Function() action) {
    final result = _queue.then((_) => action());
    _queue = result.then<void>((_) {}, onError: (Object _, StackTrace _) {});
    return result;
  }

  bool _expired(DateTime modified) =>
      clock().difference(modified) > offlineWindow;

  @override
  Future<String?> readSession(String journeyId, String sessionId) async {
    try {
      final file = await _session(journeyId, sessionId);
      if (!await file.exists()) return null;
      if (_expired(await file.lastModified()) ||
          await file.length() > _maxSessionBytes) {
        await file.delete();
        return null;
      }
      return await file.readAsString();
    } on FileSystemException {
      return null;
    }
  }

  @override
  Future<void> saveSession(JourneyOfflineSession session) {
    // Defense in depth: drafts and private documents never go to disk.
    if (!offlineLicensed(session)) {
      throw const FormatException(
        'This journey session is not licensed for download',
      );
    }
    return _serial(() async {
      final target = await _session(session.journeyId, session.sessionId);
      await target.parent.create(recursive: true);
      final staged = File('${target.path}.part');
      try {
        await staged.writeAsString(session.json, flush: true);
        await staged.rename(target.path);
        await target.setLastModified(clock());
      } finally {
        if (await staged.exists()) await staged.delete();
      }
      final manifest = await _manifest();
      (manifest[session.journeyId] ??= {})[session.sessionId] = [
        for (final item in session.media)
          if (item.valid) item.fileName,
      ];
      await _writeManifest(manifest);
    });
  }

  @override
  Future<void> confirm(JourneyOfflineSession session) async {
    try {
      if (await readSession(session.journeyId, session.sessionId) !=
          session.json) {
        return;
      }
      final file = await _session(session.journeyId, session.sessionId);
      await file.setLastModified(clock());
      for (final item in session.media) {
        if (!item.valid) continue;
        final pooled = await _poolMedia(item.fileName);
        if (await pooled.exists() && await mediaFile(item) != null) {
          await pooled.setLastModified(clock());
          _verified[item.fileName] = (
            await pooled.length(),
            await pooled.lastModified(),
          );
        }
      }
    } on FileSystemException {
      // The next check reads the files again.
    }
  }

  /// [file] when it is the exact, unexpired media; otherwise null. A bad
  /// pooled copy is deleted; the Tafsir Journey's own copy is left alone.
  Future<Uri?> _check(
    File file,
    JourneyOfflineMedia media, {
    required bool owned,
  }) async {
    if (!await file.exists()) return null;
    final modified = await file.lastModified();
    final length = await file.length();
    final ok =
        !_expired(modified) &&
        length == media.bytes &&
        (_verified[media.fileName] == (length, modified) ||
            (await sha256.bind(file.openRead()).first).toString() ==
                media.digest);
    if (!ok) {
      _verified.remove(media.fileName);
      if (owned) await file.delete();
      return null;
    }
    _verified[media.fileName] = (length, modified);
    return file.uri;
  }

  @override
  Future<Uri?> mediaFile(JourneyOfflineMedia media) async {
    if (!media.valid) return null;
    try {
      return await _check(
            await _poolMedia(media.fileName),
            media,
            owned: true,
          ) ??
          await _check(await _legacyMedia(media.fileName), media, owned: false);
    } on FileSystemException {
      return null;
    }
  }

  @override
  Future<void> saveMedia(JourneyOfflineMedia media) => _downloads.putIfAbsent(
    media.fileName,
    () => _download(media).whenComplete(() {
      _downloads.remove(media.fileName);
    }),
  );

  Future<void> _download(JourneyOfflineMedia media) async {
    if (!media.valid) throw const FormatException('Invalid journey media');
    if (await mediaFile(media) != null) return; // Already on the device.
    final request = http.Request('GET', media.url)..followRedirects = false;
    final response = await client.send(request).timeout(_timeout);
    final mime = response.headers['content-type']?.split(';').first.trim();
    if (response.statusCode != 200 ||
        mime != (media.video ? 'video/mp4' : 'audio/mpeg') ||
        (response.contentLength != null &&
            response.contentLength != media.bytes)) {
      await response.stream.listen(null).cancel();
      throw const FormatException('Unexpected journey media response');
    }
    final target = await _poolMedia(media.fileName);
    await target.parent.create(recursive: true);
    final staged = File('${target.path}.part');
    var written = 0;
    try {
      final sink = staged.openWrite();
      try {
        await sink.addStream(
          response.stream.timeout(_timeout).map((chunk) {
            written += chunk.length;
            if (written > media.bytes) {
              throw const FormatException('Media exceeded its declared size');
            }
            return chunk;
          }),
        );
      } finally {
        await sink.close();
      }
      if (written != media.bytes ||
          (await sha256.bind(staged.openRead()).first).toString() !=
              media.digest) {
        throw const FormatException('Media failed its integrity check');
      }
      await staged.rename(target.path);
      await target.setLastModified(clock());
      _verified[media.fileName] = (written, await target.lastModified());
    } finally {
      if (await staged.exists()) await staged.delete();
    }
  }

  Future<int> _size(File file) async {
    try {
      return await file.exists() ? await file.length() : 0;
    } on FileSystemException {
      return 0;
    }
  }

  /// Files in [folder] ending with [suffix], leaving out downloads still
  /// under way.
  Future<List<File>> _files(Directory folder, String suffix) async {
    if (!await folder.exists()) return const [];
    return [
      await for (final entity in folder.list())
        if (entity is File &&
            entity.path.endsWith(suffix) &&
            !entity.path.endsWith('.part'))
          entity,
    ];
  }

  String _name(File file) => file.uri.pathSegments.last;

  @override
  Future<JourneyOfflineUsage> usage() => _serial(() async {
    final manifest = await _manifest();
    final users = <String, Set<String>>{};
    for (final MapEntry(key: journey, value: sessions) in manifest.entries) {
      for (final media in sessions.values.expand((list) => list)) {
        (users[media] ??= {}).add(journey);
      }
    }
    final journeys = <String, JourneyOfflineUse>{};
    void add(String journey, int sessions, int bytes) {
      final use = journeys[journey] ?? (sessions: 0, bytes: 0);
      journeys[journey] = (
        sessions: use.sessions + sessions,
        bytes: use.bytes + bytes,
      );
    }

    final root = await _root();
    for (final journey in manifest.keys) {
      final files = await _files(
        Directory('${root.path}/sessions/$journey'),
        '.json',
      );
      var bytes = 0;
      for (final file in files) {
        bytes += await _size(file);
      }
      if (files.isNotEmpty) add(journey, files.length, bytes);
    }
    var shared = 0;
    for (final file in await _files(Directory('${root.path}/media'), '')) {
      final owners = users[_name(file)] ?? const <String>{};
      final bytes = await _size(file);
      if (owners.length == 1) {
        add(owners.single, 0, bytes);
      } else {
        shared += bytes; // Used by several journeys, or by none any more.
      }
    }
    // The Tafsir Journey's own folder.
    final legacy = await _legacy();
    final units = await _files(legacy, '.json');
    var tafsir = 0;
    for (final file in units) {
      tafsir += await _size(file);
    }
    for (final file in await _files(Directory('${legacy.path}/media'), '')) {
      final bytes = await _size(file);
      if ((users[_name(file)] ?? const {}).any((j) => j != _tafsirId)) {
        shared += bytes;
      } else {
        tafsir += bytes;
      }
    }
    if (tafsir > 0) add(_tafsirId, units.length, tafsir);
    return JourneyOfflineUsage(
      journeys: Map.unmodifiable(journeys),
      sharedBytes: shared,
    );
  });

  @override
  Future<void> removeJourney(String journeyId) => _serial(() async {
    if (!isOfflineSessionId(journeyId)) return;
    final manifest = await _manifest()
      ..remove(journeyId);
    final kept = manifest.values
        .expand((sessions) => sessions.values)
        .expand((media) => media)
        .toSet();
    final root = await _root();
    final sessions = Directory('${root.path}/sessions/$journeyId');
    if (await sessions.exists()) await sessions.delete(recursive: true);
    if (journeyId == _tafsirId) {
      // Media another journey still uses moves to the shared folder first.
      final legacy = await _legacy();
      for (final name in kept) {
        final file = await _legacyMedia(name);
        final pooled = await _poolMedia(name);
        if (await file.exists() && !await pooled.exists()) {
          await pooled.parent.create(recursive: true);
          await file.rename(pooled.path);
        }
      }
      if (await legacy.exists()) await legacy.delete(recursive: true);
    }
    for (final file in await _files(Directory('${root.path}/media'), '')) {
      final name = _name(file);
      if (!kept.contains(name)) {
        _verified.remove(name);
        await file.delete();
      }
    }
    await _writeManifest(manifest);
  });
}
