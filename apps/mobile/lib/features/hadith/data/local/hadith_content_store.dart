/// Installed hadith content in `content.sqlite`.
///
/// Every row belongs to one package. A package is installed or replaced in a
/// single transaction, so a failure always leaves the previous version in
/// place. This database holds nothing a user created: it can be deleted and
/// rebuilt from the package files at any time. See docs/hadith/DATA_SCHEMA.md.
library;

import 'dart:convert';

import 'package:sqflite/sqflite.dart';

import '../../domain/hadith_grade.dart';
import '../../domain/hadith_records.dart';
import '../../domain/hadith_search_text.dart';
import '../packages/hadith_package.dart';

List<HadithQuranRef> _readQuranRefs(Object? stored) {
  if (stored is! String || stored.isEmpty) return const [];
  try {
    return [
      for (final item in jsonDecode(stored) as List)
        HadithQuranRef(
          surah: (item as Map)['surah']! as int,
          from: item['from']! as int,
          to: item['to']! as int,
        ),
    ];
  } on Object {
    return const [];
  }
}

/// Content schema steps. Index `i` upgrades from version `i` to `i + 1`.
/// Content can always be re-imported, so a step may rebuild tables.
final List<Future<void> Function(DatabaseExecutor)> hadithContentMigrations = [
  _contentV1,
  _contentV2,
  _contentV3,
  _contentV4,
  _contentV5,
];

int get hadithContentSchemaVersion => hadithContentMigrations.length;

Future<void> _contentV4(DatabaseExecutor db) => db.execute(
  "ALTER TABLE hadiths ADD COLUMN editorial_json TEXT NOT NULL DEFAULT '{}'",
);

// Only derived full-text columns are folded. Installed record text stays intact.
Future<void> _contentV5(DatabaseExecutor db) {
  const columns = [
    'title',
    'body',
    'narrator',
    'book',
    'numbers',
    'explanation',
    'extra',
  ];
  final changes = [
    for (final column in columns)
      "$column = replace(replace($column, 'ی', 'ي'), 'ک', 'ك')",
  ].join(', ');
  final affected = [
    for (final column in columns) "$column LIKE '%ی%' OR $column LIKE '%ک%'",
  ].join(' OR ');
  return db.execute('UPDATE hadith_search SET $changes WHERE $affected');
}

/// Verified relationships between a hadith and other content (verses,
/// tafsir, fiqh issues, adhkar, articles, lessons, other hadiths…). Only
/// published, approved links arrive in a package.
Future<void> _contentV3(DatabaseExecutor db) async {
  await db.execute('''CREATE TABLE hadith_relationships(
      package_id TEXT NOT NULL,
      id TEXT NOT NULL,
      hadith_id TEXT NOT NULL,
      target_type TEXT NOT NULL,
      target_id TEXT NOT NULL,
      relation_type TEXT NOT NULL,
      description_ar TEXT NOT NULL DEFAULT '',
      description_en TEXT NOT NULL DEFAULT '',
      label_ar TEXT NOT NULL DEFAULT '',
      label_en TEXT NOT NULL DEFAULT '',
      evidence TEXT NOT NULL DEFAULT '',
      locator TEXT NOT NULL DEFAULT '',
      revision INTEGER NOT NULL DEFAULT 1,
      PRIMARY KEY(package_id, id))''');
  await db.execute(
    'CREATE INDEX relationships_hadith ON hadith_relationships(hadith_id)',
  );
}

/// Chapters can name the verses their introduction refers to (a JSON list).
Future<void> _contentV2(DatabaseExecutor db) => db.execute(
  "ALTER TABLE hadith_chapters ADD COLUMN quran_refs TEXT NOT NULL DEFAULT ''",
);

