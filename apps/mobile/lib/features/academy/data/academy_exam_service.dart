/// Online exams: the server builds an attempt (questions without keys),
/// pins it to the exam version it began with, and grades it once. The
/// learner's result is kept on the device only.
library;

import 'dart:async';
import 'dart:convert';

import 'package:http/http.dart' as http;

import '../domain/academy_models.dart';

/// Why an exam could not be taken or graded. Each server refusal code has
/// its own value, so the learner is told the real reason.
enum AcademyExamFailure {
  /// No connection, or the request timed out.
  offline,

  /// Anything not otherwise classified (bad response, unexpected status).
  unavailable,

  /// The attempt itself was malformed (a client problem).
  rejected,
  tooManyRequests,
  notFound,
  notPublished,

  /// The exam version this attempt answered is no longer available.
  versionNotFound,

  /// The exam has held questions or cannot be built.
  invalidConfiguration,

  /// A question has no valid answer key yet.
  invalidAnswerKey,
  attemptNotFound,
  alreadySubmitted,

  /// The exam opens only after earlier lessons or tracks (checked on device).
  prerequisitesNotMet,
  serverError,
}

/// The server's refusal codes (hosting/admin/academy-exam-runtime.php).
const academyExamFailureCodes = <String, AcademyExamFailure>{
  'EXAM_NOT_FOUND': AcademyExamFailure.notFound,
  'EXAM_NOT_PUBLISHED': AcademyExamFailure.notPublished,
  'EXAM_VERSION_NOT_FOUND': AcademyExamFailure.versionNotFound,
  'INVALID_EXAM_CONFIGURATION': AcademyExamFailure.invalidConfiguration,
  'INVALID_ANSWER_KEY': AcademyExamFailure.invalidAnswerKey,
  'INVALID_QUESTION': AcademyExamFailure.rejected,
  'INVALID_ANSWER': AcademyExamFailure.rejected,
  'BAD_REQUEST': AcademyExamFailure.rejected,
  'PAYLOAD_TOO_LARGE': AcademyExamFailure.rejected,
  'ATTEMPT_NOT_FOUND': AcademyExamFailure.attemptNotFound,
  'ATTEMPT_ALREADY_SUBMITTED': AcademyExamFailure.alreadySubmitted,
  'PREREQUISITES_NOT_MET': AcademyExamFailure.prerequisitesNotMet,
  'RATE_LIMITED': AcademyExamFailure.tooManyRequests,
  'SERVER_ERROR': AcademyExamFailure.serverError,
};

final class AcademyExamException implements Exception {
  const AcademyExamException(this.failure, [this.code]);
  final AcademyExamFailure failure;

  /// The server's code, when it sent one (diagnostics; never shown raw).
  final String? code;
  @override
  String toString() => 'AcademyExamException($failure, $code)';
}

class AcademyExamService {
  AcademyExamService(this._client, this._base);

  final http.Client _client;

  /// The admin endpoint, as for the library feed.
  final Uri _base;

  static const _timeout = Duration(seconds: 10);
  static const _maxResponseBytes = 512 * 1024;

  /// The server refuses larger bodies; checked here so the learner is told
  /// before sending.
  static const maxRequestBytes = 64 * 1024;

  Uri _url(Map<String, String> params) =>
      _base.replace(queryParameters: {..._base.queryParameters, ...params});

  Future<AcademyExamAttempt> start(String examId) async {
    final Object? body;
    try {
      body = await _send(
        http.Request('GET', _url({'feed': 'academy-exam', 'exam': examId})),
      );
    } on AcademyExamException catch (e) {
      // Nothing was under way yet: an unclassified refusal here means the
      // exam cannot be given now, never that it changed during an attempt.
      if (e.failure == AcademyExamFailure.rejected) {
        throw AcademyExamException(AcademyExamFailure.unavailable, e.code);
      }
      rethrow;
    }
    final attempt = AcademyExamAttempt.parse(body);
    if (attempt == null || attempt.examId != examId) {
      throw const AcademyExamException(AcademyExamFailure.unavailable);
    }
    return attempt;
  }

