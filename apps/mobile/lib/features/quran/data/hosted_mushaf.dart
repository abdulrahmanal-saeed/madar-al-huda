import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/content/managed_library.dart';

/// The page protocol this reader draws: one font per page, and for every
/// printed line the glyphs of its words.
const hostedMushafProtocol = 'page-glyph-v1';

/// What this build can read of the Quran resources published by the
/// dashboard. An edition that asks for more is not offered.
const mushafReaderLevel = 2;

/// A printed edition added from the dashboard, as published. Everything the
/// reader needs to know before downloading it; the pages themselves are
/// listed, with their hashes, in its [MushafManifest].
@immutable
class HostedMushaf {
  const HostedMushaf({
    required this.key,
    required this.version,
    required this.manifestSha256,
    required this.arabicName,
    required this.englishName,
    required this.riwaya,
    required this.source,
    required this.license,
    required this.arabicAttribution,
    required this.englishAttribution,
    required this.pages,
    required this.linesPerPage,
    required this.bytes,
  });

  final String key;
  final int version;
  final String manifestSha256;
  final String arabicName;
  final String englishName;
  final String riwaya;
  final String source;
  final String license;
  final String arabicAttribution;
  final String englishAttribution;
  final int pages;
  final int linesPerPage;
  final int bytes;

  static final _key = RegExp(r'^[a-z][a-z0-9-]{2,40}$');
  static final _sha256 = RegExp(r'^[a-f0-9]{64}$');

  /// Null when the row is damaged, uses another protocol or needs a newer
  /// reader: such an edition is simply not offered.
  static HostedMushaf? tryParse(Object? raw) {
    if (raw is! Map<String, Object?>) return null;
    final name = raw['name'];
    final attribution = raw['attribution'];
    if (raw
        case {
          'key': final String key,
          'version': final int version,
          'manifest': final String manifest,
          'protocol': hostedMushafProtocol,
          'readerLevel': final int level,
          'riwaya': final String riwaya,
          'source': final String source,
          'license': final String license,
          'pages': final int pages,
          'linesPerPage': final int lines,
          'bytes': final int bytes,
        }
        when name is Map<String, Object?> &&
            attribution is Map<String, Object?>) {
      final (ar, en) = (name['ar'], name['en']);
      final (creditAr, creditEn) = (attribution['ar'], attribution['en']);
      if (!_key.hasMatch(key) ||
          !_sha256.hasMatch(manifest) ||
          version < 1 ||
          version > 9999 ||
          level > mushafReaderLevel ||
          pages < 1 ||
          pages > 1200 ||
          lines < 1 ||
          lines > 20 ||
          bytes < 1 ||
          ar is! String ||
          en is! String ||
          creditAr is! String ||
          creditEn is! String) {
        return null;
      }
      return HostedMushaf(
        key: key,
        version: version,
        manifestSha256: manifest,
        arabicName: ar,
        englishName: en,
        riwaya: riwaya,
        source: source,
        license: license,
        arabicAttribution: creditAr,
        englishAttribution: creditEn,
        pages: pages,
        linesPerPage: lines,
        bytes: bytes,
      );
    }
    return null;
  }

  Map<String, Object?> toJson() => {
    'key': key,
    'version': version,
    'manifest': manifestSha256,
    'protocol': hostedMushafProtocol,
    'readerLevel': mushafReaderLevel,
    'name': {'ar': arabicName, 'en': englishName},
    'riwaya': riwaya,
    'source': source,
    'license': license,
    'attribution': {'ar': arabicAttribution, 'en': englishAttribution},
    'pages': pages,
    'linesPerPage': linesPerPage,
    'bytes': bytes,
  };

  /// The fixed address of a file of this edition on the app's own server.
  /// Nothing in the feed can point the reader anywhere else.
  Uri manifestUrl() => libraryFeedUrl.replace(
    queryParameters: {
      'feed': 'quran-edition',
      'key': key,
      'version': '$version',
    },
  );

  Uri fileUrl(int page, {required bool font}) => libraryFeedUrl.replace(
    queryParameters: {
      'feed': 'quran-edition-file',
      'key': key,
      'version': '$version',
      'page': '$page',
      'kind': font ? 'font' : 'data',
    },
  );