Future<void> _contentV1(DatabaseExecutor db) async {
  for (final statement in const [
    '''CREATE TABLE hadith_packages(
      id TEXT PRIMARY KEY,
      version TEXT NOT NULL,
      schema_version INTEGER NOT NULL,
      sha256 TEXT NOT NULL,
      bytes INTEGER NOT NULL,
      title_ar TEXT NOT NULL DEFAULT '',
      title_en TEXT NOT NULL DEFAULT '',
      bundled INTEGER NOT NULL DEFAULT 0,
      installed_at TEXT NOT NULL)''',
    '''CREATE TABLE hadith_sources(
      package_id TEXT NOT NULL, id TEXT NOT NULL,
      name_ar TEXT NOT NULL DEFAULT '', name_en TEXT NOT NULL DEFAULT '',
      publisher TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
      license TEXT NOT NULL DEFAULT '', version TEXT NOT NULL DEFAULT '',
      redistribution TEXT NOT NULL, modification TEXT NOT NULL DEFAULT '',
      credit_ar TEXT NOT NULL DEFAULT '', credit_en TEXT NOT NULL DEFAULT '',
      PRIMARY KEY(package_id, id))''',
    '''CREATE TABLE hadith_books(
      package_id TEXT NOT NULL, id TEXT NOT NULL, slug TEXT NOT NULL DEFAULT '',
      title_ar TEXT NOT NULL DEFAULT '', title_en TEXT NOT NULL DEFAULT '',
      author_ar TEXT NOT NULL DEFAULT '', author_en TEXT NOT NULL DEFAULT '',
      description_ar TEXT NOT NULL DEFAULT '',
      description_en TEXT NOT NULL DEFAULT '',
      edition TEXT NOT NULL DEFAULT '', cover_url TEXT NOT NULL DEFAULT '',
      sort_order INTEGER NOT NULL DEFAULT 0,
      PRIMARY KEY(package_id, id))''',
    '''CREATE TABLE hadith_chapters(
      package_id TEXT NOT NULL, id TEXT NOT NULL, book_id TEXT NOT NULL,
      parent_id TEXT,
      title_ar TEXT NOT NULL DEFAULT '', title_en TEXT NOT NULL DEFAULT '',
      description_ar TEXT NOT NULL DEFAULT '',
      description_en TEXT NOT NULL DEFAULT '',
      intro_ar TEXT NOT NULL DEFAULT '', intro_en TEXT NOT NULL DEFAULT '',
      sort_order INTEGER NOT NULL DEFAULT 0,
      PRIMARY KEY(package_id, id))''',
    '''CREATE TABLE hadiths(
      package_id TEXT NOT NULL, stable_id TEXT NOT NULL, legacy_id TEXT,
      revision INTEGER NOT NULL,
      title_ar TEXT NOT NULL DEFAULT '', title_en TEXT NOT NULL DEFAULT '',
      text_ar TEXT NOT NULL DEFAULT '', text_en TEXT NOT NULL DEFAULT '',
      intro_ar TEXT NOT NULL DEFAULT '', intro_en TEXT NOT NULL DEFAULT '',
      narrator_id TEXT,
      narrator_ar TEXT NOT NULL DEFAULT '', narrator_en TEXT NOT NULL DEFAULT '',
      isnad_ar TEXT NOT NULL DEFAULT '',
      explanation_ar TEXT NOT NULL DEFAULT '',
      explanation_en TEXT NOT NULL DEFAULT '',
      editor_note_ar TEXT NOT NULL DEFAULT '',
      editor_note_en TEXT NOT NULL DEFAULT '',
      takhrij_ar TEXT NOT NULL DEFAULT '', takhrij_en TEXT NOT NULL DEFAULT '',
      text_source_id TEXT NOT NULL DEFAULT '',
      translation_source_id TEXT NOT NULL DEFAULT '',
      explanation_source_id TEXT NOT NULL DEFAULT '',
      source_version TEXT NOT NULL DEFAULT '',
      review_status TEXT NOT NULL CHECK(review_status = 'published'),
      updated_at TEXT NOT NULL DEFAULT '',
      PRIMARY KEY(package_id, stable_id))''',
    'CREATE INDEX hadiths_stable ON hadiths(stable_id, revision)',
    'CREATE INDEX hadiths_legacy ON hadiths(legacy_id)',
    '''CREATE TABLE hadith_book_entries(
      package_id TEXT NOT NULL, id TEXT NOT NULL, hadith_id TEXT NOT NULL,
      book_id TEXT NOT NULL, chapter_id TEXT,
      number TEXT NOT NULL, sort_order INTEGER NOT NULL DEFAULT 0,
      edition TEXT NOT NULL DEFAULT '',
      text_ar TEXT NOT NULL DEFAULT '', text_en TEXT NOT NULL DEFAULT '',
      PRIMARY KEY(package_id, id))''',
    'CREATE INDEX entries_book ON hadith_book_entries(book_id, chapter_id, sort_order)',
    'CREATE INDEX entries_hadith ON hadith_book_entries(hadith_id)',
    '''CREATE TABLE hadith_references(
      package_id TEXT NOT NULL, hadith_id TEXT NOT NULL,
      sort_order INTEGER NOT NULL,
      book_ar TEXT NOT NULL DEFAULT '', book_en TEXT NOT NULL DEFAULT '',
      author_ar TEXT NOT NULL DEFAULT '', author_en TEXT NOT NULL DEFAULT '',
      chapter TEXT NOT NULL DEFAULT '', number TEXT NOT NULL DEFAULT '',
      volume TEXT NOT NULL DEFAULT '', page TEXT NOT NULL DEFAULT '',
      edition TEXT NOT NULL DEFAULT '', url TEXT NOT NULL DEFAULT '',
      PRIMARY KEY(package_id, hadith_id, sort_order))''',
    '''CREATE TABLE hadith_gradings(
      package_id TEXT NOT NULL, hadith_id TEXT NOT NULL,
      sort_order INTEGER NOT NULL,
      grade_ar TEXT NOT NULL DEFAULT '', grade_en TEXT NOT NULL DEFAULT '',
      scholar_ar TEXT NOT NULL DEFAULT '', scholar_en TEXT NOT NULL DEFAULT '',
      reference TEXT NOT NULL DEFAULT '', notes TEXT NOT NULL DEFAULT '',
      reviewed_at TEXT NOT NULL DEFAULT '', source_id TEXT NOT NULL DEFAULT '',
      PRIMARY KEY(package_id, hadith_id, sort_order))''',
    '''CREATE TABLE hadith_benefits(
      package_id TEXT NOT NULL, hadith_id TEXT NOT NULL,
      sort_order INTEGER NOT NULL,
      text_ar TEXT NOT NULL DEFAULT '', text_en TEXT NOT NULL DEFAULT '',
      source_id TEXT NOT NULL DEFAULT '',
      PRIMARY KEY(package_id, hadith_id, sort_order))''',
    '''CREATE TABLE hadith_words(
      package_id TEXT NOT NULL, hadith_id TEXT NOT NULL,
      sort_order INTEGER NOT NULL, word_ar TEXT NOT NULL,
      meaning_ar TEXT NOT NULL DEFAULT '', meaning_en TEXT NOT NULL DEFAULT '',
      source_id TEXT NOT NULL DEFAULT '',
      PRIMARY KEY(package_id, hadith_id, sort_order))''',
    '''CREATE TABLE hadith_topics(
      package_id TEXT NOT NULL, id TEXT NOT NULL, parent_id TEXT,
      title_ar TEXT NOT NULL DEFAULT '', title_en TEXT NOT NULL DEFAULT '',
      sort_order INTEGER NOT NULL DEFAULT 0,
      PRIMARY KEY(package_id, id))''',
    '''CREATE TABLE hadith_topic_links(
      package_id TEXT NOT NULL, hadith_id TEXT NOT NULL, topic_id TEXT NOT NULL,
      PRIMARY KEY(package_id, hadith_id, topic_id))''',
    // Normalised copies for search only; the shown text is never altered.
    '''CREATE VIRTUAL TABLE hadith_search USING fts4(
      package_id, stable_id, title, body, narrator, book, numbers,
      explanation, extra,
      notindexed=package_id, notindexed=stable_id)''',
  ]) {
    await db.execute(statement);
  }
}

const _childTables = [
  'hadith_relationships',
  'hadith_references',
  'hadith_gradings',
  'hadith_benefits',
  'hadith_words',
  'hadith_topic_links',
];

const _packageTables = [
  'hadith_sources',
  'hadith_books',
  'hadith_chapters',
  'hadiths',
  'hadith_book_entries',
  'hadith_topics',
  ..._childTables,
  'hadith_search',
];

