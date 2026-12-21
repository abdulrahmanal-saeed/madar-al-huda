import 'dart:async';
import 'dart:convert';

import 'package:http/http.dart' as http;

/// The pilot reader's side of the review channel (hosting/admin/pilot-review.php).
/// A personal key identifies the reviewer; nothing here publishes a lesson.

final pilotFeedUri = Uri.https('quran.abdulrahmanalsaeed.com', '/admin/', {
  'feed': 'pilot-lessons',
});
final pilotReviewUri = Uri.https('quran.abdulrahmanalsaeed.com', '/admin/', {
  'feed': 'pilot-review',
});

final pilotAddUri = Uri.https('quran.abdulrahmanalsaeed.com', '/admin/', {
  'feed': 'pilot-add',
});
final pilotAudioUploadUri = Uri.https(
  'quran.abdulrahmanalsaeed.com',
  '/admin/',
  {'feed': 'pilot-audio'},
);

Uri pilotAudioPlayUri(String attachmentId) => Uri.https(
  'quran.abdulrahmanalsaeed.com',
  '/admin/',
  {'feed': 'pilot-audio-play', 'id': attachmentId},
);

/// Server-advertised limits for voice notes (safe defaults for older servers).
class PilotAudioLimits {
  const PilotAudioLimits({
    this.maxDuration = const Duration(minutes: 10),
    this.maxBytes = 15 * 1024 * 1024,
    this.maxNoteLength = 2000,
  });

  final Duration maxDuration;
  final int maxBytes;
  final int maxNoteLength;

  static PilotAudioLimits fromJson(Object? json) {
    if (json is Map) {
      final duration = json['maxDurationMs'];
      final bytes = json['maxBytes'];
      final noteLength = json['maxNoteLength'];
      return PilotAudioLimits(
        maxDuration: duration is int && duration > 0
            ? Duration(milliseconds: duration)
            : const Duration(minutes: 10),
        maxBytes: bytes is int && bytes > 0 ? bytes : 15 * 1024 * 1024,
        maxNoteLength: noteLength is int && noteLength > 0 ? noteLength : 2000,
      );
    }
    return const PilotAudioLimits();
  }
}

/// Metadata of one private voice attachment owned by the signed-in tester.
class PilotAudioMeta {
  const PilotAudioMeta({
    required this.id,
    required this.mime,
    required this.format,
    required this.bytes,
    required this.durationMs,
    required this.createdAt,
  });

  final String id;
  final String mime;
  final String format;
  final int bytes;
  final int durationMs;
  final int createdAt;

  Duration get duration => Duration(milliseconds: durationMs);

  static PilotAudioMeta? fromJson(Object? json) {
    if (json case <String, Object?>{
      'id': final String id,
      'bytes': final int bytes,
      'durationMs': final int durationMs,
    }) {
      return PilotAudioMeta(
        id: id,
        mime: json['mime'] is String ? json['mime'] as String : 'audio/mp4',
        format: json['format'] is String ? json['format'] as String : 'm4a',
        bytes: bytes,
        durationMs: durationMs,
        createdAt: json['createdAt'] is int ? json['createdAt'] as int : 0,
      );
    }
    return null;
  }
}

const pilotDecisionNames = {
  'not_started': ('لم تبدأ', 'Not started'),
  'approved': ('سليم', 'Sound'),
  'passed': ('سليم', 'Sound'),
  'changes_requested': ('يحتاج تعديلًا', 'Needs changes'),
  'rejected': ('مرفوض', 'Rejected'),
  'note': ('ملاحظة', 'Note'),
};

/// One recorded note on one exact text, optionally carrying the tester's own
/// private voice attachment metadata.
class PilotReviewEntry {
  const PilotReviewEntry({
    required this.stage,
    required this.decision,
    required this.reviewer,
    required this.notes,
    required this.at,
    this.audio,
  });

  final String stage;
  final String decision;
  final String reviewer;
  final String? notes;
  final int at;
  final PilotAudioMeta? audio;

  static PilotReviewEntry? fromJson(Object? json) {
    if (json case <String, Object?>{
      'stage': final String stage,
      'decision': final String decision,
      'reviewer': final String reviewer,
      'at': final int at,
    }) {
      final notes = json['notes'];
      return PilotReviewEntry(
        stage: stage,
        decision: decision,
        reviewer: reviewer,
        notes: notes is String ? notes : null,
        at: at,
        audio: PilotAudioMeta.fromJson(json['audio']),
      );
    }
    return null;
  }
}

/// The signed-in reviewer, as the server describes them.
class PilotPerson {
  const PilotPerson(this.name, this.role, this.label, this.stage);

  final String name;
  final String role;
  final String label;
  final String stage;

  bool get canJudge => role != 'tester';
}

/// What the server said: who this is and every lesson with its reviews.
class PilotFeed {
  const PilotFeed(
    this.person,
    this.lessons, {
    this.audioLimits = const PilotAudioLimits(),
  });

  final PilotPerson person;
  final List<Map<String, Object?>> lessons;
  final PilotAudioLimits audioLimits;

  static PilotFeed? parse(String raw) {
    try {
      final json = jsonDecode(raw) as Map<String, Object?>;
      final person = json['person'] as Map<String, Object?>;
      return PilotFeed(
        PilotPerson(
          person['name'] as String,
          person['role'] as String,
          person['label'] as String,
          json['stage'] as String,
        ),
        [
          for (final item in (json['lessons'] as List))
            if (item is Map<String, Object?>) item,
        ],
        audioLimits: PilotAudioLimits.fromJson(json['audioLimits']),
      );
    } on FormatException {
      return null;
    } on TypeError {
      return null;
    }
  }
}

