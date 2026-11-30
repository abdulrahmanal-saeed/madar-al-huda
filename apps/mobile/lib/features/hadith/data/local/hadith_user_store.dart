/// The user's own hadith data in `user.sqlite`: favorites, bookmarks,
/// reading and memorization progress.
///
/// Kept apart from installed content so updating, removing or rebuilding
/// content can never touch it. Migrations here only ever add; a corrupt file
/// is set aside, never deleted. See docs/hadith/MIGRATION.md.
library;

import 'dart:io';

import 'package:sqflite/sqflite.dart';

/// User schema steps. Index `i` upgrades from version `i` to `i + 1`.
/// Steps must preserve every existing row.
final List<Future<void> Function(DatabaseExecutor)> hadithUserMigrations = [
  _userV1,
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
  });

  final String stableId;
  final bool favorite;
  final bool bookmarked;
  final HadithReadStatus read;
  final HadithMemorization memorization;
  final DateTime? lastReadAt;
  final DateTime? reviewAt;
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
  });
  Future<void> setReadingPosition(
    String bookId,
    String stableId, {
    String? entryId,
  });
  Future<HadithReadingPosition?> readingPosition(String bookId);
  Future<HadithReadingPosition?> latestReadingPosition();
  Future<int> readCount(Iterable<String> stableIds);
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

  @override
  Future<void> setMemorization(
    String stableId,
    HadithMemorization status, {
    DateTime? reviewAt,
  }) => _upsert(_db, stableId, {
    'memorization_status': status.name,
    'review_at': reviewAt?.toUtc().toIso8601String(),
  }, DateTime.now().toUtc().toIso8601String());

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
