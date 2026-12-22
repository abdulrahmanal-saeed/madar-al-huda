import 'dart:convert';
import 'dart:io';

import 'package:flutter_riverpod/misc.dart' show Override;
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/content/hosted_feed.dart';
import 'package:madar_al_huda/features/academy/data/academy_cache.dart';
import 'package:madar_al_huda/features/academy/data/academy_data.dart';
import 'package:madar_al_huda/features/academy/data/academy_exam_service.dart';
import 'package:madar_al_huda/features/academy/data/academy_made_data.dart';
import 'package:madar_al_huda/features/academy/data/academy_overview.dart';
import 'package:madar_al_huda/features/academy/data/academy_user_store.dart';
import 'package:madar_al_huda/features/academy/domain/academy_made.dart';
import 'package:madar_al_huda/features/academy/domain/academy_models.dart';
import 'package:madar_al_huda/features/academy/domain/academy_progress.dart';
import 'package:madar_al_huda/features/academy/domain/certificate_content.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_certificates.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_exam_screen.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_lesson_screen.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_media_panel.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_quiz_screen.dart';
import 'package:madar_al_huda/features/learning/data/learning_files.dart';
import 'package:material_ui/material_ui.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../helpers/pump_app.dart';

// What the real dashboard answered after a curriculum of 30 lessons and 5
// exams was written and published from its own pages
// (hosting/tests/m4_app_site.php). Synthetic content only.
final Map<String, Object?> captured = jsonDecode(
  File('test/fixtures/academy_made/server.json').readAsStringSync(),
) as Map<String, Object?>;
final ids = captured['ids']! as Map<String, Object?>;
final lessons = (ids['lessons']! as List).cast<String>();
final examIds = (ids['exams']! as Map).cast<String, String>();
final level = ids['level']! as String;
final subject = ids['subject']! as String;
Map<String, Object?> exam(String id) =>
    (captured['exams']! as Map)[id] as Map<String, Object?>;

/// The captured answers behind the endpoints the app asks.
class Server {
  Map<String, Object?> outline = captured['outline']! as Map<String, Object?>;
  bool online = true;
  bool pass = true;
  final asked = <String>[];

  http.Response _json(Object? body, [int status = 200, String? etag]) =>
      http.Response.bytes(
        utf8.encode(jsonEncode(body)),
        status,
        headers: {'content-type': 'application/json', 'etag': ?etag},
      );

  late final client = MockClient((r) async {
    if (!online) throw http.ClientException('offline');
    final q = r.url.queryParameters;
    asked.add('${q['feed']}${r.headers['If-None-Match'] == null ? '' : ' if'}');
    switch (q['feed']) {
      case 'academy-catalog':
        final tag = '"v${outline['version']}-${outline['schema']}"';
        if (r.headers['If-None-Match'] == tag) return http.Response('', 304);
        return _json(outline, 200, tag);
      case 'academy-catalog-lesson':
        final body = (captured['lessons']! as Map)[q['id']];
        return body == null
            ? _json({'code': 'LESSON_NOT_PUBLISHED'}, 404)
            : _json(body);
      case 'academy-catalog-exam':
        return _json(exam(q['exam']!)['attempt']);
      case 'academy-catalog-grade':
        final sent = jsonDecode(r.body) as Map;
        expect(sent.containsKey('examId'), isFalse);
        final id = examIds.values.firstWhere(
          (id) =>
              (exam(id)['attempt']! as Map)['attemptId'] == sent['attemptId'],
        );
        final result = exam(id)['result']! as Map;
        return _json(
          pass
              ? result
              : {...result, 'score': 0, 'percent': 0, 'passed': false},
        );
    }
    return http.Response('', 400);
  });

  late final exams = AcademyExamService(
    client,
    Uri.https('example.test', '/admin/'),
  );
}

