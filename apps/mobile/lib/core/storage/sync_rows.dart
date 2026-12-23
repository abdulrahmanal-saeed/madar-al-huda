import 'package:sqflite/sqflite.dart';

/// A row to save, or to remove when [row] is null, named by its [id] columns.
typedef SyncRow = ({Map<String, Object?> id, Map<String, Object?>? row});

/// Saves rows that came from the user's account. A row this version cannot
/// hold, for example one from a newer version of the app, is left out and the
/// others are still saved.
Future<void> applySyncRows(
  Database db,
  String table,
  List<SyncRow> changes,
) async {
  final columns = {
    for (final column in await db.rawQuery('PRAGMA table_info($table)'))
      column['name']! as String,
  };
  await db.transaction((txn) async {
    for (final (:id, :row) in changes) {
      final where = id.keys.map((column) => '$column = ?').join(' AND ');
      final args = id.values.toList();
      if (row == null) {
        await txn.delete(table, where: where, whereArgs: args);
        continue;
      }
      if (!columns.containsAll(row.keys)) continue;
      final values = {
        for (final column in columns)
          if (!id.containsKey(column) && (column != 'id' || row['id'] != null))
            column: row[column],
      };
      final known = await txn.query(table, where: where, whereArgs: args);
      try {
        known.isEmpty
            ? await txn.insert(table, {
                ...id,
                for (final MapEntry(:key, :value) in values.entries)
                  key: ?value,
              })
            : await txn.update(table, values, where: where, whereArgs: args);
      } on DatabaseException {
        // A constraint of this version refuses it; the phone goes without.
      }
    }
  });
}
