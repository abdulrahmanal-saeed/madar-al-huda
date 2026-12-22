/// The learner's own Academy data in `academy_user.db`, on this device:
/// lesson progress and position, activity results, attempts pinned to the
/// question revisions the learner saw, review cards, achievements and locally
/// issued certificates. It leaves the device only for the learner's own
/// account, once they choose to keep their progress there.
///
/// Kept apart from the downloaded catalog so a content update, withdrawal or
/// cache clear never touches it. Migrations only add; a corrupt file is set
/// aside, never deleted.
library;

import 'dart:convert';
import 'dart:io';

import 'package:sqflite/sqflite.dart';

import '../../../core/learning/spaced_review.dart';
import '../../../core/storage/sync_rows.dart' as sync_rows;
import '../../../core/storage/sync_rows.dart' show SyncRow;
import '../domain/academy_review.dart';

final List<Future<void> Function(DatabaseExecutor)> academyUserMigrations = [
  _v1,
  _v2,
];

int get academyUserSchemaVersion => academyUserMigrations.length;

Future<void> _v1(DatabaseExecutor db) async {
  for (final statement in const [
    '''CREATE TABLE academy_lesson_progress(
      lesson_id TEXT PRIMARY KEY,
      status TEXT NOT NULL CHECK(status IN ('started', 'completed')),
      revision INTEGER NOT NULL,
      position REAL NOT NULL DEFAULT 0,
      started_at TEXT NOT NULL,
      completed_at TEXT,
      updated_at TEXT NOT NULL)''',
    '''CREATE TABLE academy_activity_results(
      activity_id TEXT PRIMARY KEY,
      lesson_id TEXT NOT NULL,
      result TEXT,
      completed_at TEXT NOT NULL)''',
    '''CREATE TABLE academy_attempts(
      id INTEGER PRIMARY KEY AUTOINCREMENT,
      kind TEXT NOT NULL CHECK(kind IN ('lesson_quiz', 'exam')),
      assessment_id TEXT NOT NULL,
      assessment_revision INTEGER NOT NULL,
      score INTEGER NOT NULL,
      total INTEGER NOT NULL,
      pass_mark INTEGER,
      passed INTEGER,
      answers TEXT NOT NULL,
      breakdown TEXT,
      taken_at TEXT NOT NULL)''',
    'CREATE INDEX academy_attempts_assessment ON academy_attempts(assessment_id)',
    '''CREATE TABLE academy_review_cards(
      card_id TEXT PRIMARY KEY,
      lesson_id TEXT NOT NULL,
      level INTEGER NOT NULL DEFAULT 0,
      due_at TEXT NOT NULL,
      last_reviewed_at TEXT,
      lapses INTEGER NOT NULL DEFAULT 0)''',
    '''CREATE TABLE academy_achievements(
      id TEXT PRIMARY KEY,
      earned_at TEXT NOT NULL)''',
    '''CREATE TABLE academy_certificates(
      id TEXT PRIMARY KEY,
      kind TEXT NOT NULL,
      scope TEXT NOT NULL,
      issued_at TEXT NOT NULL,
      details TEXT NOT NULL)''',
  ]) {
    await db.execute(statement);
  }
}

/// When each attempt at an exam with an attempt limit began.
Future<void> _v2(DatabaseExecutor db) async {
  await db.execute('''CREATE TABLE academy_exam_starts(
    id INTEGER PRIMARY KEY AUTOINCREMENT,
    exam_id TEXT NOT NULL,
    started_at TEXT NOT NULL)''');
  await db.execute(
    'CREATE INDEX academy_exam_starts_exam ON academy_exam_starts(exam_id)',
  );
}

enum AcademyLessonStatus { started, completed }

final class AcademyLessonProgress {
  const AcademyLessonProgress({
    required this.lessonId,
    required this.status,
    required this.revision,
    required this.position,
    required this.updatedAt,
    this.completedAt,
  });

  final String lessonId;
  final AcademyLessonStatus status;

  /// The revision the learner last read.
  final int revision;

  /// Reading position as a fraction of the lesson, 0..1.
  final double position;
  final DateTime updatedAt;
  final DateTime? completedAt;
}

