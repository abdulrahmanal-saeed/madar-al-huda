import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/content/academy_v3.dart';
import 'package:madar_al_huda/core/content/hosted_feed.dart';

/// Protocol 3 delivery: a light manifest, one page per track, one file per
/// lesson, and only the lessons that changed on the next run.
void main() {
  test('reads the manifest, the tracks and each lesson once', () async {
    final dir = await Directory.systemTemp.createTemp('madar-academy-v3');
    addTearDown(() => dir.delete(recursive: true));
    final requests = <String>[];
    var offline = false;
    String? failingLesson;
    var version = 1;
    final revisions = <String, int>{
      'FND-AQD-01': 1,
      'FND-AQD-02': 1,
      'INT-PUR-01': 1,
    };

    final client = MockClient((request) async {
      if (offline) throw http.ClientException('offline');
      final query = request.url.queryParameters;
      final feed = query['feed'];
      requests.add(
        '$feed:${query['id'] ?? '${query['level']}/${query['track']}'}',
      );
      Map<String, Object?> body;
      if (feed == 'academy-manifest') {
        body = {
          'schema': 3,
          'protocol': 3,
          'contentVersion': 'v$version',
          'updatedAt': 1000,
          'planned': {'FND': 2, 'INT': 1},
          'levels': [
            {
              'code': 'FND',
              'planned': 2,
              'lessons': 2,
              'tracks': [
                {'code': 'AQD', 'lessons': 2},
              ],
            },
            {
              'code': 'INT',
              'planned': 1,
              'lessons': 1,
              'tracks': [
                {'code': 'PUR', 'lessons': 1},
              ],
            },
          ],
          'counts': {'lessons': 3},
          'exams': [
            {
              'id': 'FND-AQD-EXAM',
              'level': 'FND',
              'track': 'AQD',
              'questionCount': 10,
              'passMark': 7,
            },
          ],
        };
      } else if (feed == 'academy-track') {
        final level = query['level']!;
        final track = query['track']!;
        final ids = level == 'FND'
            ? ['FND-AQD-01', 'FND-AQD-02']
            : ['INT-PUR-01'];
        body = {
          'schema': 3,
          'level': level,
          'track': track,
          'page': 0,
          'size': 50,
          'total': ids.length,
          'pages': 1,
          'items': [
            for (final id in ids)
              {
                'id': id,
                'revision': revisions[id],
                'title': {'ar': id, 'en': id},
              },
          ],
        };
      } else if (feed == 'academy-lesson') {
        final id = query['id']!;
        if (id == failingLesson) return http.Response('', 503);
        final revision = revisions[id];
        body = {
          'schema': 3,
          'protocol': 3,
          'id': id,
          'level': id.startsWith('FND') ? 'FND' : 'INT',
          'track': id.startsWith('FND') ? 'AQD' : 'PUR',
          'revision': revision,
          'lesson': {
            'id': id,
            'title': {'ar': id, 'en': id},
            'blocks': [
              {
                'type': 'paragraph',
                'text': {'ar': 'نص $revision', 'en': 'text $revision'},
              },
            ],
          },
          'quiz': {
            'id': '$id-QUIZ',
            'passMark': 1,
            'questions': [
              {
                'id': '$id-Q01',
                'type': 'multiple_choice',
                'options': [
                  {
                    'id': 'O01',
                    'text': {'ar': 'أ', 'en': 'A'},
                  },
                  {
                    'id': 'O02',
                    'text': {'ar': 'ب', 'en': 'B'},
                  },
                ],
              },
            ],
          },
          'quizKeys': {
            '$id-Q01': {'revision': revision, 'answer': 'O02'},
          },
        };
      } else {
        return http.Response(
          jsonEncode({'error': 'unknown', 'code': 'BAD_REQUEST'}),
          400,
        );
      }
      final etag = '"$version"';
      if (request.headers['if-none-match'] == etag) {
        return http.Response('', 304);
      }
      return http.Response(
        jsonEncode(body),
        200,
        headers: {'content-type': 'application/json', 'etag': etag},
      );
    });

    final feed = HostedFeed(client, () async => dir);
    final sync = AcademyV3Sync(feed, () async => dir);
    final base = Uri.parse('https://example.test/admin/');

    // Interrupted first sync must keep the two verified lesson files.
    failingLesson = 'FND-AQD-02';
    final partial = await sync.assemble(base);
    expect(partial?['complete'], false);
    expect(await sync.saved(base), isNull);
    requests.clear();
    failingLesson = null;
    final first = await sync.assemble(base);
    expect(first?['complete'], true);
    final catalog = first!['catalog']! as Map<Object?, Object?>;
    expect(
      ((catalog['levels'] as Map<Object?, Object?>)['FND']
          as Map<Object?, Object?>)['AQD'],
      ['FND-AQD-01', 'FND-AQD-02'],
    );
    expect(
      ((catalog['levels'] as Map<Object?, Object?>)['INT']
          as Map<Object?, Object?>)['PUR'],
      ['INT-PUR-01'],
    );
    final lesson =
        (((first['lessons'] as Map<Object?, Object?>)['FND']
                as Map<Object?, Object?>)['AQD']
            as Map<Object?, Object?>);
    expect((lesson['FND-AQD-01'] as Map<Object?, Object?>)['revision'], 1);
    // The lesson endpoint carries its own quiz keys; they end up in their map.
    expect(
      (first['quizKeys'] as Map<Object?, Object?>)['FND'],
      isA<Map<Object?, Object?>>(),
    );
    expect(
      (first['exams'] as Map<Object?, Object?>)['FND-AQD-EXAM'],
      isA<Map<Object?, Object?>>(),
    );
    expect(
      requests.where((r) => r.startsWith('academy-lesson:')),
      ['academy-lesson:FND-AQD-02'],
    );

    // A second run with nothing published in between asks for no lesson again.
    requests.clear();
    expect(await sync.assemble(base), isNotNull);
    expect(requests.where((r) => r.startsWith('academy-lesson:')), isEmpty);

    // One lesson changed: exactly one lesson is downloaded again.
    revisions['FND-AQD-02'] = 7;
    version = 2;
    requests.clear();
    // A failed refresh must show the previous complete catalogue instead
    // of silently dropping a lesson from the learner's view.
    failingLesson = 'FND-AQD-02';
    final failedRefresh = await sync.assemble(base);
    expect(failedRefresh?['complete'], false);
    final retained =
        ((failedRefresh!['lessons'] as Map)['FND'] as Map)['AQD'] as Map;
    expect((retained['FND-AQD-02'] as Map)['revision'], 1);
    expect(retained.length, 2);
    failingLesson = null;
    requests.clear();
    final third = await sync.assemble(base);
    expect(third?['complete'], true);
    final asked = requests
        .where((r) => r.startsWith('academy-lesson:'))
        .toList();
    expect(asked, ['academy-lesson:FND-AQD-02']);
    final updated =
        ((third!['lessons'] as Map<Object?, Object?>)['FND']
                as Map<Object?, Object?>)['AQD']
            as Map<Object?, Object?>;
    expect((updated['FND-AQD-02'] as Map<Object?, Object?>)['revision'], 7);
    expect((updated['FND-AQD-01'] as Map<Object?, Object?>)['revision'], 1);

    // Offline: the saved catalogue is served, and the cached lessons assemble.
    offline = true;
    final saved = await sync.saved(base);
    expect(saved, isNotNull);
    expect(
      (saved!['lessons'] as Map<Object?, Object?>)['FND'],
      isA<Map<Object?, Object?>>(),
    );
    final assembled = await sync.assemble(base);
    expect(assembled, isNotNull, reason: 'cached lessons still assemble');
    expect(await sync.sizeBytes(), greaterThan(0));
    await sync.clear();
    expect(await sync.sizeBytes(), 0);
  });

  test('an older server without protocol 3 returns null', () async {
    final dir = await Directory.systemTemp.createTemp('madar-academy-v3-old');
    addTearDown(() => dir.delete(recursive: true));
    final client = MockClient(
      (request) async =>
          http.Response('{"error":"nope","code":"BAD_REQUEST"}', 400),
    );
    final sync = AcademyV3Sync(
      HostedFeed(client, () async => dir),
      () async => dir,
    );
    expect(
      await sync.assemble(Uri.parse('https://example.test/admin/')),
      isNull,
    );
  });
}
