import 'dart:convert';
import 'dart:io';

import 'package:crypto/crypto.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:http/http.dart' as http;
import 'package:http/testing.dart';
import 'package:madar_al_huda/core/content/hosted_feed.dart';
import 'package:madar_al_huda/core/content/partitioned_library.dart';
import 'package:madar_al_huda/features/academy/data/academy_cache.dart';
import 'package:madar_al_huda/features/academy/data/academy_data.dart';
import 'package:madar_al_huda/features/academy/data/academy_user_store.dart';
import 'package:madar_al_huda/features/academy/domain/academy_models.dart';
import 'package:madar_al_huda/features/academy/domain/academy_path.dart';
import 'package:madar_al_huda/features/academy/domain/academy_progress.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

// M4-08 acceptance: one synthetic learner, start to finish, across a curriculum change and its rollback.
//
// download a lesson -> read it -> pass its quiz -> the owner publishes a changed curriculum (a new lesson, a changed
// pass mark) -> the learner carries on -> passes the exam -> a local certificate -> the owner rolls the publication
// back -> nothing the learner earned changed. Synthetic ids only; no network, no real content, no Quran text.
String _sha(List<int> d) => sha256.convert(d).toString();

Map<String, Object?> _lesson(String id, {int? passMark}) => {
  'revision': 1,
  'lesson': {
    'id': id,
    'title': {'ar': 'د', 'en': 'L $id'},
    'blocks': <Object?>[],
  },
  if (passMark != null)
    'quiz': {'id': '$id-QUIZ', 'passMark': passMark, 'questions': <Object?>[]},
};

Map<String, Object?> _feed(List<String> ids, {int passMark = 3}) => {
  'catalog': {
    'levels': {
      'FND': {'AQD': ids},
    },
  },
  'lessons': {
    'FND': {
      'AQD': {
        for (final id in ids)
          id: _lesson(id, passMark: id == 'FND-AQD-01' ? passMark : null),
      },
    },
  },
};

class _Server {
  var online = true;
  var version = 0;
  var chunks = <String, List<int>>{};
  var entries = <Map<String, Object?>>[];

  void publish(Map<String, Object?> value) {
    version++;
    chunks = {};
    entries = [];
    void add(List<String> path, Object? data) {
      final bytes = utf8.encode(jsonEncode(data));
      final digest = _sha(bytes);
      chunks[digest] = bytes;
      entries.add({
        'id': _sha(utf8.encode(jsonEncode(path))),
        'path': path,
        'bytes': bytes.length,
        'hash': digest,
        'parts': [digest],
      });
    }

    add(['catalog'], value['catalog']);
    final lessons = (value['lessons']! as Map)['FND']! as Map;
    add(['lessons', 'FND', 'AQD'], lessons['AQD']);
  }

  MockClient get client => MockClient((r) async {
    if (!online) throw http.ClientException('offline');
    final q = r.url.queryParameters;
    if (q['feed'] == 'academy-manifest') {
      final etag = '"$version"';
      if (r.headers['if-none-match'] == etag) return http.Response('', 304);
      return http.Response(
        jsonEncode({
          'protocol': 2,
          'partBytes': PartitionedLibrary.partBytes,
          'bytes': entries.fold<int>(0, (s, e) => s + (e['bytes']! as int)),
          'sections': entries,
        }),
        200,
        headers: {'content-type': 'application/json', 'etag': etag},
      );
    }
    return http.Response(
      jsonEncode({'data': base64Encode(chunks[q['hash']]!)}),
      200,
      headers: {'content-type': 'application/json'},
    );
  });
}