/// A package as recorded on the device.
final class InstalledHadithPackage {
  const InstalledHadithPackage({
    required this.id,
    required this.version,
    required this.sha256,
    required this.bytes,
    required this.title,
    required this.bundled,
    required this.installedAt,
  });

  final String id;
  final String version;
  final String sha256;
  final int bytes;
  final LocalizedText title;
  final bool bundled;
  final String installedAt;
}

class HadithContentStore {
  HadithContentStore._(this._db, {required this.rebuilt});

  final Database _db;

  /// True when the file was unreadable or failed its integrity check and was
  /// recreated empty. The caller re-imports the stored package files.
  final bool rebuilt;

  /// Search ranks at most this many matches; the rest are not shown.
  static const searchWindow = 500;

  static Future<HadithContentStore> open(
    DatabaseFactory factory,
    String path,
  ) async {
    Database? db;
    try {
      db = await _open(factory, path);
      final check = await db.rawQuery('PRAGMA quick_check');
      if (check.isNotEmpty && check.first.values.first == 'ok') {
        return HadithContentStore._(db, rebuilt: false);
      }
    } on Object {
      // Fall through and rebuild from the package files.
    }
    try {
      await db?.close();
    } on Object {
      // Already unusable.
    }
    await factory.deleteDatabase(path);
    return HadithContentStore._(await _open(factory, path), rebuilt: true);
  }

  static Future<Database> _open(DatabaseFactory factory, String path) =>
      factory.openDatabase(
        path,
        options: OpenDatabaseOptions(
          version: hadithContentSchemaVersion,
          onCreate: (db, version) async {
            for (final step in hadithContentMigrations) {
              await step(db);
            }
          },
          onUpgrade: (db, from, to) async {
            for (var v = from; v < to; v++) {
              await hadithContentMigrations[v](db);
            }
          },
          // A newer app wrote this file; content is rebuilt from packages.
          onDowngrade: onDatabaseDowngradeDelete,
        ),
      );

  Future<void> close() => _db.close();

  Future<List<InstalledHadithPackage>> installedPackages() async => [
    for (final row in await _db.query('hadith_packages', orderBy: 'id'))
      InstalledHadithPackage(
        id: row['id']! as String,
        version: row['version']! as String,
        sha256: row['sha256']! as String,
        bytes: row['bytes']! as int,
        title: LocalizedText.of(
          row['title_ar'] as String?,
          row['title_en'] as String?,
        ),
        bundled: row['bundled'] == 1,
        installedAt: row['installed_at']! as String,
      ),
  ];

  Future<InstalledHadithPackage?> installed(String id) async =>
      (await installedPackages()).where((p) => p.id == id).firstOrNull;

  /// Installs [package] atomically. A full package replaces every row of
  /// the same id; a delta applies on top of [HadithPackage.baseVersion] and
  /// fails, leaving everything unchanged, if another version is installed.
  Future<void> install(
    HadithPackage package, {
    required String sha256,
    required int bytes,
    bool bundled = false,
    DateTime? now,
  }) async {
    await _db.transaction((txn) async {
      final current = await txn.query(
        'hadith_packages',
        where: 'id = ?',
        whereArgs: [package.id],
      );
      final pid = package.id;
      if (package.isDelta) {
        if (current.isEmpty ||
            current.first['version'] != package.baseVersion) {
          throw HadithPackageException(
            'delta ${package.version} needs ${package.baseVersion} installed',
          );
        }
        await _applyDeletes(txn, pid, package);
      } else {
        for (final table in _packageTables) {
          await txn.delete(table, where: 'package_id = ?', whereArgs: [pid]);
        }
      }
      await _write(txn, package);
      await _checkLinks(txn, pid);
      await _reindex(txn, package);
      await txn.insert('hadith_packages', {
        'id': pid,
        'version': package.version,
        'schema_version': hadithPackageSchemaVersion,
        'sha256': sha256,
        'bytes': bytes,
        'title_ar': package.title.ar,
        'title_en': package.title.en,
        'bundled': bundled ? 1 : 0,
        'installed_at': (now ?? DateTime.now()).toUtc().toIso8601String(),
      }, conflictAlgorithm: ConflictAlgorithm.replace);
    });
  }

  /// Removes a package's content. User progress lives elsewhere and stays.
  Future<void> remove(String packageId) => _db.transaction((txn) async {
    for (final table in [..._packageTables, 'hadith_packages']) {
      await txn.delete(
        table,
        where: table == 'hadith_packages' ? 'id = ?' : 'package_id = ?',
        whereArgs: [packageId],
      );
    }
  });

  Future<void> _applyDeletes(
    Transaction txn,
    String pid,
    HadithPackage package,
  ) async {
    Future<void> drop(String table, String column, Iterable<String> ids) async {
      for (final id in ids) {
        await txn.delete(
          table,
          where: 'package_id = ? AND $column = ?',
          whereArgs: [pid, id],
        );
      }
    }

    // Updated hadiths are written whole, so their old child rows go first.
    final replaced = {
      ...package.deletes.hadiths,
      for (final hadith in package.hadiths) hadith.stableId,
    };
    await drop('hadiths', 'stable_id', replaced);
    for (final table in _childTables) {
      await drop(table, 'hadith_id', replaced);
    }
    await drop('hadith_book_entries', 'hadith_id', package.deletes.hadiths);
    await drop('hadith_book_entries', 'id', {
      ...package.deletes.entries,
      for (final entry in package.entries) entry.id,
    });
    await drop('hadith_chapters', 'id', {
      ...package.deletes.chapters,
      for (final chapter in package.chapters) chapter.id,
    });
    await drop('hadith_books', 'id', {
      ...package.deletes.books,
      for (final book in package.books) book.id,
    });
    await drop('hadith_topics', 'id', {
      ...package.deletes.topics,
      for (final topic in package.topics) topic.id,
    });
    await drop('hadith_sources', 'id', [
      for (final source in package.sources) source.id,
    ]);
  }

