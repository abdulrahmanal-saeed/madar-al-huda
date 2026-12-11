import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../domain/journey_definition.dart';
import 'journey_offline_files_stub.dart'
    if (dart.library.io) 'journey_offline_files_io.dart'
    as platform;

/// A media file a journey session uses. It is saved once, by its digest,
/// and shared by every journey, so a recitation the learner already saved
/// for one journey is not downloaded again for another.
class JourneyOfflineMedia {
  const JourneyOfflineMedia({
    required this.url,
    required this.bytes,
    required this.digest,
    this.video = false,
  });

  final Uri url;
  final int bytes;

  /// SHA-256 of the file, in lowercase hex.
  final String digest;
  final bool video;

  String get fileName => '$digest.${video ? 'mp4' : 'mp3'}';
  bool get valid =>
      RegExp(r'^[a-f0-9]{64}$').hasMatch(digest) &&
      bytes > 0 &&
      url.scheme == 'https';
}

/// One session's published document and the media it uses.
class JourneyOfflineSession {
  const JourneyOfflineSession({
    required this.journeyId,
    required this.sessionId,
    required this.json,
    this.media = const [],
  });

  final String journeyId;
  final String sessionId;
  final String json;
  final List<JourneyOfflineMedia> media;

  int get bytes => utf8.encode(json).length;
}

/// What one journey keeps on the device.
typedef JourneyOfflineUse = ({int sessions, int bytes});

/// Everything the journeys keep on the device. Media shared by several
/// journeys is counted once, in [sharedBytes].
class JourneyOfflineUsage {
  const JourneyOfflineUsage({this.journeys = const {}, this.sharedBytes = 0});

  final Map<String, JourneyOfflineUse> journeys;
  final int sharedBytes;

  int get totalBytes =>
      journeys.values.fold(sharedBytes, (total, use) => total + use.bytes);
  bool get isEmpty => totalBytes == 0;
}

/// The device files of every journey: session documents by journey and
/// session, media in one pool by digest.
abstract interface class JourneyOfflineFiles {
  bool get available;

  /// A saved session's document, or null when none is saved or its offline
  /// window has passed.
  Future<String?> readSession(String journeyId, String sessionId);

  /// Saves a published, offline-licensed session document. Anything else is
  /// refused, so a draft never reaches the disk.
  Future<void> saveSession(JourneyOfflineSession session);

  /// Restarts the offline window of a saved session and its media after the
  /// server has just confirmed the same revision.
  Future<void> confirm(JourneyOfflineSession session);

  /// The saved file, from the shared pool or from a journey that saved it
  /// before the pool existed (the Tafsir Journey), or null.
  Future<Uri?> mediaFile(JourneyOfflineMedia media);
  Future<void> saveMedia(JourneyOfflineMedia media);

  Future<JourneyOfflineUsage> usage();

  /// Removes one journey's saved sessions, and media no other journey uses.
  Future<void> removeJourney(String journeyId);
}

final journeyOfflineFilesProvider = Provider<JourneyOfflineFiles>(
  platform.createJourneyOfflineFiles,
);

/// Session ids follow the journey id rules.
bool isOfflineSessionId(String id) => isJourneyId(id);

/// Whether [json] may be saved for offline use: published, approved,
/// cleared, offline-licensed and about this session.
bool offlineLicensed(
  JourneyOfflineSession session, {
  int maxBytes = 512 * 1024,
}) {
  if (!isJourneyId(session.journeyId) ||
      !isOfflineSessionId(session.sessionId) ||
      session.bytes > maxBytes) {
    return false;
  }
  try {
    final value = jsonDecode(session.json);
    return value is Map &&
        value['visibility'] == 'published' &&
        value['offlineLicensed'] == true &&
        value['editorial'] == 'approved' &&
        value['rights'] == 'cleared' &&
        value['journeyId'] == session.journeyId &&
        value['sessionId'] == session.sessionId;
  } on FormatException {
    return false;
  }
}

/// What a download would save, and its size, worked out before anything is
/// downloaded so the learner sees the size first.
class JourneyOfflinePlan {
  const JourneyOfflinePlan({
    required this.sessions,
    required this.media,
    required this.reusedBytes,
    required this.refused,
  });

  /// Sessions not yet saved in this revision.
  final List<JourneyOfflineSession> sessions;

  /// Media not on the device yet, each once.
  final List<JourneyOfflineMedia> media;

  /// Media the sessions use that is already on the device.
  final int reusedBytes;

  /// Sessions that may not be saved for offline use.
  final int refused;

  int get bytes =>
      sessions.fold(0, (total, s) => total + s.bytes) +
      media.fold(0, (total, m) => total + m.bytes);
  bool get isEmpty => sessions.isEmpty && media.isEmpty;

  static Future<JourneyOfflinePlan> prepare(
    JourneyOfflineFiles files,
    Iterable<JourneyOfflineSession> selection,
  ) async {
    if (!files.available) {
      throw const FormatException('Journey downloads are unavailable');
    }
    final sessions = <JourneyOfflineSession>[];
    final media = <String, JourneyOfflineMedia>{};
    final reused = <String, int>{};
    var refused = 0;
    for (final session in selection) {
      if (!offlineLicensed(session)) {
        refused++;
        continue;
      }
      final saved = await files.readSession(
        session.journeyId,
        session.sessionId,
      );
      if (saved != session.json) {
        sessions.add(session);
      } else {
        await files.confirm(session);
      }
      for (final item in session.media) {
        if (!item.valid ||
            media.containsKey(item.fileName) ||
            reused.containsKey(item.fileName)) {
          continue;
        }
        if (await files.mediaFile(item) == null) {
          media[item.fileName] = item;
        } else {
          reused[item.fileName] = item.bytes;
        }
      }
    }
    return JourneyOfflinePlan(
      sessions: List.unmodifiable(sessions),
      media: List.unmodifiable(media.values),
      reusedBytes: reused.values.fold(0, (total, bytes) => total + bytes),
      refused: refused,
    );
  }

  /// Saves everything; returns how many files failed.
  Future<int> save(JourneyOfflineFiles files) async {
    var failed = 0;
    for (final item in media) {
      try {
        await files.saveMedia(item);
      } on Exception {
        failed++;
      }
    }
    for (final session in sessions) {
      try {
        await files.saveSession(session);
      } on Exception {
        failed++;
      }
    }
    return failed;
  }
}