final class AcademyAttempt {
  const AcademyAttempt({
    required this.kind,
    required this.assessmentId,
    required this.assessmentRevision,
    required this.score,
    required this.total,
    required this.answers,
    required this.takenAt,
    this.id,
    this.passMark,
    this.passed,
    this.breakdown,
  });

  final int? id;

  /// `lesson_quiz` or `exam`.
  final String kind;
  final String assessmentId;
  final int assessmentRevision;
  final int score;
  final int total;
  final int? passMark;
  final bool? passed;

  /// Question id → the revision shown and the option chosen.
  final Map<String, ({int revision, String? answer})> answers;
  final Map<String, Object?>? breakdown;
  final DateTime takenAt;
}

final class AcademyReviewCard {
  const AcademyReviewCard({
    required this.cardId,
    required this.lessonId,
    required this.level,
    required this.dueAt,
    this.lastReviewedAt,
    this.lapses = 0,
  });

  final String cardId;
  final String lessonId;
  final int level;
  final DateTime dueAt;
  final DateTime? lastReviewedAt;
  final int lapses;
}

final class AcademyCertificateRecord {
  const AcademyCertificateRecord({
    required this.id,
    required this.kind,
    required this.scope,
    required this.issuedAt,
    required this.details,
  });

  final String id;
  final String kind;
  final String scope;
  final DateTime issuedAt;
  final Map<String, Object?> details;
}

/// Thrown when a backup file is not a valid Academy export.
final class AcademyBackupException implements Exception {
  const AcademyBackupException(this.message);
  final String message;
  @override
  String toString() => 'AcademyBackupException: $message';
}

class AcademyUserStore {
  AcademyUserStore._(this._db, {this.recoveredFrom});

  final Database _db;

  /// Where an unreadable file was moved, when one was found on open.
  final String? recoveredFrom;

  static const backupFormat = 'academy-progress/1';

  /// Larger backups are refused, so a wrong file cannot exhaust memory.
  static const maxBackupBytes = 8 * 1024 * 1024;

  static Future<AcademyUserStore> open(
    DatabaseFactory factory,
    String path, {
    DateTime? now,
  }) async {
    Database? db;
    try {
      db = await _open(factory, path);
      final check = await db.rawQuery('PRAGMA quick_check');
      if (check.isNotEmpty && check.first.values.first == 'ok') {
        return AcademyUserStore._(db);
      }
    } on Object {
      // Set the file aside below.
    }
    try {
      await db?.close();
    } on Object {
      // Already unusable.
    }
    final stamp = (now ?? DateTime.now()).toUtc().millisecondsSinceEpoch;
    final aside = '$path.corrupt-$stamp';
    try {
      await File(path).rename(aside);
    } on FileSystemException {
      await factory.deleteDatabase(path);
    }
    return AcademyUserStore._(await _open(factory, path), recoveredFrom: aside);
  }

  static Future<Database> _open(DatabaseFactory factory, String path) =>
      factory.openDatabase(
        path,
        options: OpenDatabaseOptions(
          version: academyUserSchemaVersion,
          onCreate: (db, version) async {
            for (final step in academyUserMigrations) {
              await step(db);
            }
          },
          onUpgrade: (db, from, to) async {
            for (var v = from; v < to; v++) {
              await academyUserMigrations[v](db);
            }
          },
        ),
      );

  Future<void> close() => _db.close();

  static String _iso(DateTime t) => t.toUtc().toIso8601String();

  // ------------------------------------------------------------- lessons

  /// Saves the reading position, starting the lesson when it was not. A
  /// completed lesson stays completed; only its position and revision move.
  Future<void> savePosition(
    String lessonId, {
    required int revision,
    required double position,
    DateTime? now,
  }) async {
    final at = _iso(now ?? DateTime.now());
    final clamped = position.isNaN ? 0.0 : position.clamp(0.0, 1.0);
    await _db.transaction((txn) async {
      final existing = await txn.query(
        'academy_lesson_progress',
        where: 'lesson_id = ?',
        whereArgs: [lessonId],
      );
      if (existing.isEmpty) {
        await txn.insert('academy_lesson_progress', {
          'lesson_id': lessonId,
          'status': 'started',
          'revision': revision,
          'position': clamped,
          'started_at': at,
          'updated_at': at,
        });
      } else {
        await txn.update(
          'academy_lesson_progress',
          {'revision': revision, 'position': clamped, 'updated_at': at},
          where: 'lesson_id = ?',
          whereArgs: [lessonId],
        );
      }
    });
  }