  Future<void> _write(Transaction txn, HadithPackage package) async {
    final pid = package.id;
    final batch = txn.batch();
    for (final s in package.sources) {
      batch.insert('hadith_sources', {
        'package_id': pid,
        'id': s.id,
        'name_ar': s.name.ar,
        'name_en': s.name.en,
        'publisher': s.publisher,
        'url': s.url,
        'license': s.license,
        'version': s.version,
        'redistribution': s.redistribution,
        'modification': s.modification,
        'credit_ar': s.credit.ar,
        'credit_en': s.credit.en,
      });
    }
    for (final b in package.books) {
      batch.insert('hadith_books', {
        'package_id': pid,
        'id': b.id,
        'slug': b.slug,
        'title_ar': b.title.ar,
        'title_en': b.title.en,
        'author_ar': b.author.ar,
        'author_en': b.author.en,
        'description_ar': b.description.ar,
        'description_en': b.description.en,
        'edition': b.edition,
        'cover_url': b.coverUrl,
        'sort_order': b.sortOrder,
      });
    }
    for (final c in package.chapters) {
      batch.insert('hadith_chapters', {
        'package_id': pid,
        'id': c.id,
        'book_id': c.bookId,
        'parent_id': c.parentId,
        'title_ar': c.title.ar,
        'title_en': c.title.en,
        'description_ar': c.description.ar,
        'description_en': c.description.en,
        'intro_ar': c.intro.ar,
        'intro_en': c.intro.en,
        'quran_refs': c.quranRefs.isEmpty
            ? ''
            : jsonEncode([
                for (final r in c.quranRefs)
                  {'surah': r.surah, 'from': r.from, 'to': r.to},
              ]),
        'sort_order': c.sortOrder,
      });
    }
    for (final t in package.topics) {
      batch.insert('hadith_topics', {
        'package_id': pid,
        'id': t.id,
        'parent_id': t.parentId,
        'title_ar': t.title.ar,
        'title_en': t.title.en,
        'sort_order': t.sortOrder,
      });
    }
    for (final h in package.hadiths) {
      final id = h.stableId;
      batch.insert('hadiths', {
        'package_id': pid,
        'stable_id': id,
        'legacy_id': h.legacyId,
        'revision': h.revision,
        'title_ar': h.title.ar,
        'title_en': h.title.en,
        'text_ar': h.text.ar,
        'text_en': h.text.en,
        'intro_ar': h.intro.ar,
        'intro_en': h.intro.en,
        'narrator_id': h.narratorId,
        'narrator_ar': h.narrator.ar,
        'narrator_en': h.narrator.en,
        'isnad_ar': h.isnad,
        'explanation_ar': h.explanation.ar,
        'explanation_en': h.explanation.en,
        'editor_note_ar': h.editorNote.ar,
        'editor_note_en': h.editorNote.en,
        'editorial_json': jsonEncode(h.editorial.toJson()),
        'takhrij_ar': h.takhrij.ar,
        'takhrij_en': h.takhrij.en,
        'text_source_id': h.textSourceId,
        'translation_source_id': h.translationSourceId,
        'explanation_source_id': h.explanationSourceId,
        'source_version': h.sourceVersion,
        'review_status': 'published',
        'updated_at': h.updatedAt,
      });
      for (final (i, r) in h.references.indexed) {
        batch.insert('hadith_references', {
          'package_id': pid,
          'hadith_id': id,
          'sort_order': i,
          'book_ar': r.book.ar,
          'book_en': r.book.en,
          'author_ar': r.author.ar,
          'author_en': r.author.en,
          'chapter': r.chapter,
          'number': r.number,
          'volume': r.volume,
          'page': r.page,
          'edition': r.edition,
          'url': r.url,
        });
      }
      for (final (i, g) in h.gradings.indexed) {
        batch.insert('hadith_gradings', {
          'package_id': pid,
          'hadith_id': id,
          'sort_order': i,
          'grade_ar': g.grade.ar,
          'grade_en': g.grade.en,
          'scholar_ar': g.scholar.ar,
          'scholar_en': g.scholar.en,
          'reference': g.reference,
          'notes': g.notes,
          'reviewed_at': g.reviewedAt,
          'source_id': g.sourceId,
        });
      }
      for (final (i, b) in h.benefits.indexed) {
        batch.insert('hadith_benefits', {
          'package_id': pid,
          'hadith_id': id,
          'sort_order': i,
          'text_ar': b.text.ar,
          'text_en': b.text.en,
          'source_id': b.sourceId,
        });
      }
      for (final (i, w) in h.words.indexed) {
        batch.insert('hadith_words', {
          'package_id': pid,
          'hadith_id': id,
          'sort_order': i,
          'word_ar': w.word,
          'meaning_ar': w.meaning.ar,
          'meaning_en': w.meaning.en,
          'source_id': w.sourceId,
        });
      }
      for (final topic in h.topics) {
        batch.insert('hadith_topic_links', {
          'package_id': pid,
          'hadith_id': id,
          'topic_id': topic.id,
        }, conflictAlgorithm: ConflictAlgorithm.ignore);
      }
    }
    for (final e in package.entries) {
      batch.insert('hadith_book_entries', {
        'package_id': pid,
        'id': e.id,
        'hadith_id': e.hadithId,
        'book_id': e.bookId,
        'chapter_id': e.chapterId,
        'number': e.number,
        'sort_order': e.order,
        'edition': e.edition,
        'text_ar': e.text.ar,
        'text_en': e.text.en,
      });
    }
    for (final r in package.relationships) {
      batch.insert('hadith_relationships', {
        'package_id': pid,
        'id': r.id,
        'hadith_id': r.hadithId,
        'target_type': r.targetType.wire,
        'target_id': r.targetId,
        'relation_type': r.relationType.wire,
        'description_ar': r.description.ar,
        'description_en': r.description.en,
        'label_ar': r.targetLabel.ar,
        'label_en': r.targetLabel.en,
        'evidence': r.evidence.isEmpty
            ? ''
            : jsonEncode([
                for (final e in r.evidence)
                  {
                    'sourceId': e.sourceId,
                    'reference': e.reference,
                    'ar': e.note.ar,
                    'en': e.note.en,
                  },
              ]),
        'locator': r.locator.isEmpty ? '' : jsonEncode(r.locator),
        'revision': r.revision,
      }, conflictAlgorithm: ConflictAlgorithm.replace);
    }
    await batch.commit(noResult: true);
  }

