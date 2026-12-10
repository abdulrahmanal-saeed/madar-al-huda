/// The tafsir engine.
///
/// On the phone the app reads only from SQLite files installed on the device,
/// so reading and search work with no connection and never call the server for
/// text. The web build has no local database, so it reads the same published
/// data from the Madar API (the only remaining online reader). No external
/// tafsir provider is contacted in either case.
library;

import 'dart:convert';

import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:http/http.dart' as http;

import '../domain/tafsir_models.dart';
import 'tafsir_store.dart';

/// What the reader needs from a tafsir source.
abstract interface class TafsirEngine {
  /// One verse's passage, or null when that book has nothing for it.
  Future<TafsirEntry?> entry(String bookId, TafsirAyah ayah);

  Future<TafsirSearchPage> search(String bookId, String term, {int limit = 30});
}

/// Reads installed books. One open database per book, kept for the session
/// only while the installed version (and its content hash) is unchanged.
final class LocalTafsirEngine implements TafsirEngine {
  LocalTafsirEngine(this.paths, {TafsirInstalledStore? store})
    : _store = store ?? TafsirInstalledStore(paths);

  final TafsirPaths paths;
  final TafsirInstalledStore _store;
  final Map<String, _OpenBook> _open = {};
  final Map<String, InstalledTafsir?> _installed = {};
  final Map<String, TafsirEntry?> _cache = {};
  static const _cacheLimit = 120;

  /// Reads the installed row for [bookId], then reuses the open database only
  /// when the version and hash still match. The index is read on every lookup
  /// (it is a few kilobytes), so an update, rollback, removal or reinstall is
  /// noticed immediately even if it happened outside this engine.
  Future<TafsirDatabase?> _database(String bookId) async {
    final installed = await _store.find(bookId);
    _installed[bookId] = installed;
    if (installed == null) {
      await _close(bookId);
      return null;
    }
    final open = _open[bookId];
    if (open != null &&
        open.version == installed.version &&
        open.sha256 == installed.sha256 &&
        open.overridesSha256 == installed.overridesSha256 &&
        open.databasePath == installed.databasePath) {
      return open.database;
    }
    await _close(bookId);
    final database = await TafsirDatabase.open(installed);
    _open[bookId] = _OpenBook(
      database: database,
      version: installed.version,
      sha256: installed.sha256,
      overridesSha256: installed.overridesSha256,
      databasePath: installed.databasePath,
    );
    return database;
  }

  Future<void> _close(String bookId) async {
    final open = _open.remove(bookId);
    _cache.removeWhere((key, _) => key.startsWith('$bookId|'));
    if (open != null) {
      try {
        await open.database.close();
      } on Object {
        // A handle already closed by a disposed engine is not an error.
      }
    }
  }

  @override
  Future<TafsirEntry?> entry(String bookId, TafsirAyah ayah) async {
    final database = await _database(bookId);
    if (database == null) return null;
    final installed = _installed[bookId];
    final key =
        '$bookId|${installed?.version}|${installed?.sha256}|'
        '${installed?.overridesSha256}|${ayah.key}';
    if (_cache.containsKey(key)) return _cache[key];
    final entry = await database.entry(bookId, ayah);
    if (_cache.length >= _cacheLimit) {
      _cache.remove(_cache.keys.first);
    }
    _cache[key] = entry;
    return entry;
  }

  @override
  Future<TafsirSearchPage> search(
    String bookId,
    String term, {
    int limit = 30,
  }) async {
    final database = await _database(bookId);
    if (database == null) {
      return TafsirSearchPage(
        bookId: bookId,
        term: term,
        total: 0,
        hits: const [],
      );
    }
    return database.search(bookId, term, limit: limit);
  }

  /// Whether [bookId] is readable without a connection.
  Future<bool> isInstalled(String bookId) async =>
      await _store.find(bookId) != null;

  /// Drops every cached row and open handle. Called after an install, update,
  /// removal or rollback, or when the provider is recreated.
  Future<void> invalidate([String? bookId]) async {
    final ids = bookId == null ? _open.keys.toList() : [bookId];
    for (final id in ids) {
      await _close(id);
    }
    if (bookId == null) {
      _installed.clear();
    } else {
      _installed.remove(bookId);
    }
  }

