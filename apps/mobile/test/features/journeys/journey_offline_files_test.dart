import 'dart:convert';
import 'dart:io';

import 'package:crypto/crypto.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/features/journeys/data/journey_offline_files.dart';
import 'package:madar_al_huda/features/journeys/data/journey_offline_files_io.dart';

/// A synthetic offline session: no real religious text.
JourneyOfflineSession session(
  String journey,
  String id, {
  List<JourneyOfflineMedia> media = const [],
  String visibility = 'published',
}) => JourneyOfflineSession(
  journeyId: journey,
  sessionId: id,
  json: jsonEncode({
    'journeyId': journey,
    'sessionId': id,
    'visibility': visibility,
    'editorial': 'approved',
    'rights': 'cleared',
    'offlineLicensed': true,
    'body': 'Synthetic fixture $id',
  }),
  media: media,
);

JourneyOfflineMedia audio(List<int> bytes) => JourneyOfflineMedia(
  url: Uri.parse('https://media.example.test/${bytes.length}.mp3'),
  bytes: bytes.length,
  digest: sha256.convert(bytes).toString(),
  video: false,
);

void main() {
  late Directory directory;
  late DateTime now;
  late int requests;
  late Map<String, List<int>> served;

  JourneyDeviceStorage storage() => JourneyDeviceStorage(
    () async => directory,
    MockClient((request) async {
      requests++;
      final body = served[request.url.path];
      if (body == null) return http.Response('missing', 404);
      return http.Response.bytes(
        body,
        200,
        headers: {'content-type': 'audio/mpeg'},
      );
    }),
    now: () => now,
  );

  setUp(() async {
    directory = await Directory.systemTemp.createTemp('journeys-offline-');
    now = DateTime.now();
    requests = 0;
    served = {};
  });
  tearDown(() => directory.delete(recursive: true));

  test('drafts and private sessions never reach the device', () async {
    final files = storage();
    final draft = session('sample-journey', 's1', visibility: 'private');
    expect(offlineLicensed(draft), isFalse);
    expect(() => files.saveSession(draft), throwsFormatException);
    final plan = await JourneyOfflinePlan.prepare(files, [draft]);
    expect(plan.isEmpty, isTrue);
    expect(plan.refused, 1);
    expect(await files.readSession('sample-journey', 's1'), isNull);
  });

  test('a session mismatching its journey is refused', () {
    final wrong = JourneyOfflineSession(
      journeyId: 'sample-journey',
      sessionId: 's1',
      json: jsonEncode({
        'journeyId': 'other-journey',
        'sessionId': 's1',
        'visibility': 'published',
        'editorial': 'approved',
        'rights': 'cleared',
        'offlineLicensed': true,
      }),
    );
    expect(offlineLicensed(wrong), isFalse);
  });

  test('the plan shows the size first and counts shared media once', () async {
    final files = storage();
    final bytes = utf8.encode('Shared audio fixture');
    final media = audio(bytes);
    served[media.url.path] = bytes;
    final first = session('sample-journey', 's1', media: [media]);
    final second = session('sample-journey', 's2', media: [media]);
    final plan = await JourneyOfflinePlan.prepare(files, [first, second]);
    expect(plan.media, hasLength(1));
    expect(plan.bytes, first.bytes + second.bytes + bytes.length);
    expect(requests, 0, reason: 'nothing is downloaded before the yes');
    expect(await plan.save(files), 0);
    expect(requests, 1);

    // Another journey using the same file downloads nothing new.
    final other = session('second-journey', 'a1', media: [media]);
    final again = await JourneyOfflinePlan.prepare(files, [other]);
    expect(again.media, isEmpty);
    expect(again.reusedBytes, bytes.length);
    expect(await again.save(files), 0);
    expect(requests, 1);

    final usage = await files.usage();
    expect(
      usage.journeys.keys,
      unorderedEquals(['sample-journey', 'second-journey']),
    );
    expect(usage.journeys['sample-journey']!.sessions, 2);
    expect(usage.sharedBytes, bytes.length);
    expect(
      usage.totalBytes,
      first.bytes + second.bytes + other.bytes + bytes.length,
    );
  });

  test('removing a journey keeps media another journey uses', () async {
    final files = storage();
    final shared = utf8.encode('Shared fixture');
    final own = utf8.encode('Own fixture bytes');
    served[audio(shared).url.path] = shared;
    served[audio(own).url.path] = own;
    final plan = await JourneyOfflinePlan.prepare(files, [
      session('sample-journey', 's1', media: [audio(shared), audio(own)]),
      session('second-journey', 'a1', media: [audio(shared)]),
    ]);
    expect(await plan.save(files), 0);

    await files.removeJourney('sample-journey');
    expect(await files.readSession('sample-journey', 's1'), isNull);
    expect(await files.mediaFile(audio(own)), isNull);
    expect(await files.mediaFile(audio(shared)), isNotNull);
    final usage = await files.usage();
    expect(usage.journeys.keys, ['second-journey']);
    expect(usage.sharedBytes, 0);
  });

  test(
    'media the Tafsir Journey already saved is reused, not downloaded',
    () async {
      final files = storage();
      final bytes = utf8.encode('Tafsir journey fixture');
      final media = audio(bytes);
      final legacy = File(
        '${directory.path}/tafsir-journey-v1/media/${media.fileName}',
      );
      await legacy.parent.create(recursive: true);
      await legacy.writeAsBytes(bytes);
      await File('${directory.path}/tafsir-journey-v1/QTJ-001.json')
          .writeAsString('{}');

      final plan = await JourneyOfflinePlan.prepare(files, [
        session('second-journey', 'a1', media: [media]),
      ]);
      expect(plan.media, isEmpty);
      expect(plan.reusedBytes, bytes.length);
      expect(await plan.save(files), 0);
      expect(requests, 0);

      var usage = await files.usage();
      expect(usage.journeys['quran-tafsir']!.sessions, 1);
      expect(usage.sharedBytes, bytes.length);

      // Removing the Tafsir files keeps the media the other journey uses.
      await files.removeJourney('quran-tafsir');
      expect(await legacy.exists(), isFalse);
      expect(await files.mediaFile(media), isNotNull);
      usage = await files.usage();
      expect(usage.journeys.keys, ['second-journey']);
    },
  );

  test('saved text expires after the offline window', () async {
    final files = storage();
    final saved = session('sample-journey', 's1');
    await files.saveSession(saved);
    expect(await files.readSession('sample-journey', 's1'), saved.json);
    now = now.add(const Duration(days: 8));
    expect(await files.readSession('sample-journey', 's1'), isNull);
  });

  test('media with the wrong checksum is refused', () async {
    final files = storage();
    final media = audio(utf8.encode('Expected fixture'));
    served[media.url.path] = utf8.encode('Altered fixture!');
    await expectLater(files.saveMedia(media), throwsFormatException);
    expect(await files.mediaFile(media), isNull);
  });
}
