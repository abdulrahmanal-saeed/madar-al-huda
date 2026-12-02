/// The hadith data package format (schema version 1) and its validation.
///
/// A package is a self-contained set of published records for one book or
/// bundle. Packages are built by the Madar server from published, licensed
/// records only; the app validates every rule again before installing, so a
/// faulty or tampered package never replaces a working one.
/// See docs/hadith/OFFLINE_PACKAGES.md.
library;

import '../../domain/hadith_records.dart';
import '../../domain/quran_verse_counts.dart';

const hadithPackageSchemaVersion = 1;

/// What went wrong with a package, so the screens can say it in the user's
/// language (the exception's own message is for logs and developers).
enum HadithPackageProblem {
  /// The package has no hadiths: nothing to read, so nothing is installed.
  empty,

  /// The downloaded file is not the one the server listed (size or SHA-256).
  checksum,

  /// The download stopped before the end; it resumes next time.
  incomplete,

  /// The file is not a readable package, or breaks a rule of the format.
  invalid,

  /// The package needs a newer app.
  unsupported,

  /// The file is not the package (id, version or counts) the list promised.
  mismatch,

  /// Only a part of the book arrived or the update needs another version.
  base,
}

/// Thrown when a package or manifest breaks a rule. The message names the
/// first problem found; the installed data is left untouched.
final class HadithPackageException implements Exception {
  const HadithPackageException(
    this.message, {
    this.problem = HadithPackageProblem.invalid,
  });
  final String message;
  final HadithPackageProblem problem;
  @override
  String toString() => 'HadithPackageException: $message';
}

final _packageId = RegExp(r'^[a-z0-9][a-z0-9_-]{0,63}$');
final _stableId = RegExp(r'^[a-z][a-z0-9]{1,15}:[A-Za-z0-9_.-]{1,64}$');
final _localId = RegExp(r'^[A-Za-z0-9][A-Za-z0-9_.:-]{0,127}$');
final _entryIdControl = RegExp(r'[\x00-\x1f\x7f]');
final _version = RegExp(r'^\d+\.\d+\.\d+([-+][0-9A-Za-z.-]+)?$');
final _sha256 = RegExp(r'^[0-9a-f]{64}$');
final _relationshipId = RegExp(r'^rel-[a-f0-9]{24}$');

Never _fail(
  String message, [
  HadithPackageProblem problem = HadithPackageProblem.invalid,
]) => throw HadithPackageException(message, problem: problem);

Map<String, Object?> _map(Object? value, String where) =>
    value is Map ? value.cast<String, Object?>() : _fail('$where: object');

List<Map<String, Object?>> _list(Object? value, String where) {
  if (value == null) return const [];
  if (value is! List) _fail('$where: list');
  return [for (final (i, item) in value.indexed) _map(item, '$where[$i]')];
}

String _string(Object? value, String where, {bool required = false}) {
  if (value == null) {
    if (required) _fail('$where: required');
    return '';
  }
  if (value is! String) _fail('$where: text');
  final text = value.trim();
  if (required && text.isEmpty) _fail('$where: required');
  if (text.length > 200000) _fail('$where: too long');
  return text;
}

/// Verse ranges: [{surah 1–114, from, to}], at most 50. A package written before
/// this field existed has none.
List<HadithQuranRef> _quranRefs(Object? value, String where) {
  if (value == null) return const [];
  if (value is! List || value.length > 50) _fail('$where: at most 50 ranges');
  return [
    for (final (i, item) in value.indexed)
      () {
        final row = _map(item, '$where[$i]');
        final surah = row['surah'];
        final from = row['from'];
        final to = row['to'] ?? from;
        if (surah is! int || from is! int || to is! int) {
          _fail('$where[$i]: whole numbers');
        }
        if (surah < 1 || surah > 114 || from < 1 || to < from) {
          _fail('$where[$i]: out of range');
        }
        if (to > verseCountOf(surah)) {
          _fail('$where[$i]: surah $surah has ${verseCountOf(surah)} verses');
        }
        return HadithQuranRef(surah: surah, from: from, to: to);
      }(),
  ];
}

