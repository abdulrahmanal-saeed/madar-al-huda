import 'dart:convert';
import 'dart:io';

import 'package:crypto/crypto.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/content/hosted_feed.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/dev_lab/lab_network.dart';
import 'package:madar_al_huda/features/journeys/data/journeys_store.dart';
import 'package:madar_al_huda/features/journeys/data/remote_journeys.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_enrollment.dart';
import 'package:madar_al_huda/features/tafsir_journey/data/journey_offline_io.dart';
import 'package:madar_al_huda/features/tafsir_journey/domain/journey_progress.dart';

/// M4-03: what a device does when the released snapshot of a journey changes.
///
/// The "old snapshot" is the released Ramadan feed and its `RAM-BEF-01`
/// session as the local test environment holds them (public released data,
/// read only). The "new snapshot" is built here from the old one by adding
/// AR/EN `lesson` documents made of placeholder markup: no religious text is
/// invented, it only exercises the format the editor produces. The real fresh
/// snapshot from the lab is not available in this workspace; that is stated
/// in the delivery, and this test does not pretend to replace it.
const _feedFixture = 'test/fixtures/r07/journeys_prod.json';
const _sessionFixture = 'test/fixtures/r07/journey_session_probe.json';

Map<String, dynamic> _json(String path) =>
    jsonDecode(File(path).readAsStringSync()) as Map<String, dynamic>;

String _lesson(String title) => [
  '@title $title',
  '@subtitle Placeholder subtitle',
  '',
  'Opening placeholder paragraph with a note[^1].',
  '',
  '::quran 39:53',
  'Placeholder verse words.',
  '',
  '[^1]: Placeholder source note.',
].join('\n');

Map<String, dynamic> _newSession() {
  final session = _json(_sessionFixture);
  final documents = [...(session['documents'] as List)];
  documents
    ..add({
      'kind': 'lesson',
      'language': 'ar',
      'title': 'Placeholder AR',
      'plainText': _lesson('Placeholder AR'),
    })
    ..add({
      'kind': 'lesson',
      'language': 'en',
      'title': 'Placeholder EN',
      'plainText': _lesson('Placeholder EN'),
    });
  return {...session, 'documents': documents};
}

Map<String, dynamic> _newFeed({bool swapFirstTwo = false}) {
  final feed = _json(_feedFixture);
  final journey = ((feed['journeys'] as List).single as Map<String, dynamic>);
  journey['release'] = 3;
  if (swapFirstTwo) {
    final phases = (journey['definition'] as Map)['phases'] as List;
    final sessions = ((phases.first as Map)['sessions'] as List);
    final first = sessions[0];
    sessions[0] = sessions[1];
    sessions[1] = first;
  }
  return feed;
}

class _Snapshot {
  _Snapshot(Object feed, Object session)
    : feed = utf8.encode(jsonEncode(feed)),
      session = utf8.encode(jsonEncode(session));
  final List<int> feed;
  final List<int> session;
  String get feedEtag =>
      '"${sha256.convert(feed).toString().substring(0, 16)}"';
  String get sessionEtag =>
      '"${sha256.convert(session).toString().substring(0, 16)}"';
}

class _Server {
  _Server(this.snapshot);

  late HttpServer http_;
  _Snapshot snapshot;
  final requests = <({String kind, String? ifNoneMatch, int status})>[];

  Future<void> start() async {
    http_ = await HttpServer.bind(InternetAddress.loopbackIPv4, 0);
    http_.listen((request) async {
      final q = request.uri.queryParameters;
      List<int>? body;
      String? etag;
      var kind = 'other';
      if (request.uri.path == '/admin/' && q['feed'] == 'journeys') {
        body = snapshot.feed;
        etag = snapshot.feedEtag;
        kind = 'feed';
      } else if (request.uri.path == '/admin/' &&
          q['feed'] == 'journey-session' &&
          q['journey'] == 'ramadan-v2' &&
          q['session'] == 'RAM-BEF-01') {
        body = snapshot.session;
        etag = snapshot.sessionEtag;
        kind = 'session';
      }
      final given = request.headers.value('if-none-match');
      if (body == null) {
        requests.add((kind: kind, ifNoneMatch: given, status: 404));
        request.response.statusCode = HttpStatus.notFound;
        await request.response.close();
        return;
      }
      if (given == etag) {
        requests.add((kind: kind, ifNoneMatch: given, status: 304));
        request.response.statusCode = HttpStatus.notModified;
        request.response.headers.set('etag', etag!);
        await request.response.close();
        return;
      }
      requests.add((kind: kind, ifNoneMatch: given, status: 200));
      request.response.headers.contentType = ContentType(
        'application',
        'json',
        charset: 'utf-8',
      );
      request.response.headers.set('etag', etag!);
      request.response.headers.contentLength = body.length;
      request.response.add(body);
      await request.response.close();
    });
  }

