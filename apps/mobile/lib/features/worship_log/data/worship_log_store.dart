/// The worship log in `worship_log.db`, on this device. Removed records stay
/// as marked rows, so a second phone learns that they were removed.
///
/// Migrations only add; a corrupt file is set aside, never deleted.
library;

import 'dart:io';

import 'package:sqflite/sqflite.dart';

import '../domain/worship_log.dart';

final List<Future<void> Function(DatabaseExecutor)> worshipLogMigrations = [
  (db) => db.execute('''CREATE TABLE worship_log(
    kind TEXT NOT NULL,
    key TEXT NOT NULL,
    value TEXT NOT NULL,
    updated_at TEXT NOT NULL,
    deleted INTEGER NOT NULL DEFAULT 0,
    PRIMARY KEY(kind, key)) WITHOUT ROWID'''),
];

final class WorshipRecord {
  const WorshipRecord({
    required this.kind,
    required this.key,
    required this.value,
    required this.updatedAt,
    this.deleted = false,
  });

  final LogKind kind;
  final String key;
  final String value;
  final DateTime updatedAt;
  final bool deleted;
}

class WorshipLogStore {
  WorshipLogStore._(this._db, {this.recoveredFrom});

  final Database _db;

  /// Where an unreadable file was moved, when one was found on open.
  final String? recoveredFrom;

  static Future<WorshipLogStore> open(
    DatabaseFactory factory,
    String path,
  ) async {
    Database? db;
    try {
      db = await _open(factory, path);
      final check = await db.rawQuery('PRAGMA quick_check');
      if (check.isNotEmpty && check.first.values.first == 'ok') {
        return WorshipLogStore._(db);
      }
    } on Object {
      // Set the file aside below.
    }
    try {
      await db?.close();
    } on Object {
      // Already unusable.
    }
    final aside =
        '$path.corrupt-${DateTime.now().toUtc().millisecondsSinceEpoch}';
    await File(path).rename(aside);
    return WorshipLogStore._(await _open(factory, path), recoveredFrom: aside);
  }

  static Future<Database> _open(DatabaseFactory factory, String path) =>
      factory.openDatabase(
        path,
        options: OpenDatabaseOptions(
          version: worshipLogMigrations.length,
          onCreate: (db, _) async {
            for (final step in worshipLogMigrations) {
              await step(db);
            }
          },
          onUpgrade: (db, from, to) async {
            for (var v = from; v < to; v++) {
              await worshipLogMigrations[v](db);
            }
          },
        ),
      );

  Future<void> close() => _db.close();

  Future<WorshipLog> load() async => WorshipLog({
    for (final record in await records())
      if (!record.deleted) (record.kind, record.key): record.value,
  });

  /// Every row, removed ones included. A kind from a newer version is left
  /// alone in the file.
  Future<List<WorshipRecord>> records() async {
    final kinds = LogKind.values.asNameMap();
    return [
      for (final row in await _db.query('worship_log'))
        if (kinds[row['kind']] case final kind?)
          WorshipRecord(
            kind: kind,
            key: row['key']! as String,
            value: row['value']! as String,
            updatedAt: DateTime.parse(row['updated_at']! as String),
            deleted: row['deleted'] == 1,
          ),
    ];
  }

  /// Saves [value], or marks the record removed when it is null.
  Future<void> put(LogKey key, String? value, {DateTime? now}) =>
      _db.insert('worship_log', {
        'kind': key.$1.name,
        'key': key.$2,
        'value': value ?? '',
        'updated_at': (now ?? DateTime.now()).toUtc().toIso8601String(),
        'deleted': value == null ? 1 : 0,
      }, conflictAlgorithm: ConflictAlgorithm.replace);

  /// Takes records from another device: the later change of each one stays.
  Future<int> merge(Iterable<WorshipRecord> incoming) =>
      _db.transaction((txn) async {
        var changed = 0;
        for (final record in incoming) {
          final at = record.updatedAt.toUtc().toIso8601String();
          final mine = await txn.query(
            'worship_log',
            columns: ['updated_at'],
            where: 'kind = ? AND key = ?',
            whereArgs: [record.kind.name, record.key],
          );
          if (mine.isNotEmpty &&
              !DateTime.parse(mine.first['updated_at']! as String)
                  .isBefore(record.updatedAt.toUtc())) {
            continue;
          }
          await txn.insert('worship_log', {
            'kind': record.kind.name,
            'key': record.key,
            'value': record.value,
            'updated_at': at,
            'deleted': record.deleted ? 1 : 0,
          }, conflictAlgorithm: ConflictAlgorithm.replace);
          changed++;
        }
        return changed;
      });
}
