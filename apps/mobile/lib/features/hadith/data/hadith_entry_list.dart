/// A book's list of hadiths read a page at a time, so a collection of any
/// size can be browsed and read to its last entry without loading it whole.
library;

import '../domain/hadith_records.dart';

class HadithEntryList {
  HadithEntryList({
    required this.total,
    required this.fetch,
    this.pageSize = 100,
  });

  /// How many entries the list holds.
  final int total;

  /// Reads [limit] entries from [offset] (the repository's `entries`).
  final Future<List<HadithEntry>> Function(int offset, int limit) fetch;
  final int pageSize;

  final _pages = <int, Future<List<HadithEntry>>>{};

  /// The entry at [index], loading its page once (pages are kept). Null when
  /// the index is out of range or the page came back short.
  Future<HadithEntry?> at(int index) async {
    if (index < 0 || index >= total) return null;
    final page = index ~/ pageSize;
    final rows = await (_pages[page] ??= fetch(page * pageSize, pageSize));
    final inside = index - page * pageSize;
    return inside < rows.length ? rows[inside] : null;
  }

  /// The entries already loaded for [index]'s page, without waiting; null when
  /// that page is not loaded yet.
  bool isLoaded(int index) => _pages.containsKey(index ~/ pageSize);
}
