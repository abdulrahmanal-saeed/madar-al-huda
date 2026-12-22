import 'dart:convert';

import '../core/learning/spaced_review.dart';
import '../core/storage/sync_rows.dart' show SyncRow;
import '../features/academy/data/academy_user_store.dart';
import '../features/academy/domain/academy_review.dart';

/// A made-up learner of the private screen preview (M4-13): the Academy
/// store kept in memory, so a new and an advanced learner can be tried in a
/// browser. Nothing is read from or written to any device.
class MemoryLearner implements AcademyUserStore {
  MemoryLearner();

  /// [source] is `{lessons: [id], quizzes: [passed], exams: [passed]}`, each
  /// passed one `{id, version, score, total, passMark}`, made by the server
  /// from the content being previewed.
  factory MemoryLearner.from(String source, DateTime now) {
    final store = MemoryLearner();
    final data = jsonDecode(source);
    if (data is! Map) return store;
    final at = now.subtract(const Duration(days: 1));
    for (final id in (data['lessons'] as List?) ?? const []) {
      if (id is! String) continue;
      store._lessons[id] = AcademyLessonProgress(
        lessonId: id,
        status: AcademyLessonStatus.completed,
        revision: 1,
        position: 1,
        updatedAt: at,
        completedAt: at,
      );
    }
    for (final (kind, exam) in [
      for (final quiz in (data['quizzes'] as List?) ?? const [])
        ('lesson_quiz', quiz),
      for (final exam in (data['exams'] as List?) ?? const []) ('exam', exam),
    ]) {
      if (exam is! Map || exam['id'] is! String) continue;
      store._attempts.add(
        AcademyAttempt(
          id: store._attempts.length + 1,
          kind: kind,
          assessmentId: exam['id'] as String,
          assessmentRevision: exam['version'] as int? ?? 1,
          score: exam['score'] as int? ?? 0,
          total: exam['total'] as int? ?? 0,
          passMark: exam['passMark'] as int?,
          passed: true,
          answers: const {},
          takenAt: at,
        ),
      );
    }
    return store;
  }

  final _lessons = <String, AcademyLessonProgress>{};
  final _activities = <String, ({String lesson, String? result})>{};
  final _attempts = <AcademyAttempt>[];
  final _starts = <({String exam, DateTime at})>[];
  final _cards = <String, AcademyReviewCard>{};
  final _earned = <String, DateTime>{};
  final _certificates = <String, AcademyCertificateRecord>{};

  @override
  String? get recoveredFrom => null;

  @override
  Future<void> close() async {}

  @override
  Future<void> savePosition(
    String lessonId, {
    required int revision,
    required double position,
    DateTime? now,
  }) async {
    final was = _lessons[lessonId];
    _lessons[lessonId] = AcademyLessonProgress(
      lessonId: lessonId,
      status: was?.status ?? AcademyLessonStatus.started,
      revision: revision,
      position: position.isNaN ? 0 : position.clamp(0, 1).toDouble(),
      updatedAt: now ?? DateTime.now(),
      completedAt: was?.completedAt,
    );
  }

  @override
  Future<void> completeLesson(
    String lessonId, {
    required int revision,
    DateTime? now,
  }) async {
    final at = now ?? DateTime.now();
    _lessons[lessonId] = AcademyLessonProgress(
      lessonId: lessonId,
      status: AcademyLessonStatus.completed,
      revision: revision,
      position: _lessons[lessonId]?.position ?? 1,
      updatedAt: at,
      completedAt: at,
    );
  }

  @override
  Future<AcademyLessonProgress?> lessonProgress(String lessonId) async =>
      _lessons[lessonId];

  @override
  Future<Map<String, AcademyLessonProgress>> allLessonProgress() async => {
    ..._lessons,
  };

  @override
  Future<AcademyLessonProgress?> lastOpenLesson() async {
    final open = [
      for (final p in _lessons.values)
        if (p.status == AcademyLessonStatus.started) p,
    ]..sort((a, b) => b.updatedAt.compareTo(a.updatedAt));
    return open.firstOrNull;
  }

  @override
  Future<void> saveActivity(
    String activityId,
    String lessonId, {
    String? result,
    DateTime? now,
  }) async => _activities[activityId] = (lesson: lessonId, result: result);

  @override
  Future<Map<String, String?>> activityResults(String lessonId) async => {
    for (final e in _activities.entries)
      if (e.value.lesson == lessonId) e.key: e.value.result,
  };

  @override
  Future<int> recordAttempt(AcademyAttempt attempt) async {
    _attempts.add(attempt);
    return _attempts.length;
  }

  @override
  Future<List<AcademyAttempt>> attempts(String assessmentId) async => [
    for (final a in _attempts.reversed)
      if (a.assessmentId == assessmentId) a,
  ]..sort((a, b) => b.takenAt.compareTo(a.takenAt));

