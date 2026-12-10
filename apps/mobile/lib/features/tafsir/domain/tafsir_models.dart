/// Local tafsir data models: the published manifest, a book, a downloaded
/// copy and one resolved passage. Nothing here holds tafsir text from any
/// external provider.
library;

import 'dart:convert';

/// Compares two `x.y.z` versions; a pre-release sorts before its release.
int compareTafsirVersions(String a, String b) {
  List<int> core(String value) => [
    for (final part in value.split(RegExp('[-+]')).first.split('.'))
      int.tryParse(part) ?? 0,
  ];
  final left = core(a);
  final right = core(b);
  for (var index = 0; index < 3; index++) {
    final cmp = (index < left.length ? left[index] : 0).compareTo(
      index < right.length ? right[index] : 0,
    );
    if (cmp != 0) return cmp;
  }
  final leftPre = a.contains('-');
  final rightPre = b.contains('-');
  if (leftPre == rightPre) return a.compareTo(b);
  return leftPre ? -1 : 1;
}

/// Why a tafsir operation could not finish.
enum TafsirProblem {
  network,
  server,
  checksum,
  corrupt,
  unsupported,
  space,
  cancelled,
  notInstalled,
  notConfigured,
  mismatch,
}

final class TafsirException implements Exception {
  const TafsirException(this.message, {this.problem = TafsirProblem.network});

  final String message;
  final TafsirProblem problem;

  @override
  String toString() => 'TafsirException(${problem.name}): $message';
}

/// A verse key `surah:ayah` in the Kufi 6236 numbering.
final class TafsirAyah {
  const TafsirAyah(this.surah, this.ayah);

  final int surah;
  final int ayah;

  static TafsirAyah? tryParse(String value) {
    final match = RegExp(r'^([0-9]{1,3}):([0-9]{1,3})$').firstMatch(value);
    if (match == null) return null;
    final surah = int.parse(match.group(1)!);
    final ayah = int.parse(match.group(2)!);
    if (surah < 1 || surah > 114 || ayah < 1 || ayah > 286) return null;
    return TafsirAyah(surah, ayah);
  }

  String get key => '$surah:$ayah';

  @override
  bool operator ==(Object other) =>
      other is TafsirAyah && other.surah == surah && other.ayah == ayah;

  @override
  int get hashCode => Object.hash(surah, ayah);

  @override
  String toString() => key;
}

/// The identity of a published release: the compressed database hash plus the
/// overrides hash (or `none`). A text edit changes the identity even when the
/// publisher keeps the same version number.
String tafsirReleaseIdentity(TafsirBook book) =>
    '${book.sha256}:${book.overridesSha256 ?? 'none'}';

/// The directory name for an installed release: version plus a short hash of
/// the database and the overrides, so an install never replaces another
/// release in place.
String tafsirInstallDirName(TafsirBook book) {
  final overrides =
      (book.overridesSha256 == null || book.overridesSha256!.isEmpty)
      ? 'none'
      : book.overridesSha256!.substring(0, 12);
  return '${book.version}-${book.sha256.substring(0, 12)}-$overrides';
}

/// Whether an installed copy is older or from a different release identity.
bool tafsirNeedsUpdate(InstalledTafsir? installed, TafsirBook book) {
  if (installed == null) return true;
  return compareTafsirVersions(installed.version, book.version) < 0 ||
      installed.sha256 != book.sha256 ||
      installed.overridesSha256 != (book.overridesSha256 ?? '');
}

/// One book in `tafsir-data/manifest.json`.
final class TafsirBook {
  const TafsirBook({
    required this.id,
    required this.nameAr,
    required this.nameEn,
    required this.language,
    required this.version,
    required this.downloadUrl,
    required this.bytes,
    required this.sha256,
    required this.uncompressedBytes,
    required this.uncompressedSha256,
    required this.coverage,
    this.authorAr = '',
    this.authorEn = '',
    this.direction = 'rtl',
    this.order = 0,
    this.overridesUrl,
    this.overridesSha256,
    this.metadataPath = '',
    this.enabled = true,
  });

  final String id;
  final String nameAr;
  final String nameEn;
  final String authorAr;
  final String authorEn;

  /// `ar` or `en`.
  final String language;

  /// `rtl` or `ltr`.
  final String direction;
  final String version;

  /// The compressed SQLite artifact (HTTPS).
  final Uri downloadUrl;
  final int bytes;
  final String sha256;
  final int uncompressedBytes;
  final String uncompressedSha256;
  final Map<String, int> coverage;
  final int order;
  final bool enabled;
  final String metadataPath;

  /// Optional owner-edit overrides that a reader applies on top of the text.
  final Uri? overridesUrl;
  final String? overridesSha256;