  Future<void> completeLesson(
    String lessonId, {
    required int revision,
    DateTime? now,
  }) async {
    final at = _iso(now ?? DateTime.now());
    await _db.transaction((txn) async {
      final updated = await txn.update(
        'academy_lesson_progress',
        {
          'status': 'completed',
          'revision': revision,
          'completed_at': at,
          'updated_at': at,
        },
        where: 'lesson_id = ?',
        whereArgs: [lessonId],
      );
      if (updated == 0) {
        await txn.insert('academy_lesson_progress', {
          'lesson_id': lessonId,
          'status': 'completed',
          'revision': revision,
          'position': 1.0,
          'started_at': at,
          'completed_at': at,
          'updated_at': at,
        });
      }
    });
  }

  AcademyLessonProgress _progress(Map<String, Object?> row) =>
      AcademyLessonProgress(
        lessonId: row['lesson_id']! as String,
        status: row['status'] == 'completed'
            ? AcademyLessonStatus.completed
            : AcademyLessonStatus.started,
        revision: row['revision']! as int,
        position: (row['position']! as num).toDouble(),
        updatedAt: DateTime.parse(row['updated_at']! as String),
        completedAt: row['completed_at'] == null
            ? null
            : DateTime.parse(row['completed_at']! as String),
      );

  Future<AcademyLessonProgress?> lessonProgress(String lessonId) async {
    final rows = await _db.query(
      'academy_lesson_progress',
      where: 'lesson_id = ?',
      whereArgs: [lessonId],
    );
    return rows.isEmpty ? null : _progress(rows.first);
  }

  Future<Map<String, AcademyLessonProgress>> allLessonProgress() async => {
    for (final row in await _db.query('academy_lesson_progress'))
      row['lesson_id']! as String: _progress(row),
  };

  /// The lesson read most recently and not finished, for "continue".
  Future<AcademyLessonProgress?> lastOpenLesson() async {
    final rows = await _db.query(
      'academy_lesson_progress',
      where: "status = 'started'",
      orderBy: 'updated_at DESC',
      limit: 1,
    );
    return rows.isEmpty ? null : _progress(rows.first);
  }

  // ---------------------------------------------------------- activities

  Future<void> saveActivity(
    String activityId,
    String lessonId, {
    String? result,
    DateTime? now,
  }) => _db.insert('academy_activity_results', {
    'activity_id': activityId,
    'lesson_id': lessonId,
    'result': result,
    'completed_at': _iso(now ?? DateTime.now()),
  }, conflictAlgorithm: ConflictAlgorithm.replace);

  Future<Map<String, String?>> activityResults(String lessonId) async => {
    for (final row in await _db.query(
      'academy_activity_results',
      where: 'lesson_id = ?',
      whereArgs: [lessonId],
    ))
      row['activity_id']! as String: row['result'] as String?,
  };

  // ------------------------------------------------------------ attempts

  Future<int> recordAttempt(AcademyAttempt attempt) =>
      _db.insert('academy_attempts', {
        'kind': attempt.kind,
        'assessment_id': attempt.assessmentId,
        'assessment_revision': attempt.assessmentRevision,
        'score': attempt.score,
        'total': attempt.total,
        'pass_mark': attempt.passMark,
        'passed': attempt.passed == null ? null : (attempt.passed! ? 1 : 0),
        'answers': jsonEncode({
          for (final e in attempt.answers.entries)
            e.key: {'revision': e.value.revision, 'answer': e.value.answer},
        }),
        'breakdown': attempt.breakdown == null
            ? null
            : jsonEncode(attempt.breakdown),
        'taken_at': _iso(attempt.takenAt),
      });

