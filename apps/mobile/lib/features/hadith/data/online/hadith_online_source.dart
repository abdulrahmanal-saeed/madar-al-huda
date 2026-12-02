/// Reads published hadith books straight from the Madar server, without
/// installing them: the catalogue, a book with its chapters, a page of its
/// hadiths, one hadith and a search.
///
/// The server answers only with published content (a draft, an unapproved
/// record or a book with no published hadith does not exist for these
/// feeds), and every answer is checked again here before it is shown. A
/// record arrives in the same package format as an installed book, so one
/// parser validates both. See docs/hadith/ONLINE_READING.md.
library;

import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:http/http.dart' as http;

import '../../domain/hadith_records.dart';
import '../packages/hadith_package.dart';

/// The Madar server's admin endpoint; feeds are `?feed=<name>`.
Uri hadithFeedUrl(String feed, [Map<String, String> query = const {}]) =>
    Uri.https('quran.abdulrahmanalsaeed.com', '/admin/', {
      'feed': feed,
      ...query,
    });

/// The downloadable package of a published book, as the catalogue lists it.
final class HadithRemotePackage {
  const HadithRemotePackage({
    required this.version,
    required this.bytes,
    required this.hadithCount,
  });

  final String version;
  final int bytes;
  final int hadithCount;
}

/// A published book as the server's catalogue lists it. [info] counts only
/// published hadiths; [package] is null when no valid package is built yet
/// (the book can still be read online).
final class HadithOnlineBook {
  const HadithOnlineBook({required this.info, this.package});

  final HadithBookInfo info;
  final HadithRemotePackage? package;
}

/// Thrown when the server's answer is not a feed this app understands.
final class HadithFeedException implements Exception {
  const HadithFeedException(this.message);
  final String message;
  @override
  String toString() => 'HadithFeedException: $message';
}

class HadithOnlineSource {
  HadithOnlineSource({
    required this.client,
    this.timeout = const Duration(seconds: 15),
    Uri Function(String feed, [Map<String, String> query])? feedUrl,
  }) : _url = feedUrl ?? hadithFeedUrl;

  final http.Client client;
  final Duration timeout;
  final Uri Function(String feed, [Map<String, String> query]) _url;

  static const _maxBytes = 4 * 1024 * 1024;
  static final _stableId = RegExp(
    r'^[a-z][a-z0-9]{1,15}:[A-Za-z0-9_.-]{1,64}$',
  );

  /// Page size the server accepts for entries.
  static const entryPage = 100;

  /// The decoded JSON of [feed], or null when the server says 404.
  Future<Map<String, Object?>?> _get(
    String feed,
    Map<String, String> query,
    String kind,
  ) async {
    final request = http.Request('GET', _url(feed, query))
      ..followRedirects = false
      ..headers['Accept'] = 'application/json';
    final response = await client.send(request).timeout(timeout);
    if (response.statusCode == 404) {
      await response.stream.drain<void>();
      return null;
    }
    if (response.statusCode != 200) {
      await response.stream.drain<void>();
      throw HttpException('$feed status ${response.statusCode}');
    }
    final bytes = <int>[];
    await for (final chunk in response.stream.timeout(timeout)) {
      bytes.addAll(chunk);
      if (bytes.length > _maxBytes) {
        throw const HadithFeedException('answer is too large');
      }
    }
    final Object? json;
    try {
      json = jsonDecode(utf8.decode(bytes));
    } on FormatException {
      throw const HadithFeedException('answer is not JSON');
    }
    if (json is! Map<String, Object?> ||
        json['schemaVersion'] != 1 ||
        json['kind'] != kind) {
      throw HadithFeedException('unexpected answer for $feed');
    }
    return json;
  }

  static LocalizedText _text(Object? value) => value is Map
      ? LocalizedText.of(value['ar'] as String?, value['en'] as String?)
      : LocalizedText.empty;

  static int _int(Object? value) => value is int && value >= 0 ? value : 0;

  static String _str(Object? value) => value is String ? value : '';

  HadithBookInfo _book(Map<Object?, Object?> row) {
    final id = _str(row['id']);
    if (!RegExp(r'^[a-z0-9][a-z0-9_-]{0,63}$').hasMatch(id)) {
      throw const HadithFeedException('book id is invalid');
    }
    final cover = _str(row['coverUrl']);
    return HadithBookInfo(
      id: id,
      packageId: id,
      slug: _str(row['slug']),
      title: _text(row['title']),
      author: _text(row['author']),
      description: _text(row['description']),
      edition: _str(row['edition']),
      // Only an https cover is ever loaded.
      coverUrl: cover.startsWith('https://') ? cover : '',
      sortOrder: _int(row['sortOrder']),
      hadithCount: _int(row['hadithCount']),
      chapterCount: _int(row['chapterCount']),
    );
  }