  String name(String languageCode) =>
      languageCode == 'en' && nameEn.isNotEmpty ? nameEn : nameAr;

  String author(String languageCode) =>
      languageCode == 'en' && authorEn.isNotEmpty ? authorEn : authorAr;

  bool get isArabic => language == 'ar';

  /// Parses one manifest entry, refusing anything the downloader cannot prove.
  factory TafsirBook.fromJson(Map<String, dynamic> json) {
    String required(String key) {
      final value = json[key];
      if (value is! String || value.isEmpty) {
        throw TafsirException(
          'manifest: missing $key',
          problem: TafsirProblem.server,
        );
      }
      return value;
    }

    final artifact = json['artifact'];
    if (artifact is! Map) {
      throw const TafsirException(
        'manifest: missing artifact',
        problem: TafsirProblem.server,
      );
    }
    Map<String, dynamic> map(Object? value) =>
        (value as Map).cast<String, dynamic>();

    final id = required('id');
    if (!RegExp(r'^[a-z0-9][a-z0-9-]{0,47}$').hasMatch(id)) {
      throw const TafsirException(
        'manifest: invalid book id',
        problem: TafsirProblem.server,
      );
    }
    final version = required('version');
    if (!RegExp(r'^\d+\.\d+\.\d+').hasMatch(version)) {
      throw const TafsirException(
        'manifest: invalid version',
        problem: TafsirProblem.server,
      );
    }

    Uri https(String key) {
      final uri = Uri.tryParse(required(key));
      if (uri == null ||
          uri.scheme != 'https' ||
          !uri.hasAuthority ||
          uri.userInfo.isNotEmpty) {
        throw TafsirException(
          'manifest: $key must be HTTPS',
          problem: TafsirProblem.server,
        );
      }
      return uri;
    }

    int positive(Object? value) {
      if (value is! int || value <= 0) {
        throw const TafsirException(
          'manifest: invalid size',
          problem: TafsirProblem.server,
        );
      }
      return value;
    }

    String digest(Object? value) {
      if (value is! String || !RegExp(r'^[0-9a-f]{64}$').hasMatch(value)) {
        throw const TafsirException(
          'manifest: invalid digest',
          problem: TafsirProblem.server,
        );
      }
      return value;
    }

    final artifactMap = map(artifact);
    final coverage = <String, int>{};
    if (json['coverage'] is Map) {
      for (final entry in map(json['coverage']).entries) {
        if (entry.value is int) coverage[entry.key] = entry.value as int;
      }
    }
    final language = json['language'] == 'en' ? 'en' : 'ar';
    final direction = json['direction'] == 'ltr' || language == 'en'
        ? 'ltr'
        : 'rtl';
    final download = https('download_url');
    final overrides = json['overrides'] is Map ? map(json['overrides']) : null;
    final overridesSha = overrides?['sha256'];
    return TafsirBook(
      id: id,
      nameAr: json['name_ar'] is String ? json['name_ar'] as String : id,
      nameEn: json['name_en'] is String ? json['name_en'] as String : id,
      authorAr: json['author_ar'] is String ? json['author_ar'] as String : '',
      authorEn: json['author_en'] is String ? json['author_en'] as String : '',
      language: language,
      direction: direction,
      version: version,
      downloadUrl: download,
      bytes: positive(artifactMap['bytes']),
      sha256: digest(artifactMap['sha256']),
      uncompressedBytes: positive(artifactMap['uncompressed_bytes']),
      uncompressedSha256: digest(artifactMap['uncompressed_sha256']),
      coverage: coverage,
      order: json['order'] is int ? json['order'] as int : 0,
      enabled: json['enabled'] != false,
      metadataPath: json['metadata_path'] is String
          ? json['metadata_path'] as String
          : '',
      overridesUrl: overridesSha is String
          ? _overridesUri(download, overrides?['path'])
          : null,
      overridesSha256: overridesSha is String ? overridesSha : null,
    );
  }

  /// Resolves the overrides file from its manifest `path` (for example
  /// `ar-ibn-kathir/1.0.0/edits-1a2b3c4d5e6f.json`). The path is validated and
  /// never allowed to escape the published tree.
  static Uri? _overridesUri(Uri download, Object? rawPath) {
    if (rawPath is! String || rawPath.isEmpty) return null;
    if (rawPath.startsWith('/') ||
        rawPath.contains('..') ||
        rawPath.contains('\\')) {
      throw const TafsirException(
        'manifest: unsafe overrides path',
        problem: TafsirProblem.server,
      );
    }
    final segments = download.pathSegments
        .where((part) => part.isNotEmpty)
        .toList();
    if (segments.length < 3) return null;
    final base = segments.sublist(0, segments.length - 3);
    final relative = rawPath
        .split('/')
        .where((part) => part.isNotEmpty)
        .toList();
    if (relative.isEmpty) return null;
    return download.replace(pathSegments: [...base, ...relative]);
  }