  @override
  bool operator ==(Object other) =>
      other is HostedMushaf &&
      other.key == key &&
      other.version == version &&
      other.manifestSha256 == manifestSha256;

  @override
  int get hashCode => Object.hash(key, version, manifestSha256);
}

typedef MushafFileEntry = ({String sha256, int bytes});

/// The full index of one version: where each page starts, and the hash and
/// size of every file. Checked against the published hash before it is used.
@immutable
class MushafManifest {
  const MushafManifest._(this.pageStarts, this._data, this._fonts);

  /// The first verse of each page, as `surah:ayah`.
  final List<String> pageStarts;
  final List<MushafFileEntry> _data;
  final List<MushafFileEntry> _fonts;

  MushafFileEntry data(int page) => _data[page - 1];
  MushafFileEntry font(int page) => _fonts[page - 1];

  static MushafManifest parse(Uint8List bytes, HostedMushaf edition) {
    final json = jsonDecode(utf8.decode(bytes));
    if (json is! Map<String, Object?> ||
        json['protocol'] != hostedMushafProtocol ||
        json['key'] != edition.key ||
        json['version'] != edition.version ||
        json['pages'] != edition.pages) {
      throw const FormatException('Mushaf manifest identity');
    }
    final starts = json['pageStarts'];
    final files = json['files'];
    if (starts is! List<Object?> ||
        files is! List<Object?> ||
        starts.length != edition.pages ||
        files.length != edition.pages ||
        starts.first != '1:1' ||
        starts.any((start) => start is! String)) {
      throw const FormatException('Mushaf manifest index');
    }
    final data = <MushafFileEntry>[];
    final fonts = <MushafFileEntry>[];
    for (final row in files) {
      if (row case [
        final String dataHash,
        final int dataBytes,
        final String fontHash,
        final int fontBytes,
      ]) {
        if (!HostedMushaf._sha256.hasMatch(dataHash) ||
            !HostedMushaf._sha256.hasMatch(fontHash) ||
            dataBytes < 1 ||
            fontBytes < 1) {
          throw const FormatException('Mushaf manifest file');
        }
        data.add((sha256: dataHash, bytes: dataBytes));
        fonts.add((sha256: fontHash, bytes: fontBytes));
      } else {
        throw const FormatException('Mushaf manifest file');
      }
    }
    return MushafManifest._(
      List.unmodifiable(starts.cast<String>()),
      data,
      fonts,
    );
  }
}

/// The editions the owner currently offers. [known] is false until the
/// published library has been read: nothing is withdrawn on a guess.
typedef PublishedMushafs = ({
  bool known,
  Set<String> stopped,
  List<HostedMushaf> hosted,
  List<HostedMushaf> stoppedHosted,
});

const _noPublishedMushafs = (
  known: false,
  stopped: <String>{},
  hosted: <HostedMushaf>[],
  stoppedHosted: <HostedMushaf>[],
);

final publishedMushafsProvider = Provider<PublishedMushafs>((ref) {
  final library = ref.watch(managedLibraryProvider).asData?.value;
  return library == null
      ? _noPublishedMushafs
      : parsePublishedMushafs(publishedQuran(library));
});

PublishedMushafs parsePublishedMushafs(Object? raw) {
  final quran = raw is Map<String, Object?> ? raw : const <String, Object?>{};
  final stopped = <String>{};
  if (quran['editions'] case final List<Object?> editions) {
    for (final row in editions.whereType<Map<String, Object?>>()) {
      final key = row['key'];
      if (key is String && row['available'] == false) stopped.add(key);
    }
  }
  final hosted = <String, HostedMushaf>{};
  final stoppedHosted = <String, HostedMushaf>{};
  if (quran['hosted'] case final List<Object?> rows) {
    for (final row in rows) {
      final edition = HostedMushaf.tryParse(row);
      if (edition == null) continue;
      final offered = (row! as Map<String, Object?>)['available'] == true;
      (offered ? hosted : stoppedHosted).putIfAbsent(
        edition.key,
        () => edition,
      );
    }
  }
  return (
    known: true,
    stopped: stopped,
    hosted: List.unmodifiable(hosted.values),
    stoppedHosted: List.unmodifiable(stoppedHosted.values),
  );
}
