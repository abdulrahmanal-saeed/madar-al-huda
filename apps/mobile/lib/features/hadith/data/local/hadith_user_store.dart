/// The user's own hadith data in `user.sqlite`: favorites, bookmarks,
/// reading and memorization progress.
///
/// Kept apart from installed content so updating, removing or rebuilding
/// content can never touch it. Migrations here only ever add; a corrupt file
/// is set aside, never deleted. See docs/hadith/MIGRATION.md.
library;

import 'dart:io';

import 'package:sqflite/sqflite.dart';

import '../../../../core/storage/sync_rows.dart' as sync_rows;
import '../../../../core/storage/sync_rows.dart' show SyncRow;
import '../../domain/hadith_review.dart';

/// User schema steps. Index `i` upgrades from version `i` to `i + 1`.
/// Steps must preserve every existing row.
final List<Future<void> Function(DatabaseExecutor)> hadithUserMigrations = [
  _userV1,
  _userV2,
];

int get hadithUserSchemaVersion => hadithUserMigrations.length;

Future<void> _userV1(DatabaseExecutor db) async {
  for (final statement in const [
    '''CREATE TABLE hadith_user_progress(
      stable_id TEXT PRIMARY KEY,
      favorite INTEGER NOT NULL DEFAULT 0,
      bookmarked INTEGER NOT NULL DEFAULT 0,
      read_status TEXT NOT NULL DEFAULT 'unread'
        CHECK(read_status IN ('unread', 'read')),
      memorization_status TEXT NOT NULL DEFAULT 'none'
        CHECK(memorization_status IN ('none', 'planned', 'learning', 'memorized')),
      last_read_at TEXT,
      review_at TEXT,
      updated_at TEXT NOT NULL)''',
    '''CREATE TABLE hadith_reading_positions(
      book_id TEXT PRIMARY KEY,
      stable_id TEXT NOT NULL,
      entry_id TEXT,
      updated_at TEXT NOT NULL)''',
    'CREATE TABLE hadith_user_meta(key TEXT PRIMARY KEY, value TEXT NOT NULL)',
  ]) {
    await db.execute(statement);
  }
}

/// Adds the spaced-review level, and puts hadiths that were already being
/// learned or memorized into the review schedule: version 1 could save such a
/// hadith with no review date, which would never come up for review. A review
/// date that already exists is kept as it is, and so is every other value.
/// Learning hadiths are due tomorrow (level 0); memorized ones in a week
/// (level 2), so a long list does not all fall due on one day.
Future<void> _userV2(DatabaseExecutor db) async {
  await db.execute(
    'ALTER TABLE hadith_user_progress '
    'ADD COLUMN review_level INTEGER NOT NULL DEFAULT 0',
  );
  // The same calendar day the review screens use (the device's date), not the date in UTC,
  // so a hadith is never due a day early or late near midnight.
  final today = DateTime.now();
  final tomorrow = dueAfter(0, today).toIso8601String();
  final inAWeek = dueAfter(2, today).toIso8601String();
  await db.update(
    'hadith_user_progress',
    {'review_level': 0, 'review_at': tomorrow},
    where: "memorization_status = 'learning' AND (review_at IS NULL OR review_at = '')",
  );
  await db.update(
    'hadith_user_progress',
    {'review_level': 2, 'review_at': inAWeek},
    where: "memorization_status = 'memorized' AND (review_at IS NULL OR review_at = '')",
  );
}

enum HadithReadStatus { unread, read }

enum HadithMemorization { none, planned, learning, memorized }

final class HadithProgress {
  const HadithProgress({
    required this.stableId,
    this.favorite = false,
    this.bookmarked = false,
    this.read = HadithReadStatus.unread,
    this.memorization = HadithMemorization.none,
    this.lastReadAt,
    this.reviewAt,
    this.reviewLevel = 0,
  });

  final String stableId;
  final bool favorite;
  final bool bookmarked;
  final HadithReadStatus read;
  final HadithMemorization memorization;
  final DateTime? lastReadAt;
  final DateTime? reviewAt;

  /// Step of the spaced review (see `hadith_review.dart`).
  final int reviewLevel;
}