String? _optionalId(Object? value, String where) {
  if (value == null) return null;
  final id = _string(value, where);
  if (id.isEmpty) return null;
  if (!_localId.hasMatch(id)) _fail('$where: invalid id');
  return id;
}

String _id(Object? value, String where) {
  final id = _string(value, where, required: true);
  if (!_localId.hasMatch(id)) _fail('$where: invalid id');
  return id;
}

int _int(Object? value, String where, {int fallback = 0}) {
  if (value == null) return fallback;
  if (value is int) return value;
  _fail('$where: integer');
}

/// A small map of text values (at most 8 entries), or empty.
Map<String, String> _stringMap(Object? value, String where) {
  if (value == null) return const {};
  final map = _map(value, where);
  if (map.length > 8) _fail('$where: at most 8 entries');
  return {
    for (final MapEntry(:key, :value) in map.entries)
      key: _string(value, '$where.$key'),
  };
}

LocalizedText _text(Object? value, String where) {
  if (value == null) return LocalizedText.empty;
  final map = _map(value, where);
  return LocalizedText(
    ar: _string(map['ar'], '$where.ar'),
    en: _string(map['en'], '$where.en'),
  );
}

/// One package as listed in the server manifest.
final class HadithManifestEntry {
  const HadithManifestEntry({
    required this.id,
    required this.version,
    required this.bytes,
    required this.sha256,
    required this.url,
    required this.title,
    this.kind = 'full',
    this.baseVersion,
    this.minSchema = hadithPackageSchemaVersion,
    this.hadithCount = 0,
    this.entryCount = 0,
    this.chapterCount = 0,
  });

  final String id;
  final String version;
  final String kind;
  final String? baseVersion;

  /// Download size, shown before downloading.
  final int bytes;
  final String sha256;
  final Uri url;
  final int minSchema;

  /// Hadiths the package really holds, counted by the server from the file.
  /// 0 when an older server did not say.
  final int hadithCount;
  final int entryCount;
  final int chapterCount;
  final LocalizedText title;

  bool get isDelta => kind == 'delta';
}

/// A package the server no longer lets users keep: its book is no longer
/// published or visible, a hadith in it was unpublished, or a source stopped
/// allowing redistribution. [reason] is `book_unavailable`, `hadith_withdrawn`,
/// `rights_changed`, `editorial_clearance_changed` or `relationship_withdrawn`.
final class HadithWithdrawal {
  const HadithWithdrawal({
    required this.id,
    required this.version,
    required this.reason,
  });
  final String id;
  final String version;
  final String reason;
}

final class HadithManifest {
  const HadithManifest(this.packages, {this.withdrawn = const []});

  static const empty = HadithManifest([]);

  /// Packages the server withdrew. An app that has one installed removes it.
  final List<HadithWithdrawal> withdrawn;

  /// Packages larger than this are refused.
  static const maxPackageBytes = 64 * 1024 * 1024;

  final List<HadithManifestEntry> packages;

