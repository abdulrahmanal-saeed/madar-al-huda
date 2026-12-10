/// Where tafsir files live on the device, and how a downloaded copy is read.
///
/// Layout under `<app support>/tafsir`:
///
///     manifest.json                 last verified manifest
///     index.json                    installed versions
///     downloads/<id>-<v>.part       resumable download
///     installed/<id>/<version>/     tafsir.db, meta.json, edits.json
///
/// Nothing is ever read from `downloads/`; a version only becomes readable
/// after it is verified and moved into `installed/`.
library;

import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:sqflite/sqflite.dart' as sqflite;

import '../domain/tafsir_models.dart';

final class TafsirPaths {
  const TafsirPaths(this.root);

  final Directory root;

  Directory get installed => Directory('${root.path}/installed');
  Directory get downloads => Directory('${root.path}/downloads');
  File get index => File('${root.path}/index.json');
  File get manifestCache => File('${root.path}/manifest.json');

  Future<void> ensure() async {
    await root.create(recursive: true);
    await downloads.create(recursive: true);
    await installed.create(recursive: true);
  }
}

/// The versions present on this device.
final class TafsirInstalledStore {
  TafsirInstalledStore(this.paths, {this.beforeCommit});

  final TafsirPaths paths;

  /// Test seam: called just before the index is renamed into place. Throwing
  /// simulates a failed index write without touching the old index.
  final Future<void> Function()? beforeCommit;

  Future<T> _locked<T>(Future<T> Function() body) async {
    await paths.ensure();
    // Serialise in-process callers first: a second flock() on the same file
    // from the same process fails on Windows instead of waiting.
    final key = paths.index.path;
    final previous = _queues[key] ?? Future<void>.value();
    final done = Completer<void>();
    _queues[key] = previous.then((_) => done.future);
    await previous;
    try {
      final file = File('${paths.root.path}/index.lock');
      final handle = await file.open(mode: FileMode.append);
      try {
        await handle.lock(FileLock.exclusive);
        return await body();
      } finally {
        try {
          await handle.unlock();
        } on Object {
          // Closing releases the lock anyway.
        }
        await handle.close();
      }
    } finally {
      if (!done.isCompleted) done.complete();
    }
  }

  static final Map<String, Future<void>> _queues = {};

  Future<List<InstalledTafsir>> list() async {
    await paths.ensure();
    if (!await paths.index.exists()) return const [];
    try {
      final value = jsonDecode(await paths.index.readAsString());
      if (value is! Map ||
          value['schema'] != 1 ||
          value['installed'] is! List) {
        return const [];
      }
      final result = <InstalledTafsir>[];
      for (final item in value['installed'] as List) {
        if (item is! Map) continue;
        try {
          final entry = InstalledTafsir.fromJson(item.cast<String, dynamic>());
          if (await File(entry.databasePath).exists()) result.add(entry);
        } on Object {
          // A corrupt index row is skipped, not fatal.
        }
      }
      return result;
    } on Object {
      return const [];
    }
  }

  Future<InstalledTafsir?> find(String id) async {
    for (final entry in await list()) {
      if (entry.id == id) return entry;
    }
    return null;
  }

  /// Writes the index atomically. Callers must hold the lock (put/remove).
  Future<void> _write(List<InstalledTafsir> installed) async {
    await paths.ensure();
    final payload = {
      'schema': 1,
      'installed': [for (final entry in installed) entry.toJson()],
    };
    final staging = File('${paths.index.path}.tmp');
    await staging.writeAsString(jsonEncode(payload), flush: true);
    await beforeCommit?.call();
    await staging.rename(paths.index.path);
  }

  /// Commits [entry] as the installed copy of its book and removes the older
  /// directories only after the index is safely written. If the write fails,
  /// the previous index and directories are untouched.
  Future<void> put(InstalledTafsir entry, {bool prune = true}) async {
    await _locked(() async {
      final installed = [...await list()];
      installed.removeWhere((item) => item.id == entry.id);
      installed.add(entry);
      await _write(installed);
      if (prune) {
        await _pruneDirectories(entry.id, _baseName(entry.path));
      }
    });
  }