void main() {
  late Directory dir;
  late _Server server;
  late AcademyCache cache;
  late DatabaseFactory factory;
  late AcademyUserStore store;
  final t0 = DateTime.utc(2026, 12, 21, 8);

  setUp(() async {
    dir = await Directory.systemTemp.createTemp('m4-journey');
    server = _Server()..publish(_feed(['FND-AQD-01', 'FND-AQD-02']));
    cache = AcademyCache(() async => dir);
    sqfliteFfiInit();
    factory = databaseFactoryFfiNoIsolate;
    store = await AcademyUserStore.open(factory, '${dir.path}/academy_user.db');
  });
  tearDown(() async {
    await store.close();
    await dir.delete(recursive: true);
  });

  Future<AcademyCatalog> load() {
    final client = server.client;
    addTearDown(client.close);
    return academyFeedFor(
      HostedFeed(client, () async => dir),
      url: Uri.https('example.test', '/admin/'),
      cache: cache,
    ).load<AcademyCatalog>(
      decode: AcademyCatalog.fromFeed,
      fallback: () async => AcademyCatalog.empty,
    );
  }

  Future<AcademyPath> pathOf(AcademyCatalog catalog) async {
    final done = (await store.allLessonProgress()).entries
        .where((e) => e.value.status == AcademyLessonStatus.completed)
        .map((e) => e.key)
        .toSet();
    final quizzes = await store.bestAttempts('lesson_quiz');
    final exams = await store.bestAttempts('exam');
    return computeAcademyPath(
      catalog: catalog,
      completed: done,
      passedQuizzes: {
        for (final e in quizzes.entries)
          if (e.value.passed == true) e.key,
      },
      passedExams: {
        for (final e in exams.entries)
          if (e.value.passed == true) e.key,
      },
    );
  }

  test('download, learn, pass, curriculum change, certificate, rollback', () async {
    // 1. Download (first load) and read offline afterwards.
    var catalog = await load();
    expect(catalog.lessons.keys, ['FND-AQD-01', 'FND-AQD-02']);
    server.online = false;
    expect((await load()).lessons.keys, [
      'FND-AQD-01',
      'FND-AQD-02',
    ], reason: 'offline copy');
    server.online = true;

    // 2. Learn: lesson 1 read, its quiz passed at the old mark (3 of 4).
    await store.savePosition('FND-AQD-01', revision: 1, position: 0.5, now: t0);
    await store.completeLesson('FND-AQD-01', revision: 1, now: t0);
    await store.recordAttempt(
      AcademyAttempt(
        kind: 'lesson_quiz',
        assessmentId: 'FND-AQD-01-QUIZ',
        assessmentRevision: 1,
        score: 3,
        total: 4,
        passMark: 3,
        passed: true,
        answers: const {'FND-AQD-01-Q01': (revision: 1, answer: 'O02')},
        takenAt: t0,
      ),
    );
    final before = await pathOf(catalog);
    final progressBefore = (await store.allLessonProgress()).keys.toSet();
    final attemptBefore = (await store.bestAttempts(
      'lesson_quiz',
    ))['FND-AQD-01-QUIZ']!;

    // 3. The owner publishes a changed curriculum: a new lesson and a stricter pass mark.
    server.publish(
      _feed(['FND-AQD-01', 'FND-AQD-02', 'FND-AQD-03'], passMark: 4),
    );
    catalog = await load();
    expect(catalog.lessons.keys, ['FND-AQD-01', 'FND-AQD-02', 'FND-AQD-03']);
    final during = await pathOf(catalog);
    expect(
      during.lesson('FND-AQD-01'),
      before.lesson('FND-AQD-01'),
      reason: 'a completed lesson stays completed',
    );
    expect(
      (await store.bestAttempts('lesson_quiz'))['FND-AQD-01-QUIZ']!.passed,
      isTrue,
      reason: 'the stored verdict is the one it had when taken',
    );
    expect((await store.allLessonProgress()).keys.toSet(), progressBefore);

    // 4. Carry on in the new curriculum: lessons 2 and 3, then the exam.
    for (final id in ['FND-AQD-02', 'FND-AQD-03']) {
      await store.completeLesson(
        id,
        revision: 1,
        now: t0.add(const Duration(days: 1)),
      );
    }
    await store.recordAttempt(
      AcademyAttempt(
        kind: 'exam',
        assessmentId: 'FND-AQD-EXAM',
        assessmentRevision: 1,
        score: 7,
        total: 8,
        passMark: 6,
        passed: true,
        answers: const {},
        takenAt: t0.add(const Duration(days: 2)),
      ),
    );
    final exams = await store.bestAttempts('exam');
    final offers = certificateOffers({
      for (final e in exams.entries)
        e.key: AcademyResult(
          score: e.value.score,
          total: e.value.total,
          passed: e.value.passed,
        ),
    });
    expect(offers.map((o) => o.scope), ['FND-AQD']);
    await store.saveCertificate(
      AcademyCertificateRecord(
        id: 'cert-FND-AQD',
        kind: 'track',
        scope: 'FND-AQD',
        issuedAt: t0.add(const Duration(days: 2)),
        details: const {'score': 7, 'total': 8},
      ),
    );

    // 5. The owner rolls the publication back: the previous curriculum is what readers get again.
    server.publish(_feed(['FND-AQD-01', 'FND-AQD-02']));
    catalog = await load();
    expect(catalog.lessons.keys, ['FND-AQD-01', 'FND-AQD-02']);
    final after = await pathOf(catalog);
    expect(after.lesson('FND-AQD-01'), before.lesson('FND-AQD-01'));
    final progressAfter = await store.allLessonProgress();
    expect(
      progressAfter.keys.toSet(),
      {...progressBefore, 'FND-AQD-02', 'FND-AQD-03'},
      reason:
          'lesson 3 was done while it existed; its record is kept, not erased',
    );
    final attemptAfter = (await store.bestAttempts(
      'lesson_quiz',
    ))['FND-AQD-01-QUIZ']!;
    expect(
      (attemptAfter.score, attemptAfter.total, attemptAfter.passed),
      (attemptBefore.score, attemptBefore.total, attemptBefore.passed),
    );
    expect(
      (await store.certificates()).single.id,
      'cert-FND-AQD',
      reason: 'the local certificate survives the rollback',
    );
    expect(
      (await store.attempts('FND-AQD-01-QUIZ'))
          .single
          .answers['FND-AQD-01-Q01']!
          .answer,
      'O02',
    );
  });

  test('a lost connection never takes the learner back (last good copy, progress kept)', () async {
    await load();
    await store.completeLesson('FND-AQD-01', revision: 1, now: t0);
    server.publish(_feed(['FND-AQD-01', 'FND-AQD-02', 'FND-AQD-03']));
    server.online = false;
    expect((await load()).lessons.keys, [
      'FND-AQD-01',
      'FND-AQD-02',
    ], reason: 'last good copy');
    expect(
      (await store.lessonProgress('FND-AQD-01'))!.status,
      AcademyLessonStatus.completed,
    );
  });
}