/// The stable id of a record that came from HadeethEnc.
String hadeethEncStableId(String legacyId) => 'hadeethenc:$legacyId';

/// Where a reader stopped in a book.
typedef HadithReadingPosition = ({
  String bookId,
  String stableId,
  String? entryId,
});

/// What the screens need from the user's own hadith data, so widget tests
/// can supply an in-memory copy.
abstract interface class HadithProgressStore {
  Future<HadithProgress> progress(String stableId);
  Future<List<HadithProgress>> favorites();
  Future<void> setFavorite(String stableId, {required bool value});
  Future<void> setBookmarked(String stableId, {required bool value});
  Future<void> setRead(
    String stableId,
    HadithReadStatus status, {
    DateTime? at,
  });
  Future<void> setMemorization(
    String stableId,
    HadithMemorization status, {
    DateTime? reviewAt,
    DateTime? now,
  });
  Future<void> setReadingPosition(
    String bookId,
    String stableId, {
    String? entryId,
  });
  Future<HadithReadingPosition?> readingPosition(String bookId);
  Future<HadithReadingPosition?> latestReadingPosition();
  Future<int> readCount(Iterable<String> stableIds);

  /// Every hadith marked read, newest first.
  Future<List<HadithProgress>> readList({int limit});

  /// Hadiths in the given memorization states, soonest review first.
  Future<List<HadithProgress>> memorizationList(Set<HadithMemorization> states);

  /// Learning or memorized hadiths whose review is due on [now].
  Future<List<HadithProgress>> dueForReview(DateTime now);

  /// Records the result of recalling [stableId] and schedules the next review.
  Future<void> recordReview(
    String stableId, {
    required bool remembered,
    DateTime? now,
  });
}

class HadithUserStore implements HadithProgressStore {
  HadithUserStore._(this._db, {this.recoveredFrom});

  final Database _db;

  /// Where an unreadable file was moved, when one was found on open.
  final String? recoveredFrom;

  static const _legacySynced = 'legacy_favorites_synced';