  /// [answers]: question id → the answer (an option id; for several
  /// answers, ordering or matching the canonical text "a,c" / "c,a,b" /
  /// "1:y,2:z"), null when unanswered. Exactly the attempt's questions are
  /// sent. Sending the same attempt again returns the same stored result.
  Future<AcademyExamResult> grade(
    AcademyExamAttempt attempt,
    Map<String, String?> answers,
  ) async {
    final payload = jsonEncode({
      'examId': attempt.examId,
      'attemptId': ?attempt.attemptId,
      'answers': [
        for (final q in attempt.questions)
          {'id': q.id, 'revision': q.revision, 'answer': answers[q.id]},
      ],
    });
    if (utf8.encode(payload).length > maxRequestBytes) {
      throw const AcademyExamException(AcademyExamFailure.rejected);
    }
    final request = http.Request('POST', _url({'feed': 'academy-grade'}))
      ..headers['Content-Type'] = 'application/json'
      ..body = payload;
    final result = AcademyExamResult.parse(await _send(request));
    if (result == null ||
        result.examId != attempt.examId ||
        result.total != attempt.questionCount) {
      throw const AcademyExamException(AcademyExamFailure.unavailable);
    }
    return result;
  }

  Future<Object?> _send(http.Request request) async {
    request
      ..followRedirects = false
      ..headers['Accept'] = 'application/json';
    final http.StreamedResponse response;
    try {
      response = await _client.send(request).timeout(_timeout);
    } on TimeoutException {
      throw const AcademyExamException(AcademyExamFailure.offline);
    } on http.ClientException {
      throw const AcademyExamException(AcademyExamFailure.offline);
    }
    final type = response.headers['content-type']?.split(';').first.trim();
    if (response.statusCode == 429) {
      await response.stream.listen(null).cancel();
      throw const AcademyExamException(AcademyExamFailure.tooManyRequests);
    }
    if (response.statusCode != 200 &&
        response.statusCode != 304 &&
        type == 'application/json') {
      // A refusal names its reason; read the small error body (bounded).
      final code = await _errorCode(response);
      final failure = academyExamFailureCodes[code];
      if (failure != null) throw AcademyExamException(failure, code);
      throw AcademyExamException(
        response.statusCode >= 500
            ? AcademyExamFailure.serverError
            : response.statusCode == 404
            ? AcademyExamFailure.notFound
            : AcademyExamFailure.rejected,
        code,
      );
    }
    if (response.statusCode >= 500) {
      await response.stream.listen(null).cancel();
      throw const AcademyExamException(AcademyExamFailure.serverError);
    }
    if (response.statusCode == 409 || response.statusCode == 422) {
      await response.stream.listen(null).cancel();
      throw const AcademyExamException(AcademyExamFailure.rejected);
    }
    if (response.statusCode != 200 ||
        type != 'application/json' ||
        (response.contentLength ?? 0) > _maxResponseBytes) {
      await response.stream.listen(null).cancel();
      throw const AcademyExamException(AcademyExamFailure.unavailable);
    }
    final bytes = <int>[];
    await for (final chunk in response.stream.timeout(_timeout)) {
      if (bytes.length + chunk.length > _maxResponseBytes) {
        throw const AcademyExamException(AcademyExamFailure.unavailable);
      }
      bytes.addAll(chunk);
    }
    try {
      return jsonDecode(utf8.decode(bytes));
    } on FormatException {
      throw const AcademyExamException(AcademyExamFailure.unavailable);
    }
  }

  static const _maxErrorBytes = 8 * 1024;

  Future<String?> _errorCode(http.StreamedResponse response) async {
    final bytes = <int>[];
    try {
      await for (final chunk in response.stream.timeout(_timeout)) {
        bytes.addAll(chunk);
        if (bytes.length > _maxErrorBytes) return null;
      }
      final body = jsonDecode(utf8.decode(bytes));
      final code = body is Map ? body['code'] : null;
      return code is String && code.length <= 64 ? code : null;
    } on Object {
      return null;
    }
  }
}
