import 'dart:convert';
import 'dart:io';

import 'package:crypto/crypto.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/content/hosted_feed.dart';
import 'package:madar_al_huda/core/content/partitioned_library.dart';
import 'package:madar_al_huda/features/academy/data/academy_data.dart';
import 'package:madar_al_huda/features/academy/data/academy_exam_service.dart';
import 'package:madar_al_huda/features/academy/domain/academy_models.dart';

// Synthetic fixtures only: ids follow the grammar, the text is placeholder.
Map<String, Object?> question(String id, {int revision = 1}) => {
  'id': id,
  'revision': revision,
  'type': 'multiple_choice',
  'prompt': {'ar': 'سؤال $id', 'en': 'Question $id'},
  'options': [
    {'id': 'O01', 'text': 'one'},
    {'id': 'O02', 'text': 'two'},
  ],
};

Map<String, Object?> feedSections() => {
  'catalog': {
    'levels': {
      'FND': {
        'AQD': ['FND-AQD-01', 'FND-AQD-02'],
      },
    },
    'planned': {'FND': 80, 'INT': 121, 'ADV': 159},
  },
  'exams': {
    'FND-AQD-EXAM': {'questionCount': 5, 'passMark': 4},
    'BAD-EXAM': {'questionCount': 5, 'passMark': 9},
  },
  'lessons': {
    'FND': {
      'AQD': {
        'FND-AQD-01': {
          'revision': 3,
          'lesson': {
            'id': 'FND-AQD-01',
            'title': {'ar': 'درس', 'en': 'Lesson'},
          },
          'quiz': {
            'id': 'FND-AQD-01-QUIZ',
            'passMark': 2,
            'questions': [
              question('FND-AQD-01-Q01'),
              question('FND-AQD-01-Q02'),
            ],
          },
        },
        // Listed in no catalog and broken: dropped.
        'FND-AQD-09': {'revision': 'x'},
      },
    },
  },
  'quizKeys': {
    'FND': {
      'AQD': {
        'FND-AQD-01-Q01': {'revision': 1, 'answer': 'O01'},
        'FND-AQD-01-Q02': {
          'revision': 2,
          'answer': 'O02',
          'feedback': {'ar': 'ش', 'en': 'why'},
        },
      },
    },
  },
};