  /// Removes a version and its files. User bookmarks and reading position are
  /// kept elsewhere and are never touched here.
  Future<void> remove(String id) async {
    await _locked(() async {
      final installed = [...await list()];
      installed.removeWhere((item) => item.id == id);
      await _write(installed);
    });
    final folder = Directory('${paths.installed.path}/$id');
    if (await folder.exists()) await folder.delete(recursive: true);
    final downloads = paths.downloads;
    if (await downloads.exists()) {
      await for (final file in downloads.list()) {
        if (file is File &&
            file.uri.pathSegments.isNotEmpty &&
            file.uri.pathSegments.last.startsWith('$id-')) {
          await file.delete();
        }
      }
    }
  }

  /// Drops unreferenced directories and index rows whose database vanished
  /// (for example after the process was killed during an install). Safe to run
  /// at start-up; in-progress staging folders (dot-prefixed) are left alone.
  Future<void> recover() async {
    await _locked(() async {
      final entries = [...await list()];
      // Drop index rows whose files no longer exist.
      await _write(entries);
      final keep = {
        for (final entry in entries) entry.id: _baseName(entry.path),
      };
      for (final entry in entries) {
        await _pruneDirectories(entry.id, keep[entry.id]!);
      }
      // Books no longer installed: remove their known directories but keep
      // hidden staging folders.
      final root = Directory(paths.installed.path);
      if (await root.exists()) {
        await for (final item in root.list()) {
          if (item is! Directory) continue;
          final id = _baseName(item.path);
          if (!keep.containsKey(id)) {
            await _deleteChildren(item.path, keep: const {});
          }
        }
      }
    });
  }

  static String _baseName(String path) =>
      path.split(RegExp(r'[\\/]')).where((part) => part.isNotEmpty).last;

  Future<void> _pruneDirectories(String id, String keep) async {
    final folder = Directory('${paths.installed.path}/$id');
    if (!await folder.exists()) return;
    await _deleteChildren(folder.path, keep: {keep});
  }

  Future<void> _deleteChildren(
    String folder, {
    required Set<String> keep,
  }) async {
    await for (final item in Directory(folder).list()) {
      if (item is! Directory) continue;
      final name = _baseName(item.path);
      if (name.startsWith('.')) continue; // an install in progress
      if (keep.contains(name)) continue;
      try {
        await item.delete(recursive: true);
      } on FileSystemException {
        // A locked folder is retried on the next install or recover().
      }
    }
  }
}

/// Reads one installed SQLite file. Opened read-only, one handle per book.
final class TafsirDatabase {
  TafsirDatabase._(this._db, this.overrides);

  final sqflite.Database _db;

  /// `ayah_key -> text` from the publisher's optional edits file.
  final Map<String, String> overrides;

  static Future<TafsirDatabase> open(InstalledTafsir entry) async {
    final overrides = <String, String>{};
    if (entry.overridesPath != null) {
      try {
        final value = jsonDecode(
          await File(entry.overridesPath!).readAsString(),
        );
        if (value is Map && value['edits'] is List) {
          for (final edit in value['edits'] as List) {
            if (edit is Map &&
                edit['ayah_key'] is String &&
                edit['text'] is String) {
              overrides[edit['ayah_key'] as String] = edit['text'] as String;
            }
          }
        }
      } on Object {
        // A broken overrides file leaves the original text in place.
      }
    }
    final db = await sqflite.openDatabase(
      entry.databasePath,
      readOnly: true,
      singleInstance: false,
    );
    return TafsirDatabase._(db, overrides);
  }

