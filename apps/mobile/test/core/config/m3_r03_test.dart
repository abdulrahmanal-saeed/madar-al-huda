import 'dart:convert';
import 'dart:io';
import 'dart:typed_data';

import 'package:crypto/crypto.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/config/m3_asset_validation.dart';
import 'package:madar_al_huda/core/config/m3_config_cache_io.dart';
import 'package:madar_al_huda/core/config/m3_config_cache_stub.dart'
    show MemoryM3ConfigCache;
import 'package:madar_al_huda/core/config/m3_config_controller.dart';

import 'm3_test_fixture.dart';

void main() {
  final uri = Uri.parse(
    'https://quran.abdulrahmanalsaeed.com/madar-web/art.png',
  );
  test(
    'R03 decoder opens real PNG, JPEG and WebP and rejects corrupt content',
    () async {
      final png = m3TestPng();
      for (final data in [
        png,
        base64Decode(
          '/9j/4AAQSkZJRgABAQAAAQABAAD/2wBDAAgGBgcGBQgHBwcJCQgKDBQNDAsLDBkSEw8UHRofHh0aHBwgJC4nICIsIxwcKDcpLDAxNDQ0Hyc5PTgyPC4zNDL/2wBDAQkJCQwLDBgNDRgyIRwhMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjIyMjL/wAARCAAEAAQDASIAAhEBAxEB/8QAHwAAAQUBAQEBAQEAAAAAAAAAAAECAwQFBgcICQoL/8QAtRAAAgEDAwIEAwUFBAQAAAF9AQIDAAQRBRIhMUEGE1FhByJxFDKBkaEII0KxwRVS0fAkM2JyggkKFhcYGRolJicoKSo0NTY3ODk6Q0RFRkdISUpTVFVWV1hZWmNkZWZnaGlqc3R1dnd4eXqDhIWGh4iJipKTlJWWl5iZmqKjpKWmp6ipqrKztLW2t7i5usLDxMXGx8jJytLT1NXW19jZ2uHi4+Tl5ufo6erx8vP09fb3+Pn6/8QAHwEAAwEBAQEBAQEBAQAAAAAAAAECAwQFBgcICQoL/8QAtREAAgECBAQDBAcFBAQAAQJ3AAECAxEEBSExBhJBUQdhcRMiMoEIFEKRobHBCSMzUvAVYnLRChYkNOEl8RcYGRomJygpKjU2Nzg5OkNERUZHSElKU1RVVldYWVpjZGVmZ2hpanN0dXZ3eHl6goOEhYaHiImKkpOUlZaXmJmaoqOkpaanqKmqsrO0tba3uLm6wsPExcbHyMnK0tPU1dbX2Nna4uPk5ebn6Onq8vP09fb3+Pn6/9oADAMBAAIRAxEAPwDzOiiivpTxz//Z',
        ),
        base64Decode(
          'UklGRjYAAABXRUJQVlA4ICoAAACQAQCdASoEAAQAAUAmJaACdLoAA5gA/vi1F/8zR95vst6k/+xZy2BYgAA=',
        ),
      ]) {
        expect(
          await m3DecodableArtwork(data, sha256: sha256HexBytes(data)),
          isTrue,
        );
      }
      expect(
        await m3DecodableArtwork(
          png,
          sha256: sha256HexBytes(png),
          uri: uri.replace(path: '/art.webp'),
        ),
        isFalse,
      );
      final broken = Uint8List.fromList(png)..fillRange(33, png.length, 0);
      expect(
        await m3DecodableArtwork(broken, sha256: sha256HexBytes(broken)),
        isFalse,
      );
    },
  );
  test(
    'R03 streaming enforces size, redirects, MIME, and truncation',
    () async {
      Future<Uint8List?> receive(
        List<List<int>> body, {
        int? length,
        int status = 200,
        String type = 'image/png',
      }) async {
        final client = MockClient.streaming((req, _) async {
          expect(req.followRedirects, isFalse);
          return http.StreamedResponse(
            Stream.fromIterable(body),
            status,
            contentLength: length,
            headers: {'content-type': type},
          );
        });
        return m3ReadArtwork(client, uri);
      }

      final png = m3TestPng();
      expect(await receive([png]), png);
      expect(await receive([png], type: 'text/html'), isNull);
      expect(await receive([png], status: 302), isNull);
      expect(await receive([png], length: m3MaxArtworkBytes + 1), isNull);
      expect(await receive([png], length: png.length + 1), isNull);
      expect(
        await receive([
          Uint8List(m3MaxArtworkBytes),
          [1],
        ]),
        isNull,
      );
    },
  );
  test('R03 bounded artwork storage over 50 generations', () async {
    final dir = await Directory.systemTemp.createTemp('m3-budget-');
    addTearDown(() => dir.delete(recursive: true));
    final disk = FileM3ConfigCache(() async => dir);
    final memory = MemoryM3ConfigCache();
    final png = m3TestPng();
    final digest = sha256HexBytes(png);
    for (var g = 1; g <= 50; g++) {
      final body = jsonEncode({
        'payload': {'generation': g},
      });
      for (final cache in [disk, memory]) {
        expect(
          (await cache.activate(
            envelopeJson: body,
            generation: g,
            sha256: sha256.convert(utf8.encode(body)).toString(),
          )).ok,
          isTrue,
        );
        expect(
          await cache.cacheArtwork(
            m3ArtworkCacheKey(g, 'logoLight'),
            png,
            digest,
          ),
          isTrue,
        );
        if (g > 1) {
          expect(
            await cache.readArtwork(
              m3ArtworkCacheKey(g - 1, 'logoLight'),
              digest,
            ),
            png,
          );
        }
        if (g > 2) {
          expect(
            await cache.readArtwork(
              m3ArtworkCacheKey(g - 2, 'logoLight'),
              digest,
            ),
            isNull,
          );
        }
      }
    }
    final files = Directory('${dir.path}/m3-config/art')
        .listSync()
        .whereType<File>();
    expect(files.length, 2);
    expect(
      files.fold<int>(0, (total, f) => total + f.lengthSync()),
      2 * png.length,
    );
    expect(memory.artwork.length, 2);
    expect(memory.generations.length, 2);
  });
}