  Future<void> close() async {
    for (final book in _open.values) {
      try {
        await book.database.close();
      } on Object {
        // Already closed; nothing to release.
      }
    }
    _open.clear();
    _cache.clear();
    _installed.clear();
  }
}

final class _OpenBook {
  const _OpenBook({
    required this.database,
    required this.version,
    required this.sha256,
    required this.overridesSha256,
    required this.databasePath,
  });

  final TafsirDatabase database;
  final String version;
  final String sha256;
  final String overridesSha256;
  final String databasePath;
}

/// Reads the published data from the Madar site. Used by the web build only:
/// the phone app never reads tafsir text online.
final class RemoteTafsirEngine implements TafsirEngine {
  RemoteTafsirEngine({
    required this.client,
    Uri? base,
    this.timeout = const Duration(seconds: 15),
  }) : base = base ?? Uri.https('quran.abdulrahmanalsaeed.com', '/admin/');

  final http.Client client;
  final Uri base;
  final Duration timeout;

  @override
  Future<TafsirEntry?> entry(String bookId, TafsirAyah ayah) async {
    final uri = base.replace(
      queryParameters: {'feed': 'tafsir', 'book': bookId, 'ayah': ayah.key},
    );
    final response = await client
        .get(uri, headers: {'Accept': 'application/json'})
        .timeout(timeout);
    if (response.statusCode == 404) return null;
    if (response.statusCode != 200) {
      throw TafsirException(
        'reader status ${response.statusCode}',
        problem: TafsirProblem.server,
      );
    }
    final value = jsonDecode(utf8.decode(response.bodyBytes));
    if (value is! Map) {
      throw const TafsirException(
        'reader: not an object',
        problem: TafsirProblem.server,
      );
    }
    return TafsirEntry.fromJson(value.cast<String, dynamic>());
  }

  @override
  Future<TafsirSearchPage> search(
    String bookId,
    String term, {
    int limit = 30,
  }) async {
    final uri = base.replace(
      queryParameters: {'feed': 'tafsir-search', 'book': bookId, 'q': term},
    );
    final response = await client
        .get(uri, headers: {'Accept': 'application/json'})
        .timeout(timeout);
    if (response.statusCode == 404) return TafsirSearchPage.empty;
    if (response.statusCode != 200) {
      throw TafsirException(
        'search status ${response.statusCode}',
        problem: TafsirProblem.server,
      );
    }
    final value = jsonDecode(utf8.decode(response.bodyBytes));
    if (value is! Map) {
      throw const TafsirException(
        'search: not an object',
        problem: TafsirProblem.server,
      );
    }
    return TafsirSearchPage.fromJson(value.cast<String, dynamic>());
  }
}

/// Chooses the installed copy on the phone; the Madar API on the web only.
final class TafsirRepository implements TafsirEngine {
  TafsirRepository({required this.local, this.remote});

  final LocalTafsirEngine? local;
  final RemoteTafsirEngine? remote;

  @override
  Future<TafsirEntry?> entry(String bookId, TafsirAyah ayah) async {
    final engine = await _engine(bookId);
    if (engine == null) {
      throw const TafsirException(
        'this tafsir is not downloaded and the server is unreachable',
        problem: TafsirProblem.notInstalled,
      );
    }
    return engine.entry(bookId, ayah);
  }

  @override
  Future<TafsirSearchPage> search(
    String bookId,
    String term, {
    int limit = 30,
  }) async {
    final engine = await _engine(bookId);
    if (engine == null) {
      return TafsirSearchPage(
        bookId: bookId,
        term: term,
        total: 0,
        hits: const [],
      );
    }
    return engine.search(bookId, term, limit: limit);
  }

  Future<TafsirEngine?> _engine(String bookId) async {
    // The web build has no on-device database, so it is the only reader that
    // uses the server. On a phone an uninstalled book is a hard "not
    // downloaded" state: no text is fetched online, even as a fallback.
    if (kIsWeb) return remote;
    final localEngine = local;
    if (localEngine != null && await localEngine.isInstalled(bookId)) {
      return localEngine;
    }
    return null;
  }
}