void main() {
  group('catalog parsing', () {
    test('reads lessons, keys and exams; drops what is malformed', () {
      final catalog = AcademyCatalog.fromFeed(feedSections());
      expect(catalog.lessons.keys, ['FND-AQD-01']);
      expect(catalog.lessons['FND-AQD-01']!.revision, 3);
      expect(catalog.lessons['FND-AQD-01']!.title!.forLanguage('en'), 'Lesson');
      // The catalog lists a lesson that was not delivered: it is not shown.
      expect(catalog.levels['FND']!['AQD'], ['FND-AQD-01']);
      expect(catalog.planned['INT'], 121);
      expect(catalog.exams.keys, ['FND-AQD-EXAM']);
      expect(catalog.keys.keys, hasLength(2));
      expect(catalog.isEmpty, isFalse);
    });

    test('garbage is an empty catalog', () {
      for (final value in [null, 3, 'x', <Object?>[], <String, Object?>{}]) {
        expect(AcademyCatalog.fromFeed(value).isEmpty, isTrue);
      }
    });

    test('text falls back to the other language', () {
      expect(const AcademyText(ar: 'a').forLanguage('en'), 'a');
      expect(const AcademyText(en: 'e').forLanguage('ar'), 'e');
      expect(AcademyText.parse(7), isNull);
    });
  });

  group('lesson quiz scoring', () {
    final catalog = AcademyCatalog.fromFeed(feedSections());
    final quiz = catalog.lessons['FND-AQD-01']!.quiz!;

    ({int score, int total, bool? passed}) score(Map<String, String> a) =>
        scoreQuiz(
          questions: quiz.questions,
          keys: catalog.keys,
          answers: a,
          passMark: quiz.passMark,
        );

    test('one point per correct answer, no negative marking', () {
      // Q02's key is for revision 2 while the quiz shows revision 1, so it can
      // never grade that question.
      expect(
        score({'FND-AQD-01-Q01': 'O01', 'FND-AQD-01-Q02': 'O02'}).score,
        1,
      );
      expect(
        score({'FND-AQD-01-Q01': 'O02', 'FND-AQD-01-Q02': 'O01'}).score,
        0,
      );
      expect(score({}).score, 0);
    });

    test('pass is score >= pass mark; no pass mark means practice', () {
      expect(score({'FND-AQD-01-Q01': 'O01'}).passed, isFalse);
      final exact = scoreQuiz(
        questions: quiz.questions,
        keys: catalog.keys,
        answers: {'FND-AQD-01-Q01': 'O01'},
        passMark: 1,
      );
      expect(exact.passed, isTrue);
      expect(
        scoreQuiz(
          questions: quiz.questions,
          keys: catalog.keys,
          answers: {},
        ).passed,
        isNull,
      );
    });
  });

  group('exam parsing', () {
    test('an attempt with the wrong question count is refused', () {
      Map<String, Object?> attempt(int count) => {
        'examId': 'FND-AQD-EXAM',
        'examRevision': 2,
        'questionCount': count,
        'passMark': 4,
        'questions': [question('FND-AQD-01-Q01'), question('FND-AQD-01-Q02')],
      };
      expect(AcademyExamAttempt.parse(attempt(2)), isNotNull);
      expect(AcademyExamAttempt.parse(attempt(5)), isNull);
    });

    test('pass is recomputed locally from the score', () {
      final result = AcademyExamResult.parse({
        'examId': 'FND-FINAL',
        'score': 63,
        'total': 80,
        'passMark': 64,
        'passed': true,
        'breakdown': {
          'level': {
            'FND': {'correct': 63, 'total': 80},
          },
          'track': {},
        },
        'review': [],
      })!;
      expect(result.passed, isFalse);
      expect(result.byLevel['FND']!.correct, 63);
    });
  });

  group('feed over the partitioned protocol', () {
    late Directory dir;
    setUp(() async {
      dir = await Directory.systemTemp.createTemp('academy-feed');
    });
    tearDown(() => dir.delete(recursive: true));

    String hash(List<int> data) => sha256.convert(data).toString();

    MockClient server(
      Map<String, Object?> sections, {
      bool corrupt = false,
      List<String>? asked,
    }) {
      final chunks = <String, List<int>>{};
      final entries = <Map<String, Object?>>[];
      for (final MapEntry(key: name, :value) in _flatten(sections)) {
        final data = utf8.encode(jsonEncode(value));
        final digest = hash(data);
        chunks[digest] = data;
        entries.add({
          'id': hash(utf8.encode(jsonEncode(name))),
          'path': name,
          'bytes': data.length,
          'hash': digest,
          'parts': [digest],
        });
      }
      return MockClient((request) async {
        final query = request.url.queryParameters;
        asked?.add(query['feed']!);
        if (query['feed'] == 'academy-manifest') {
          return http.Response(
            jsonEncode({
              'protocol': 2,
              'partBytes': PartitionedLibrary.partBytes,
              'bytes': entries.fold<int>(0, (s, e) => s + (e['bytes'] as int)),
              'sections': entries,
            }),
            200,
            headers: {'content-type': 'application/json', 'etag': '"1"'},
          );
        }
        expect(query['feed'], 'academy-part');
        final data = chunks[query['hash']]!;
        return http.Response(
          jsonEncode({
            'data': base64Encode(corrupt ? [0] : data),
          }),
          200,
          headers: {'content-type': 'application/json'},
        );
      });
    }

    test('three-level section paths assemble and parse', () async {
      final asked = <String>[];
      final client = server(feedSections(), asked: asked);
      addTearDown(client.close);
      final catalog =
          await academyFeedFor(
            HostedFeed(client, () async => dir),
            url: Uri.https('example.test', '/admin/'),
          ).load<AcademyCatalog>(
            decode: AcademyCatalog.fromFeed,
            fallback: () async => AcademyCatalog.empty,
          );
      expect(catalog.lessons.keys, ['FND-AQD-01']);
      expect(catalog.keys, hasLength(2));
      expect(asked.toSet(), {'academy-manifest', 'academy-part'});
    });

    test('a corrupted part never produces a catalog', () async {
      final client = server(feedSections(), corrupt: true);
      addTearDown(client.close);
      final catalog =
          await academyFeedFor(
            HostedFeed(client, () async => dir),
            url: Uri.https('example.test', '/admin/'),
          ).load<AcademyCatalog>(
            decode: AcademyCatalog.fromFeed,
            fallback: () async => AcademyCatalog.empty,
          );
      expect(catalog.isEmpty, isTrue);
    });

    test('the library keeps its own cache and endpoint names', () {
      final library = PartitionedLibrary(
        HostedFeed(
          MockClient((_) async => http.Response('', 500)),
          () async => dir,
        ),
        Uri.https('example.test', '/admin/'),
      );
      expect(library.feedName, 'library');
      expect(library.maxPathDepth, 2);
    });
  });

  group('online exams', () {
    final base = Uri.https('example.test', '/admin/');

    AcademyExamService service(MockClient client) =>
        AcademyExamService(client, base);

    Map<String, Object?> attemptJson() => {
      'examId': 'FND-AQD-EXAM',
      'examRevision': 1,
      'questionCount': 2,
      'passMark': 2,
      'questions': [question('FND-AQD-01-Q01'), question('FND-AQD-01-Q02')],
    };

    http.Response ok(Object body) => http.Response(
      jsonEncode(body),
      200,
      headers: {'content-type': 'application/json'},
    );

    test(
      'start builds an attempt; grade posts exactly its questions',
      () async {
        Map<String, Object?>? posted;
        final client = MockClient((request) async {
          expect(
            request.url.queryParameters['feed'],
            anyOf('academy-exam', 'academy-grade'),
          );
          if (request.method == 'POST') {
            posted = jsonDecode(request.body) as Map<String, Object?>;
            return ok({
              'examId': 'FND-AQD-EXAM',
              'score': 1,
              'total': 2,
              'passMark': 2,
              'passed': false,
              'breakdown': {'level': {}, 'track': {}},
              'review': [],
            });
          }
          expect(request.url.queryParameters['exam'], 'FND-AQD-EXAM');
          return ok(attemptJson());
        });
        addTearDown(client.close);
        final exams = service(client);
        final attempt = await exams.start('FND-AQD-EXAM');
        final result = await exams.grade(attempt, {'FND-AQD-01-Q01': 'O01'});
        expect(result.score, 1);
        expect(result.passed, isFalse);
        final answers = posted!['answers']! as List;
        expect(answers, hasLength(2));
        expect((answers[1] as Map)['answer'], isNull);
        expect((answers[0] as Map)['revision'], 1);
      },
    );

    test('failures are classified, never partial results', () async {
      Future<AcademyExamFailure> failure(MockClient client) async {
        try {
          await service(client).start('FND-AQD-EXAM');
        } on AcademyExamException catch (e) {
          return e.failure;
        }
        fail('expected a failure');
      }

      expect(
        await failure(MockClient((_) async => throw http.ClientException('x'))),
        AcademyExamFailure.offline,
      );
      expect(
        // A refused start is "not available", never "changed during the
        // attempt": nothing was under way yet.
        await failure(MockClient((_) async => http.Response('{}', 409))),
        AcademyExamFailure.unavailable,
      );
      expect(
        await failure(MockClient((_) async => http.Response('{}', 429))),
        AcademyExamFailure.tooManyRequests,
      );
      expect(
        await failure(MockClient((_) async => http.Response('<html>', 200))),
        AcademyExamFailure.unavailable,
      );
      // Every server refusal code has its own failure; a start refusal is
      // never reported as "changed during the attempt".
      for (final MapEntry(key: code, value: expected)
          in academyExamFailureCodes.entries) {
        expect(
          await failure(
            MockClient(
              (_) async => http.Response(
                jsonEncode({'error': 'x', 'code': code}),
                ACADEMY_STATUS[code] ?? 409,
                headers: {'content-type': 'application/json'},
              ),
            ),
          ),
          expected == AcademyExamFailure.rejected
              ? AcademyExamFailure.unavailable
              : expected,
          reason: code,
        );
      }
      expect(
        await failure(
          MockClient(
            (_) async => http.Response(
              '{"error":"x"}',
              500,
              headers: {'content-type': 'application/json'},
            ),
          ),
        ),
        AcademyExamFailure.serverError,
      );
      // An attempt for a different exam is not accepted.
      expect(
        await failure(
          MockClient((_) async => ok({...attemptJson(), 'examId': 'OTHER'})),
        ),
        AcademyExamFailure.unavailable,
      );
    });
  });
}

