import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/diagnostics/error_log.dart';
import 'package:madar_al_huda/core/diagnostics/error_sender.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';

void main() {
  late Directory folder;
  late ErrorLog log;
  late InMemoryKeyValueStore store;
  late List<Map<String, Object?>> posted;
  var status = 204;

  setUp(() async {
    folder = await Directory.systemTemp.createTemp('reports');
    log = ErrorLog(() async => folder);
    store = InMemoryKeyValueStore();
    posted = [];
    status = 204;
  });
  tearDown(() => folder.delete(recursive: true));

  ErrorSender sender() => ErrorSender(
    log: log,
    store: store,
    build: 13,
    device: () async => (model: 'Test Phone', sdk: 34),
    now: () => DateTime.utc(2026, 12, 25, 10),
    client: MockClient((request) async {
      posted.add(jsonDecode(request.body) as Map<String, Object?>);
      return http.Response('', status);
    }),
  );

  Future<void> fail(String message, {String line = 'a.dart:1'}) => log.record(
    StateError(message),
    StackTrace.fromString('#0 f (package:madar_al_huda/$line)'),
  );

  test('nothing of the person leaves the phone', () {
    const text =
        'Bad state: no "my private note" for someone@example.com at '
        'https://host.example/path?q=secret in /data/user/0/app/x.db '
        'id 123456789 ابحث عن شيء\nsecond line with more';
    final clean = scrub(text, 300);
    for (final private in [
      'private',
      'someone@',
      'secret',
      '/data/',
      '123456789',
      'ابحث',
      'second line',
    ]) {
      expect(clean, isNot(contains(private)), reason: private);
    }
    expect(clean, contains('https://host.example'));
    expect(
      scrub("type 'Null' is not a subtype of type 'String'", 200),
      "type 'Null' is not a subtype of type 'String'",
    );
    expect(scrub("can't find 'my secret note'", 200), "can't find '…'");
  });

  test('one fault is sent once a day, with the build and phone', () async {
    await fail('broken');
    await fail('broken');
    await fail('other', line: 'b.dart:2');
    await sender().send();
    await sender().send();
    expect(posted, hasLength(2));
    expect(posted.first['build'], 13);
    expect(posted.first['device'], 'Test Phone');
    expect(posted.first['android'], 34);
    expect(posted.first.keys, isNot(contains('id')));
  });

  test('switched off, nothing is sent', () async {
    await store.setBool(ErrorSender.enabledKey, value: false);
    await fail('broken');
    await sender().send();
    expect(posted, isEmpty);
  });

  test('a busy server is tried again, and a day has a limit', () async {
    for (var i = 0; i < 15; i++) {
      await fail('broken $i', line: 'a.dart:$i');
    }
    status = 503;
    await sender().send();
    expect(posted, hasLength(1));
    status = 204;
    await sender().send();
    expect(posted, hasLength(1 + ErrorSender.perDay));
  });
}