  Future<List<AcademyAttempt>> attempts(String assessmentId) async {
    final rows = await _db.query(
      'academy_attempts',
      where: 'assessment_id = ?',
      whereArgs: [assessmentId],
      orderBy: 'taken_at DESC, id DESC',
    );
    return [for (final row in rows) _attempt(row)];
  }

  /// Best attempt per assessment id, for progress and certificate rules. One
  /// that passed comes before a higher score that did not: a later version may
  /// ask for more, and what was passed stays passed.
  Future<Map<String, AcademyAttempt>> bestAttempts(String kind) async {
    final best = <String, AcademyAttempt>{};
    for (final row in await _db.query(
      'academy_attempts',
      where: 'kind = ?',
      whereArgs: [kind],
    )) {
      final attempt = _attempt(row);
      final current = best[attempt.assessmentId];
      final passed = attempt.passed == true;
      final had = current?.passed == true;
      if (current == null ||
          (passed && !had) ||
          (passed == had && attempt.score > current.score)) {
        best[attempt.assessmentId] = attempt;
      }
    }
    return best;
  }

  /// Notes that an attempt at [examId] began.
  Future<void> startExam(String examId, {DateTime? now}) => _db.insert(
    'academy_exam_starts',
    {'exam_id': examId, 'started_at': _iso(now ?? DateTime.now())},
  );

  /// The attempts begun since [examId] was last passed, oldest first, in
  /// seconds.
  Future<List<int>> examStarts(String examId) async {
    final passes = await _db.query(
      'academy_attempts',
      columns: ['taken_at'],
      where: "kind = 'exam' AND passed = 1 AND assessment_id = ?",
      whereArgs: [examId],
      orderBy: 'taken_at DESC',
      limit: 1,
    );
    final since = passes.isEmpty ? '' : passes.first['taken_at']! as String;
    final rows = await _db.query(
      'academy_exam_starts',
      where: 'exam_id = ? AND started_at > ?',
      whereArgs: [examId, since],
      orderBy: 'id ASC',
    );
    return [
      for (final row in rows)
        DateTime.parse(row['started_at']! as String).millisecondsSinceEpoch ~/
            1000,
    ];
  }

  AcademyAttempt _attempt(Map<String, Object?> row) {
    final answers = <String, ({int revision, String? answer})>{};
    final decoded = jsonDecode(row['answers']! as String);
    if (decoded is Map) {
      decoded.forEach((key, value) {
        if (key is String && value is Map && value['revision'] is int) {
          answers[key] = (
            revision: value['revision'] as int,
            answer: value['answer'] as String?,
          );
        }
      });
    }
    final breakdown = row['breakdown'] as String?;
    return AcademyAttempt(
      id: row['id'] as int?,
      kind: row['kind']! as String,
      assessmentId: row['assessment_id']! as String,
      assessmentRevision: row['assessment_revision']! as int,
      score: row['score']! as int,
      total: row['total']! as int,
      passMark: row['pass_mark'] as int?,
      passed: row['passed'] == null ? null : row['passed'] == 1,
      answers: answers,
      breakdown: breakdown == null
          ? null
          : Map<String, Object?>.from(jsonDecode(breakdown) as Map),
      takenAt: DateTime.parse(row['taken_at']! as String),
    );
  }

  // ------------------------------------------------------- review cards

  Future<void> saveCard(AcademyReviewCard card) =>
      _db.insert('academy_review_cards', {
        'card_id': card.cardId,
        'lesson_id': card.lessonId,
        'level': card.level,
        'due_at': _iso(card.dueAt),
        'last_reviewed_at': card.lastReviewedAt == null
            ? null
            : _iso(card.lastReviewedAt!),
        'lapses': card.lapses,
      }, conflictAlgorithm: ConflictAlgorithm.replace);

  AcademyReviewCard _card(Map<String, Object?> row) => AcademyReviewCard(
    cardId: row['card_id']! as String,
    lessonId: row['lesson_id']! as String,
    level: row['level']! as int,
    dueAt: DateTime.parse(row['due_at']! as String),
    lastReviewedAt: row['last_reviewed_at'] == null
        ? null
        : DateTime.parse(row['last_reviewed_at']! as String),
    lapses: row['lapses']! as int,
  );

