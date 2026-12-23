/// What this phone last saw and last agreed with the account, in
/// `account_sync.db`. Comparing against it is how a change or a removal is
/// noticed without every feature having to report it.
library;

import 'dart:convert';

import 'package:sqflite/sqflite.dart';

import 'sync_item.dart';

final class ShadowItem {
  const ShadowItem({
    required this.data,
    required this.changedAt,
    this.base,
    this.pending = false,
  });

  /// The phone's own content when last looked at; null once removed.
  final Object? data;

  /// What phone and account last agreed on; null when they never did.
  final Object? base;
  final DateTime changedAt;

  /// Changed here and not in the account yet.
  final bool pending;
}

class SyncShadow {
  SyncShadow._(this._db);

  final Database _db;

  /// Losing this file loses no progress: the next sync compares everything
  /// again. So an unreadable one is simply started over.
  static Future<SyncShadow> open(DatabaseFactory factory, String path) async {
    try {
      return SyncShadow._(await _open(factory, path));
    } on Object {
      await factory.deleteDatabase(path);
      return SyncShadow._(await _open(factory, path));
    }
  }

  static Future<Database> _open(
    DatabaseFactory factory,
    String path,
  ) => factory.openDatabase(
    path,
    options: OpenDatabaseOptions(
      version: 1,
      onCreate: (db, _) async {
        await db.execute('''CREATE TABLE sync_item(
              kind TEXT NOT NULL,
              item TEXT NOT NULL,
              data TEXT NOT NULL,
              base TEXT NOT NULL,
              changed_at TEXT NOT NULL,
              pending INTEGER NOT NULL,
              PRIMARY KEY(kind, item)) WITHOUT ROWID''');
        await db.execute(
          'CREATE TABLE sync_meta(key TEXT PRIMARY KEY, value TEXT NOT NULL)',
        );
      },
    ),
  );

  Future<void> close() => _db.close();

  Future<String?> meta(String key) async {
    final rows = await _db.query(
      'sync_meta',
      where: 'key = ?',
      whereArgs: [key],
    );
    return rows.isEmpty ? null : rows.single['value']! as String;
  }

  Future<Map<SyncKey, ShadowItem>> load() async => {
    for (final row in await _db.query('sync_item'))
      (kind: row['kind']! as String, item: row['item']! as String): ShadowItem(
        data: jsonDecode(row['data']! as String),
        base: jsonDecode(row['base']! as String),
        changedAt: DateTime.parse(row['changed_at']! as String),
        pending: row['pending'] == 1,
      ),
  };

  /// Saves items and notes together, or not at all.
  Future<void> save(
    Map<SyncKey, ShadowItem> items, {
    Map<String, String> meta = const {},
  }) async {
    if (items.isEmpty && meta.isEmpty) return;
    await _db.transaction((txn) async {
      final batch = txn.batch();
      for (final MapEntry(:key, :value) in items.entries) {
        batch.insert('sync_item', {
          'kind': key.kind,
          'item': key.item,
          'data': canonicalJson(value.data),
          'base': canonicalJson(value.base),
          'changed_at': value.changedAt.toUtc().toIso8601String(),
          'pending': value.pending ? 1 : 0,
        }, conflictAlgorithm: ConflictAlgorithm.replace);
      }
      for (final MapEntry(:key, :value) in meta.entries) {
        batch.insert('sync_meta', {
          'key': key,
          'value': value,
        }, conflictAlgorithm: ConflictAlgorithm.replace);
      }
      await batch.commit(noResult: true);
    });
  }

  Future<void> forget(String kind) =>
      _db.delete('sync_item', where: 'kind = ?', whereArgs: [kind]);

  Future<void> clear() => _db.transaction((txn) async {
    await txn.delete('sync_item');
    await txn.delete('sync_meta');
  });
}