  /// Every link inside the package must resolve after the write; otherwise
  /// the whole install rolls back.
  Future<void> _checkLinks(Transaction txn, String pid) async {
    const checks = {
      'an entry points to a missing hadith':
          'SELECT e.id FROM hadith_book_entries e LEFT JOIN hadiths h '
          'ON h.package_id = e.package_id AND h.stable_id = e.hadith_id '
          'WHERE e.package_id = ? AND h.stable_id IS NULL',
      'an entry points to a missing book':
          'SELECT e.id FROM hadith_book_entries e LEFT JOIN hadith_books b '
          'ON b.package_id = e.package_id AND b.id = e.book_id '
          'WHERE e.package_id = ? AND b.id IS NULL',
      'an entry points to a missing chapter':
          'SELECT e.id FROM hadith_book_entries e LEFT JOIN hadith_chapters c '
          'ON c.package_id = e.package_id AND c.id = e.chapter_id '
          'WHERE e.package_id = ? AND e.chapter_id IS NOT NULL AND c.id IS NULL',
      'a chapter points to a missing book':
          'SELECT c.id FROM hadith_chapters c LEFT JOIN hadith_books b '
          'ON b.package_id = c.package_id AND b.id = c.book_id '
          'WHERE c.package_id = ? AND b.id IS NULL',
      'a topic link points to a missing topic':
          'SELECT l.topic_id FROM hadith_topic_links l LEFT JOIN hadith_topics t '
          'ON t.package_id = l.package_id AND t.id = l.topic_id '
          'WHERE l.package_id = ? AND t.id IS NULL',
      'a number repeats within a book':
          'SELECT book_id FROM hadith_book_entries WHERE package_id = ? '
          'GROUP BY book_id, edition, number HAVING COUNT(*) > 1',
    };
    for (final MapEntry(key: problem, value: sql) in checks.entries) {
      final rows = await txn.rawQuery('$sql LIMIT 1', [pid]);
      if (rows.isNotEmpty) throw HadithPackageException('$pid: $problem');
    }
  }

  /// Writes the search rows. A full package is indexed from memory; a delta
  /// re-reads the hadiths it touched, plus every hadith in a book whose
  /// title it changed.
  Future<void> _reindex(Transaction txn, HadithPackage package) async {
    final pid = package.id;
    if (!package.isDelta) {
      final bookTitles = {for (final b in package.books) b.id: b.title};
      final topicTitles = {for (final t in package.topics) t.id: t.title};
      final entriesOf = <String, List<HadithEntry>>{};
      for (final e in package.entries) {
        (entriesOf[e.hadithId] ??= []).add(e);
      }
      final batch = txn.batch();
      for (final h in package.hadiths) {
        final entries = entriesOf[h.stableId] ?? const <HadithEntry>[];
        batch.insert(
          'hadith_search',
          _searchRow(
            pid,
            h,
            entries: entries,
            books: [for (final e in entries) ?bookTitles[e.bookId]],
            topics: [for (final t in h.topics) ?topicTitles[t.id]],
          ),
        );
      }
      await batch.commit(noResult: true);
      return;
    }

    final touchedBooks = {for (final b in package.books) b.id};
    final ids = {
      ...package.deletes.hadiths,
      for (final h in package.hadiths) h.stableId,
      for (final e in package.entries) e.hadithId,
      if (touchedBooks.isNotEmpty)
        for (final row in await txn.query(
          'hadith_book_entries',
          columns: ['hadith_id', 'book_id'],
          where: 'package_id = ?',
          whereArgs: [pid],
        ))
          if (touchedBooks.contains(row['book_id']))
            row['hadith_id']! as String,
    };
    for (final id in ids) {
      await txn.delete(
        'hadith_search',
        where: 'package_id = ? AND stable_id = ?',
        whereArgs: [pid, id],
      );
      final record = await _record(txn, pid, id);
      if (record == null) continue;
      final books = await txn.rawQuery(
        'SELECT b.title_ar, b.title_en FROM hadith_book_entries e '
        'JOIN hadith_books b ON b.package_id = e.package_id AND b.id = e.book_id '
        'WHERE e.package_id = ? AND e.hadith_id = ?',
        [pid, id],
      );
      await txn.insert(
        'hadith_search',
        _searchRow(
          pid,
          record,
          entries: record.entries,
          books: [for (final row in books) _text(row, 'title')],
          topics: [for (final t in record.topics) t.title],
        ),
      );
    }
  }

  static Map<String, Object?> _searchRow(
    String pid,
    HadithRecord record, {
    required List<HadithEntry> entries,
    required List<LocalizedText> books,
    required List<LocalizedText> topics,
  }) {
    String norm(Iterable<String> parts) =>
        hadithIndexText(parts.where((p) => p.isNotEmpty).join(' '));
    return {
      'package_id': pid,
      'stable_id': record.stableId,
      'title': norm([record.title.ar, record.title.en]),
      'body': norm([
        record.text.ar,
        record.text.en,
        for (final e in entries) ...[e.text.ar, e.text.en],
      ]),
      'narrator': norm([
        record.narratorId ?? '',
        record.narrator.ar,
        record.narrator.en,
        for (final n in record.editorial.narrators) ...[
          n.id,
          n.name.ar,
          n.name.en,
        ],
      ]),
      'book': norm([
        for (final b in books) ...[b.ar, b.en],
      ]),
      'numbers': norm([
        for (final e in entries) e.number,
        for (final r in record.references) r.number,
        ?record.legacyId,
      ]),
      'explanation': norm([
        record.explanation.ar,
        record.explanation.en,
        record.editorNote.ar,
        record.editorNote.en,
      ]),
      'extra': norm([
        for (final item in record.editorial.enrichment) ...[
          item.text.ar,
          item.text.en,
        ],
        for (final b in record.benefits) ...[b.text.ar, b.text.en],
        for (final t in topics) ...[t.ar, t.en],
        for (final r in record.references) ...[r.book.ar, r.book.en],
        record.takhrij.ar,
        record.takhrij.en,
        for (final w in record.words) ...[w.word, w.meaning.ar, w.meaning.en],
      ]),
    };
  }

