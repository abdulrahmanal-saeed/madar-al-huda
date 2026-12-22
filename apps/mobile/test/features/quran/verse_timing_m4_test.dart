import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/features/quran/data/quran_services.dart';
import 'package:madar_al_huda/features/quran/data/verse_timings.dart';

// M4-05 (REQ-014): a recording whose verse times are missing, going backwards, partial or longer than the recording
// gives NO highlight (never a wrong one); verses with sound times highlight; and the same samples are judged the same
// way by the dashboard (hosting/tests/m4_quran_test.php, section 9).

VerseTimingApi _api(
  List<List<int>> ayahs, {
  int duration = 20000,
  bool complete = true,
}) {
  final client = MockClient((request) async {
    final path = request.url.path;
    if (path.endsWith('/ayah-timings')) {
      return http.Response(
        jsonEncode({
          'data': {'surah': 1, 'complete': complete, 'ayahs': ayahs},
        }),
        200,
      );
    }
    return http.Response(
      jsonEncode({
        'data': {
          'surah': 1,
          'duration_ms': duration,
          'files': {
            'original': {'url': 'https://server.mp3quran.net/x/001.mp3'},
          },
        },
      }),
      200,
    );
  });
  return VerseTimingApi(client, QuranApi(client, 'https://example.test', 'k'));
}

Future<bool> _usable(
  List<List<int>> ayahs, {
  int duration = 20000,
  bool complete = true,
}) async =>
    (await _api(
      ayahs,
      duration: duration,
      complete: complete,
    ).publisherChapter('x-reciter', 1, 3)) !=
    null;

void main() {
  test(
    'complete, increasing times with ends inside the recording are used',
    () async {
      expect(
        await _usable([
          [1, 0, 4000],
          [2, 4000, 9000],
          [3, 9000, 15000],
        ]),
        isTrue,
      );
    },
  );

  test(
    'the invocation line and a verse recited twice do not break the times',
    () async {
      expect(
        await _usable([
          [0, 0, 500],
          [1, 500, 4000],
          [2, 4000, 9000],
          [3, 9000, 15000],
        ]),
        isTrue,
      );
      expect(
        await _usable([
          [1, 0, 4000],
          [1, 4000, 6000],
          [2, 6000, 9000],
          [3, 9000, 15000],
        ]),
        isTrue,
      );
    },
  );

  test('missing, backwards, skipped, partial, overlong and unfinished times are all refused', () async {
    expect(await _usable([]), isFalse, reason: 'missing');
    expect(
      await _usable([
        [1, 0, 4000],
        [2, 4000, 9000],
        [3, 3000, 15000],
      ]),
      isFalse,
      reason: 'backwards',
    );
    expect(
      await _usable([
        [1, 0, 4000],
        [3, 4000, 9000],
      ]),
      isFalse,
      reason: 'skipped verse',
    );
    expect(
      await _usable([
        [1, 0, 4000],
        [2, 4000, 9000],
      ]),
      isFalse,
      reason: 'partial',
    );
    expect(
      await _usable([
        [1, 0, 4000],
        [2, 4000, 25000],
        [3, 25000, 26000],
      ]),
      isFalse,
      reason: 'beyond the recording',
    );
    expect(
      await _usable([
        [1, 0, 4000],
        [2, 4000, 9000],
        [3, 9000, 15000],
      ], complete: false),
      isFalse,
      reason: 'publisher says incomplete',
    );
  });

  test(
    'with no usable times the audio plays on and nothing is highlighted',
    () {
      final none = VerseTimeline.complete({});
      expect(none.ayahAt(const Duration(seconds: 5)), isNull);
      expect(none.verifiedStart(1), isNull);
      final times = VerseTimeline.complete({1: 0, 2: 4000, 3: 9000});
      expect(times.ayahAt(Duration.zero), 1);
      expect(times.ayahAt(const Duration(milliseconds: 4000)), 2);
      expect(times.ayahAt(const Duration(milliseconds: 14000)), 3);
      expect(times.verifiedStart(2), const Duration(milliseconds: 4000));
    },
  );

  test('a recording that is not served from the publisher\'s own host is not trusted', () async {
    final client = MockClient((request) async {
      if (request.url.path.endsWith('/ayah-timings')) {
        return http.Response(
          jsonEncode({
            'data': {
              'surah': 1,
              'complete': true,
              'ayahs': [
                [1, 0, 4000],
                [2, 4000, 9000],
                [3, 9000, 15000],
              ],
            },
          }),
          200,
        );
      }
      return http.Response(
        jsonEncode({
          'data': {
            'surah': 1,
            'duration_ms': 20000,
            'files': {
              'original': {'url': 'https://evil.example/001.mp3'},
            },
          },
        }),
        200,
      );
    });
    final api = VerseTimingApi(
      client,
      QuranApi(client, 'https://example.test', 'k'),
    );
    expect(await api.publisherChapter('x-reciter', 1, 3), isNull);
  });

  test(
    'a service that times out gives no highlight rather than a hang',
    () async {
      final client = MockClient((request) async => http.Response('down', 503));
      final api = VerseTimingApi(
        client,
        QuranApi(client, 'https://example.test', 'k'),
      );
      expect(await api.publisherChapter('x-reciter', 1, 3), isNull);
    },
  );
}
