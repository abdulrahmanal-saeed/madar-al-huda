import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/content/hosted_feed.dart';
import 'package:madar_al_huda/features/journeys/data/journey_reading.dart';

import 'journey_story_test.dart' show storyMarkup;

void main() {
  late Directory base;
  setUp(() async => base = await Directory.systemTemp.createTemp('reading'));
  tearDown(() => base.delete(recursive: true));

  var online = true;
  var pictures = 0;
  setUp(() {
    online = true;
    pictures = 0;
  });

  final client = MockClient((request) async {
    if (!online) throw const SocketException('offline');
    if (request.url.path.startsWith('/journey-media/')) {
      pictures++;
      return http.Response.bytes(
        List.filled(100, 1),
        200,
        headers: {'content-type': 'image/webp'},
      );
    }
    return http.Response.bytes(
      utf8.encode(
        jsonEncode({
          'version': 1,
          'journeyId': 'tales',
          'id': request.url.queryParameters['session'],
          'documents': [
            {'kind': 'story', 'language': 'ar', 'plainText': storyMarkup()},
          ],
        }),
      ),
      200,
      headers: {'content-type': 'application/json'},
    );
  });

  JourneyReading reading() =>
      JourneyReading(HostedFeed(client, () async => base), () async => base);

  final sessions = [for (var i = 1; i <= 12; i++) 's$i'];

  Future<int> download(JourneyReading reading) => reading.download(
    'tales',
    sessions,
    onSaved: (_) {},
    stopped: () => false,
  );

  test('saves every lesson and its pictures, then removes them', () async {
    final kept = reading();
    expect((await kept.state('tales', sessions)).saved, 0);

    expect(await download(kept), 0);
    final state = await kept.state('tales', sessions);
    expect(state.complete, isTrue);
    expect(state.bytes, greaterThan(100));
    expect(await kept.pictures('tales'), contains('one-ab12.webp'));
    // A picture shared by several stories is fetched once.
    expect(pictures, (await kept.pictures('tales')).length);

    // Everything is on the phone, so a second run needs no connection.
    online = false;
    expect(await download(kept), 0);

    await kept.remove('tales', sessions);
    expect((await kept.state('tales', sessions)).saved, 0);
    expect(await kept.pictures('tales'), isEmpty);
  });

  test('without a connection it stops and says what is left', () async {
    online = false;
    final kept = reading();
    expect(await download(kept), sessions.length);
    expect((await kept.state('tales', sessions)).saved, 0);
  });
}