  /// Parses the manifest at [base]. Package URLs must stay on https.
  static HadithManifest parse(Object? json, Uri base) {
    final root = _map(json, 'manifest');
    if (root['schemaVersion'] != 1 || root['kind'] != 'hadith_packages') {
      _fail('manifest: unsupported format');
    }
    final seen = <String>{};
    final packages = <HadithManifestEntry>[];
    for (final (i, row) in _list(root['packages'], 'packages').indexed) {
      final where = 'packages[$i]';
      final id = _string(row['id'], '$where.id', required: true);
      if (!_packageId.hasMatch(id)) _fail('$where.id: invalid');
      final version = _string(row['version'], '$where.version', required: true);
      if (!_version.hasMatch(version)) _fail('$where.version: invalid');
      final kind = _string(row['kind'], '$where.kind');
      if (kind.isNotEmpty && kind != 'full' && kind != 'delta') {
        _fail('$where.kind: invalid');
      }
      final base0 = _string(row['baseVersion'], '$where.baseVersion');
      if (kind == 'delta' && !_version.hasMatch(base0)) {
        _fail('$where.baseVersion: required for a delta');
      }
      if (!seen.add('$id@$version@${kind.isEmpty ? 'full' : kind}')) {
        _fail('$where: duplicate');
      }
      final bytes = _int(row['bytes'], '$where.bytes');
      if (bytes <= 0 || bytes > maxPackageBytes) _fail('$where.bytes: range');
      // A package the server itself counts as empty is never offered: it
      // would install a book with nothing to read.
      if (kind != 'delta' &&
          row.containsKey('hadithCount') &&
          _int(row['hadithCount'], '$where.hadithCount') < 1) {
        continue;
      }
      final sha = _string(row['sha256'], '$where.sha256', required: true);
      if (!_sha256.hasMatch(sha)) _fail('$where.sha256: invalid');
      final url = base.resolve(
        _string(row['url'], '$where.url', required: true),
      );
      if (url.scheme != 'https' || url.host != base.host) {
        _fail('$where.url: must be https on the manifest host');
      }
      packages.add(
        HadithManifestEntry(
          id: id,
          version: version,
          kind: kind.isEmpty ? 'full' : kind,
          baseVersion: kind == 'delta' ? base0 : null,
          bytes: bytes,
          sha256: sha,
          url: url,
          minSchema: _int(row['minSchema'], '$where.minSchema', fallback: 1),
          hadithCount: _int(row['hadithCount'], '$where.hadithCount'),
          entryCount: _int(row['entryCount'], '$where.entryCount'),
          chapterCount: _int(row['chapterCount'], '$where.chapterCount'),
          title: _text(row['titles'], '$where.titles'),
        ),
      );
    }
    final withdrawn = [
      for (final (i, row) in _list(root['withdrawn'], 'withdrawn').indexed)
        () {
          final id = _string(row['id'], 'withdrawn[$i].id', required: true);
          if (!_packageId.hasMatch(id)) _fail('withdrawn[$i].id: invalid');
          return HadithWithdrawal(
            id: id,
            version: _string(row['version'], 'withdrawn[$i].version'),
            reason: _string(row['reason'], 'withdrawn[$i].reason'),
          );
        }(),
    ];
    return HadithManifest(packages, withdrawn: withdrawn);
  }
}

/// A validated package, ready to install.
final class HadithPackage {
  const HadithPackage({
    required this.id,
    required this.version,
    required this.title,
    required this.sources,
    required this.books,
    required this.chapters,
    required this.topics,
    required this.hadiths,
    required this.entries,
    this.relationships = const [],
    this.kind = 'full',
    this.baseVersion,
    this.deletes = const HadithPackageDeletes(),
  });

  final String id;
  final String version;
  final String kind;
  final String? baseVersion;
  final LocalizedText title;
  final List<HadithSourceInfo> sources;
  final List<HadithBookInfo> books;
  final List<HadithChapterInfo> chapters;
  final List<HadithTopicInfo> topics;

  /// Hadith records with their references, gradings, benefits, words and
  /// topic links. Entries are in [entries].
  final List<HadithRecord> hadiths;
  final List<HadithEntry> entries;

  /// Approved, published links from these hadiths to other content.
  final List<HadithRelationship> relationships;
  final HadithPackageDeletes deletes;

  bool get isDelta => kind == 'delta';