enum PilotFetch { updated, unchanged, offline, rejected }

class PilotApi {
  PilotApi(this.client, this.key);

  final http.Client client;
  final String key;

  Map<String, String> get _headers => {'X-Pilot-Key': key};

  /// The feed, or why there is none. `etag` lets the server answer "unchanged".
  Future<(PilotFetch, String?, String?)> fetch({String? etag}) async {
    try {
      final response = await client
          .get(pilotFeedUri, headers: {..._headers, 'If-None-Match': ?etag})
          .timeout(const Duration(seconds: 25));
      return switch (response.statusCode) {
        200 => (
          PilotFetch.updated,
          utf8.decode(response.bodyBytes),
          response.headers['etag'],
        ),
        304 => (PilotFetch.unchanged, null, etag),
        401 => (PilotFetch.rejected, null, null),
        _ => (PilotFetch.offline, null, null),
      };
    } on Object {
      return (PilotFetch.offline, null, null);
    }
  }

  /// Sends one decision. Returns the lesson as it now stands, or the error
  /// code the server gave ("lesson_changed" when the text moved on).
  Future<(Map<String, Object?>?, String?)> review({
    required String lessonId,
    required int version,
    required String hash,
    required String decision,
    String? notes,
  }) async {
    try {
      final response = await client
          .post(
            pilotReviewUri,
            headers: {..._headers, 'Content-Type': 'application/json'},
            body: jsonEncode({
              'lessonId': lessonId,
              'version': version,
              'hash': hash,
              'decision': decision,
              if (notes != null && notes.isNotEmpty) 'notes': notes,
            }),
          )
          .timeout(const Duration(seconds: 25));
      final json = jsonDecode(utf8.decode(response.bodyBytes));
      if (response.statusCode == 200 && json is Map<String, Object?>) {
        if (json['lesson'] case final Map<String, Object?> lesson) {
          return (lesson, null);
        }
      }
      return (
        null,
        json is Map<String, Object?> ? json['error'] as String? : 'error',
      );
    } on Object {
      return (null, 'offline');
    }
  }

  /// Uploads a private voice note (optionally with written text) using
  /// multipart streaming and reports upload progress in bytes.
  Future<(Map<String, Object?>?, String?)> uploadAudio({
    required String path,
    required String lessonId,
    required int version,
    required String hash,
    required String idempotencyKey,
    String? notes,
    void Function(int sent, int total)? onProgress,
  }) async {
    try {
      final request = _ProgressMultipartRequest(
        'POST',
        pilotAudioUploadUri,
        onProgress: onProgress,
      );
      request.headers.addAll(_headers);
      request.fields['lessonId'] = lessonId;
      request.fields['version'] = '$version';
      request.fields['hash'] = hash;
      request.fields['idempotencyKey'] = idempotencyKey;
      if (notes != null && notes.isNotEmpty) request.fields['notes'] = notes;
      request.files.add(
        await http.MultipartFile.fromPath('audio', path, filename: 'voice.m4a'),
      );
      final response = await client
          .send(request)
          .timeout(const Duration(seconds: 120));
      final raw = await response.stream.toBytes().timeout(
        const Duration(seconds: 60),
      );
      final Object? json;
      try {
        json = jsonDecode(utf8.decode(raw));
      } on FormatException {
        return (null, 'error');
      }
      if (response.statusCode == 200 &&
          json is Map<String, Object?> &&
          json['lesson'] is Map<String, Object?>) {
        return (json['lesson'] as Map<String, Object?>, null);
      }
      return (
        null,
        json is Map<String, Object?> ? json['error'] as String? : 'error',
      );
    } on Object {
      return (null, 'offline');
    }
  }

  /// Adds lessons (plain `{"id","ar","en"}` objects). The server checks the
  /// password and the lessons; each result says created, unchanged or refused
  /// with its reasons. The error is the server's code ("wrong_password",
  /// "locked", "not_configured") or "offline".
  Future<(List<Map<String, Object?>>?, String?)> addLessons(
    String password,
    List<Object?> lessons,
  ) async {
    try {
      final response = await client
          .post(
            pilotAddUri,
            headers: {..._headers, 'Content-Type': 'application/json'},
            body: jsonEncode({'password': password, 'lessons': lessons}),
          )
          .timeout(const Duration(seconds: 60));
      final json = jsonDecode(utf8.decode(response.bodyBytes));
      if (response.statusCode == 200 &&
          json is Map<String, Object?> &&
          json['results'] is List) {
        return (
          [
            for (final r in json['results'] as List)
              if (r is Map<String, Object?>) r,
          ],
          null,
        );
      }
      return (
        null,
        json is Map<String, Object?> ? json['error'] as String? : 'error',
      );
    } on Object {
      return (null, 'offline');
    }
  }
}

class _ProgressMultipartRequest extends http.MultipartRequest {
  _ProgressMultipartRequest(super.method, super.url, {this.onProgress});

  final void Function(int sent, int total)? onProgress;

  @override
  http.ByteStream finalize() {
    final inner = super.finalize();
    final total = contentLength;
    var sent = 0;
    final controller = StreamController<List<int>>();
    inner.listen(
      (chunk) {
        sent += chunk.length;
        onProgress?.call(sent, total);
        controller.add(chunk);
      },
      onError: controller.addError,
      onDone: controller.close,
    );
    return http.ByteStream(controller.stream);
  }
}