  Map<String, Object?> toJson() => {
    'id': id,
    'name_ar': nameAr,
    'name_en': nameEn,
    'author_ar': authorAr,
    'author_en': authorEn,
    'language': language,
    'direction': direction,
    'version': version,
    'download_url': downloadUrl.toString(),
    'bytes': bytes,
    'sha256': sha256,
    'uncompressed_bytes': uncompressedBytes,
    'uncompressed_sha256': uncompressedSha256,
    'coverage': coverage,
    'order': order,
    'enabled': enabled,
  };
}

/// `tafsir-data/manifest.json`.
final class TafsirManifest {
  const TafsirManifest({
    required this.schemaVersion,
    required this.datasetVersion,
    required this.books,
  });

  static const empty = TafsirManifest(
    schemaVersion: 1,
    datasetVersion: '',
    books: [],
  );

  /// The highest manifest shape this build understands.
  static const supportedSchema = 1;
  static const maxBytes = 1024 * 1024;

  final int schemaVersion;
  final String datasetVersion;
  final List<TafsirBook> books;

  factory TafsirManifest.parse(Object? value) {
    if (value is! Map) {
      throw const TafsirException(
        'manifest: not an object',
        problem: TafsirProblem.server,
      );
    }
    final json = value.cast<String, dynamic>();
    final schema = json['schema_version'];
    if (schema is! int || schema < 1) {
      throw const TafsirException(
        'manifest: invalid schema',
        problem: TafsirProblem.server,
      );
    }
    if (schema > supportedSchema) {
      throw const TafsirException(
        'manifest: newer schema than this app understands',
        problem: TafsirProblem.unsupported,
      );
    }
    final books = json['books'];
    if (books is! List) {
      throw const TafsirException(
        'manifest: missing books',
        problem: TafsirProblem.server,
      );
    }
    return TafsirManifest(
      schemaVersion: schema,
      datasetVersion: json['dataset_version'] is String
          ? json['dataset_version'] as String
          : '',
      books: [
        for (final book in books)
          if (book is Map) TafsirBook.fromJson(book.cast<String, dynamic>()),
      ],
    );
  }

  static TafsirManifest decode(List<int> bytes) {
    if (bytes.length > maxBytes) {
      throw const TafsirException(
        'manifest is too large',
        problem: TafsirProblem.server,
      );
    }
    try {
      return TafsirManifest.parse(jsonDecode(utf8.decode(bytes)));
    } on FormatException catch (error) {
      throw TafsirException(
        'manifest is not JSON: ${error.message}',
        problem: TafsirProblem.server,
      );
    }
  }

  TafsirBook? book(String id) {
    for (final book in books) {
      if (book.id == id) return book;
    }
    return null;
  }

  /// Books in display order, enabled first.
  List<TafsirBook> get ordered {
    final list = [...books.where((book) => book.enabled)]
      ..sort((a, b) {
        final order = a.order.compareTo(b.order);
        return order != 0 ? order : a.id.compareTo(b.id);
      });
    return list;
  }
}

/// A version present on this device.
final class InstalledTafsir {
  const InstalledTafsir({
    required this.id,
    required this.version,
    required this.bytes,
    required this.installedAt,
    required this.path,
    required this.databasePath,
    required this.textEntries,
    this.sha256 = '',
    this.overridesSha256 = '',
    this.overridesPath,
  });

  final String id;
  final String version;

  /// The SHA-256 of the compressed artifact this copy came from. Two releases
  /// may share a version string but never a hash, so an update is visible.
  final String sha256;

  /// The SHA-256 of the published overrides file (`edits-<hash>.json`), or an
  /// empty string when the release has none. An edit-only publication changes
  /// this without changing [sha256].
  final String overridesSha256;

  /// Uncompressed size on disk.
  final int bytes;
  final DateTime installedAt;
  final String path;
  final String databasePath;
  final int textEntries;
  final String? overridesPath;

  /// The full release identity (database + overrides) of this copy.
  String get releaseIdentity =>
      '$sha256:${overridesSha256.isEmpty ? 'none' : overridesSha256}';

  Map<String, Object?> toJson() => {
    'id': id,
    'version': version,
    'sha256': sha256,
    'overrides_sha256': overridesSha256,
    'bytes': bytes,
    'installed_at': installedAt.toUtc().toIso8601String(),
    'path': path,
    'database': databasePath,
    'text_entries': textEntries,
    if (overridesPath != null) 'overrides': overridesPath,
  };

