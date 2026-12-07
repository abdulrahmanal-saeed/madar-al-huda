/// Online exams: the server builds an attempt (questions without keys) and
/// grades it statelessly. Nothing is cached and nothing is stored there; the
/// learner's result is kept on the device only.
library;

import 'dart:async';
import 'dart:convert';

import 'package:http/http.dart' as http;

import '../domain/academy_models.dart';

/// Why an exam could not be taken or graded.
enum AcademyExamFailure { offline, unavailable, rejected, tooManyRequests }

final class AcademyExamException implements Exception {
  const AcademyExamException(this.failure, [this.message]);
  final AcademyExamFailure failure;
  final String? message;
  @override
  String toString() => 'AcademyExamException($failure, $message)';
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
      // Nothing was under way yet: a refusal here means the exam cannot be
      // given now, not that it changed during the attempt.
      if (e.failure == AcademyExamFailure.rejected) {
        throw const AcademyExamException(AcademyExamFailure.unavailable);
      }
      rethrow;
    }
    final attempt = AcademyExamAttempt.parse(body);
    if (attempt == null || attempt.examId != examId) {
      throw const AcademyExamException(AcademyExamFailure.unavailable);
    }
    return attempt;
  }

  /// [answers]: question id → the revision shown and the option chosen
  /// (null when unanswered). Exactly the attempt's questions must be sent.
  Future<AcademyExamResult> grade(
    AcademyExamAttempt attempt,
    Map<String, String?> answers,
  ) async {
    final payload = jsonEncode({
      'examId': attempt.examId,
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
}