  // ---------------------------------------------------------------- reads

  /// Installed books, ordered as their packages order them, with counts
  /// taken from the installed entries.
  Future<List<HadithBookInfo>> books() async {
    final rows = await _db.rawQuery('''
      SELECT b.*,
        (SELECT COUNT(*) FROM hadith_book_entries e
          WHERE e.package_id = b.package_id AND e.book_id = b.id) AS hadiths,
        (SELECT COUNT(*) FROM hadith_chapters c
          WHERE c.package_id = b.package_id AND c.book_id = b.id) AS chapters
      FROM hadith_books b ORDER BY b.sort_order, b.title_ar''');
    final seen = <String>{};
    return [
      for (final row in rows)
        if (seen.add(row['id']! as String)) _book(row),
    ];
  }

  Future<HadithBookInfo?> book(String id) async =>
      (await books()).where((b) => b.id == id).firstOrNull;

  HadithBookInfo _book(Map<String, Object?> row) => HadithBookInfo(
    id: row['id']! as String,
    packageId: row['package_id']! as String,
    slug: row['slug']! as String,
    title: _text(row, 'title'),
    author: _text(row, 'author'),
    description: _text(row, 'description'),
    edition: row['edition']! as String,
    coverUrl: row['cover_url']! as String,
    sortOrder: row['sort_order']! as int,
    hadithCount: (row['hadiths'] as int?) ?? 0,
    chapterCount: (row['chapters'] as int?) ?? 0,
  );

  Future<List<HadithChapterInfo>> chapters(String bookId) async => [
    for (final row in await _db.query(
      'hadith_chapters',
      where: 'book_id = ?',
      whereArgs: [bookId],
      orderBy: 'sort_order, id',
    ))
      HadithChapterInfo(
        id: row['id']! as String,
        bookId: bookId,
        parentId: row['parent_id'] as String?,
        title: _text(row, 'title'),
        description: _text(row, 'description'),
        intro: _text(row, 'intro'),
        quranRefs: _readQuranRefs(row['quran_refs']),
        sortOrder: row['sort_order']! as int,
      ),
  ];

  /// A book's entries in the edition's order, optionally one chapter only.
  Future<List<HadithEntry>> entries(
    String bookId, {
    String? chapterId,
    int offset = 0,
    int limit = 50,
  }) async {
    final rows = await _db.rawQuery(
      '''
      SELECT e.*, h.title_ar AS h_title_ar, h.title_en AS h_title_en,
        substr(h.text_ar, 1, 200) AS h_text_ar, substr(h.text_en, 1, 200) AS h_text_en
      FROM hadith_book_entries e
      JOIN hadiths h ON h.package_id = e.package_id AND h.stable_id = e.hadith_id
      WHERE e.book_id = ? ${chapterId == null ? '' : 'AND e.chapter_id = ?'}
      ORDER BY e.sort_order, e.id LIMIT ? OFFSET ?''',
      [bookId, ?chapterId, limit, offset],
    );
    return [for (final row in rows) _entry(row)];
  }

  HadithEntry _entry(Map<String, Object?> row) => HadithEntry(
    id: row['id']! as String,
    hadithId: row['hadith_id']! as String,
    bookId: row['book_id']! as String,
    chapterId: row['chapter_id'] as String?,
    number: row['number']! as String,
    order: row['sort_order']! as int,
    edition: row['edition']! as String,
    text: _text(row, 'text'),
    title: LocalizedText.of(
      row['h_title_ar'] as String?,
      row['h_title_en'] as String?,
    ),
    preview: LocalizedText.of(
      row['h_text_ar'] as String?,
      row['h_text_en'] as String?,
    ),
  );

  /// How many entries a book (or one chapter of it) lists.
  Future<int> entryCount(String bookId, {String? chapterId}) async =>
      Sqflite.firstIntValue(
        await _db.rawQuery(
          'SELECT COUNT(*) FROM hadith_book_entries WHERE book_id = ?'
          '${chapterId == null ? '' : ' AND chapter_id = ?'}',
          [bookId, ?chapterId],
        ),
      ) ??
      0;

  /// The zero-based position of [stableId] in the book's list (or the
  /// chapter's), in the same order [entries] uses. Null when it is not there.
  Future<int?> entryIndex(
    String bookId,
    String stableId, {
    String? chapterId,
  }) async {
    final scope =
        'book_id = ?${chapterId == null ? '' : ' AND chapter_id = ?'}';
    final args = [bookId, ?chapterId];
    final me = await _db.rawQuery(
      'SELECT sort_order, id FROM hadith_book_entries WHERE hadith_id = ? AND $scope '
      'ORDER BY sort_order, id LIMIT 1',
      [stableId, ...args],
    );
    if (me.isEmpty) return null;
    final before = await _db.rawQuery(
      'SELECT COUNT(*) FROM hadith_book_entries WHERE $scope AND '
      '(sort_order < ? OR (sort_order = ? AND id < ?))',
      [...args, me.first['sort_order'], me.first['sort_order'], me.first['id']],
    );
    return Sqflite.firstIntValue(before);
  }

  /// The stable ids of a book's hadiths in the edition's order.
  Future<List<String>> bookHadithIds(String bookId) async => [
    for (final row in await _db.rawQuery(
      'SELECT hadith_id FROM hadith_book_entries WHERE book_id = ? '
      'GROUP BY hadith_id ORDER BY MIN(sort_order), hadith_id',
      [bookId],
    ))
      row['hadith_id']! as String,
  ];

  /// Hadiths that share a topic with [stableId], most shared topics first.
  Future<List<({String stableId, LocalizedText title})>> related(
    String stableId, {
    int limit = 6,
  }) async {
    final rows = await _db.rawQuery(
      'SELECT b.hadith_id AS id, COUNT(*) AS shared FROM hadith_topic_links a '
      'JOIN hadith_topic_links b ON a.topic_id = b.topic_id '
      'WHERE a.hadith_id = ? AND b.hadith_id <> ? GROUP BY b.hadith_id '
      'ORDER BY shared DESC, b.hadith_id LIMIT ?',
      [stableId, stableId, limit],
    );
    final found = <({String stableId, LocalizedText title})>[];
    for (final row in rows) {
      final record = await hadith(row['id']! as String);
      if (record != null) {
        found.add((stableId: record.stableId, title: record.title));
      }
    }
    return found;
  }

