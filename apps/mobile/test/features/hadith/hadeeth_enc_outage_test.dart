import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/features/hadith/data/hadeeth_enc.dart';

// M4-04 (REQ-038): the external provider's outage behaviour of the shipped app. The app keeps the last good copy on the device,
// says nothing it did not receive, and never invents a text when it has neither a connection nor a copy.

void main() {
  late Directory dir;
  setUp(
    () async =>
        dir = await Directory.systemTemp.createTemp('madar-hadeethenc-outage'),
  );
  tearDown(() => dir.delete(recursive: true));

  Future<Object?> read(HadeethEnc client) =>
      client.get('hadeeths/one', {'id': '7', 'language': 'ar'});

  test(
    'a good answer is kept, then served when the provider is down',
    () async {
      final good = HadeethEnc(
        MockClient(
          (_) async =>
              http.Response(jsonEncode({'id': '7', 'title': 'x'}), 200),
        ),
        () async => dir,
      );
      expect((await read(good) as Map)['id'], '7');
      for (final failure in <Future<http.Response> Function(http.Request)>[
        (_) async => http.Response('oops', 503),
        (_) async => throw TimeoutException('slow'),
        (_) async => throw const SocketException('offline'),
        (_) async => http.Response('<html>not json</html>', 200),
      ]) {
        final down = HadeethEnc(MockClient(failure), () async => dir);
        expect((await read(down) as Map)['title'], 'x');
      }
    },
  );

  test('with no connection and no saved copy nothing is invented', () async {
    final down = HadeethEnc(
      MockClient((_) async => throw TimeoutException('slow')),
      () async => dir,
    );
    await expectLater(read(down), throwsA(isA<TimeoutException>()));
    final broken = HadeethEnc(
      MockClient((_) async => http.Response('oops', 500)),
      () async => dir,
    );
    await expectLater(read(broken), throwsA(isA<StateError>()));
  });

  test('a bad answer never replaces a good saved copy', () async {
    final good = HadeethEnc(
      MockClient(
        (_) async =>
            http.Response(jsonEncode({'id': '7', 'title': 'first'}), 200),
      ),
      () async => dir,
    );
    await read(good);
    final bad = HadeethEnc(
      MockClient((_) async => http.Response('{broken', 200)),
      () async => dir,
    );
    expect((await read(bad) as Map)['title'], 'first');
    final still = HadeethEnc(
      MockClient((_) async => throw const SocketException('offline')),
      () async => dir,
    );
    expect((await read(still) as Map)['title'], 'first');
  });

  test('the app only ever contacts the one supported host', () async {
    final seen = <String>[];
    final client = HadeethEnc(
      MockClient((request) async {
        seen.add(request.url.host);
        return http.Response(jsonEncode([]), 200);
      }),
      () async => dir,
    );
    await client.get('categories/list', {'language': 'ar'});
    expect(seen, ['hadeethenc.com']);
  });
}
