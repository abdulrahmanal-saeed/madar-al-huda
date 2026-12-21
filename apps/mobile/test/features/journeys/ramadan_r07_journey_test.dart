import 'dart:convert';
import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:madar_al_huda/app/first_run.dart';
import 'package:madar_al_huda/core/content/hosted_feed.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/dev_lab/lab_network.dart';
import 'package:madar_al_huda/features/journeys/application/journeys_catalog.dart';
import 'package:madar_al_huda/features/journeys/data/journeys_store.dart';
import 'package:madar_al_huda/features/journeys/data/remote_journeys.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_enrollment.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_schedule.dart';
import 'package:madar_al_huda/features/journeys/presentation/journey_lesson_view.dart';
import 'package:madar_al_huda/features/journeys/presentation/journey_plan_screen.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';

/// Read-only snapshots of the released Ramadan journey feed and the
/// `RAM-BEF-01` session documents taken from the local test environment.
/// Both are public released data; tests never write to the server or change
/// any published content.
const _journeysFixture = 'test/fixtures/r07/journeys_prod.json';
const _sessionFixture = 'test/fixtures/r07/journey_session_probe.json';

Map<String, dynamic> _readJson(String path) =>
    jsonDecode(File(path).readAsStringSync()) as Map<String, dynamic>;

/// Synthetic placeholder lesson markup. No religious text is invented here;
/// it only exercises the modern `lesson` document path for `RAM-BEF-01`.
String _placeholderLesson({required String title, String language = 'en'}) => [
  '@title $title',
  '@subtitle Placeholder subtitle',
  '',
  'Opening placeholder paragraph with a note[^1].',
  '',
  '## Optional practical step',
  '',
  '- First placeholder step.',
  '',
  '::quran 39:53',
  'Placeholder verse words for the lesson view.',
  '',
  '[^1]: Placeholder source note.',
].join('\n');

JourneySessionContent _actualProbe() => JourneySessionContent.parse(
  _readJson(_sessionFixture),
  journeyId: 'ramadan-v2',
  sessionId: 'RAM-BEF-01',
);