  /// Parses and validates [json]. Throws [HadithPackageException].
  static HadithPackage parse(Object? json) {
    final root = _map(json, 'package file');
    final schema = root['schemaVersion'];
    if (schema is! int || schema < 1) _fail('schemaVersion: invalid');
    if (schema > hadithPackageSchemaVersion) {
      _fail(
        'schemaVersion $schema is newer than this app supports',
        HadithPackageProblem.unsupported,
      );
    }
    if (root['kind'] != 'hadith_package') _fail('kind: not a hadith package');
    final info = _map(root['package'], 'package');
    final id = _string(info['id'], 'package.id', required: true);
    if (!_packageId.hasMatch(id)) _fail('package.id: invalid');
    final version = _string(info['version'], 'package.version', required: true);
    if (!_version.hasMatch(version)) _fail('package.version: invalid');
    final kind = _string(info['kind'], 'package.kind');
    if (kind.isNotEmpty && kind != 'full' && kind != 'delta') {
      _fail('package.kind: invalid');
    }
    final baseVersion = _string(info['baseVersion'], 'package.baseVersion');
    if (kind == 'delta' && !_version.hasMatch(baseVersion)) {
      _fail('package.baseVersion: required for a delta');
    }

    final sources = <String, HadithSourceInfo>{};
    for (final (i, row) in _list(root['sources'], 'sources').indexed) {
      final where = 'sources[$i]';
      final source = HadithSourceInfo(
        id: _id(row['id'], '$where.id'),
        name: _text(row['name'], '$where.name'),
        publisher: _string(row['publisher'], '$where.publisher'),
        url: _string(row['url'], '$where.url'),
        license: _string(row['license'], '$where.license'),
        version: _string(row['version'], '$where.version'),
        redistribution: _string(row['redistribution'], '$where.redistribution'),
        modification: _string(row['modification'], '$where.modification'),
        credit: _text(row['credit'], '$where.credit'),
      );
      if (sources.containsKey(source.id)) _fail('$where.id: duplicate');
      // The licence gate: only sources whose terms allow redistribution.
      if (source.redistribution != 'allowed') {
        _fail(
          '$where: source "${source.id}" is not cleared for redistribution',
        );
      }
      sources[source.id] = source;
    }

    String sourceRef(Object? value, String where) {
      final ref = _optionalId(value, where);
      if (ref == null) return '';
      if (!sources.containsKey(ref)) _fail('$where: unknown source "$ref"');
      return ref;
    }

    final books = <String, HadithBookInfo>{};
    for (final (i, row) in _list(root['books'], 'books').indexed) {
      final where = 'books[$i]';
      final book = HadithBookInfo(
        id: _id(row['id'], '$where.id'),
        packageId: id,
        slug: _string(row['slug'], '$where.slug'),
        title: _text(row['title'], '$where.title'),
        author: _text(row['author'], '$where.author'),
        description: _text(row['description'], '$where.description'),
        edition: _string(row['edition'], '$where.edition'),
        coverUrl: _string(row['coverUrl'], '$where.coverUrl'),
        sortOrder: _int(row['sortOrder'], '$where.sortOrder'),
      );
      if (book.title.isEmpty) _fail('$where.title: required');
      if (books.containsKey(book.id)) _fail('$where.id: duplicate');
      books[book.id] = book;
    }

    final chapters = <String, HadithChapterInfo>{};
    for (final (i, row) in _list(root['chapters'], 'chapters').indexed) {
      final where = 'chapters[$i]';
      final chapter = HadithChapterInfo(
        id: _id(row['id'], '$where.id'),
        bookId: _id(row['bookId'], '$where.bookId'),
        parentId: _optionalId(row['parentId'], '$where.parentId'),
        title: _text(row['title'], '$where.title'),
        description: _text(row['description'], '$where.description'),
        intro: _text(row['intro'], '$where.intro'),
        quranRefs: _quranRefs(row['quranRefs'], '$where.quranRefs'),
        sortOrder: _int(row['sortOrder'], '$where.sortOrder'),
      );
      if (chapter.title.isEmpty) _fail('$where.title: required');
      if (chapters.containsKey(chapter.id)) _fail('$where.id: duplicate');
      chapters[chapter.id] = chapter;
    }

    final topics = <String, HadithTopicInfo>{};
    for (final (i, row) in _list(root['topics'], 'topics').indexed) {
      final where = 'topics[$i]';
      final topic = HadithTopicInfo(
        id: _id(row['id'], '$where.id'),
        parentId: _optionalId(row['parentId'], '$where.parentId'),
        title: _text(row['title'], '$where.title'),
        sortOrder: _int(row['sortOrder'], '$where.sortOrder'),
      );
      if (topic.title.isEmpty) _fail('$where.title: required');
      if (topics.containsKey(topic.id)) _fail('$where.id: duplicate');
      topics[topic.id] = topic;
    }

    final hadiths = <String, HadithRecord>{};
    final legacy = <String>{};
    for (final (i, row) in _list(root['hadiths'], 'hadiths').indexed) {
      final where = 'hadiths[$i]';
      final stableId = _string(
        row['stableId'],
        '$where.stableId',
        required: true,
      );
      if (!_stableId.hasMatch(stableId)) _fail('$where.stableId: invalid');
      if (hadiths.containsKey(stableId)) _fail('$where.stableId: duplicate');
      // The review gate: drafts and unapproved records never reach a phone.
      if (row['reviewStatus'] != 'published') {
        _fail('$where: "$stableId" is not published');
      }
      final legacyId = _optionalId(row['legacyId'], '$where.legacyId');
      if (legacyId != null && !legacy.add(legacyId)) {
        _fail('$where.legacyId: duplicate');
      }
      final text = _text(row['text'], '$where.text');
      if (text.isEmpty) _fail('$where.text: required');
      final revision = _int(row['revision'], '$where.revision', fallback: 1);
      if (revision < 1) _fail('$where.revision: must be positive');
      final rowSources = row['sources'] == null
          ? const <String, Object?>{}
          : _map(row['sources'], '$where.sources');
      final narrator = row['narrator'] == null
          ? const <String, Object?>{}
          : _map(row['narrator'], '$where.narrator');
      final topicIds = row['topics'] ?? const [];
      if (topicIds is! List) _fail('$where.topics: list');
      final HadithEditorial editorial;
      try {
        editorial = HadithEditorial.fromJson(row);
      } on FormatException catch (error) {
        _fail('$where: ${error.message}');
      }
      for (final id in editorial.sourceIds) {
        if (!sources.containsKey(id)) {
          _fail('$where: unknown editorial source "$id"');
        }
      }
      for (final item in editorial.enrichment) {
        if (item.usage != 'adapted') continue;
        for (final id in item.materialSourceIds) {
          if (sources[id]?.modification != 'allowed') {
            _fail('$where: source "$id" does not permit adaptation');
          }
        }
      }
      hadiths[stableId] = HadithRecord(
        stableId: stableId,
        packageId: id,
        legacyId: legacyId,
        revision: revision,
        title: _text(row['title'], '$where.title'),
        text: text,
        intro: _text(row['intro'], '$where.intro'),
        narratorId: _optionalId(narrator['id'], '$where.narrator.id'),
        narrator: LocalizedText(
          ar: _string(narrator['ar'], '$where.narrator.ar'),
          en: _string(narrator['en'], '$where.narrator.en'),
        ),
        isnad: _string(row['isnad'], '$where.isnad'),
        explanation: _text(row['explanation'], '$where.explanation'),
        editorNote: _text(row['editorNote'], '$where.editorNote'),
        editorial: editorial,
        takhrij: _text(row['takhrij'], '$where.takhrij'),
        textSourceId: sourceRef(rowSources['text'], '$where.sources.text'),
        translationSourceId: sourceRef(
          rowSources['translation'],
          '$where.sources.translation',
        ),
        explanationSourceId: sourceRef(
          rowSources['explanation'],
          '$where.sources.explanation',
        ),
        sourceVersion: _string(row['sourceVersion'], '$where.sourceVersion'),
        updatedAt: _string(row['updatedAt'], '$where.updatedAt'),
        references: [
          for (final (j, ref) in _list(
            row['references'],
            '$where.references',
          ).indexed)
            HadithReference(
              book: _text(ref['book'], '$where.references[$j].book'),
              author: _text(ref['author'], '$where.references[$j].author'),
              chapter: _string(ref['chapter'], '$where.references[$j].chapter'),
              number: _string(ref['number'], '$where.references[$j].number'),
              volume: _string(ref['volume'], '$where.references[$j].volume'),
              page: _string(ref['page'], '$where.references[$j].page'),
              edition: _string(ref['edition'], '$where.references[$j].edition'),
              url: _string(ref['url'], '$where.references[$j].url'),
            ),
        ],
        gradings: [
          for (final (j, grade) in _list(
            row['gradings'],
            '$where.gradings',
          ).indexed)
            HadithGrading(
              grade: switch (_text(
                grade['grade'],
                '$where.gradings[$j].grade',
              )) {
                final text when text.isEmpty => _fail(
                  '$where.gradings[$j].grade: required',
                ),
                final text => text,
              },
              scholar: _text(grade['scholar'], '$where.gradings[$j].scholar'),
              reference: _string(
                grade['reference'],
                '$where.gradings[$j].reference',
              ),
              notes: _string(grade['notes'], '$where.gradings[$j].notes'),
              reviewedAt: _string(
                grade['reviewedAt'],
                '$where.gradings[$j].reviewedAt',
              ),
              sourceId: sourceRef(
                grade['sourceId'],
                '$where.gradings[$j].sourceId',
              ),
            ),
        ],
        benefits: [
          for (final (j, benefit) in _list(
            row['benefits'],
            '$where.benefits',
          ).indexed)
            HadithBenefit(
              text: _text(benefit['text'], '$where.benefits[$j].text'),
              sourceId: sourceRef(
                benefit['sourceId'],
                '$where.benefits[$j].sourceId',
              ),
            ),
        ],
        words: [
          for (final (j, word) in _list(row['words'], '$where.words').indexed)
            HadithWordMeaning(
              word: _string(
                word['word'],
                '$where.words[$j].word',
                required: true,
              ),
              meaning: _text(word['meaning'], '$where.words[$j].meaning'),
              sourceId: sourceRef(
                word['sourceId'],
                '$where.words[$j].sourceId',
              ),
            ),
        ],
        topics: [
          for (final (j, topic) in topicIds.indexed)
            HadithTopicInfo(
              id: _id(topic, '$where.topics[$j]'),
              title: LocalizedText.empty,
            ),
        ],
      );
    }

    final entries = <String, HadithEntry>{};
    for (final (i, row) in _list(root['entries'], 'entries').indexed) {
      final where = 'entries[$i]';
      final id = _string(row['id'], '$where.id', required: true);
      final bookId = _id(row['bookId'], '$where.bookId');
      final number = _string(row['number'], '$where.number', required: true);
      final edition = _string(row['edition'], '$where.edition');
      // The server builds entry IDs from the book, edition and displayed
      // number. The edition and number are text and can contain spaces.
      if (!_localId.hasMatch(id)) {
        final serverId = edition.isEmpty
            ? '$bookId:$number'
            : '$bookId:$edition:$number';
        if (id != serverId ||
            edition.runes.length > 200 ||
            number.runes.length > 40 ||
            _entryIdControl.hasMatch(id)) {
          _fail('$where.id: invalid id');
        }
      }
      final entry = HadithEntry(
        id: id,
        hadithId: _string(row['hadithId'], '$where.hadithId', required: true),
        bookId: bookId,
        chapterId: _optionalId(row['chapterId'], '$where.chapterId'),
        number: number,
        order: _int(row['order'], '$where.order'),
        edition: edition,
        text: _text(row['text'], '$where.text'),
      );
      if (entries.containsKey(entry.id)) _fail('$where.id: duplicate');
      entries[entry.id] = entry;
    }

    final relationships = <String, HadithRelationship>{};
    for (final (i, row) in _list(
      root['relationships'],
      'relationships',
    ).indexed) {
      final where = 'relationships[$i]';
      final relId = _string(row['id'], '$where.id', required: true);
      if (!_relationshipId.hasMatch(relId)) _fail('$where.id: invalid');
      if (relationships.containsKey(relId)) _fail('$where.id: duplicate');
      final hadithId = _string(
        row['hadithId'],
        '$where.hadithId',
        required: true,
      );
      if (kind != 'delta' && !hadiths.containsKey(hadithId)) {
        _fail('$where.hadithId: "$hadithId" is not in this package');
      }
      final target = HadithTargetType.fromWire(
        _string(row['targetType'], '$where.targetType'),
      );
      final relation = HadithRelationType.fromWire(
        _string(row['relationType'], '$where.relationType'),
      );
      // A type this app does not know is left out; it is never guessed.
      if (target == null || relation == null) continue;
      final description = _text(row['description'], '$where.description');
      if (description.isEmpty) _fail('$where.description: required');
      relationships[relId] = HadithRelationship(
        id: relId,
        hadithId: hadithId,
        targetType: target,
        targetId: _string(row['targetId'], '$where.targetId', required: true),
        relationType: relation,
        description: description,
        targetLabel: _text(row['targetLabel'], '$where.targetLabel'),
        locator: _stringMap(row['targetLocator'], '$where.targetLocator'),
        revision: _int(row['revision'], '$where.revision', fallback: 1),
        evidence: [
          for (final (j, e) in _list(
            row['evidence'],
            '$where.evidence',
          ).indexed)
            HadithRelationEvidence(
              sourceId: _string(e['sourceId'], '$where.evidence[$j].sourceId'),
              reference: _string(
                e['reference'],
                '$where.evidence[$j].reference',
              ),
              note: _text(e['note'], '$where.evidence[$j].note'),
            ),
        ],
      );
    }

    final deletes = root['deletes'] == null
        ? const HadithPackageDeletes()
        : HadithPackageDeletes.parse(_map(root['deletes'], 'deletes'));
    if (kind != 'delta' && !deletes.isEmpty) {
      _fail('deletes: only a delta package may delete records');
    }

    final package = HadithPackage(
      id: id,
      version: version,
      kind: kind.isEmpty ? 'full' : kind,
      baseVersion: kind == 'delta' ? baseVersion : null,
      title: _text(info['titles'], 'package.titles'),
      sources: sources.values.toList(),
      books: books.values.toList(),
      chapters: chapters.values.toList(),
      topics: topics.values.toList(),
      hadiths: hadiths.values.toList(),
      entries: entries.values.toList(),
      relationships: relationships.values.toList(),
      deletes: deletes,
    );
    // A full package must be complete on its own. A delta's links are
    // checked against the installed rows inside the install transaction.
    if (!package.isDelta) {
      package._checkLinks();
      package._checkReadable(info['counts']);
    }
    return package;
  }

