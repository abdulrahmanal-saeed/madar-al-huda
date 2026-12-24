import 'dart:async';
import 'dart:convert';

import 'package:flutter/foundation.dart';
import 'package:flutter/widgets.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/content/collection_downloads.dart';
import '../../../core/content/hosted_feed.dart';
import '../../../core/storage/storage_providers.dart';
import '../../downloads/data/download_usage.dart';
import '../domain/book.dart';
import 'book_files.dart';

/// The published books, from the last list this phone saved when the server
/// cannot be reached. Null while no list was ever received: that is not the
/// same as an empty library, and nothing is deleted because of it.
final booksProvider = FutureProvider<BookList?>((ref) async {
  final lifecycle = AppLifecycleListener(onResume: ref.invalidateSelf);
  ref.onDispose(lifecycle.dispose);
  final files = ref.watch(bookFilesProvider);
  final list = await ref
      .watch(hostedFeedProvider)
      .load<BookList?>(
        url: booksFeedUrl,
        cacheName: 'madar-books-v1',
        decode: parseBooks,
        fallback: () async => null,
      );
  // A withdrawn book leaves the phone here; its place stays saved.
  if (list != null && !kIsWeb) await files.sweep(list);
  return list;
});

/// The ids of books whose present file is on this phone.
final savedBooksProvider = FutureProvider<Set<String>>((ref) async {
  final list = await ref.watch(booksProvider.future);
  final files = ref.watch(bookFilesProvider);
  return {
    for (final book in list?.books ?? const <Book>[])
      if (await files.saved(book) != null) book.id,
  };
});

/// The book that is being downloaded now and how much of it arrived, or how
/// the last attempt failed.
typedef BookDownload = ({String id, int received, BookProblem? problem});

class BookDownloads extends Notifier<BookDownload?> {
  @override
  BookDownload? build() => null;

  /// Downloads through the app's one download queue, so it shows in the
  /// notification and can be stopped there. True when the file is here.
  Future<bool> start(Book book, String label) async {
    final queue = ref.read(collectionDownloadsProvider.notifier);
    if (ref.read(collectionDownloadsProvider)?.running ?? false) return false;
    final files = ref.read(bookFilesProvider);
    state = (id: book.id, received: 0, problem: null);
    BookProblem? problem;
    var percent = -1;
    await queue.start(label, [
      () async {
        try {
          await files.download(
            book,
            stopped: () => queue.stopping,
            onProgress: (received) {
              final now = received * 100 ~/ book.bytes;
              if (now == percent || !ref.mounted) return;
              percent = now;
              state = (id: book.id, received: received, problem: null);
            },
          );
        } on BookException catch (error) {
          problem = error.problem;
          rethrow;
        }
      },
    ]);
    if (!ref.mounted) return false;
    state = problem == null
        ? null
        : (id: book.id, received: 0, problem: problem);
    // The server no longer gives it: ask for the list again.
    if (problem == BookProblem.gone) ref.invalidate(booksProvider);
    _changed();
    return await files.saved(book) != null;
  }

  Future<void> remove(Book book) async {
    await ref.read(bookFilesProvider).remove(book);
    _changed();
  }

  void _changed() {
    ref
      ..invalidate(savedBooksProvider)
      ..invalidate(downloadUsageProvider);
  }
}

final bookDownloadsProvider = NotifierProvider<BookDownloads, BookDownload?>(
  BookDownloads.new,
);

/// The page each book was left at. It stays on this phone: it is not part of
/// the account, and is never sent.
class BookPlaces extends Notifier<Map<String, int>> {
  static const key = 'books.places.v1';

  @override
  Map<String, int> build() {
    try {
      final raw = jsonDecode(
        ref.watch(keyValueStoreProvider).getString(key) ?? '{}',
      );
      return {
        if (raw is Map)
          for (final MapEntry(:key, :value) in raw.entries)
            if (key is String && value is int && value >= 0) key: value,
      };
    } on FormatException {
      return {};
    }
  }

  Future<void> set(String id, int page) async {
    if (state[id] == page) return;
    state = {...state, id: page};
    await ref.read(keyValueStoreProvider).setString(key, jsonEncode(state));
  }
}

final bookPlacesProvider = NotifierProvider<BookPlaces, Map<String, int>>(
  BookPlaces.new,
);
