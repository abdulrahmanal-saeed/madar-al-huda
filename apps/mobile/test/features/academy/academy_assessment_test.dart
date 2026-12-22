import 'dart:convert';
import 'dart:io';
import 'dart:math';

import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/academy/data/academy_data.dart';
import 'package:madar_al_huda/features/academy/data/academy_exam_drafts.dart';
import 'package:madar_al_huda/features/academy/data/academy_exam_service.dart';
import 'package:madar_al_huda/features/academy/data/academy_user_store.dart';
import 'package:madar_al_huda/features/academy/domain/academy_assessment.dart';
import 'package:madar_al_huda/features/academy/domain/academy_models.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_exam_screen.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_lesson_screen.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_quiz_screen.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../helpers/pump_app.dart';

// Synthetic content only.
Map<String, Object?> q(
  String id, {
  String type = 'multiple_choice',
  String? skill,
}) => {
  'id': id,
  'revision': 1,
  'type': type,
  'skill': ?skill,
  'prompt': {'ar': 'سؤال', 'en': 'Prompt $id'},
  'options': type == 'short_answer'
      ? []
      : [
          {
            'id': 'O01',
            'text': {'ar': 'أ', 'en': 'Alpha $id'},
          },
          {
            'id': 'O02',
            'text': {'ar': 'ب', 'en': 'Beta $id'},
          },
        ],
};

final catalog = AcademyCatalog.fromFeed({
  'catalog': {
    'levels': {
      'FND': {
        'AQD': ['FND-AQD-01'],
      },
    },
  },
  'exams': {
    'FND-AQD-EXAM': {'questionCount': 2, 'passMark': 2},
  },
  'lessons': {
    'FND': {
      'AQD': {
        'FND-AQD-01': {
          'revision': 4,
          'lesson': {
            'id': 'FND-AQD-01',
            'title': {'ar': 'د', 'en': 'Lesson one'},
            'blocks': [
              {
                'type': 'paragraph',
                'language': 'en',
                'text': {'en': 'Body'},
              },
            ],
          },
          'quiz': {
            'id': 'FND-AQD-01-QUIZ',
            'passMark': 1,
            'questions': [
              q('FND-AQD-01-Q01', skill: 'recall'),
              q('FND-AQD-01-Q02', skill: 'recall'),
              q('FND-AQD-01-Q03', type: 'short_answer'),
            ],
          },
        },
      },
    },
  },
  'quizKeys': {
    'FND': {
      'AQD': {
        'FND-AQD-01-Q01': {
          'revision': 1,
          'answer': 'O01',
          'feedback': {'ar': 'ل', 'en': 'Because alpha'},
        },
        'FND-AQD-01-Q02': {'revision': 1, 'answer': 'O02'},
        'FND-AQD-01-Q03': {'revision': 1, 'answer': 'free'},
      },
    },
  },
});

/// Lets a streamed fake response and the sqflite write finish in real time.
Future<void> settleNetwork(WidgetTester tester) async {
  for (var i = 0; i < 5; i++) {
    await tester.runAsync(
      () => Future<void>.delayed(const Duration(milliseconds: 50)),
    );
    await tester.pump();
  }
}