void main() {
  late Directory folder;
  late AcademyUserStore store;
  late Server server;
  final outline = AcademyMadeOutline.parse(captured['outline']);
  final later = AcademyMadeOutline.parse(captured['later']);

  setUp(() async {
    folder = await Directory.systemTemp.createTemp('academy-made');
    sqfliteFfiInit();
    store = await AcademyUserStore.open(
      databaseFactoryFfiNoIsolate,
      '${folder.path}/a.db',
    );
    server = Server();
  });
  tearDown(() async {
    await store.close();
    await folder.delete(recursive: true);
  });

  HostedFeed feed() => HostedFeed(server.client, () async => folder);
  Future<AcademyMadeOutline> load() => feed().load(
    url: academyMadeFeedUrl('academy-catalog'),
    cacheName: 'madar-academy-made',
    decode: AcademyMadeOutline.parse,
    fallback: () async => AcademyMadeOutline.empty,
  );

  /// Does what the learner does at one step.
  Future<void> take(String id) async {
    final node = outline.nodes[id]!;
    if (node.kind == AcademyMadeKind.lesson) {
      final lesson = await loadAcademyMadeLesson(feed(), id);
      expect(lesson.body['blocks'], isNotEmpty);
      if (!node.quizCompletes) {
        await store.completeLesson(id, revision: outline.version);
        return;
      }
      await store.recordAttempt(
        AcademyAttempt(
          kind: 'lesson_quiz',
          assessmentId: id,
          assessmentRevision: outline.version,
          score: lesson.questions.length,
          total: lesson.questions.length,
          passMark: lesson.quizPass,
          passed: true,
          answers: const {},
          takenAt: DateTime.now(),
        ),
      );
      return;
    }
    final attempt = await server.exams.start(id);
    await store.startExam(id);
    final result = await server.exams.grade(
      attempt,
      (exam(id)['answers']! as Map).cast<String, String?>(),
    );
    await store.recordAttempt(
      AcademyAttempt(
        kind: 'exam',
        assessmentId: id,
        assessmentRevision: attempt.examRevision,
        score: result.score,
        total: result.total,
        passMark: result.passMark,
        passed: result.passed,
        answers: const {},
        takenAt: DateTime.now(),
      ),
    );
  }

  Future<List<String>> study() async {
    final taken = <String>[];
    for (;;) {
      final standing = await loadAcademyMadeStanding(store, outline);
      final next = standing.next;
      if (next == null) return taken;
      expect(taken, isNot(contains(next)));
      await take(next);
      taken.add(next);
    }
  }

  group('the whole curriculum', () {
    test('is studied in order to its two certificates', () async {
      final taken = await study();
      expect(taken, hasLength(35));
      expect(taken.where(lessons.contains), lessons);
      expect(taken.indexOf(examIds['middle']!), 5);
      expect(taken.last, examIds['level']);
      final standing = await loadAcademyMadeStanding(store, outline);
      expect(standing.isDone(level), isTrue);

      final shelf = await academyCertificates(store, outline, standing);
      expect(
        shelf.offers.map((o) => o.scope),
        unorderedEquals([level, subject]),
      );
      final offer = shelf.offers.firstWhere((o) => o.scope == level);
      expect(offer.kind, AcademyCertificateKind.made);
      expect(offer.examIds, hasLength(5));
      final record = await issueCertificate(
        store,
        offer,
        name: 'متعلّم',
        now: DateTime.utc(2026, 12, 1, 12),
        outline: outline,
      );
      final saved = (await store.certificates()).single;
      final paper = certificateContentFor(saved);
      expect(paper.titleAr, 'شهادة إتمام مستوى من الواجهة');
      expect(paper.titleEn, 'Completion of Level from the page');
      expect(paper.lineEn, 'Completed on ${paper.dateText}');
      expect(paper.scoreLines, hasLength(5));
      expect(paper.scoreLines.last.labelEn, 'Level exam');
      expect(paper.scoreLines.last.result, '3 / 3');
      expect(paper.learnerName, 'متعلّم');
      expect(certificateDisclaimerEn, contains('not an ijazah'));

      // The owner takes everything back: what was issued reads the same.
      final after = await academyCertificates(
        store,
        AcademyMadeOutline.empty,
        await loadAcademyMadeStanding(store, AcademyMadeOutline.empty),
      );
      expect(after.offers, isEmpty);
      final again = certificateContentFor(after.issued.single);
      expect(record.id, again.id);
      expect(again.titleAr, paper.titleAr);
      expect(again.scopeEn, paper.scopeEn);
    });

    test('a stricter later version takes nothing back', () async {
      await study();
      final standing = await loadAcademyMadeStanding(store, later);
      expect(later.nodes[examIds['middle']!]!.passMark, 3);
      expect(standing.next, isNull);
      expect(standing.isDone(level), isTrue);
      // Failing it now, by the new rule and with a higher score, neither.
      await store.recordAttempt(
        AcademyAttempt(
          kind: 'exam',
          assessmentId: examIds['middle']!,
          assessmentRevision: later.version,
          score: 9,
          total: 10,
          passMark: 10,
          passed: false,
          answers: const {},
          takenAt: DateTime.now(),
        ),
      );
      final best = (await store.bestAttempts('exam'))[examIds['middle']!]!;
      expect((best.passed, best.score, best.passMark), (true, 3, 2));
      expect(
        (await loadAcademyMadeStanding(
          store,
          later,
        )).isDone(examIds['middle']!),
        isTrue,
      );
    });

    test('what was finished stays finished without its records', () async {
      await study();
      final kept = (await store.achievements()).keys.where(
        (id) => id.startsWith(academyMadeKeptPrefix),
      );
      expect(kept, hasLength(1 + 1 + 3));
      final overview = await loadAcademyOverview(store, AcademyCatalog.empty);
      expect(
        overview.achievements.keys.where((id) => id.startsWith('made:')),
        isEmpty,
      );
    });
  });

  group('loading', () {
    test('first run offline is the built-in Academy', () async {
      server.online = false;
      expect((await load()).isEmpty, isTrue);
    });

    test('saved, checked by tag, and read offline', () async {
      expect((await load()).version, outline.version);
      await load();
      expect(server.asked, ['academy-catalog', 'academy-catalog if']);
      server.online = false;
      expect((await load()).nodes, hasLength(outline.nodes.length));
      expect(await AcademyCache(() async => folder).sizeBytes(), isPositive);
    });

    test('a newer shape or a damaged answer keeps the last good one', () async {
      await load();
      for (final change in <Map<String, Object?>>[
        {'schema': 2, 'version': 9},
        {'minReader': 2, 'version': 9},
        {'levels': null, 'version': 9},
      ]) {
        server.outline = {
          ...captured['outline']! as Map<String, Object?>,
          ...change,
        };
        expect((await load()).version, outline.version, reason: '$change');
      }
      // Still the last good one with no server at all: nothing was overwritten.
      server.online = false;
      expect((await load()).version, outline.version);
    });

    test(
      'a lesson opened once opens offline; an unknown one does not',
      () async {
        await loadAcademyMadeLesson(feed(), lessons.first);
        server.online = false;
        final lesson = await loadAcademyMadeLesson(feed(), lessons.first);
        expect(lesson.title.en, 'Lesson 1-1');
        expect(lesson.references, 'مرجع اصطناعي');
        await expectLater(
          loadAcademyMadeLesson(feed(), lessons[1]),
          throwsA(anything),
        );
      },
    );

    test('an attempt keeps its time and an expired one says so', () async {
      final attempt = await server.exams.start(examIds['unit1']!);
      final left = attempt.endsAt!.difference(DateTime.now());
      expect(left.inMinutes, inInclusiveRange(29, 30));
      final kept = AcademyExamAttempt.parse(
        jsonDecode(jsonEncode(attempt.raw)),
      )!;
      expect(kept.endsAt, attempt.endsAt);
      final late = AcademyExamService(
        MockClient(
          (_) async => http.Response(
            '{"code":"ATTEMPT_EXPIRED"}',
            409,
            headers: {'content-type': 'application/json'},
          ),
        ),
        Uri.https('example.test', '/admin/'),
      );
      await expectLater(
        late.grade(attempt, const {}),
        throwsA(
          isA<AcademyExamException>().having(
            (e) => e.failure,
            'failure',
            AcademyExamFailure.expired,
          ),
        ),
      );
    });
  });

  group('the learner store', () {
    test('an earlier database and an earlier backup keep everything', () async {
      final path = '${folder.path}/old.db';
      final old = await databaseFactoryFfiNoIsolate.openDatabase(
        path,
        options: OpenDatabaseOptions(
          version: 1,
          onCreate: (db, _) => academyUserMigrations.first(db),
        ),
      );
      await old.insert('academy_achievements', {
        'id': 'cleared:FND-AQD',
        'earned_at': '2026-01-01T00:00:00.000Z',
      });
      await old.close();
      final upgraded = await AcademyUserStore.open(
        databaseFactoryFfiNoIsolate,
        path,
      );
      expect((await upgraded.achievements()).keys, ['cleared:FND-AQD']);
      expect(await upgraded.examStarts('X-EX-00000001'), isEmpty);

      final backup = jsonDecode(await upgraded.exportJson()) as Map;
      (backup['tables'] as Map).remove('academy_exam_starts');
      backup['schema'] = 1;
      await store.restoreJson(jsonEncode(backup));
      expect((await store.achievements()).keys, ['cleared:FND-AQD']);
      await upgraded.close();
    });

    test('attempts are counted from the last pass', () async {
      final id = examIds['unit1']!;
      final t = DateTime.utc(2026, 5, 1, 10);
      for (var i = 0; i < 3; i++) {
        await store.startExam(id, now: t.add(Duration(minutes: i)));
      }
      expect(await store.examStarts(id), hasLength(3));
      await store.recordAttempt(
        AcademyAttempt(
          kind: 'exam',
          assessmentId: id,
          assessmentRevision: 1,
          score: 3,
          total: 3,
          passMark: 2,
          passed: true,
          answers: const {},
          takenAt: t.add(const Duration(minutes: 5)),
        ),
      );
      expect(await store.examStarts(id), isEmpty);
    });
  });

  group('screens', () {
    Future<void> settle(WidgetTester tester) async {
      for (var i = 0; i < 4; i++) {
        await tester.runAsync(
          () => Future<void>.delayed(const Duration(milliseconds: 30)),
        );
        await tester.pump(const Duration(milliseconds: 400));
      }
    }

    Future<void> open(
      WidgetTester tester,
      String location, {
      AcademyMadeOutline? made,
      AcademyCatalog catalog = AcademyCatalog.empty,
      List<Locale> locales = const [Locale('en', 'US')],
      Size size = phoneSize,
      List<Override> overrides = const [],
    }) async {
      final loaded = <String, AcademyMadeLesson>{
        for (final id in lessons.take(3))
          id: AcademyMadeLesson.parse((captured['lessons']! as Map)[id], id),
      };
      await pumpMadarApp(
        tester,
        initialLocation: location,
        deviceLocales: locales,
        size: size,
        managedLibrary: {
          'app': {
            'features': {'academy': true},
          },
        },
        academyCatalog: catalog,
        academyStore: store,
        academyMade: made ?? outline,
        additionalOverrides: [
          academyExamServiceProvider.overrideWithValue(server.exams),
          academyMadeLessonProvider.overrideWith((_, id) => loaded[id]!),
          ...overrides,
        ],
      );
      await settle(tester);
    }

    Future<void> tap(WidgetTester tester, Finder what) async {
      await tester.ensureVisible(what);
      await tester.pump();
      await tester.tap(what);
      await settle(tester);
    }

    testWidgets('from the Academy to a finished lesson and what it opened', (
      tester,
    ) async {
      await open(tester, '/academy');
      expect(find.text('Level from the page'), findsOneWidget);
      await tap(tester, find.byKey(ValueKey('academy-made-$level')));
      await tap(tester, find.byKey(ValueKey('academy-made-$subject')));
      expect(find.text('Unit 1'), findsOneWidget);
      expect(find.text('Middle exam'), findsOneWidget);

      // The third lesson waits for the second.
      await tap(tester, find.byKey(ValueKey('academy-made-${lessons[2]}')));
      expect(find.text('Lesson 1-3 is locked'), findsOneWidget);
      expect(find.text('Finish these first, and it opens:'), findsOneWidget);
      await tester.tapAt(const Offset(10, 60));
      await settle(tester);

      // The first is finished by its short quiz only.
      await tap(tester, find.byKey(ValueKey('academy-made-${lessons[0]}')));
      expect(find.text('Text 1'), findsOneWidget);
      expect(find.text('مرجع اصطناعي'), findsOneWidget);
      expect(find.byKey(AcademyLessonScreen.completeKey), findsNothing);
      await tap(tester, find.byKey(AcademyLessonScreen.quizKey));
      await tap(tester, find.text('خطأ'));
      await tap(tester, find.byKey(AcademyQuizScreen.submitKey));
      expect(find.text('Not passed yet'), findsOneWidget);
      await tap(tester, find.byKey(AcademyQuizScreen.retryKey));
      await tap(tester, find.text('صح'));
      await tap(tester, find.byKey(AcademyQuizScreen.submitKey));
      expect(find.text('Passed'), findsOneWidget);
      await tap(tester, find.byType(BackButton).last);
      expect(find.text('Completed'), findsOneWidget);

      // The next one opens from here and is finished by reading.
      await tap(tester, find.byKey(const ValueKey('academy-made-next')));
      expect(find.text('Text 2'), findsOneWidget);
      await tap(tester, find.byKey(AcademyLessonScreen.completeKey));
      expect(find.text('Completed'), findsOneWidget);
      final progress = (await tester.runAsync(store.allLessonProgress))!;
      expect(progress[lessons[1]]!.status, AcademyLessonStatus.completed);
    });

    testWidgets('a recording the owner attached is offered and kept offline', (
      tester,
    ) async {
      final recording = captured['recording']! as Map<String, Object?>;
      final id = '${recording['id']}.mp3';
      final bytes = base64Decode(recording['base64']! as String);
      final asked = <Uri>[];
      final files = LearningFiles(
        () async => folder,
        MockClient.streaming((request, _) async {
          asked.add(request.url);
          return http.StreamedResponse(
            Stream.value(bytes),
            200,
            contentLength: bytes.length,
            headers: {'content-type': 'audio/mpeg'},
          );
        }),
      );
      expect(recording['lesson'], lessons[1]);
      await tester.runAsync(() => take(lessons[0]));
      await open(
        tester,
        '/academy/lesson/${lessons[1]}',
        locales: const [Locale('ar')],
        overrides: [learningFilesProvider.overrideWithValue(files)],
      );
      expect(find.byKey(AcademyMediaPanel.playKey(id)), findsOneWidget);
      await tap(tester, find.byKey(AcademyMediaPanel.saveKey(id)));
      final kept = find.byKey(AcademyMediaPanel.removeKey(id));
      for (var i = 0; i < 20 && kept.evaluate().isEmpty; i++) {
        await settle(tester);
      }
      expect(kept, findsOneWidget);
      expect(asked.single.queryParameters, {
        'feed': 'academy-media',
        'id': recording['id'],
      });
    });

    testWidgets('an exam: closed, then timed, limited and passed', (
      tester,
    ) async {
      final id = examIds['middle']!;
      await open(tester, '/academy/exam/$id');
      expect(find.byKey(AcademyExamScreen.lockedKey), findsOneWidget);
      expect(find.byKey(AcademyExamScreen.startKey), findsNothing);

      await tester.runAsync(() async {
        for (final lesson in lessons.take(5)) {
          await take(lesson);
        }
      });
      await open(tester, '/academy/exam/$id');
      expect(find.textContaining('Time limit: 30 minutes'), findsOneWidget);
      expect(find.text('3 attempts left'), findsOneWidget);

      server.pass = false;
      await tap(tester, find.byKey(AcademyExamScreen.startKey));
      expect(find.byKey(const ValueKey('academy-exam-time')), findsOneWidget);
      await tap(tester, find.byKey(AcademyExamScreen.submitKey));
      expect(find.text('Not passed yet'), findsOneWidget);
      expect(find.text('2 attempts left'), findsOneWidget);
      expect(find.byKey(const ValueKey('academy-exam-time')), findsNothing);

      server.pass = true;
      await tap(tester, find.text('Try again'));
      await tap(tester, find.byKey(AcademyExamScreen.submitKey));
      expect(find.text('Passed'), findsOneWidget);
      final best = (await tester.runAsync(() => store.bestAttempts('exam')))!;
      expect(best[id]!.passed, isTrue);
    });

    testWidgets('the limit closes the exam and says until when', (
      tester,
    ) async {
      final id = examIds['middle']!;
      await tester.runAsync(() async {
        for (final lesson in lessons.take(5)) {
          await take(lesson);
        }
        await store.startExam(id);
      });
      await open(tester, '/academy/exam/$id', made: later);
      expect(find.textContaining('You can try again on'), findsOneWidget);
      await tap(tester, find.byKey(AcademyExamScreen.startKey));
      expect(find.byKey(AcademyExamScreen.submitKey), findsNothing);
    });

    testWidgets('finishing offers both certificates, in the owner’s words', (
      tester,
    ) async {
      await tester.runAsync(study);
      await open(tester, '/academy');
      expect(find.text('Issue certificate'), findsNWidgets(2));
      await tap(tester, find.byKey(AcademyCertificates.issueKey).first);
      expect(find.textContaining('not an ijazah'), findsWidgets);
      await tap(tester, find.text('Issue certificate').last);
      final issued = (await tester.runAsync(store.certificates))!;
      expect(issued, hasLength(1));
      expect(
        certificateContentFor(issued.single).titleEn,
        startsWith('Completion of '),
      );
    });

    testWidgets('new names reach the built-in path, in both languages', (
      tester,
    ) async {
      final catalog = AcademyCatalog.fromFeed({
        'catalog': {
          'levels': {
            'FND': {
              'AQD': ['FND-AQD-01'],
              'PUR': ['FND-PUR-01'],
            },
          },
        },
        'lessons': {
          'FND': {
            for (final t in ['AQD', 'PUR'])
              t: {
                'FND-$t-01': {
                  'revision': 1,
                  'lesson': {
                    'id': 'FND-$t-01',
                    'title': {'ar': 'درس', 'en': 'Lesson'},
                    'blocks': <Object?>[],
                  },
                },
              },
          },
        },
      });
      await open(tester, '/academy', catalog: catalog);
      expect(find.text('Renamed subject'), findsWidgets);
      expect(find.text('Starting level path'), findsOneWidget);
      expect(find.text('Creed'), findsNothing);
      expect(find.text('Level from the page'), findsOneWidget);
      await open(
        tester,
        '/academy',
        catalog: catalog,
        locales: const [Locale('ar')],
      );
      expect(find.text('اسم آخر للمادة'), findsWidgets);
      expect(find.text('مستوى من الواجهة'), findsOneWidget);
    });

    testWidgets('a narrow Arabic screen with large text does not overflow', (
      tester,
    ) async {
      tester.platformDispatcher.textScaleFactorTestValue = 1.6;
      addTearDown(tester.platformDispatcher.clearTextScaleFactorTestValue);
      for (final location in [
        '/academy',
        '/academy/level/$level',
        '/academy/level/$subject',
        '/academy/lesson/${lessons.first}',
        '/academy/quiz/${lessons.first}',
      ]) {
        await open(
          tester,
          location,
          locales: const [Locale('ar')],
          size: const Size(320, 640),
        );
        expect(tester.takeException(), isNull, reason: location);
      }
    });
  });
}
