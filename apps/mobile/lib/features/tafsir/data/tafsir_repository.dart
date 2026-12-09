/// The local-first tafsir engine.
///
/// A book that is installed is read from its SQLite file on the device and
/// needs no connection. A book that is not installed yet is read from the
/// Madar server's own API, which serves the same published data. No external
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

/// Reads installed books. One open database per book, kept for the session.
final class LocalTafsirEngine implements TafsirEngine {
  LocalTafsirEngine(this.paths);

  final TafsirPaths paths;
  final Map<String, TafsirDatabase> _open = {};
  final Map<String, InstalledTafsir> _versions = {};
  final Map<String, TafsirEntry?> _cache = {};
  static const _cacheLimit = 120;

  Future<TafsirDatabase?> _database(String bookId) async {
    final installed = await TafsirInstalledStore(paths).find(bookId);
    if (installed == null) return null;
    final known = _versions[bookId];
    if (known != null && known.version != installed.version) {
      await _open.remove(bookId)?.close();
      _cache.removeWhere((key, _) => key.startsWith('$bookId|'));
    }
    _versions[bookId] = installed;
    return _open[bookId] ??= await TafsirDatabase.open(installed);
  }

  @override
  Future<TafsirEntry?> entry(String bookId, TafsirAyah ayah) async {
    final key = '$bookId|${ayah.key}';
    if (_cache.containsKey(key)) return _cache[key];
    final database = await _database(bookId);
    if (database == null) return null;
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
      await TafsirInstalledStore(paths).find(bookId) != null;

  Future<void> close() async {
    for (final database in _open.values) {
      await database.close();
    }
    _open.clear();
  }
}

/// Reads the published data from the Madar site when nothing is installed.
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

/// Chooses the installed copy first, the Madar API second.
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
    final localEngine = local;
    if (!kIsWeb &&
        localEngine != null &&
        await localEngine.isInstalled(bookId)) {
      return localEngine;
    }
    return remote;
  }
}
