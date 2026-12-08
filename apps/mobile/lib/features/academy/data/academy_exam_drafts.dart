import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/storage/key_value_store.dart';
import '../../../core/storage/storage_providers.dart';
import '../domain/academy_models.dart';

/// Exam attempts in progress, kept on this device so that closing the app or
/// losing the connection does not lose the learner's answers. An attempt holds
/// questions without keys (the server never sends keys before grading), and
/// it is pinned server-side to the exam version it began with, so resuming
/// answers the same version. A draft is removed once graded, or when the
/// server says the attempt can no longer be graded.
class AcademyExamDrafts {
  AcademyExamDrafts(this._store, {DateTime Function()? now})
    : _now = now ?? DateTime.now;

  static const key = 'academy.examDrafts.v1';

  /// The server stops grading an attempt after three days.
  static const maxAge = Duration(days: 3);
  static const _maxDrafts = 8;

  final KeyValueStore _store;
  final DateTime Function() _now;

  Map<String, Object?> _all() {
    try {
      final raw = jsonDecode(_store.getString(key) ?? '{}');
      if (raw is Map) return {for (final e in raw.entries) '${e.key}': e.value};
    } on FormatException {
      // A damaged entry is dropped below.
    }
    return {};
  }

  /// The unfinished attempt at [examId], if any and still gradable.
  ({AcademyExamAttempt attempt, Map<String, String?> answers})? read(
    String examId,
  ) {
    final entry = _all()[examId];
    if (entry is! Map) return null;
    final savedAt = DateTime.tryParse('${entry['savedAt']}');
    if (savedAt == null || _now().difference(savedAt) > maxAge) return null;
    final attempt = AcademyExamAttempt.parse(entry['attempt']);
    if (attempt == null ||
        attempt.examId != examId ||
        attempt.attemptId == null) {
      return null;
    }
    final answers = <String, String?>{};
    final saved = entry['answers'];
    if (saved is Map) {
      for (final q in attempt.questions) {
        final v = saved[q.id];
        if (v is String && v.length <= 256) answers[q.id] = v;
      }
    }
    return (attempt: attempt, answers: answers);
  }

  /// Keeps [attempt] and its current [answers]. Attempts without a server id
  /// cannot be resumed (the server could not tell their version), so they
  /// are not kept.
  Future<void> save(
    AcademyExamAttempt attempt,
    Map<String, String?> answers,
  ) async {
    if (attempt.attemptId == null) return;
    final all = _all()
      ..removeWhere((_, v) {
        final at = v is Map ? DateTime.tryParse('${v['savedAt']}') : null;
        return at == null || _now().difference(at) > maxAge;
      });
    all[attempt.examId] = {
      'savedAt': _now().toUtc().toIso8601String(),
      'attempt': attempt.raw,
      'answers': {
        for (final e in answers.entries)
          if (e.value != null) e.key: e.value,
      },
    };
    while (all.length > _maxDrafts) {
      all.remove(all.keys.first);
    }
    await _store.setString(key, jsonEncode(all));
  }

  Future<void> clear(String examId) async {
    final all = _all();
    if (all.remove(examId) == null) return;
    await _store.setString(key, jsonEncode(all));
  }
}

final academyExamDraftsProvider = Provider<AcademyExamDrafts>(
  (ref) => AcademyExamDrafts(ref.watch(keyValueStoreProvider)),
);