  /// The newest revision of a hadith across installed packages.
  Future<HadithRecord?> hadith(String stableId) async {
    final rows = await _db.query(
      'hadiths',
      columns: ['package_id'],
      where: 'stable_id = ?',
      whereArgs: [stableId],
      orderBy: 'revision DESC',
      limit: 1,
    );
    if (rows.isEmpty) return null;
    return _record(_db, rows.first['package_id']! as String, stableId);
  }

  Future<HadithRecord?> byLegacyId(String legacyId) async {
    final rows = await _db.query(
      'hadiths',
      columns: ['stable_id'],
      where: 'legacy_id = ?',
      whereArgs: [legacyId],
      orderBy: 'revision DESC',
      limit: 1,
    );
    if (rows.isEmpty) return null;
    return hadith(rows.first['stable_id']! as String);
  }

  /// The approved links of [stableId] to other content.
  Future<List<HadithRelationship>> relationshipsOf(String stableId) async =>
      _relationships(
        await _db.query(
          'hadith_relationships',
          where: 'hadith_id = ?',
          whereArgs: [stableId],
          orderBy: 'relation_type, id',
        ),
      );

  List<HadithRelationship> _relationships(List<Map<String, Object?>> rows) => [
    for (final r in rows)
      if (HadithTargetType.fromWire(r['target_type'] as String?) case final t?)
        if (HadithRelationType.fromWire(r['relation_type'] as String?)
            case final k?)
          HadithRelationship(
            id: r['id']! as String,
            hadithId: r['hadith_id']! as String,
            targetType: t,
            targetId: r['target_id']! as String,
            relationType: k,
            description: _text(r, 'description'),
            targetLabel: _text(r, 'label'),
            revision: r['revision']! as int,
            evidence: _readEvidence(r['evidence']),
            locator: _readLocator(r['locator']),
          ),
  ];

  Map<String, String> _readLocator(Object? raw) {
    if (raw is! String || raw.isEmpty) return const {};
    try {
      final map = jsonDecode(raw);
      return map is Map
          ? {for (final e in map.entries) '${e.key}': '${e.value}'}
          : const {};
    } on FormatException {
      return const {};
    }
  }

  List<HadithRelationEvidence> _readEvidence(Object? raw) {
    if (raw is! String || raw.isEmpty) return const [];
    try {
      final list = jsonDecode(raw);
      if (list is! List) return const [];
      return [
        for (final e in list)
          if (e is Map)
            HadithRelationEvidence(
              sourceId: (e['sourceId'] as String?) ?? '',
              reference: (e['reference'] as String?) ?? '',
              note: LocalizedText.of(e['ar'] as String?, e['en'] as String?),
            ),
      ];
    } on FormatException {
      return const [];
    }
  }

  /// Hadiths installed for [packageId]; 0 means the package is empty.
  Future<int> hadithCountOf(String packageId) async =>
      Sqflite.firstIntValue(
        await _db.rawQuery(
          'SELECT COUNT(*) FROM hadiths WHERE package_id = ?',
          [packageId],
        ),
      ) ??
      0;

  Future<HadithRecord?> _record(
    DatabaseExecutor db,
    String pid,
    String id,
  ) async {
    final rows = await db.query(
      'hadiths',
      where: 'package_id = ? AND stable_id = ?',
      whereArgs: [pid, id],
    );
    if (rows.isEmpty) return null;
    final row = rows.first;
    Future<List<Map<String, Object?>>> children(String table) => db.query(
      table,
      where: 'package_id = ? AND hadith_id = ?',
      whereArgs: [pid, id],
      orderBy: 'sort_order',
    );
    final topics = await db.rawQuery(
      'SELECT t.* FROM hadith_topic_links l JOIN hadith_topics t '
      'ON t.package_id = l.package_id AND t.id = l.topic_id '
      'WHERE l.package_id = ? AND l.hadith_id = ? ORDER BY t.sort_order',
      [pid, id],
    );
    final entries = await db.rawQuery(
      'SELECT * FROM hadith_book_entries WHERE hadith_id = ? '
      'ORDER BY package_id = ? DESC, sort_order',
      [id, pid],
    );
    final editorial = HadithEditorial.fromJson(
      (jsonDecode(row['editorial_json']! as String) as Map)
          .cast<String, Object?>(),
    );
    final sourceIds = <String>{
      ...editorial.sourceIds,
      row['text_source_id']! as String,
      row['translation_source_id']! as String,
      row['explanation_source_id']! as String,
    }..remove('');
    final gradings = await children('hadith_gradings');
    final benefits = await children('hadith_benefits');
    final words = await children('hadith_words');
    for (final r in [...gradings, ...benefits, ...words]) {
      if (r['source_id'] case final String s when s.isNotEmpty) {
        sourceIds.add(s);
      }
    }
    final sources = sourceIds.isEmpty
        ? const <Map<String, Object?>>[]
        : await db.query(
            'hadith_sources',
            where:
                'package_id = ? AND id IN (${List.filled(sourceIds.length, '?').join(',')})',
            whereArgs: [pid, ...sourceIds],
          );
    final seenEntries = <String>{};
    final relationships = _relationships(
      await db.query(
        'hadith_relationships',
        where: 'hadith_id = ?',
        whereArgs: [id],
        orderBy: 'relation_type, id',
      ),
    );
    return HadithRecord(
      relationships: relationships,
      stableId: id,
      packageId: pid,
      legacyId: row['legacy_id'] as String?,
      revision: row['revision']! as int,
      title: _text(row, 'title'),
      text: _text(row, 'text'),
      intro: _text(row, 'intro'),
      narratorId: row['narrator_id'] as String?,
      narrator: _text(row, 'narrator'),
      isnad: row['isnad_ar']! as String,
      explanation: _text(row, 'explanation'),
      editorNote: _text(row, 'editor_note'),
      editorial: editorial,
      takhrij: _text(row, 'takhrij'),
      textSourceId: row['text_source_id']! as String,
      translationSourceId: row['translation_source_id']! as String,
      explanationSourceId: row['explanation_source_id']! as String,
      sourceVersion: row['source_version']! as String,
      updatedAt: row['updated_at']! as String,
      references: [
        for (final r in await children('hadith_references'))
          HadithReference(
            book: _text(r, 'book'),
            author: _text(r, 'author'),
            chapter: r['chapter']! as String,
            number: r['number']! as String,
            volume: r['volume']! as String,
            page: r['page']! as String,
            edition: r['edition']! as String,
            url: r['url']! as String,
          ),
      ],
      gradings: [
        for (final g in gradings)
          HadithGrading(
            grade: _text(g, 'grade'),
            scholar: _text(g, 'scholar'),
            reference: g['reference']! as String,
            notes: g['notes']! as String,
            reviewedAt: g['reviewed_at']! as String,
            sourceId: g['source_id']! as String,
          ),
      ],
      benefits: [
        for (final b in benefits)
          HadithBenefit(
            text: _text(b, 'text'),
            sourceId: b['source_id']! as String,
          ),
      ],
      words: [
        for (final w in words)
          HadithWordMeaning(
            word: w['word_ar']! as String,
            meaning: _text(w, 'meaning'),
            sourceId: w['source_id']! as String,
          ),
      ],
      topics: [
        for (final t in topics)
          HadithTopicInfo(
            id: t['id']! as String,
            parentId: t['parent_id'] as String?,
            title: _text(t, 'title'),
            sortOrder: t['sort_order']! as int,
          ),
      ],
      entries: [
        // A hadith shipped in two packages is listed once per book entry.
        for (final e in entries)
          if (seenEntries.add('${e['book_id']}\u0000${e['id']}')) _entry(e),
      ],
      sources: [
        for (final s in sources)
          HadithSourceInfo(
            id: s['id']! as String,
            name: _text(s, 'name'),
            publisher: s['publisher']! as String,
            url: s['url']! as String,
            license: s['license']! as String,
            version: s['version']! as String,
            redistribution: s['redistribution']! as String,
            modification: s['modification']! as String,
            credit: _text(s, 'credit'),
          ),
      ],
    );
  }