  static Future<HadithUserStore> open(
    DatabaseFactory factory,
    String path, {
    DateTime? now,
  }) async {
    Database? db;
    try {
      db = await _open(factory, path);
      final check = await db.rawQuery('PRAGMA quick_check');
      if (check.isNotEmpty && check.first.values.first == 'ok') {
        return HadithUserStore._(db);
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
    return HadithUserStore._(await _open(factory, path), recoveredFrom: aside);
  }

  static Future<Database> _open(DatabaseFactory factory, String path) =>
      factory.openDatabase(
        path,
        options: OpenDatabaseOptions(
          version: hadithUserSchemaVersion,
          onCreate: (db, version) async {
            for (final step in hadithUserMigrations) {
              await step(db);
            }
          },
          onUpgrade: (db, from, to) async {
            for (var v = from; v < to; v++) {
              await hadithUserMigrations[v](db);
            }
          },
        ),
      );

  Future<void> close() => _db.close();

  /// A table as it is, for the user's account.
  Future<List<Map<String, Object?>>> syncRows(String table) => _db.query(table);

  Future<void> applySyncRows(String table, List<SyncRow> changes) =>
      sync_rows.applySyncRows(_db, table, changes);

  /// Makes the HadeethEnc favorites here match [legacyIds], the ids kept
  /// under `hadith.favorites.v1`. That key stays the source of truth for
  /// HadeethEnc ids so older builds keep seeing the same favorites.
  /// Running it again changes nothing.
  Future<void> syncLegacyFavorites(Set<String> legacyIds, {DateTime? now}) {
    final stamp = (now ?? DateTime.now()).toUtc().toIso8601String();
    return _db.transaction((txn) async {
      final wanted = {for (final id in legacyIds) hadeethEncStableId(id)};
      final current = {
        for (final row in await txn.query(
          'hadith_user_progress',
          columns: ['stable_id'],
          where: "favorite = 1 AND stable_id LIKE 'hadeethenc:%'",
        ))
          row['stable_id']! as String,
      };
      for (final id in wanted.difference(current)) {
        await _setFlag(txn, id, 'favorite', value: true, stamp: stamp);
      }
      for (final id in current.difference(wanted)) {
        await _setFlag(txn, id, 'favorite', value: false, stamp: stamp);
      }
      await txn.insert('hadith_user_meta', {
        'key': _legacySynced,
        'value': stamp,
      }, conflictAlgorithm: ConflictAlgorithm.replace);
    });
  }

  Future<String?> meta(String key) async {
    final rows = await _db.query(
      'hadith_user_meta',
      where: 'key = ?',
      whereArgs: [key],
    );
    return rows.isEmpty ? null : rows.first['value'] as String?;
  }

  Future<String?> get legacyFavoritesSyncedAt => meta(_legacySynced);

  @override
  Future<void> setFavorite(String stableId, {required bool value}) =>
      _setFlag(_db, stableId, 'favorite', value: value);

  @override
  Future<void> setBookmarked(String stableId, {required bool value}) =>
      _setFlag(_db, stableId, 'bookmarked', value: value);

  @override
  Future<void> setRead(
    String stableId,
    HadithReadStatus status, {
    DateTime? at,
  }) {
    final stamp = (at ?? DateTime.now()).toUtc().toIso8601String();
    return _upsert(_db, stableId, {
      'read_status': status.name,
      if (status == HadithReadStatus.read) 'last_read_at': stamp,
    }, stamp);
  }

  /// Sets the memorization state. Starting to learn or marking memorized
  /// schedules a review (tomorrow, or at the level's gap); clearing it
  /// forgets the schedule.
  @override
  Future<void> setMemorization(
    String stableId,
    HadithMemorization status, {
    DateTime? reviewAt,
    DateTime? now,
  }) {
    final at = now ?? DateTime.now();
    final level = status == HadithMemorization.memorized ? 2 : 0;
    final due = switch (status) {
      HadithMemorization.none || HadithMemorization.planned => null,
      HadithMemorization.learning =>
        reviewAt == null ? dueAfter(0, at) : hadithStoredDay(reviewAt),
      HadithMemorization.memorized =>
        reviewAt == null ? dueAfter(level, at) : hadithStoredDay(reviewAt),
    };
    return _upsert(_db, stableId, {
      'memorization_status': status.name,
      'review_at': due?.toUtc().toIso8601String(),
      'review_level': level,
    }, at.toUtc().toIso8601String());
  }

  @override
  Future<void> recordReview(
    String stableId, {
    required bool remembered,
    DateTime? now,
  }) async {
    final at = now ?? DateTime.now();
    final current = await progress(stableId);
    final next = hadithNextReview(
      level: current.reviewLevel,
      remembered: remembered,
      now: at,
    );
    await _upsert(_db, stableId, {
      'memorization_status':
          next.level >= hadithTopReviewLevel - 1 && remembered
          ? HadithMemorization.memorized.name
          : HadithMemorization.learning.name,
      'review_level': next.level,
      'review_at': next.due.toUtc().toIso8601String(),
    }, at.toUtc().toIso8601String());
  }

  @override
  Future<List<HadithProgress>> memorizationList(
    Set<HadithMemorization> states,
  ) async {
    if (states.isEmpty) return const [];
    final rows = await _db.query(
      'hadith_user_progress',
      where:
          'memorization_status IN (${List.filled(states.length, '?').join(',')})',
      whereArgs: [for (final state in states) state.name],
      orderBy: 'review_at IS NULL, review_at, updated_at DESC',
    );
    return [for (final row in rows) _progress(row)];
  }

  @override
  Future<List<HadithProgress>> dueForReview(DateTime now) async {
    final end = DateTime.utc(
      now.year,
      now.month,
      now.day + 1,
    ).toIso8601String();
    final rows = await _db.query(
      'hadith_user_progress',
      where:
          "memorization_status IN ('learning', 'memorized') "
          'AND review_at IS NOT NULL AND review_at < ?',
      whereArgs: [end],
      orderBy: 'review_at',
    );
    return [for (final row in rows) _progress(row)];
  }

  @override
  Future<List<HadithProgress>> readList({int limit = 200}) async => [
    for (final row in await _db.query(
      'hadith_user_progress',
      where: "read_status = 'read'",
      orderBy: 'last_read_at DESC',
      limit: limit,
    ))
      _progress(row),
  ];

  @override
  Future<void> setReadingPosition(
    String bookId,
    String stableId, {
    String? entryId,
  }) => _db.insert('hadith_reading_positions', {
    'book_id': bookId,
    'stable_id': stableId,
    'entry_id': entryId,
    'updated_at': DateTime.now().toUtc().toIso8601String(),
  }, conflictAlgorithm: ConflictAlgorithm.replace);

  @override
  Future<HadithReadingPosition?> readingPosition(String bookId) async {
    final rows = await _db.query(
      'hadith_reading_positions',
      where: 'book_id = ?',
      whereArgs: [bookId],
    );
    return rows.isEmpty ? null : _position(rows.first);
  }

  @override
  Future<HadithReadingPosition?> latestReadingPosition() async {
    final rows = await _db.query(
      'hadith_reading_positions',
      orderBy: 'updated_at DESC',
      limit: 1,
    );
    return rows.isEmpty ? null : _position(rows.first);
  }

  static HadithReadingPosition _position(Map<String, Object?> row) => (
    bookId: row['book_id']! as String,
    stableId: row['stable_id']! as String,
    entryId: row['entry_id'] as String?,
  );

  @override
  Future<HadithProgress> progress(String stableId) async {
    final rows = await _db.query(
      'hadith_user_progress',
      where: 'stable_id = ?',
      whereArgs: [stableId],
    );
    return rows.isEmpty
        ? HadithProgress(stableId: stableId)
        : _progress(rows.first);
  }

  @override
  Future<List<HadithProgress>> favorites() async => [
    for (final row in await _db.query(
      'hadith_user_progress',
      where: 'favorite = 1',
      orderBy: 'updated_at DESC',
    ))
      _progress(row),
  ];

  /// How many of [stableIds] are marked read, for a book's progress.
  @override
  Future<int> readCount(Iterable<String> stableIds) async {
    final ids = stableIds.toList();
    var count = 0;
    // Stay under SQLite's bound-parameter limit on large books.
    for (var i = 0; i < ids.length; i += 500) {
      final chunk = ids.sublist(i, i + 500 > ids.length ? ids.length : i + 500);
      final rows = await _db.rawQuery(
        'SELECT COUNT(*) AS n FROM hadith_user_progress '
        "WHERE read_status = 'read' AND stable_id IN "
        '(${List.filled(chunk.length, '?').join(',')})',
        chunk,
      );
      count += rows.first['n']! as int;
    }
    return count;
  }

  static HadithProgress _progress(Map<String, Object?> row) => HadithProgress(
    stableId: row['stable_id']! as String,
    favorite: row['favorite'] == 1,
    bookmarked: row['bookmarked'] == 1,
    read: HadithReadStatus.values.byName(row['read_status']! as String),
    memorization: HadithMemorization.values.byName(
      row['memorization_status']! as String,
    ),
    lastReadAt: DateTime.tryParse('${row['last_read_at'] ?? ''}'),
    reviewAt: DateTime.tryParse('${row['review_at'] ?? ''}'),
    reviewLevel: (row['review_level'] as int?) ?? 0,
  );

  static Future<void> _setFlag(
    DatabaseExecutor db,
    String stableId,
    String column, {
    required bool value,
    String? stamp,
  }) => _upsert(db, stableId, {
    column: value ? 1 : 0,
  }, stamp ?? DateTime.now().toUtc().toIso8601String());

  static Future<void> _upsert(
    DatabaseExecutor db,
    String stableId,
    Map<String, Object?> values,
    String stamp,
  ) async {
    final changed = await db.update(
      'hadith_user_progress',
      {...values, 'updated_at': stamp},
      where: 'stable_id = ?',
      whereArgs: [stableId],
    );
    if (changed == 0) {
      await db.insert('hadith_user_progress', {
        'stable_id': stableId,
        ...values,
        'updated_at': stamp,
      });
    }
  }
}
