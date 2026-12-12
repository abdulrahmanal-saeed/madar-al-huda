import 'dart:convert';
import 'dart:js_interop';

import 'package:web/web.dart' as web;

/// A private namespace for public Academy JSON only. Never open device files.
class AcademyCache {
  AcademyCache(Object unused);

  static const _name = 'madar-academy-v3';
  Future<web.Cache> get _cache => web.window.caches.open(_name).toDart;
  JSString _url(String key) => '/.madar-academy/$key.json'.toJS;

  Future<String?> read(String key) async {
    final response = await (await _cache).match(_url(key)).toDart;
    if (response == null) return null;
    return (await response.text().toDart).toDart;
  }

  Future<void> write(String key, String body) async {
    final response = web.Response(body.toJS);
    response.headers.set(
      'X-Academy-Bytes',
      utf8.encode(body).length.toString(),
    );
    await (await _cache).put(_url(key), response).toDart;
  }

  Future<int> sizeBytes() async {
    final cache = await _cache;
    final keys = (await cache.keys().toDart).toDart;
    var total = 0;
    for (final key in keys) {
      final item = await cache.match(key).toDart;
      total += int.tryParse(item?.headers.get('X-Academy-Bytes') ?? '') ?? 0;
    }
    return total;
  }

  Future<int> clear() async =>
      (await web.window.caches.delete(_name).toDart).toDart ? 1 : 0;
  Future<int> pruneParts(Set<String> keep) async => 0;
}
