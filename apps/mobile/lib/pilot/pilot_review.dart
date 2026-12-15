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

/// The stages a person can speak for, in the order the dashboard shows them.
const pilotStageNames = {
  'human_scholarly_review': ('شرعي', 'Scholarly'),
  'human_language_review': ('لغوي', 'Language'),
  'translation_review': ('الترجمة', 'Translation'),
};

const pilotDecisionNames = {
  'not_started': ('لم تبدأ', 'Not started'),
  'approved': ('سليم', 'Sound'),
  'passed': ('سليم', 'Sound'),
  'changes_requested': ('يحتاج تعديلًا', 'Needs changes'),
  'rejected': ('مرفوض', 'Rejected'),
  'note': ('ملاحظة', 'Note'),
};

/// One recorded decision or note on one exact text.
class PilotReviewEntry {
  const PilotReviewEntry({
    required this.stage,
    required this.decision,
    required this.reviewer,
    required this.notes,
    required this.at,
  });

  final String stage;
  final String decision;
  final String reviewer;
  final String? notes;
  final int at;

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
  const PilotFeed(this.person, this.lessons);

  final PilotPerson person;
  final List<Map<String, Object?>> lessons;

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