  @override
  Future<Map<String, AcademyAttempt>> bestAttempts(String kind) async {
    final best = <String, AcademyAttempt>{};
    for (final a in _attempts) {
      if (a.kind != kind) continue;
      final was = best[a.assessmentId];
      final passed = a.passed == true;
      final had = was?.passed == true;
      if (was == null ||
          (passed && !had) ||
          (passed == had && a.score > was.score)) {
        best[a.assessmentId] = a;
      }
    }
    return best;
  }

  @override
  Future<void> startExam(String examId, {DateTime? now}) async =>
      _starts.add((exam: examId, at: now ?? DateTime.now()));

  @override
  Future<List<int>> examStarts(String examId) async {
    DateTime? passed;
    for (final a in _attempts) {
      if (a.kind == 'exam' && a.assessmentId == examId && a.passed == true) {
        if (passed == null || a.takenAt.isAfter(passed)) passed = a.takenAt;
      }
    }
    return [
      for (final s in _starts)
        if (s.exam == examId && (passed == null || s.at.isAfter(passed)))
          s.at.millisecondsSinceEpoch ~/ 1000,
    ];
  }

  @override
  Future<void> saveCard(AcademyReviewCard card) async =>
      _cards[card.cardId] = card;

  @override
  Future<AcademyReviewCard?> card(String cardId) async => _cards[cardId];

  @override
  Future<List<AcademyReviewCard>> dueCards(
    DateTime now, {
    int limit = 5,
  }) async {
    final today = reviewStoredDay(now);
    final due = [
      for (final c in _cards.values)
        if (!c.dueAt.isAfter(today)) c,
    ]..sort((a, b) => a.dueAt.compareTo(b.dueAt));
    return due.take(limit).toList();
  }

  @override
  Future<void> syncLessonCards(
    String lessonId,
    Iterable<String> cardIds, {
    DateTime? now,
  }) async {
    final wanted = cardIds.toSet();
    _cards.removeWhere(
      (id, card) => card.lessonId == lessonId && !wanted.contains(id),
    );
    final due = academyReviewSchedule.dueAfter(0, now ?? DateTime.now());
    for (final id in wanted) {
      _cards.putIfAbsent(
        id,
        () => AcademyReviewCard(
          cardId: id,
          lessonId: lessonId,
          level: 0,
          dueAt: due,
        ),
      );
    }
  }

  @override
  Future<AcademyReviewCard?> recordReview(
    String cardId, {
    required bool remembered,
    DateTime? now,
  }) async {
    final was = _cards[cardId];
    if (was == null) return null;
    final at = now ?? DateTime.now();
    final next = academyReviewResult(
      level: was.level,
      lapses: was.lapses,
      remembered: remembered,
      now: at,
    );
    return _cards[cardId] = AcademyReviewCard(
      cardId: cardId,
      lessonId: was.lessonId,
      level: next.level,
      dueAt: next.due,
      lastReviewedAt: at,
      lapses: next.lapses,
    );
  }

  @override
  Future<int> removeCardsOutside(Set<String> publishedLessonIds) async {
    final before = _cards.length;
    _cards.removeWhere((_, c) => !publishedLessonIds.contains(c.lessonId));
    return before - _cards.length;
  }

  @override
  Future<void> removeCardsOfLesson(String lessonId) async =>
      _cards.removeWhere((_, c) => c.lessonId == lessonId);

  @override
  Future<bool> earn(String id, {DateTime? now}) async {
    if (_earned.containsKey(id)) return false;
    _earned[id] = now ?? DateTime.now();
    return true;
  }

  @override
  Future<Map<String, DateTime>> achievements() async => {..._earned};

  @override
  Future<void> saveCertificate(AcademyCertificateRecord record) async =>
      _certificates.putIfAbsent(record.id, () => record);

  @override
  Future<List<AcademyCertificateRecord>> certificates() async =>
      _certificates.values.toList()
        ..sort((a, b) => b.issuedAt.compareTo(a.issuedAt));

  @override
  Future<String> exportJson({DateTime? now}) =>
      throw const AcademyBackupException('Not available in the preview.');

  @override
  Future<void> restoreJson(String source) =>
      throw const AcademyBackupException('Not available in the preview.');

  @override
  Future<void> eraseAll() async {
    _lessons.clear();
    _activities.clear();
    _attempts.clear();
    _starts.clear();
    _cards.clear();
    _earned.clear();
    _certificates.clear();
  }

  /// The preview has no account.
  @override
  Future<List<Map<String, Object?>>> syncRows(String table) async => const [];

  @override
  Future<void> applySyncRows(String table, List<SyncRow> changes) async {}
}