  /// The record of [stableId] as the reader shows it: its entries in this
  /// package, the sources it cites, its topics with their titles and its
  /// approved relationships. Null when the package does not hold it.
  HadithRecord? recordOf(String stableId) {
    final record = hadiths.where((h) => h.stableId == stableId).firstOrNull;
    if (record == null) return null;
    final cited = {
      record.textSourceId,
      record.translationSourceId,
      record.explanationSourceId,
      for (final g in record.gradings) g.sourceId,
      for (final b in record.benefits) b.sourceId,
      for (final w in record.words) w.sourceId,
      ...record.editorial.sourceIds,
    }..remove('');
    final topicById = {for (final t in topics) t.id: t};
    return HadithRecord(
      stableId: record.stableId,
      packageId: record.packageId,
      legacyId: record.legacyId,
      revision: record.revision,
      title: record.title,
      text: record.text,
      intro: record.intro,
      narratorId: record.narratorId,
      narrator: record.narrator,
      isnad: record.isnad,
      explanation: record.explanation,
      editorNote: record.editorNote,
      editorial: record.editorial,
      takhrij: record.takhrij,
      textSourceId: record.textSourceId,
      translationSourceId: record.translationSourceId,
      explanationSourceId: record.explanationSourceId,
      sourceVersion: record.sourceVersion,
      updatedAt: record.updatedAt,
      references: record.references,
      gradings: record.gradings,
      benefits: record.benefits,
      words: record.words,
      topics: [for (final t in record.topics) topicById[t.id] ?? t],
      entries: [
        for (final e in entries)
          if (e.hadithId == stableId) e,
      ],
      sources: [
        for (final s in sources)
          if (cited.contains(s.id)) s,
      ],
      relationships: [
        for (final r in relationships)
          if (r.hadithId == stableId) r,
      ],
    );
  }