  static InstalledTafsir fromJson(Map<String, dynamic> json) => InstalledTafsir(
    id: json['id'] as String,
    version: json['version'] as String,
    sha256: json['sha256'] as String? ?? '',
    overridesSha256: json['overrides_sha256'] as String? ?? '',
    bytes: json['bytes'] as int,
    installedAt: DateTime.parse(json['installed_at'] as String),
    path: json['path'] as String,
    databasePath: json['database'] as String,
    textEntries: json['text_entries'] as int? ?? 0,
    overridesPath: json['overrides'] as String?,
  );
}

/// One resolved passage: the text, its group and where it came from.
final class TafsirEntry {
  const TafsirEntry({
    required this.bookId,
    required this.ayah,
    required this.group,
    required this.from,
    required this.to,
    required this.ayahs,
    required this.text,
    required this.language,
    required this.direction,
    required this.version,
    this.nameAr = '',
    this.nameEn = '',
    this.authorAr = '',
    this.authorEn = '',
    this.edited = false,
    this.source = '',
  });

  final String bookId;
  final String ayah;
  final String group;
  final String from;
  final String to;
  final List<String> ayahs;
  final String text;
  final String language;
  final String direction;
  final String version;
  final String nameAr;
  final String nameEn;
  final String authorAr;
  final String authorEn;
  final bool edited;
  final String source;

  String name(String languageCode) =>
      languageCode == 'en' && nameEn.isNotEmpty ? nameEn : nameAr;

  String author(String languageCode) =>
      languageCode == 'en' && authorEn.isNotEmpty ? authorEn : authorAr;

  bool get isArabic => language == 'ar';

  factory TafsirEntry.fromJson(Map<String, dynamic> json) {
    final text = json['text'];
    final ayah = json['ayah'];
    final book = json['book'];
    if (text is! String || ayah is! String || book is! String) {
      throw const TafsirException(
        'reader: incomplete entry',
        problem: TafsirProblem.server,
      );
    }
    final names = json['name'];
    final authors = json['author'];
    return TafsirEntry(
      bookId: book,
      ayah: ayah,
      group: json['group'] is String ? json['group'] as String : ayah,
      from: json['from'] is String ? json['from'] as String : ayah,
      to: json['to'] is String ? json['to'] as String : ayah,
      ayahs: json['ayahs'] is List
          ? [
              for (final value in json['ayahs'] as List)
                if (value is String) value,
            ]
          : [ayah],
      text: text,
      language: json['language'] == 'en' ? 'en' : 'ar',
      direction: json['direction'] == 'ltr' ? 'ltr' : 'rtl',
      version: json['version'] is String ? json['version'] as String : '',
      nameAr: names is Map && names['ar'] is String
          ? names['ar'] as String
          : '',
      nameEn: names is Map && names['en'] is String
          ? names['en'] as String
          : '',
      authorAr: authors is Map && authors['ar'] is String
          ? authors['ar'] as String
          : '',
      authorEn: authors is Map && authors['en'] is String
          ? authors['en'] as String
          : '',
      edited: json['edited'] == true,
      source: json['source'] is String ? json['source'] as String : '',
    );
  }
}

/// One search hit inside a stored passage.
final class TafsirSearchHit {
  const TafsirSearchHit({
    required this.ayah,
    required this.from,
    required this.to,
    required this.excerpt,
  });

  final String ayah;
  final String from;
  final String to;
  final String excerpt;

  factory TafsirSearchHit.fromJson(Map<String, dynamic> json) =>
      TafsirSearchHit(
        ayah: json['ayah'] is String ? json['ayah'] as String : '',
        from: json['from'] is String ? json['from'] as String : '',
        to: json['to'] is String ? json['to'] as String : '',
        excerpt: json['excerpt'] is String ? json['excerpt'] as String : '',
      );
}

final class TafsirSearchPage {
  const TafsirSearchPage({
    required this.bookId,
    required this.term,
    required this.total,
    required this.hits,
  });

  static const empty = TafsirSearchPage(
    bookId: '',
    term: '',
    total: 0,
    hits: [],
  );

  final String bookId;
  final String term;
  final int total;
  final List<TafsirSearchHit> hits;

  factory TafsirSearchPage.fromJson(Map<String, dynamic> json) =>
      TafsirSearchPage(
        bookId: json['book'] is String ? json['book'] as String : '',
        term: json['term'] is String ? json['term'] as String : '',
        total: json['total'] is int ? json['total'] as int : 0,
        hits: json['hits'] is List
            ? [
                for (final hit in json['hits'] as List)
                  if (hit is Map)
                    TafsirSearchHit.fromJson(hit.cast<String, dynamic>()),
              ]
            : const [],
      );
}