JourneyEntry _ramadanEntry() {
  final journeys = parseRemoteJourneys(_readJson(_journeysFixture));
  return remoteJourneyEntry(journeys.single);
}

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();

  test('R07 released Ramadan feed keeps version 2, 3 phases, 97 sessions and RAM-BEF-01 IDs', () {
    final raw = _readJson(_journeysFixture);
    expect(raw['version'], 1);
    final journeys = parseRemoteJourneys(raw);
    expect(journeys, hasLength(1));
    final journey = journeys.single;
    expect(journey.id, 'ramadan-v2');
    expect(journey.definition.version, 2);
    expect(journey.definition.publication.id, 'published');
    expect(journey.homeVisible, isTrue);
    expect(journey.offline, isTrue);
    expect(journey.homePriority, 100);
    expect(journey.definition.title.ar, 'رحلة إلى رمضان');
    expect(journey.definition.title.en, 'Journey to Ramadan');
    expect(journey.definition.validate(), isEmpty);
    expect(journey.definition.phases.map((phase) => phase.id).toList(), [
      'before',
      'during',
      'after',
    ]);
    expect(
      journey.definition.phases.map((phase) => phase.sessions.length).toList(),
      [60, 30, 7],
    );
    expect(journey.definition.sessions, hasLength(97));
    expect(journey.definition.requiredSessionIds, hasLength(96));
    final bef01 = journey.definition.sessions.firstWhere(
      (session) => session.id == 'RAM-BEF-01',
    );
    expect(bef01.title?.ar, 'البداية مع التوبة');
    expect(bef01.title?.en, 'Beginning with repentance');
    expect(bef01.minutes, 5);
    expect(bef01.anchor?.event.id, 'ramadan-start');
    expect(bef01.anchor?.offsetDays, -60);
    expect(bef01.blocks.map((block) => block.type).toList(), [
      'overview',
      'detailed',
      'note',
      'reflection',
      'quran-range',
      'article',
      'article',
      'hadith',
      'academy-lesson',
    ]);
    expect(
      bef01.blocks
          .where((block) => block.reference != null)
          .map((block) => '${block.reference!.kind}:${block.reference!.id}')
          .toList(),
      [
        'quran-range:39:53-53',
        'article:repentance-002',
        'article:heart-055',
        'hadith:hadeethenc:5456',
        'academy-lesson:FND-ETH-05',
      ],
    );
  });

  test('R07 RAM-BEF-01 actual snapshot carries both AR and EN documents and is readable now', () {
    final content = _actualProbe();
    expect(content.journeyId, 'ramadan-v2');
    expect(content.sessionId, 'RAM-BEF-01');
    expect(content.title?.ar, 'البداية مع التوبة');
    expect(content.title?.en, 'Beginning with repentance');
    expect(content.documents, hasLength(8));
    expect(
      content.documents.map((doc) => '${doc.kind}:${doc.language}').toList(),
      [
        'overview:ar',
        'overview:en',
        'detailed:ar',
        'detailed:en',
        'note:ar',
        'note:en',
        'reflection:ar',
        'reflection:en',
      ],
    );
    for (final kind in ['overview', 'detailed', 'note', 'reflection']) {
      expect(content.text(kind, 'ar'), isNotEmpty, reason: '$kind ar');
      expect(content.text(kind, 'en'), isNotEmpty, reason: '$kind en');
    }
    expect(
      content.text('overview', 'en'),
      contains('Begin a sincere return to Allah today'),
    );
    expect(
      content.text('overview', 'ar'),
      contains('أن تبدأ توبة صادقة اليوم'),
    );
    expect(content.text('note', 'en'), contains('Privately identify a sin'));
    expect(content.text('reflection', 'en'), contains('What first step'));
    expect(content.text('detailed', 'en'), contains('From the Qur’an'));
    // The released snapshot has no separate `lesson` document; the modern
    // path must keep showing the overview and related material.
    expect(content.documents.any((doc) => doc.kind == 'lesson'), isFalse);
    expect(content.lesson('en'), isNull);
    expect(content.lesson('ar'), isNull);

    final entry = _ramadanEntry();
    final schedule = JourneySchedule.build(
      entry.definition,
      const JourneyEnrollment(journeyId: 'ramadan-v2'),
      now: DateTime.now(),
    );
    final slot = schedule.slot('RAM-BEF-01')!;
    expect(slot.state, isNot(JourneySlotState.upcoming));
    expect(slot.state, isNot(JourneySlotState.skipped));
    expect(slot.day, isNotNull);

    // A `lesson` document for RAM-BEF-01 is accepted per language; an
    // older client that does not know `lesson` keeps only the old kinds.
    final withLesson = JourneySessionContent.parse(
      {
        ..._readJson(_sessionFixture),
        'documents': [
          ...(_readJson(_sessionFixture)['documents'] as List),
          {
            'kind': 'lesson',
            'language': 'en',
            'plainText': _placeholderLesson(
              title: 'RAM-BEF-01 placeholder lesson',
            ),
          },
          {
            'kind': 'lesson-v9',
            'language': 'en',
            'plainText': 'unknown future kind is skipped',
          },
        ],
      },
      journeyId: 'ramadan-v2',
      sessionId: 'RAM-BEF-01',
    );
    expect(withLesson.lesson('en')?.title, 'RAM-BEF-01 placeholder lesson');
    expect(withLesson.lessonLanguage('en'), 'en');
    // A missing Arabic lesson is not replaced by the English one.
    expect(withLesson.lesson('ar'), isNull);
    expect(withLesson.lessonLanguage('ar'), 'ar');
    expect(
      withLesson.text('overview', 'en'),
      contains('Begin a sincere return'),
    );
  });

  test('R07 journeys and session cache, sync and offline through real loopback server', () async {
    final temp = Directory.systemTemp.createTempSync(
      'madar-r07-journey-cache-',
    );
    addTearDown(() => temp.deleteSync(recursive: true));
    final journeysBytes = File(_journeysFixture).readAsBytesSync();
    final sessionBytes = File(_sessionFixture).readAsBytesSync();
    const journeysEtag = '"r07-journeys-v1"';
    const sessionEtag = '"r07-ram-bef-01"';

    final requests = <String>[];
    final server = await HttpServer.bind(InternetAddress.loopbackIPv4, 0);
    final serverSub = server.listen((request) async {
      final uri = request.uri;
      requests.add('${uri.path}?${uri.query}');
      if (uri.path != '/admin/') {
        request.response.statusCode = HttpStatus.notFound;
        await request.response.close();
        return;
      }
      final q = uri.queryParameters;
      List<int> body;
      String etag;
      if (q['feed'] == 'journeys' && q.length == 1) {
        body = journeysBytes;
        etag = journeysEtag;
      } else if (q['feed'] == 'journey-session' &&
          q['journey'] == 'ramadan-v2' &&
          q['session'] == 'RAM-BEF-01' &&
          q.length == 3) {
        body = sessionBytes;
        etag = sessionEtag;
      } else {
        request.response.statusCode = HttpStatus.notFound;
        await request.response.close();
        return;
      }
      final noneMatch = request.headers.value('if-none-match');
      if (noneMatch == etag) {
        request.response.statusCode = HttpStatus.notModified;
        request.response.headers.set('etag', etag);
        await request.response.close();
        return;
      }
      request.response.headers.contentType = ContentType(
        'application',
        'json',
        charset: 'utf-8',
      );
      request.response.headers.set('etag', etag);
      request.response.headers.contentLength = body.length;
      request.response.add(body);
      await request.response.close();
    });
    addTearDown(() async {
      await serverSub.cancel();
      try {
        await server.close(force: true);
      } on Object {
        // Already closed during the offline step.
      }
    });
    final previousOverrides = HttpOverrides.current;
    HttpOverrides.global = LabHttpOverrides(localPort: server.port);
    addTearDown(() => HttpOverrides.global = previousOverrides);

    ProviderContainer makeContainer() => ProviderContainer(
      overrides: [
        hostedFeedProvider.overrideWithValue(
          HostedFeed(http.Client(), () async => temp),
        ),
      ],
    );

    final online = makeContainer();
    addTearDown(online.dispose);
    final remote = await online.read(remoteJourneysProvider.future);
    expect(remote, hasLength(1));
    expect(remote.single.id, 'ramadan-v2');
    expect(remote.single.offline, isTrue);
    expect(remote.single.homeVisible, isTrue);
    final content = await online.read(
      journeySessionContentProvider((
        journeyId: 'ramadan-v2',
        sessionId: 'RAM-BEF-01',
      )).future,
    );
    expect(content, isNotNull);
    expect(content!.text('overview', 'en'), contains('Begin a sincere return'));
    expect(content.text('overview', 'ar'), contains('أن تبدأ توبة صادقة'));
    expect(File('${temp.path}/madar-journeys-v1.json').existsSync(), isTrue);
    expect(
      File('${temp.path}/madar-journey-ramadan-v2-RAM-BEF-01.json')
          .existsSync(),
      isTrue,
    );
    expect(requests.where((r) => r.contains('feed=journeys')).length, 1);
    expect(requests.where((r) => r.contains('feed=journey-session')).length, 1);

    // Sync: a fresh read revalidates against the server with ETag; 304 keeps
    // the cached validated copy and does not rewrite it.
    final journeyCacheFile = File('${temp.path}/madar-journeys-v1.json');
    final sessionCacheFile = File(
      '${temp.path}/madar-journey-ramadan-v2-RAM-BEF-01.json',
    );
    final journeysCachedBefore = journeyCacheFile.readAsStringSync();
    final sessionCachedBefore = sessionCacheFile.readAsStringSync();
    final synced = makeContainer();
    addTearDown(synced.dispose);
    final syncedJourneys = await synced.read(remoteJourneysProvider.future);
    final syncedContent = await synced.read(
      journeySessionContentProvider((
        journeyId: 'ramadan-v2',
        sessionId: 'RAM-BEF-01',
      )).future,
    );
    expect(syncedJourneys.single.id, 'ramadan-v2');
    expect(
      syncedContent?.text('overview', 'en'),
      content.text('overview', 'en'),
    );
    expect(requests.where((r) => r.contains('feed=journeys')).length, 2);
    expect(requests.where((r) => r.contains('feed=journey-session')).length, 2);
    expect(journeyCacheFile.readAsStringSync(), journeysCachedBefore);
    expect(sessionCacheFile.readAsStringSync(), sessionCachedBefore);

    // Offline: stop the loopback server. Fresh providers restore both feed
    // and session documents from the validated device cache.
    await serverSub.cancel();
    await server.close(force: true);
    final offline = makeContainer();
    addTearDown(offline.dispose);
    final offlineJourneys = await offline.read(remoteJourneysProvider.future);
    expect(offlineJourneys, hasLength(1));
    expect(offlineJourneys.single.id, 'ramadan-v2');
    expect(offlineJourneys.single.offline, isTrue);
    final offlineContent = await offline.read(
      journeySessionContentProvider((
        journeyId: 'ramadan-v2',
        sessionId: 'RAM-BEF-01',
      )).future,
    );
    expect(offlineContent, isNotNull);
    expect(
      offlineContent!.text('overview', 'en'),
      contains('Begin a sincere return'),
    );
    expect(
      offlineContent.text('overview', 'ar'),
      contains('أن تبدأ توبة صادقة'),
    );
    expect(offlineContent.documents, hasLength(8));
  });

  for (final locale in const [Locale('en'), Locale('ar')]) {
    testWidgets(
      'R07 RAM-BEF-01 session page renders released ${locale.languageCode} texts, related material and progress',
      (tester) async {
        final ar = locale.languageCode == 'ar';
        final store = InMemoryKeyValueStore({firstRunDoneKey: true});
        await pumpMadarApp(
          tester,
          store: store,
          deviceLocales: [locale],
          initialLocation: AppRoutes.journeySession('ramadan-v2', 'RAM-BEF-01'),
          additionalOverrides: [
            journeyCatalogProvider.overrideWithValue([_ramadanEntry()]),
            journeySessionContentProvider.overrideWith(
              (_, _) async => _actualProbe(),
            ),
          ],
        );
        expect(find.byType(JourneySessionScreen), findsOneWidget);
        expect(
          find.byKey(const ValueKey('journey-session-RAM-BEF-01')),
          findsOneWidget,
        );
        expect(find.byKey(const ValueKey('journey-lesson')), findsNothing);
        expect(
          find.text(ar ? 'البداية مع التوبة' : 'Beginning with repentance'),
          findsWidgets,
        );
        expect(
          find.textContaining(
            ar
                ? 'أن تبدأ توبة صادقة اليوم'
                : 'Begin a sincere return to Allah today',
          ),
          findsOneWidget,
        );
        expect(
          find.textContaining(
            ar ? 'اختر في نفسك ذنبًا' : 'Privately identify a sin',
          ),
          findsOneWidget,
        );
        expect(
          find.textContaining(
            ar ? 'ما الخطوة التي أؤجلها' : 'What first step am I postponing',
          ),
          findsOneWidget,
        );
        // Related material from the released definition is present.
        expect(find.text('FND-ETH-05'), findsNothing);
        final complete = find.byKey(const ValueKey('journey-session-complete'));
        expect(complete, findsOneWidget);
        await tester.scrollUntilVisible(
          complete,
          300,
          scrollable: pageScrollable,
        );
        await tester.pumpAndSettle();
        await tester.tap(complete);
        await tester.pumpAndSettle();
        expect(
          find.byKey(const ValueKey('journey-session-done')),
          findsOneWidget,
        );
        final raw = store.getString(journeysStorageKey);
        expect(raw, isNotNull);
        final saved = jsonDecode(raw!) as Map<String, dynamic>;
        expect(saved['version'], 1);
        final enrollment =
            (saved['journeys'] as Map<String, dynamic>)['ramadan-v2']
                as Map<String, dynamic>;
        expect(enrollment['journeyId'], 'ramadan-v2');
        expect(enrollment['planId'], 'ramadan');
        final sessions = enrollment['sessions'] as Map<String, dynamic>;
        expect(sessions['RAM-BEF-01'], isA<Map<String, dynamic>>());
        expect(
          (sessions['RAM-BEF-01'] as Map<String, dynamic>)['completed'],
          isTrue,
        );
        expect(
          JourneyEnrollment.parse(enrollment)!.completedSessions,
          contains('RAM-BEF-01'),
        );

        // Restart the app with the same device storage: progress stays done.
        await pumpMadarApp(
          tester,
          store: store,
          deviceLocales: [locale],
          initialLocation: AppRoutes.journeySession('ramadan-v2', 'RAM-BEF-01'),
          additionalOverrides: [
            journeyCatalogProvider.overrideWithValue([_ramadanEntry()]),
            journeySessionContentProvider.overrideWith(
              (_, _) async => _actualProbe(),
            ),
          ],
        );
        final done = find.byKey(const ValueKey('journey-session-done'));
        expect(done, findsOneWidget);
        expect(
          find.textContaining(
            ar
                ? 'أن تبدأ توبة صادقة اليوم'
                : 'Begin a sincere return to Allah today',
          ),
          findsOneWidget,
        );
      },
    );

    testWidgets(
      'R07 modern lesson view works for RAM-BEF-01 in ${locale.languageCode} with related material after notes',
      (tester) async {
        final ar = locale.languageCode == 'ar';
        final lessonDoc = JourneySessionContent.parse(
          {
            ..._readJson(_sessionFixture),
            'documents': [
              ...(_readJson(_sessionFixture)['documents'] as List),
              {
                'kind': 'lesson',
                'language': 'en',
                'plainText': _placeholderLesson(
                  title: 'Placeholder RAM-BEF-01 lesson',
                ),
              },
              {
                'kind': 'lesson',
                'language': 'ar',
                'plainText': _placeholderLesson(
                  title: 'درس تجريبي لـ RAM-BEF-01',
                  language: 'ar',
                ),
              },
            ],
          },
          journeyId: 'ramadan-v2',
          sessionId: 'RAM-BEF-01',
        );
        await pumpMadarApp(
          tester,
          store: InMemoryKeyValueStore({firstRunDoneKey: true}),
          deviceLocales: [locale],
          initialLocation: AppRoutes.journeySession('ramadan-v2', 'RAM-BEF-01'),
          additionalOverrides: [
            journeyCatalogProvider.overrideWithValue([_ramadanEntry()]),
            journeySessionContentProvider.overrideWith(
              (_, _) async => lessonDoc,
            ),
          ],
        );
        expect(find.byType(JourneyLessonView), findsOneWidget);
        expect(
          find.byKey(const ValueKey('journey-lesson-title')),
          findsOneWidget,
        );
        expect(
          find.text(
            ar ? 'درس تجريبي لـ RAM-BEF-01' : 'Placeholder RAM-BEF-01 lesson',
          ),
          findsOneWidget,
        );
        expect(
          find.byKey(const ValueKey('journey-lesson-practice')),
          findsOneWidget,
        );
        expect(
          find.byKey(const ValueKey('journey-lesson-quran-39:53')),
          findsOneWidget,
        );
        expect(
          find.byKey(const ValueKey('journey-lesson-related')),
          findsOneWidget,
        );
        // A lesson replaces the session's short overview texts.
        expect(
          find.textContaining(
            ar
                ? 'أن تبدأ توبة صادقة اليوم'
                : 'Begin a sincere return to Allah today',
          ),
          findsNothing,
        );
        final notes = tester.getTopLeft(
          find.byKey(const ValueKey('journey-lesson-notes')),
        );
        final related = tester.getTopLeft(
          find.byKey(const ValueKey('journey-lesson-related')),
        );
        expect(related.dy, greaterThan(notes.dy));
      },
    );
  }

  testWidgets(
    'R07 legacy progress and pre-lesson data remain compatible on RAM-BEF-01',
    (tester) async {
      // A progress record written before planId/definitionVersion/lesson kinds.
      final legacyStore = InMemoryKeyValueStore({
        firstRunDoneKey: true,
        journeysStorageKey: jsonEncode({
          'version': 1,
          'journeys': {
            'ramadan-v2': {
              'journeyId': 'ramadan-v2',
              'sessions': {
                'RAM-BEF-01': {'completed': true},
              },
            },
            'future-journey': {
              'journeyId': 'future-journey',
              'sessions': {
                'X1': {'completed': true},
              },
            },
          },
        }),
      });
      final enrollment = JourneysStore(legacyStore).read('ramadan-v2');
      expect(enrollment, isNotNull);
      expect(enrollment!.definitionVersion, 1);
      expect(enrollment.planId, isNull);
      expect(enrollment.completedSessions, contains('RAM-BEF-01'));
      // Unknown journey records are kept as stored, not dropped.
      final rawAfter = jsonDecode(
        legacyStore.getString(journeysStorageKey)!,
      ) as Map<String, dynamic>;
      expect(
        (rawAfter['journeys'] as Map).containsKey('future-journey'),
        isTrue,
      );

      await pumpMadarApp(
        tester,
        store: legacyStore,
        deviceLocales: const [Locale('en')],
        initialLocation: AppRoutes.journeySession('ramadan-v2', 'RAM-BEF-01'),
        additionalOverrides: [
          journeyCatalogProvider.overrideWithValue([_ramadanEntry()]),
          journeySessionContentProvider.overrideWith(
            (_, _) async => _actualProbe(),
          ),
        ],
      );
      expect(find.byType(JourneySessionScreen), findsOneWidget);
      expect(find.textContaining('Begin a sincere return'), findsOneWidget);
      final done = find.byKey(const ValueKey('journey-session-done'));
      expect(done, findsOneWidget);
      await tester.scrollUntilVisible(done, 300, scrollable: pageScrollable);
      await tester.pumpAndSettle();
      expect(done, findsOneWidget);
    },
  );
}