  Future<TafsirEntry?> entry(String bookId, TafsirAyah ayah) async {
    final row = await _row(ayah.key);
    if (row == null) return null;
    var head = row;
    if ((head['text'] as String? ?? '').trim().isEmpty) {
      final target = head['group_ayah_key'] as String? ?? '';
      final resolved = await _row(target);
      if (resolved == null ||
          (resolved['text'] as String? ?? '').trim().isEmpty) {
        return null;
      }
      head = resolved;
    }
    final headKey = head['ayah_key'] as String;
    final members = (head['ayah_keys'] as String? ?? '')
        .split(',')
        .map((value) => value.trim())
        .where((value) => value.isNotEmpty)
        .toList();
    return TafsirEntry(
      bookId: bookId,
      ayah: ayah.key,
      group: headKey,
      from: (head['from_ayah'] as String?)?.isNotEmpty == true
          ? head['from_ayah'] as String
          : (members.isEmpty ? ayah.key : members.first),
      to: (head['to_ayah'] as String?)?.isNotEmpty == true
          ? head['to_ayah'] as String
          : (members.isEmpty ? ayah.key : members.last),
      ayahs: members.isEmpty ? [ayah.key] : members,
      text: overrides[headKey] ?? head['text'] as String,
      language: 'ar',
      direction: 'rtl',
      version: '',
      edited: overrides.containsKey(headKey),
    );
  }

  Future<Map<String, Object?>?> _row(String key) async {
    final rows = await _db.query(
      'tafsir',
      columns: [
        'ayah_key',
        'group_ayah_key',
        'from_ayah',
        'to_ayah',
        'ayah_keys',
        'text',
      ],
      where: 'ayah_key = ?',
      whereArgs: [key],
      limit: 1,
    );
    return rows.isEmpty ? null : rows.first;
  }

  /// Case-insensitive substring search over the stored passages.
  Future<TafsirSearchPage> search(
    String bookId,
    String term, {
    int limit = 30,
  }) async {
    final pattern = '%${term.replaceAll('%', r'\%').replaceAll('_', r'\_')}%';
    final total =
        sqflite.Sqflite.firstIntValue(
          await _db.rawQuery(
            "SELECT COUNT(*) FROM tafsir WHERE trim(COALESCE(text, '')) <> '' "
            "AND text LIKE ? ESCAPE '\\'",
            [pattern],
          ),
        ) ??
        0;
    final rows = await _db.rawQuery(
      'SELECT ayah_key, from_ayah, to_ayah, text FROM tafsir '
      "WHERE trim(COALESCE(text, '')) <> '' AND text LIKE ? ESCAPE '\\' "
      'ORDER BY ayah_key LIMIT ${limit.clamp(1, 50)}',
      [pattern],
    );
    return TafsirSearchPage(
      bookId: bookId,
      term: term,
      total: total,
      hits: [
        for (final row in rows)
          TafsirSearchHit(
            ayah: row['ayah_key'] as String,
            from: row['from_ayah'] as String? ?? '',
            to: row['to_ayah'] as String? ?? '',
            excerpt: _excerpt(row['text'] as String? ?? '', term),
          ),
      ],
    );
  }

  Future<int> textEntries() async =>
      sqflite.Sqflite.firstIntValue(
        await _db.rawQuery(
          "SELECT COUNT(*) FROM tafsir WHERE trim(COALESCE(text, '')) <> ''",
        ),
      ) ??
      0;

  Future<String> integrity() async {
    final rows = await _db.rawQuery('PRAGMA integrity_check');
    return rows.isEmpty ? 'unknown' : '${rows.first.values.first}';
  }

  Future<void> close() => _db.close();
}

String _excerpt(String html, String term) {
  final plain = html
      .replaceAll(RegExp(r'<[^>]*>'), ' ')
      .replaceAll(RegExp(r'\s+'), ' ')
      .trim();
  final index = plain.toLowerCase().indexOf(term.toLowerCase());
  final start = index <= 80 ? 0 : index - 80;
  final end = (start + 260).clamp(0, plain.length);
  return '${start > 0 ? '…' : ''}${plain.substring(start, end)}'
      '${end < plain.length ? '…' : ''}';
}