// HTTP status the server uses for each refusal code (academy-exam-runtime.php).
// ignore: constant_identifier_names
const ACADEMY_STATUS = {
  'EXAM_NOT_FOUND': 404,
  'EXAM_NOT_PUBLISHED': 404,
  'ATTEMPT_NOT_FOUND': 404,
  'INVALID_QUESTION': 400,
  'INVALID_ANSWER': 400,
  'BAD_REQUEST': 400,
  'PAYLOAD_TOO_LARGE': 413,
  'RATE_LIMITED': 429,
  'SERVER_ERROR': 500,
};

/// Flattens nested sections into (path → value) leaves the way the server
/// does: `catalog`, `exams`, `lessons/<L>/<T>`, `quizKeys/<L>/<T>`.
Iterable<MapEntry<List<String>, Object?>> _flatten(
  Map<String, Object?> sections,
) sync* {
  for (final MapEntry(key: name, :value) in sections.entries) {
    if (name == 'lessons' || name == 'quizKeys') {
      for (final MapEntry(key: level, value: tracks)
          in (value! as Map<String, Object?>).entries) {
        for (final MapEntry(key: track, value: data)
            in (tracks! as Map<String, Object?>).entries) {
          yield MapEntry([name, level, track], data);
        }
      }
    } else {
      yield MapEntry([name], value);
    }
  }
}