void main() {
  test('shuffling keeps ids; true/false keeps its order', () {
    final question = AcademyQuestion.parse(q('FND-AQD-01-Q01'))!;
    final shuffled = shuffledOptions(question, Random(3));
    expect(shuffled.map((o) => o.id).toSet(), {'O01', 'O02'});
    final tf = AcademyQuestion.parse(q('FND-AQD-01-Q01', type: 'true_false'))!;
    expect(shuffledOptions(tf, Random(3)).map((o) => o.id), ['O01', 'O02']);
    expect(
      isOptionQuestion(AcademyQuestion.parse(q('x', type: 'short_answer'))!),
      isFalse,
    );
  });

  test('skill breakdown counts per skill and ignores stale keys', () {
    final questions = [
      for (final id in ['FND-AQD-01-Q01', 'FND-AQD-01-Q02'])
        AcademyQuestion.parse(q(id, skill: 'recall'))!,
    ];
    final r = skillBreakdown(
      questions: questions,
      keys: catalog.keys,
      answers: {'FND-AQD-01-Q01': 'O01', 'FND-AQD-01-Q02': 'O01'},
    );
    expect(r['recall'], (correct: 1, total: 2));
  });

  group('screens', () {
    late Directory folder;
    late AcademyUserStore store;
    setUp(() async {
      folder = await Directory.systemTemp.createTemp('academy-assess');
      sqfliteFfiInit();
      store = await AcademyUserStore.open(
        databaseFactoryFfiNoIsolate,
        '${folder.path}/a.db',
      );
    });
    tearDown(() async {
      await store.close();
      await folder.delete(recursive: true);
    });

    Future<void> open(
      WidgetTester tester,
      String location, {
      MockClient? exams,
    }) async {
      await pumpMadarApp(
        tester,
        initialLocation: location,
        managedLibrary: {
          'app': {
            'features': {'academy': true},
          },
        },
        academyCatalog: catalog,
        academyStore: store,
        additionalOverrides: [
          if (exams != null)
            academyExamServiceProvider.overrideWithValue(
              AcademyExamService(exams, Uri.https('example.test', '/admin/')),
            ),
        ],
      );
      await tester.pumpAndSettle();
    }

    testWidgets('lesson quiz: answer, mark offline, attempt saved', (
      tester,
    ) async {
      await open(tester, '/academy/lesson/FND-AQD-01');
      // A lesson with a quiz is completed by the quiz, not by hand.
      expect(find.byKey(AcademyLessonScreen.completeKey), findsNothing);
      await tester.ensureVisible(find.byKey(AcademyLessonScreen.quizKey));
      await tester.tap(find.byKey(AcademyLessonScreen.quizKey));
      await tester.pumpAndSettle();
      // The short-answer question is reported, not silently dropped.
      expect(find.textContaining('1 question needs a format'), findsOneWidget);
      expect(find.text('1. Prompt FND-AQD-01-Q01'), findsOneWidget);
      expect(find.text('3. Prompt FND-AQD-01-Q03'), findsNothing);

      await tester.tap(find.text('Alpha FND-AQD-01-Q01'));
      await tester.pump();
      await tester.ensureVisible(find.byKey(AcademyQuizScreen.submitKey));
      await tester.tap(find.byKey(AcademyQuizScreen.submitKey));
      await tester.pumpAndSettle();
      expect(find.text('Score: 1 of 2'), findsOneWidget);
      expect(find.text('Passed'), findsOneWidget);
      expect(find.text('Because alpha'), findsOneWidget);
      expect(find.text('Not answered'), findsOneWidget);

      final saved = (await tester.runAsync(
        () => store.attempts('FND-AQD-01-QUIZ'),
      ))!;
      expect(saved.single.score, 1);
      expect(saved.single.assessmentRevision, 4);
      expect(saved.single.answers['FND-AQD-01-Q01']!.answer, 'O01');
      expect(saved.single.answers['FND-AQD-01-Q02']!.answer, isNull);
      // Passing the quiz completes the lesson; no separate button is needed.
      final progress = await tester.runAsync(
        () => store.lessonProgress('FND-AQD-01'),
      );
      expect(progress!.status, AcademyLessonStatus.completed);
      expect(progress.revision, 4);

      await tester.ensureVisible(find.byKey(AcademyQuizScreen.retryKey));
      await tester.tap(find.byKey(AcademyQuizScreen.retryKey));
      await tester.pumpAndSettle();
      expect(find.byKey(AcademyQuizScreen.submitKey), findsOneWidget);
    });

    MockClient examServer({bool offline = false}) => MockClient((r) async {
      if (offline) throw http.ClientException('offline');
      http.Response ok(Object b) => http.Response(
        jsonEncode(b),
        200,
        headers: {'content-type': 'application/json'},
      );
      if (r.method == 'POST') {
        return ok({
          'examId': 'FND-AQD-EXAM',
          'score': 1,
          'total': 2,
          'passMark': 2,
          'passed': true, // contradicts the score: must not be trusted
          'breakdown': {
            'level': {
              'FND': {'correct': 1, 'total': 2},
            },
            'track': {
              'AQD': {'correct': 1, 'total': 2},
            },
          },
          'review': [
            {
              'id': 'FND-AQD-01-Q01',
              'revision': 1,
              'given': 'O01',
              'correct': true,
              'answer': 'O01',
            },
            {
              'id': 'FND-AQD-01-Q02',
              'revision': 1,
              'given': null,
              'correct': false,
              'answer': 'O02',
            },
          ],
        });
      }
      return ok({
        'examId': 'FND-AQD-EXAM',
        'examRevision': 2,
        'questionCount': 2,
        'passMark': 2,
        'questions': [q('FND-AQD-01-Q01'), q('FND-AQD-01-Q02')],
      });
    });

    testWidgets('exam: graded online, result and breakdown saved locally', (
      tester,
    ) async {
      await open(tester, '/academy/exam/FND-AQD-EXAM', exams: examServer());
      expect(find.textContaining('2 questions. Pass mark 2'), findsOneWidget);
      await tester.tap(find.byKey(AcademyExamScreen.startKey));
      await settleNetwork(tester);
      await tester.tap(find.text('Alpha FND-AQD-01-Q01'));
      await tester.pump();
      await tester.ensureVisible(find.byKey(AcademyExamScreen.submitKey));
      await tester.tap(find.byKey(AcademyExamScreen.submitKey));
      await settleNetwork(tester);
      expect(find.text('Score: 1 of 2'), findsOneWidget);
      // 1 < pass mark 2, whatever the response claimed.
      expect(find.text('Not passed yet'), findsOneWidget);
      expect(find.text('FND: 1/2'), findsOneWidget);
      final saved = (await tester.runAsync(
        () => store.attempts('FND-AQD-EXAM'),
      ))!;
      expect(saved.single.passed, isFalse);
      expect(saved.single.assessmentRevision, 2);
    });

    testWidgets('exam offline explains and starts nothing', (tester) async {
      await open(
        tester,
        '/academy/exam/FND-AQD-EXAM',
        exams: examServer(offline: true),
      );
      await tester.tap(find.byKey(AcademyExamScreen.startKey));
      await tester.pumpAndSettle();
      expect(find.textContaining('needs an internet connection'), findsWidgets);
      expect(find.byKey(AcademyExamScreen.submitKey), findsNothing);
    });

    MockClient pinnedServer(
      List<Map<String, Object?>> posted, {
      bool gradeOffline = false,
      String? refuse,
    }) => MockClient((r) async {
      http.Response json(Object b, [int status = 200]) => http.Response(
        jsonEncode(b),
        status,
        headers: {'content-type': 'application/json'},
      );
      if (refuse != null) {
        return json({'error': 'diagnostic text', 'code': refuse}, 409);
      }
      if (r.method == 'POST') {
        if (gradeOffline) throw http.ClientException('offline');
        posted.add(jsonDecode(r.body) as Map<String, Object?>);
        return json({
          'examId': 'FND-AQD-EXAM',
          'score': 2,
          'total': 2,
          'passMark': 2,
          'breakdown': {'level': {}, 'track': {}},
          'review': [
            {
              'id': 'FND-AQD-EXAM-Q001',
              'revision': 3,
              'given': 'O01,O02',
              'correct': true,
              'answer': 'O01,O02',
            },
            {
              'id': 'FND-AQD-EXAM-Q002',
              'revision': 3,
              'given': 'O02,O01',
              'correct': true,
              'answer': 'O02,O01',
            },
          ],
        });
      }
      return json({
        'examId': 'FND-AQD-EXAM',
        'examRevision': 2,
        'formRevision': 3,
        'attemptId': 'a1.FND-AQD-EXAM.2.1900000000.0011223344556677.abc',
        'questionCount': 2,
        'passMark': 2,
        'questions': [
          {...q('FND-AQD-EXAM-Q001', type: 'multiple_select'), 'revision': 3},
          {...q('FND-AQD-EXAM-Q002', type: 'ordering'), 'revision': 3},
        ],
      });
    });

    testWidgets('a refused start says why, never "changed"', (tester) async {
      await open(
        tester,
        '/academy/exam/FND-AQD-EXAM',
        exams: pinnedServer([], refuse: 'INVALID_EXAM_CONFIGURATION'),
      );
      await tester.tap(find.byKey(AcademyExamScreen.startKey));
      await settleNetwork(tester);
      expect(find.textContaining('still being prepared'), findsOneWidget);
      expect(find.textContaining('changed'), findsNothing);
      expect(find.textContaining('diagnostic'), findsNothing);
    });

    testWidgets(
      'several answers and ordering; an attempt survives closing the app '
      'and a lost connection, and is sent with its attempt id',
      (tester) async {
        final kv = InMemoryKeyValueStore();
        final posted = <Map<String, Object?>>[];
        await pumpMadarApp(
          tester,
          store: kv,
          initialLocation: '/academy/exam/FND-AQD-EXAM',
          managedLibrary: {
            'app': {
              'features': {'academy': true},
            },
          },
          academyCatalog: catalog,
          academyStore: store,
          additionalOverrides: [
            academyExamServiceProvider.overrideWithValue(
              AcademyExamService(
                pinnedServer(posted, gradeOffline: true),
                Uri.https('example.test', '/admin/'),
              ),
            ),
          ],
        );
        await tester.pumpAndSettle();
        await tester.tap(find.byKey(AcademyExamScreen.startKey));
        await settleNetwork(tester);
        expect(find.text('Choose every correct answer.'), findsOneWidget);
        await tester.tap(find.text('Beta FND-AQD-EXAM-Q001'));
        await tester.pump();
        await tester.tap(find.text('Alpha FND-AQD-EXAM-Q001'));
        await tester.pump();
        // Ordering: move the second item up; the order is the answer.
        await tester.ensureVisible(find.byTooltip('Move up').at(1));
        await tester.tap(find.byTooltip('Move up').at(1));
        await tester.pump();
        await tester.ensureVisible(find.byKey(AcademyExamScreen.submitKey));
        await tester.tap(find.byKey(AcademyExamScreen.submitKey));
        await settleNetwork(tester);
        expect(find.textContaining('Your answers are kept'), findsOneWidget);
        // On screen where the learner pressed, not above a long exam.
        final failure = find.byKey(AcademyExamScreen.failureKey);
        expect(failure.hitTestable(), findsOneWidget);
        // This exam is short, so being seen is not enough: it is right above.
        expect(
          tester.getTopLeft(find.byKey(AcademyExamScreen.submitKey)).dy -
              tester.getBottomLeft(failure).dy,
          inInclusiveRange(0, 24),
        );
        expect(kv.getString(AcademyExamDrafts.key), contains('O01,O02'));

        // The app closes and opens again, online: the attempt is resumed.
        await pumpMadarApp(
          tester,
          store: kv,
          initialLocation: '/academy/exam/FND-AQD-EXAM',
          managedLibrary: {
            'app': {
              'features': {'academy': true},
            },
          },
          academyCatalog: catalog,
          academyStore: store,
          additionalOverrides: [
            academyExamServiceProvider.overrideWithValue(
              AcademyExamService(
                pinnedServer(posted),
                Uri.https('example.test', '/admin/'),
              ),
            ),
          ],
        );
        await tester.pumpAndSettle();
        expect(find.byKey(AcademyExamScreen.resumedKey), findsOneWidget);
        await tester.ensureVisible(find.byKey(AcademyExamScreen.submitKey));
        await tester.tap(find.byKey(AcademyExamScreen.submitKey));
        await settleNetwork(tester);
        expect(find.text('Score: 2 of 2'), findsOneWidget);
        final sent = posted.single;
        expect(sent['attemptId'], startsWith('a1.FND-AQD-EXAM.2.'));
        final answers = sent['answers']! as List;
        expect((answers[0] as Map)['answer'], 'O01,O02');
        expect((answers[1] as Map)['answer'], 'O02,O01');
        expect((answers[1] as Map)['revision'], 3);
        // Graded: the draft is gone.
        expect(kv.getString(AcademyExamDrafts.key), isNot(contains('O01,O02')));
      },
    );

    testWidgets('level page lists its exams', (tester) async {
      await open(tester, '/academy/level/FND');
      expect(find.text('Take the Creed exam'), findsOneWidget);
      expect(find.textContaining('FND-AQD-EXAM'), findsNothing);
    });
  });
}