  Future<AcademyReviewCard?> card(String cardId) async {
    final rows = await _db.query(
      'academy_review_cards',
      where: 'card_id = ?',
      whereArgs: [cardId],
    );
    return rows.isEmpty ? null : _card(rows.first);
  }

  Future<List<AcademyReviewCard>> dueCards(
    DateTime now, {
    int limit = 5,
  }) async {
    final rows = await _db.query(
      'academy_review_cards',
      // Review dates are whole days: everything due today or earlier.
      where: 'due_at <= ?',
      whereArgs: [_iso(reviewStoredDay(now))],
      orderBy: 'due_at ASC, card_id ASC',
      limit: limit,
    );
    return [for (final row in rows) _card(row)];
  }

  /// Brings a lesson's cards in line with what is published: new cards start
  /// at the first step, cards that are no longer published are removed, and
  /// every card that stays keeps its level and due date.
  Future<void> syncLessonCards(
    String lessonId,
    Iterable<String> cardIds, {
    DateTime? now,
  }) async {
    final wanted = cardIds.toSet();
    final due = _iso(academyReviewSchedule.dueAfter(0, now ?? DateTime.now()));
    await _db.transaction((txn) async {
      final rows = await txn.query(
        'academy_review_cards',
        columns: ['card_id'],
        where: 'lesson_id = ?',
        whereArgs: [lessonId],
      );
      final have = {for (final r in rows) r['card_id']! as String};
      for (final id in have.difference(wanted)) {
        await txn.delete(
          'academy_review_cards',
          where: 'card_id = ?',
          whereArgs: [id],
        );
      }
      for (final id in wanted.difference(have)) {
        await txn.insert('academy_review_cards', {
          'card_id': id,
          'lesson_id': lessonId,
          'level': 0,
          'due_at': due,
          'lapses': 0,
        });
      }
    });
  }

  /// Records a recall (or a miss) and schedules the next review. Returns the
  /// updated card, or null when it is no longer in the schedule.
  Future<AcademyReviewCard?> recordReview(
    String cardId, {
    required bool remembered,
    DateTime? now,
  }) async {
    final at = now ?? DateTime.now();
    final current = await card(cardId);
    if (current == null) return null;
    final next = academyReviewResult(
      level: current.level,
      lapses: current.lapses,
      remembered: remembered,
      now: at,
    );
    final updated = AcademyReviewCard(
      cardId: current.cardId,
      lessonId: current.lessonId,
      level: next.level,
      dueAt: next.due,
      lastReviewedAt: at.toUtc(),
      lapses: next.lapses,
    );
    await saveCard(updated);
    return updated;
  }

  /// Removes review cards of lessons that are no longer published. Progress,
  /// attempts and certificates are kept: a republished lesson resumes.
  Future<int> removeCardsOutside(Set<String> publishedLessonIds) async {
    final rows = await _db.query(
      'academy_review_cards',
      columns: ['lesson_id'],
      distinct: true,
    );
    var removed = 0;
    for (final row in rows) {
      final id = row['lesson_id']! as String;
      if (!publishedLessonIds.contains(id)) {
        removed += await _db.delete(
          'academy_review_cards',
          where: 'lesson_id = ?',
          whereArgs: [id],
        );
      }
    }
    return removed;
  }

  Future<void> removeCardsOfLesson(String lessonId) => _db.delete(
    'academy_review_cards',
    where: 'lesson_id = ?',
    whereArgs: [lessonId],
  );

  // ------------------------------------------- achievements, certificates

  /// Returns true when the achievement was new.
  Future<bool> earn(String id, {DateTime? now}) async {
    final inserted = await _db.insert('academy_achievements', {
      'id': id,
      'earned_at': _iso(now ?? DateTime.now()),
    }, conflictAlgorithm: ConflictAlgorithm.ignore);
    return inserted != 0;
  }

  Future<Map<String, DateTime>> achievements() async => {
    for (final row in await _db.query('academy_achievements'))
      row['id']! as String: DateTime.parse(row['earned_at']! as String),
  };