  int get port => http_.port;
  Future<void> stop() => http_.close(force: true);
  List<int> statuses(String kind) => [
    for (final r in requests)
      if (r.kind == kind) r.status,
  ];
}

const _sessionKey = (journeyId: 'ramadan-v2', sessionId: 'RAM-BEF-01');

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  late Directory temp;
  late _Server server;
  late HttpOverrides? previous;

  setUp(() async {
    temp = Directory.systemTemp.createTempSync('madar-m4-03-snapshot-');
    server = _Server(_Snapshot(_json(_feedFixture), _json(_sessionFixture)));
    await server.start();
    previous = HttpOverrides.current;
    HttpOverrides.global = LabHttpOverrides(localPort: server.port);
  });

  tearDown(() async {
    HttpOverrides.global = previous;
    try {
      await server.stop();
    } on Object {
      // Already stopped by the offline step.
    }
    temp.deleteSync(recursive: true);
  });

  ProviderContainer open({KeyValueStore? store}) {
    final container = ProviderContainer(
      overrides: [
        hostedFeedProvider.overrideWithValue(
          HostedFeed(http.Client(), () async => temp),
        ),
      ],
    );
    addTearDown(container.dispose);
    return container;
  }

  Future<JourneySessionContent?> readSession(ProviderContainer c) =>
      c.read(journeySessionContentProvider(_sessionKey).future);

  File cache(String name) => File('${temp.path}/$name.json');

  String ids(JourneySessionContent c) =>
      c.documents.map((d) => '${d.kind}:${d.language}').join(',');

  test('old snapshot → new snapshot: ETag changes, the cache is replaced, then 304, offline and reopen', () async {
    // Old snapshot, first start.
    final first = open();
    final oldFeed = await first.read(remoteJourneysProvider.future);
    final oldContent = (await readSession(first))!;
    expect(oldFeed.single.id, 'ramadan-v2');
    expect(oldFeed.single.definition.sessions, hasLength(97));
    expect(oldContent.sessionId, 'RAM-BEF-01');
    expect(oldContent.documents, hasLength(8));
    expect(oldContent.documents.any((d) => d.kind == 'lesson'), isFalse);
    expect(oldContent.lesson('en'), isNull);
    final oldCachedFeed = cache('madar-journeys-v1').readAsStringSync();
    final oldCachedSession = cache('madar-journey-ramadan-v2-RAM-BEF-01')
        .readAsStringSync();

    // The server publishes the new snapshot: both ETags change.
    final oldSnapshot = server.snapshot;
    server.snapshot = _Snapshot(_newFeed(), _newSession());
    expect(server.snapshot.feedEtag, isNot(oldSnapshot.feedEtag));
    expect(server.snapshot.sessionEtag, isNot(oldSnapshot.sessionEtag));

    final second = open();
    final newFeed = await second.read(remoteJourneysProvider.future);
    final newContent = (await readSession(second))!;
    // The device asked with the old validators and was answered with 200.
    expect(server.requests.last.status, 200);
    expect(
      server.requests
          .where((r) => r.kind == 'feed')
          .map((r) => r.ifNoneMatch)
          .toList(),
      [null, oldSnapshot.feedEtag],
    );
    expect(
      server.requests
          .where((r) => r.kind == 'session')
          .map((r) => r.ifNoneMatch)
          .toList(),
      [null, oldSnapshot.sessionEtag],
    );
    expect(server.statuses('feed'), [200, 200]);
    expect(server.statuses('session'), [200, 200]);
    expect(newFeed.single.definition.sessions, hasLength(97));
    expect(newContent.documents, hasLength(10));
    expect(newContent.lessonLanguage('ar'), 'ar');
    expect(newContent.lessonLanguage('en'), 'en');
    expect(newContent.lesson('ar'), isNotNull);
    expect(newContent.lesson('en'), isNotNull);
    expect(
      cache('madar-journeys-v1').readAsStringSync(),
      isNot(oldCachedFeed),
      reason: 'the new feed replaced the cached one',
    );
    expect(
      cache('madar-journey-ramadan-v2-RAM-BEF-01').readAsStringSync(),
      isNot(oldCachedSession),
    );

    // By id: what a reader that does not know `lesson` sees is the same in
    // both snapshots; what a current reader sees only adds the lesson.
    String oldReader(JourneySessionContent c) => c.documents
        .where((d) => d.kind != 'lesson')
        .map((d) => '${d.kind}:${d.language}:${d.text}')
        .join('\n---\n');
    expect(oldReader(newContent), oldReader(oldContent));
    expect(ids(oldContent), isNot(contains('lesson')));
    expect(ids(newContent), endsWith('lesson:ar,lesson:en'));
    expect(
      newContent.text('overview', 'ar'),
      oldContent.text('overview', 'ar'),
    );
    expect(
      newContent.text('overview', 'en'),
      oldContent.text('overview', 'en'),
    );
    expect(
      newFeed.single.definition.sessions.map((s) => s.id).toList(),
      oldFeed.single.definition.sessions.map((s) => s.id).toList(),
      reason: 'the session ids and their order are the same',
    );

    // Same snapshot again: 304 and the cached files are not rewritten.
    final feedBefore = cache('madar-journeys-v1').readAsStringSync();
    final sessionBefore = cache('madar-journey-ramadan-v2-RAM-BEF-01')
        .readAsStringSync();
    final third = open();
    await third.read(remoteJourneysProvider.future);
    final same = (await readSession(third))!;
    expect(server.statuses('feed').last, 304);
    expect(server.statuses('session').last, 304);
    expect(same.documents, hasLength(10));
    expect(cache('madar-journeys-v1').readAsStringSync(), feedBefore);
    expect(
      cache('madar-journey-ramadan-v2-RAM-BEF-01').readAsStringSync(),
      sessionBefore,
    );

    // Offline, and reopened more than once: the new copy is what is kept.
    await server.stop();
    for (var i = 0; i < 2; i++) {
      final offline = open();
      final feed = await offline.read(remoteJourneysProvider.future);
      final content = (await readSession(offline))!;
      expect(feed.single.id, 'ramadan-v2');
      expect(content.documents, hasLength(10));
      expect(content.lesson('en'), isNotNull);
      expect(content.text('overview', 'ar'), oldContent.text('overview', 'ar'));
    }
  });

  test('a journey the owner stops disappears after sync, while the downloaded text and the learner’s progress stay', () async {
    final store = InMemoryKeyValueStore({});
    final journeys = JourneysStore(store);
    final enrollment = JourneyEnrollment(
      journeyId: 'ramadan-v2',
      started: DateTime.utc(2027, 1, 1),
      currentSession: 'RAM-BEF-01',
    );
    await journeys.write(enrollment);
    final saved = jsonEncode(enrollment.toJson());

    final first = open();
    expect((await first.read(remoteJourneysProvider.future)), hasLength(1));
    expect(await readSession(first), isNotNull);

    // The server no longer lists the journey (the owner switched it off).
    server.snapshot = _Snapshot({
      'version': 1,
      'journeys': <Object>[],
    }, _json(_sessionFixture));
    final synced = open();
    expect(await synced.read(remoteJourneysProvider.future), isEmpty);
    // Nothing bundled brings it back: after the sync the list is empty,
    // and the offline copy of the list is now the empty one too.
    await server.stop();
    final offline = open();
    expect(await offline.read(remoteJourneysProvider.future), isEmpty);

    // Not deleted: the learner's progress and the downloaded session text.
    expect(jsonEncode(journeys.read('ramadan-v2')!.toJson()), saved);
    expect(cache('madar-journey-ramadan-v2-RAM-BEF-01').existsSync(), isTrue);
    expect((await readSession(offline))!.documents, hasLength(8));

    // Switched on again: the same id comes back with the progress intact.
    server = _Server(_Snapshot(_newFeed(), _newSession()));
    await server.start();
    HttpOverrides.global = LabHttpOverrides(localPort: server.port);
    final back = open();
    final list = await back.read(remoteJourneysProvider.future);
    expect(list.single.id, 'ramadan-v2');
    expect(jsonEncode(journeys.read('ramadan-v2')!.toJson()), saved);
  });

  test('reordering sessions after a download keeps every downloaded session readable by its id', () async {
    final first = open();
    final before = (await first.read(remoteJourneysProvider.future)).single;
    final beforeIds = before.definition.sessions.map((s) => s.id).toList();
    final text = (await readSession(first))!.text('overview', 'ar');

    server.snapshot = _Snapshot(
      _newFeed(swapFirstTwo: true),
      _json(_sessionFixture),
    );
    final second = open();
    final after = (await second.read(remoteJourneysProvider.future)).single;
    final afterIds = after.definition.sessions.map((s) => s.id).toList();
    expect(afterIds, hasLength(97));
    expect(afterIds.toSet(), beforeIds.toSet(), reason: 'no id added or lost');
    expect(afterIds.take(2).toList(), [beforeIds[1], beforeIds[0]]);
    expect(after.definition.validate(), isEmpty);

    await server.stop();
    final offline = open();
    expect(
      (await readSession(offline))!.text('overview', 'ar'),
      text,
      reason: 'the downloaded session is found by id, wherever it now sits',
    );
  });

  test('an interrupted update of a tafsir unit keeps the old copy and the progress; a completed one replaces it; rollback restores it', () async {
    final directory = Directory.systemTemp.createTempSync('madar-m4-03-unit-');
    addTearDown(() => directory.deleteSync(recursive: true));
    final files = JourneyDeviceFiles(
      () async => directory,
      MockClient((request) => throw StateError('No network request expected')),
      now: () => DateTime.utc(2026, 12, 10),
    );
    String unit(String version) => jsonEncode({
      'id': 'QTJ-004',
      'visibility': 'published',
      'editorial': 'approved',
      'rights': 'cleared',
      'offlineLicensed': true,
      'version': version,
    });

    // A learner on a fixed plan who has missed days and is catching up.
    final day1 = DateTime(2026, 12, 1);
    var progress = const JourneyProgress(plan: JourneyPlan.thirty)
        .select(JourneyPlan.thirty, day1);
    for (final order in [1, 2, 3]) {
      progress = progress.completeUnit(order, day1);
    }
    progress = progress.recordReading(4, 12);
    final today = day1.add(const Duration(days: 6));
    expect(progress.pace(today).state, JourneyPaceState.behind);
    final encoded = progress.encode();

    await files.save(4, unit('v1'));
    expect(await files.read(4), unit('v1'));

    // The new text arrives while the learner is behind: it replaces v1 and
    // changes nothing in the progress (progress holds orders, not text).
    await files.save(4, unit('v2'));
    expect(await files.read(4), unit('v2'));
    expect(progress.encode(), encoded);
    expect(JourneyProgress.decode(encoded).completed, {1, 2, 3});
    expect(JourneyProgress.decode(encoded).readingOffsets, {4: 12});

    // An update that is interrupted (a body the app refuses to keep, as a
    // failed or partial download would leave) writes nothing and leaves no
    // half-written file behind.
    // A killed process leaves a half-written staging file next to the
    // real one; reading ignores it and the next save replaces it.
    final real = directory
        .listSync(recursive: true)
        .whereType<File>()
        .singleWhere((f) => f.readAsStringSync() == unit('v2'));
    File('${real.path}.part').writeAsStringSync('{"id":"QTJ-004","vers');
    expect(await files.read(4), unit('v2'));
    expect(
      () => files.save(
        4,
        jsonEncode({
          ...jsonDecode(unit('v3')) as Map,
          'visibility': 'private_staging',
        }),
      ),
      throwsFormatException,
    );
    expect(await files.read(4), unit('v2'));
    expect(
      directory
          .listSync(recursive: true)
          .whereType<File>()
          .where((f) => f.path.endsWith('.part'))
          .map((f) => f.path),
      isNotEmpty,
      reason:
          'the leftover of the killed write is still there until the next save',
    );
    await files.save(4, unit('v2'));
    expect(
      directory
          .listSync(recursive: true)
          .whereType<File>()
          .where((f) => f.path.endsWith('.part')),
      isEmpty,
    );

    // Rollback: the earlier text is saved again, progress still the same.
    await files.save(4, unit('v1'));
    expect(await files.read(4), unit('v1'));
    expect(progress.encode(), encoded);
  });
}