  /// Full-text search over installed content, ranked by where the words
  /// match. At most [searchWindow] matches are ranked.
  Future<HadithSearchPage> search(HadithQuery query) async {
    final match = query.narratorOnly
        ? hadithFtsQuery(query.text, column: 'narrator')
        : hadithFtsQuery(query.text);
    if (match == null) return HadithSearchPage.empty;
    final rows = await _db.rawQuery(
      '''
      SELECT s.package_id, s.stable_id, s.title, s.body, s.narrator, s.book,
        s.numbers, s.explanation, s.extra, h.revision,
        h.title_ar, h.title_en, h.text_ar, h.text_en
      FROM hadith_search s
      JOIN hadiths h ON h.package_id = s.package_id AND h.stable_id = s.stable_id
      WHERE hadith_search MATCH ?
      ${query.bookId == null ? '' : 'AND s.stable_id IN (SELECT hadith_id FROM hadith_book_entries WHERE book_id = ?)'}
      LIMIT $searchWindow''',
      [match, ?query.bookId],
    );
    final terms = hadithSearchTerms(query.text);
    final phrase = terms.join(' ');
    const weights = {
      'title': 6.0,
      'numbers': 5.0,
      'body': 3.0,
      'narrator': 2.0,
      'book': 1.5,
      'explanation': 1.0,
      'extra': 1.0,
    };
    final best = <String, (double, int, Map<String, Object?>)>{};
    for (final row in rows) {
      var score = 0.0;
      for (final MapEntry(key: column, value: weight) in weights.entries) {
        final words = ' ${row[column]} ';
        for (final term in terms) {
          // A whole-word match counts well above a word that only starts
          // with the term: "1234" should not rank below "12340".
          if (words.contains(' $term ')) {
            score += weight * 3;
          } else if (words.contains(' $term')) {
            score += weight;
          }
        }
        if (terms.length > 1 && words.contains(' $phrase')) score += weight * 2;
      }
      final id = row['stable_id']! as String;
      final revision = row['revision']! as int;
      final previous = best[id];
      if (previous == null || revision > previous.$2) {
        best[id] = (score, revision, row);
      }
    }
    var ranked = best.values.toList();
    if (query.gradeTone case final tone?) {
      final tones = await _tones([for (final hit in ranked) hit.$3]);
      ranked = [
        for (final hit in ranked)
          if (tones[hit.$3['stable_id']] == tone) hit,
      ];
    }
    ranked.sort((a, b) {
      final byScore = b.$1.compareTo(a.$1);
      return byScore != 0
          ? byScore
          : (a.$3['stable_id']! as String).compareTo(
              b.$3['stable_id']! as String,
            );
    });
    return HadithSearchPage(
      total: ranked.length,
      offset: query.offset,
      hits: [
        for (final (score, _, row)
            in ranked.skip(query.offset).take(query.limit))
          HadithSearchHit(
            stableId: row['stable_id']! as String,
            title: _text(row, 'title'),
            snippet: _text(row, 'text'),
            score: score,
          ),
      ],
    );
  }

  /// The first grading's tone for each row, for filtering.
  Future<Map<String, String>> _tones(List<Map<String, Object?>> rows) async {
    final tones = <String, String>{};
    for (final row in rows) {
      final grade = await _db.query(
        'hadith_gradings',
        where: 'package_id = ? AND hadith_id = ?',
        whereArgs: [row['package_id'], row['stable_id']],
        orderBy: 'sort_order',
      );
      final readings = {
        for (final g in grade)
          readHadithGrade(
            (g['grade_ar']! as String).isNotEmpty
                ? g['grade_ar']! as String
                : g['grade_en']! as String,
          ).tone.name,
      };
      tones[row['stable_id']! as String] = switch (readings.length) {
        0 => HadithGradeTone.neutral.name,
        1 => readings.single,
        // Scholars differ: never filed under one confident tone.
        _ => HadithGradeTone.neutral.name,
      };
    }
    return tones;
  }

  static LocalizedText _text(Map<String, Object?> row, String prefix) =>
      LocalizedText.of(
        row['${prefix}_ar'] as String?,
        row['${prefix}_en'] as String?,
      );
}