  Future<void> saveCertificate(AcademyCertificateRecord record) =>
      _db.insert('academy_certificates', {
        'id': record.id,
        'kind': record.kind,
        'scope': record.scope,
        'issued_at': _iso(record.issuedAt),
        'details': jsonEncode(record.details),
      }, conflictAlgorithm: ConflictAlgorithm.ignore);

  Future<List<AcademyCertificateRecord>> certificates() async => [
    for (final row in await _db.query(
      'academy_certificates',
      orderBy: 'issued_at DESC',
    ))
      AcademyCertificateRecord(
        id: row['id']! as String,
        kind: row['kind']! as String,
        scope: row['scope']! as String,
        issuedAt: DateTime.parse(row['issued_at']! as String),
        details: Map<String, Object?>.from(
          jsonDecode(row['details']! as String) as Map,
        ),
      ),
  ];

  // ------------------------------------------------------ export, restore

  static const _tables = [
    'academy_lesson_progress',
    'academy_activity_results',
    'academy_attempts',
    'academy_review_cards',
    'academy_achievements',
    'academy_certificates',
    'academy_exam_starts',
  ];

  /// Tables a backup from an older version does not have.
  static const _laterTables = {'academy_exam_starts'};

  /// Everything the learner has done, as one JSON document they can save and
  /// restore on another device. Contains private reflections: it is written
  /// only where the learner chooses.
  Future<String> exportJson({DateTime? now}) async {
    final tables = <String, Object?>{};
    for (final table in _tables) {
      tables[table] = await _db.query(table);
    }
    return jsonEncode({
      'format': backupFormat,
      'schema': academyUserSchemaVersion,
      'exportedAt': _iso(now ?? DateTime.now()),
      'tables': tables,
    });
  }

  /// Replaces this device's Academy data with a backup. The file is checked
  /// completely first and applied in one transaction: a bad or newer file
  /// changes nothing.
  Future<void> restoreJson(String source) async {
    if (source.length > maxBackupBytes) {
      throw const AcademyBackupException('The backup file is too large.');
    }
    final Object? decoded;
    try {
      decoded = jsonDecode(source);
    } on FormatException {
      throw const AcademyBackupException('The file is not valid JSON.');
    }
    if (decoded is! Map || decoded['format'] != backupFormat) {
      throw const AcademyBackupException('This is not an Academy backup.');
    }
    final schema = decoded['schema'];
    if (schema is! int || schema > academyUserSchemaVersion) {
      throw const AcademyBackupException(
        'The backup was made by a newer version of the app.',
      );
    }
    final tables = decoded['tables'];
    if (tables is! Map) {
      throw const AcademyBackupException('The backup has no data.');
    }
    final rowsByTable = <String, List<Map<String, Object?>>>{};
    for (final table in _tables) {
      final rows = tables.containsKey(table) || !_laterTables.contains(table)
          ? tables[table]
          : const <Object?>[];
      if (rows is! List) {
        throw AcademyBackupException('The backup is missing $table.');
      }
      final parsed = <Map<String, Object?>>[];
      for (final row in rows) {
        if (row is! Map) {
          throw AcademyBackupException('A row in $table is invalid.');
        }
        parsed.add({
          for (final e in row.entries)
            if (e.key is String &&
                (e.value == null || e.value is num || e.value is String))
              e.key as String: e.value,
        });
      }
      rowsByTable[table] = parsed;
    }
    try {
      await _db.transaction((txn) async {
        for (final table in _tables) {
          await txn.delete(table);
        }
        for (final table in _tables) {
          for (final row in rowsByTable[table]!) {
            await txn.insert(table, row);
          }
        }
      });
    } on DatabaseException {
      // The transaction rolled back: nothing changed.
      throw const AcademyBackupException('The backup contains invalid data.');
    }
  }

  /// A table as it is, for the learner's account.
  Future<List<Map<String, Object?>>> syncRows(String table) => _db.query(table);

  Future<void> applySyncRows(String table, List<SyncRow> changes) =>
      sync_rows.applySyncRows(_db, table, changes);

  /// Removes all Academy progress from this device.
  Future<void> eraseAll() => _db.transaction((txn) async {
    for (final table in _tables) {
      await txn.delete(table);
    }
  });
}