  /// Every readable published book. A book the server lists with no
  /// hadiths is left out here too.
  Future<List<HadithOnlineBook>> books() async {
    final json = await _get('hadith-books', const {}, 'hadith_books');
    final rows = json?['books'];
    if (rows is! List) return const [];
    final books = <HadithOnlineBook>[];
    for (final row in rows) {
      if (row is! Map) continue;
      final info = _book(row);
      if (info.hadithCount < 1) continue;
      final package = row['package'];
      books.add(
        HadithOnlineBook(
          info: info,
          package: package is Map && _int(package['bytes']) > 0
              ? HadithRemotePackage(
                  version: _str(package['version']),
                  bytes: _int(package['bytes']),
                  hadithCount: _int(package['hadithCount']),
                )
              : null,
        ),
      );
    }
    return books;
  }

  /// All published daily candidates, without fetching the books' entry pages.
  Future<List<String>> dailyIds() async {
    final json = await _get('hadith-daily-ids', const {}, 'hadith_daily_ids');
    final ids = json?['ids'];
    if (ids is! List ||
        ids.any((id) => id is! String || !_stableId.hasMatch(id))) {
      throw const HadithFeedException('invalid daily hadith catalogue');
    }
    return List<String>.from(ids);
  }

  /// One published book with its chapters, or null when it is not published.
  Future<({HadithBookInfo book, List<HadithChapterInfo> chapters})?> book(
    String id,
  ) async {
    final json = await _get('hadith-book', {'id': id}, 'hadith_book');
    final row = json?['book'];
    if (row is! Map) return null;
    final info = _book(row);
    if (info.id != id) throw const HadithFeedException('wrong book');
    final chapters = <HadithChapterInfo>[];
    for (final c in (json?['chapters'] as List?) ?? const []) {
      if (c is! Map) continue;
      chapters.add(
        HadithChapterInfo(
          id: _str(c['id']),
          bookId: id,
          parentId: c['parentId'] as String?,
          title: _text(c['title']),
          description: _text(c['description']),
          intro: _text(c['intro']),
          sortOrder: _int(c['sortOrder']),
        ),
      );
    }
    return (book: info, chapters: chapters);
  }

  /// A page of a book's published hadiths, whole book or one chapter.
  Future<({int total, List<HadithEntry> entries})> entries(
    String bookId, {
    String? chapterId,
    int offset = 0,
    int limit = entryPage,
  }) async {
    final json = await _get('hadith-entries', {
      'book': bookId,
      'chapter': ?chapterId,
      'offset': '$offset',
      'limit': '${limit.clamp(1, entryPage)}',
    }, 'hadith_entries');
    final rows = json?['entries'];
    if (json == null || rows is! List) {
      return (total: 0, entries: const <HadithEntry>[]);
    }
    return (
      total: _int(json['total']),
      entries: [
        for (final r in rows)
          if (r is Map)
            HadithEntry(
              id: _str(r['id']),
              hadithId: _str(r['hadithId']),
              bookId: _str(r['bookId']),
              chapterId: r['chapterId'] as String?,
              number: _str(r['number']),
              order: _int(r['order']),
              edition: _str(r['edition']),
              text: LocalizedText.empty,
              title: _text(r['title']),
              preview: _text(r['preview']),
            ),
      ],
    );
  }

  /// Where [stableId] stands in a book's list (whole book, or one chapter):
  /// its zero-based index and the size of the list. Null when it is not there.
  Future<({int index, int total})?> position(
    String bookId,
    String stableId, {
    String? chapterId,
  }) async {
    final json = await _get('hadith-position', {
      'book': bookId,
      'id': stableId,
      'chapter': ?chapterId,
    }, 'hadith_position');
    if (json == null) return null;
    final index = json['index'];
    final total = json['total'];
    if (index is! int || total is! int || index < 0 || index >= total) {
      throw const HadithFeedException('position is out of range');
    }
    return (index: index, total: total);
  }

  /// One published hadith, or null when it is not published. The answer is
  /// parsed and validated like an installed package.
  Future<HadithRecord?> record(String stableId) async {
    final json = await _get('hadith-record', {
      'id': stableId,
    }, 'hadith_package');
    if (json == null) return null;
    final package = HadithPackage.parse(json);
    return package.recordOf(stableId);
  }

  /// Full-text search over published hadiths. The server matches Arabic
  /// without marks and with alef/ya/ta variants folded, and English without
  /// case; a number alone finds the hadith with that number.
  Future<HadithSearchPage> search(HadithQuery query) async {
    final json = await _get('hadith-search', {
      'q': query.text,
      if (query.narratorOnly) 'field': 'narrator',
      'book': ?query.bookId,
      'offset': '${query.offset}',
      'limit': '${query.limit.clamp(1, 50)}',
    }, 'hadith_search');
    final rows = json?['hits'];
    if (json == null || rows is! List) return HadithSearchPage.empty;
    return HadithSearchPage(
      total: _int(json['total']),
      offset: query.offset,
      hits: [
        for (final r in rows)
          if (r is Map)
            HadithSearchHit(
              stableId: _str(r['stableId']),
              title: _text(r['title']),
              snippet: _text(r['snippet']),
              score: (r['score'] as num?)?.toDouble() ?? 1,
              bookIds: [
                for (final b in (r['bookIds'] as List?) ?? const [])
                  if (b is String) b,
              ],
            ),
      ],
    );
  }
}
