import 'dart:convert';
import 'dart:typed_data';

import 'package:crypto/crypto.dart';

import 'hosted_feed.dart';

/// Transport v2: immutable hashed pieces, committed only after the entire
/// manifest has been validated and reconstructed. Consumers keep the v1 shape.
class PartitionedLibrary {
  PartitionedLibrary(
    this._feed,
    this._legacyUrl, {
    this.feedName = 'library',
    this.cachePrefix = 'madar-library',
    this.maxPathDepth = 2,
    this.onCommitted,
  });

  final HostedFeed _feed;
  final Uri _legacyUrl;

  /// `?feed=<feedName>-manifest` and `-part`: the library and the Academy
  /// publish through the same protocol on their own endpoints.
  final String feedName;
  final String cachePrefix;

  /// Longest section path accepted (the library uses two keys, the Academy
  /// `lessons/<level>/<track>`).
  final int maxPathDepth;

  /// Called after a whole snapshot was verified and committed, with the cache
  /// names of every part it uses, so a caller can drop parts of older
  /// snapshots. Never called for an incomplete or failed update.
  final Future<void> Function(Set<String> partCacheNames)? onCommitted;
  static const maxBytes = 16 * 1024 * 1024;
  static const partBytes = 256 * 1024;
  static const _maxParts = 512;
  static const _maxSections = 256;

  Uri _url(String kind, [Map<String, String> params = const {}]) =>
      _legacyUrl.replace(queryParameters: {'feed': kind, ...params});

  Future<T> load<T>({
    required T Function(Object?) decode,
    required Future<T> Function() fallback,
  }) {
    final manifestUrl = _url('$feedName-manifest');
    return _feed.load<T>(
      url: manifestUrl,
      cacheName: '$cachePrefix-v2',
      cacheMaxBytes: maxBytes + 65536,
      decode: decode,
      fallback: fallback,
      fetch: (etag) async {
        final response = await _feed.fetchJson(manifestUrl, etag);
        if (response == null) return null;
        final manifest = jsonDecode(response.body);
        final catalog = await _assemble(manifest);
        return (body: jsonEncode(catalog), etag: response.etag);
      },
    );
  }

  bool _isHash(Object? value) =>
      value is String && RegExp(r'^[0-9a-f]{64}$').hasMatch(value);

  Future<Map<String, Object?>> _assemble(Object? raw) async {
    if (raw is! Map<String, Object?> ||
        raw['protocol'] != 2 ||
        raw['partBytes'] != partBytes ||
        raw['bytes'] is! int ||
        (raw['bytes'] as int) > maxBytes ||
        (raw['bytes'] as int) <= 0 ||
        raw['sections'] is! List) {
      throw const FormatException('Invalid library manifest');
    }
    final sections = raw['sections'] as List;
    if (sections.isEmpty || sections.length > _maxSections) {
      throw const FormatException('Invalid section count');
    }
    final catalog = <String, Object?>{};
    final ids = <String>{};
    final leaves = <List<String>>[];
    final partNames = <String>{};
    var bytes = 0;
    var count = 0;
    for (final entry in sections) {
      if (entry is! Map<String, Object?> ||
          !_isHash(entry['id']) ||
          !_isHash(entry['hash']) ||
          entry['bytes'] is! int ||
          entry['parts'] is! List ||
          entry['path'] is! List) {
        throw const FormatException('Invalid library section');
      }
      final id = entry['id'] as String;
      final size = entry['bytes'] as int;
      final hashes = entry['parts'] as List;
      final path = entry['path'] as List;
      if (path.isEmpty ||
          path.length > maxPathDepth ||
          path.any(
            (key) => key is! String || key.isEmpty || key.length > 128,
          ) ||
          !ids.add(id) ||
          size <= 0 ||
          size > maxBytes ||
          hashes.length != (size + partBytes - 1) ~/ partBytes ||
          hashes.any((hash) => !_isHash(hash))) {
        throw const FormatException('Invalid section descriptor');
      }
      bytes += size;
      count += hashes.length;
      if (bytes > maxBytes || count > _maxParts) {
        throw const FormatException('Library limits exceeded');
      }
      final keys = [for (final key in path) key as String];
      for (final other in leaves) {
        final shared = keys.length < other.length ? keys.length : other.length;
        var prefix = true;
        for (var i = 0; i < shared; i++) {
          if (keys[i] != other[i]) prefix = false;
        }
        if (prefix) throw const FormatException('Conflicting library section');
      }
      leaves.add(keys);
      final buffer = BytesBuilder(copy: false);
      for (var i = 0; i < hashes.length; i++) {
        final hash = hashes[i] as String;
        partNames.add(_partName(id, i));
        final expected = i == hashes.length - 1
            ? size - i * partBytes
            : partBytes;
        final part = await _feed.load<List<int>?>(
          url: _url('$feedName-part', {'id': id, 'part': '$i', 'hash': hash}),
          cacheName: _partName(id, i),
          preferCache: true,
          decode: (value) {
            if (value is! Map<String, Object?> || value['data'] is! String) {
              throw const FormatException('Invalid library part');
            }
            final data = base64Decode(value['data'] as String);
            if (data.length != expected ||
                sha256.convert(data).toString() != hash) {
              throw const FormatException('Library part checksum mismatch');
            }
            return data;
          },
          fallback: () async => null,
        );
        if (part == null) {
          throw const FormatException('Incomplete library update');
        }
        buffer.add(part);
      }
      final data = buffer.takeBytes();
      if (sha256.convert(data).toString() != entry['hash']) {
        throw const FormatException('Library section checksum mismatch');
      }
      final value = jsonDecode(utf8.decode(data));
      var node = catalog;
      for (final key in keys.take(keys.length - 1)) {
        node = node.putIfAbsent(
          key,
          () => <String, Object?>{},
        ) as Map<String, Object?>;
      }
      node[keys.last] = value;
    }
    if (bytes != raw['bytes']) {
      throw const FormatException('Library size mismatch');
    }
    try {
      await onCommitted?.call(partNames);
    } on Object {
      // Housekeeping must never fail an update that was verified.
    }
    return catalog;
  }

  String _partName(String id, int index) => '$cachePrefix-part-$id-$index';
}