  /// A full package must hold something to read, say which book it holds,
  /// and say true things about its own size. A metadata-only package (a book
  /// record with no hadiths) is refused here, whatever the server listed.
  void _checkReadable(Object? declared) {
    if (hadiths.isEmpty || entries.isEmpty) {
      _fail(
        'package "$id" has no hadiths; it cannot be installed',
        HadithPackageProblem.empty,
      );
    }
    // Every entry's book is in the package (checked with the links), and a
    // package with no book record cannot say what it is.
    if (books.isEmpty) {
      _fail('package "$id" has no book record', HadithPackageProblem.mismatch);
    }
    if (declared is Map) {
      void same(String key, int actual) {
        final said = declared[key];
        if (said is int && said != actual) {
          _fail(
            'package says $said $key but holds $actual',
            HadithPackageProblem.mismatch,
          );
        }
      }

      same('hadiths', hadiths.length);
      same('entries', entries.length);
      same('chapters', chapters.length);
      same('relationships', relationships.length);
    }
  }

  void _checkLinks() {
    final bookIds = {for (final book in books) book.id};
    final chapterIds = {for (final chapter in chapters) chapter.id};
    final topicIds = {for (final topic in topics) topic.id};
    final hadithIds = {for (final hadith in hadiths) hadith.stableId};
    for (final chapter in chapters) {
      if (!bookIds.contains(chapter.bookId)) {
        _fail('chapter "${chapter.id}": unknown book "${chapter.bookId}"');
      }
      if (chapter.parentId case final parent?
          when !chapterIds.contains(parent)) {
        _fail('chapter "${chapter.id}": unknown parent "$parent"');
      }
    }
    for (final topic in topics) {
      if (topic.parentId case final parent? when !topicIds.contains(parent)) {
        _fail('topic "${topic.id}": unknown parent "$parent"');
      }
    }
    for (final hadith in hadiths) {
      for (final topic in hadith.topics) {
        if (!topicIds.contains(topic.id)) {
          _fail('hadith "${hadith.stableId}": unknown topic "${topic.id}"');
        }
      }
    }
    final positions = <String>{};
    for (final entry in entries) {
      if (!hadithIds.contains(entry.hadithId)) {
        _fail('entry "${entry.id}": unknown hadith "${entry.hadithId}"');
      }
      if (!bookIds.contains(entry.bookId)) {
        _fail('entry "${entry.id}": unknown book "${entry.bookId}"');
      }
      if (entry.chapterId case final chapter?
          when !chapterIds.contains(chapter)) {
        _fail('entry "${entry.id}": unknown chapter "$chapter"');
      }
      // One number per edition of a book: numbering is never ambiguous.
      if (!positions.add(
        '${entry.bookId}\u0000${entry.edition}\u0000${entry.number}',
      )) {
        _fail(
          'entry "${entry.id}": number ${entry.number} repeats in its book',
        );
      }
    }
  }
}

/// Records a delta package removes, by id.
final class HadithPackageDeletes {
  const HadithPackageDeletes({
    this.hadiths = const [],
    this.entries = const [],
    this.chapters = const [],
    this.books = const [],
    this.topics = const [],
  });

  final List<String> hadiths;
  final List<String> entries;
  final List<String> chapters;
  final List<String> books;
  final List<String> topics;

  bool get isEmpty =>
      hadiths.isEmpty &&
      entries.isEmpty &&
      chapters.isEmpty &&
      books.isEmpty &&
      topics.isEmpty;

  static HadithPackageDeletes parse(Map<String, Object?> map) {
    List<String> ids(String key) {
      final value = map[key] ?? const [];
      if (value is! List) _fail('deletes.$key: list');
      return [
        for (final (i, item) in value.indexed)
          _string(item, 'deletes.$key[$i]', required: true),
      ];
    }

    return HadithPackageDeletes(
      hadiths: ids('hadiths'),
      entries: ids('entries'),
      chapters: ids('chapters'),
      books: ids('books'),
      topics: ids('topics'),
    );
  }
}
