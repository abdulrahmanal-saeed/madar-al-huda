import 'dart:convert';
import 'dart:io';

import 'package:crypto/crypto.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/content/hosted_feed.dart';
import 'package:madar_al_huda/core/content/partitioned_library.dart';

void main() {
  test('reuses unchanged parts and commits only complete snapshots', () async {
    final dir = await Directory.systemTemp.createTemp('madar-library-v2-test');
    addTearDown(() => dir.delete(recursive: true));
    final chunks = <String, List<int>>{};
    final requested = <String>[];
    var sections = <Map<String, Object?>>[];
    var revision = 1;
    var broken = false;
    var offline = false;

    String hash(List<int> data) => sha256.convert(data).toString();

    void publish(Map<String, Object?> values) {
      chunks.clear();
      sections = [];
      for (final entry in values.entries) {
        final path = [entry.key];
        final data = utf8.encode(jsonEncode(entry.value));
        final parts = <String>[];
        for (
          var offset = 0;
          offset < data.length;
          offset += PartitionedLibrary.partBytes
        ) {
          final end = offset + PartitionedLibrary.partBytes;
          final part = data.sublist(
            offset,
            end < data.length ? end : data.length,
          );
          final digest = hash(part);
          chunks[digest] = part;
          parts.add(digest);
        }
        sections.add({
          'id': hash(utf8.encode(jsonEncode(path))),
          'path': path,
          'bytes': data.length,
          'hash': hash(data),
          'parts': parts,
        });
      }
    }

    final client = MockClient((request) async {
      if (offline) throw http.ClientException('offline');
      final query = request.url.queryParameters;
      final etag = '"$revision"';
      if (query['feed'] == 'library-manifest') {
        if (request.headers['if-none-match'] == etag) {
          return http.Response('', 304);
        }
        return http.Response(
          jsonEncode({
            'protocol': 2,
            'partBytes': PartitionedLibrary.partBytes,
            'bytes': sections.fold<int>(
              0,
              (sum, item) => sum + (item['bytes'] as int),
            ),
            'sections': sections,
          }),
          200,
          headers: {'content-type': 'application/json', 'etag': etag},
        );
      }
      expect(query['feed'], 'library-part');
      final digest = query['hash']!;
      requested.add(digest);
      return http.Response(
        jsonEncode({
          'data': base64Encode(broken ? [0] : chunks[digest]!),
        }),
        200,
        headers: {'content-type': 'application/json'},
      );
    });
    addTearDown(client.close);
    final library = PartitionedLibrary(
      HostedFeed(client, () async => dir),
      Uri.https('example.test', '/admin/', {'feed': 'library'}),
    );
    Future<Map<String, Object?>> load() => library.load(
      decode: (value) => value as Map<String, Object?>,
      fallback: () async => {'fallback': true},
    );

    final stable = List.filled(150000, 'ع').join();
    publish({'version': 1, 'articles': stable, 'name': 'old'});
    expect((await load())['articles'], stable);
    expect(requested.length, greaterThan(3));

    revision++;
    requested.clear();
    publish({'version': 1, 'articles': stable, 'name': 'new'});
    expect((await load())['name'], 'new');
    expect(requested, hasLength(1));
    requested.clear();
    expect((await load())['name'], 'new');
    expect(requested, isEmpty);

    revision++;
    broken = true;
    publish({'version': 1, 'articles': stable, 'name': 'corrupt'});
    expect((await load())['name'], 'new');
    offline = true;
    expect((await load())['name'], 'new');
  });

  test('falls back when the modular endpoint is not deployed', () async {
    final dir = await Directory.systemTemp.createTemp('madar-library-v2-old');
    addTearDown(() => dir.delete(recursive: true));
    final client = MockClient((request) async => http.Response('', 404));
    addTearDown(client.close);
    final library = PartitionedLibrary(
      HostedFeed(client, () async => dir),
      Uri.https('example.test', '/admin/', {'feed': 'library'}),
    );
    expect(
      await library.load(
        decode: (value) => value as Map<String, Object?>,
        fallback: () async => {'version': 1},
      ),
      {'version': 1},
    );
  });
}
