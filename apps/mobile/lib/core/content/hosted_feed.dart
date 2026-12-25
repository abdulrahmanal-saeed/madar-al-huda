import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:flutter/foundation.dart' show kIsWeb;
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:http/http.dart' as http;
import 'package:path_provider/path_provider.dart';

final hostedFeedProvider = Provider<HostedFeed>((ref) {
  final client = http.Client();
  ref.onDispose(client.close);
  return HostedFeed(client, getApplicationSupportDirectory);
});

class HostedFeed {
  HostedFeed(this._client, this._directory);

  final http.Client _client;
  final Future<Directory> Function() _directory;
  static const _timeout = Duration(seconds: 5);
  // The library feed holds every published article and lesson, so it gets
  // room to grow; the admin warns before a publish approaches this limit.
  static const maxBytes = 4 * 1024 * 1024;

  Future<File?> _cacheFile(String name) async {
    if (kIsWeb) return null;
    return File('${(await _directory()).path}/$name.json');
  }

  Future<bool> hasCache(String name) async {
    try {
      final file = await _cacheFile(name);
      return file != null && await file.exists();
    } on Object {
      return false;
    }
  }

  Future<T> load<T>({
    required Uri? url,
    required String cacheName,
    required T Function(Object?) decode,
    required Future<T> Function() fallback,
    int cacheMaxBytes = maxBytes,
    bool preferCache = false,
    Future<({String body, String? etag})?> Function(String? etag)? fetch,
  }) async {
    if (url == null) return fallback();
    File? file;
    String? etag;
    T? saved;
    try {
      file = await _cacheFile(cacheName);
      if (file != null &&
          await file.exists() &&
          await file.length() < cacheMaxBytes * 2 + 4096) {
        final cache = jsonDecode(await file.readAsString()) as Map;
        if (cache['url'] == url.toString()) {
          saved = decode(jsonDecode(cache['body'] as String));
          etag = cache['etag'] as String?;
        }
      }
    } catch (_) {
      // A corrupted or inaccessible cache can be replaced by the server.
    }

    if (preferCache && saved != null) return saved;
    try {
      final response = fetch == null
          ? await _fetch(url, etag).timeout(_timeout)
          : await fetch(etag);
      if (response == null && saved != null) return saved;
      if (response != null) {
        final result = decode(jsonDecode(response.body));
        if (file != null) {
          await _save(file, url, response.body, response.etag);
        }
        return result;
      }
    } catch (_) {
      // Keep the last validated catalog when the server or connection fails.
    }
    return saved ?? await fallback();
  }

  /// Fetch a bounded JSON response without changing any cached catalog.
  Future<({String body, String? etag})?> fetchJson(Uri url, String? etag) =>
      _fetch(url, etag).timeout(_timeout);

  /// One published picture, or null when the server does not answer with a
  /// picture of at most [max] bytes.
  Future<List<int>?> fetchPicture(Uri url, {required int max}) async {
    final response = await _client
        .get(url)
        .timeout(const Duration(seconds: 20));
    final type = response.headers['content-type'] ?? '';
    return response.statusCode == 200 &&
            type.startsWith('image/') &&
            response.bodyBytes.length <= max
        ? response.bodyBytes
        : null;
  }

  Future<({String body, String? etag})?> _fetch(Uri url, String? etag) async {
    final request = http.Request('GET', url)
      ..followRedirects = false
      ..headers['Accept'] = 'application/json';
    if (etag != null) {
      // The same tag twice: some shared-hosting caches drop If-None-Match.
      request.headers['If-None-Match'] = etag;
      request.headers['X-If-None-Match'] = etag;
    }
    final response = await _client.send(request);
    if (response.statusCode == 304) {
      await response.stream.listen(null).cancel();
      return null;
    }
    final type = response.headers['content-type']?.split(';').first.trim();
    if (response.statusCode != 200 ||
        type != 'application/json' ||
        (response.contentLength ?? 0) > maxBytes) {
      await response.stream.listen(null).cancel();
      throw const FormatException('Invalid catalog response');
    }
    final bytes = <int>[];
    await for (final chunk in response.stream.timeout(_timeout)) {
      if (bytes.length + chunk.length > maxBytes) {
        throw const FormatException('Catalog response is too large');
      }
      bytes.addAll(chunk);
    }
    return (body: utf8.decode(bytes), etag: response.headers['etag']);
  }

  Future<void> _save(File file, Uri url, String body, String? etag) async {
    Directory? staging;
    try {
      staging = await file.parent.createTemp('catalog-');
      final pending = File('${staging.path}/content.json');
      await pending.writeAsString(
        jsonEncode({'url': url.toString(), 'etag': etag, 'body': body}),
        flush: true,
      );
      await pending.rename(file.path);
    } on FileSystemException {
      // A validated response still works in memory when storage is full.
    } finally {
      try {
        await staging?.delete(recursive: true);
      } on FileSystemException {
        // Temporary files are ignored on subsequent loads.
      }
    }
  }
}
