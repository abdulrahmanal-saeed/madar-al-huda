import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/academy/data/academy_user_store.dart';
import 'package:madar_al_huda/features/academy/domain/academy_review.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

void main() {
  group('review schedule', reviewScheduleTests);

  late Directory folder;
  late DatabaseFactory factory;
  late String path;
  final t0 = DateTime.utc(2026, 12, 7, 8);

  setUp(() async {
    folder = await Directory.systemTemp.createTemp('academy-user');
    sqfliteFfiInit();
    factory = databaseFactoryFfiNoIsolate;
    path = '${folder.path}/academy_user.db';
  });
  tearDown(() => folder.delete(recursive: true));

  Future<AcademyUserStore> open() async {
    final store = await AcademyUserStore.open(factory, path);
    addTearDown(store.close);
    return store;
  }

  test('position resumes, completion sticks, positions are clamped', () async {
    final store = await open();
    expect(await store.lessonProgress('FND-AQD-01'), isNull);
    await store.savePosition('FND-AQD-01', revision: 2, position: 0.4, now: t0);
    var p = (await store.lessonProgress('FND-AQD-01'))!;
    expect(
      (p.status, p.position, p.revision),
      (AcademyLessonStatus.started, 0.4, 2),
    );
    expect((await store.lastOpenLesson())!.lessonId, 'FND-AQD-01');

    await store.completeLesson('FND-AQD-01', revision: 2, now: t0);
    await store.savePosition('FND-AQD-01', revision: 3, position: 9, now: t0);
    p = (await store.lessonProgress('FND-AQD-01'))!;
    expect(p.status, AcademyLessonStatus.completed);
    expect(p.position, 1.0);
    expect(p.revision, 3);
    expect(await store.lastOpenLesson(), isNull);

    // Completing a lesson never opened still records it.
    await store.completeLesson('FND-AQD-02', revision: 1, now: t0);
    expect((await store.allLessonProgress()).keys, {
      'FND-AQD-01',
      'FND-AQD-02',
    });
    await store.savePosition(
      'FND-AQD-03',
      revision: 1,
      position: double.nan,
      now: t0,
    );
    expect((await store.lessonProgress('FND-AQD-03'))!.position, 0);
  });

  test('attempts keep the revisions the learner saw', () async {
    final store = await open();
    await store.recordAttempt(
      AcademyAttempt(
        kind: 'exam',
        assessmentId: 'FND-FINAL',
        assessmentRevision: 2,
        score: 63,
        total: 80,
        passMark: 64,
        passed: false,
        answers: {'FND-AQD-01-Q01': (revision: 3, answer: 'O02')},
        breakdown: {
          'level': {'FND': 63},
        },
        takenAt: t0,
      ),
    );
    await store.recordAttempt(
      AcademyAttempt(
        kind: 'exam',
        assessmentId: 'FND-FINAL',
        assessmentRevision: 2,
        score: 70,
        total: 80,
        passMark: 64,
        passed: true,
        answers: {'FND-AQD-01-Q01': (revision: 3, answer: null)},
        takenAt: t0.add(const Duration(days: 1)),
      ),
    );
    final all = await store.attempts('FND-FINAL');
    expect(all.map((a) => a.score), [70, 63]);
    expect(all.last.answers['FND-AQD-01-Q01']!.revision, 3);
    expect(all.first.answers['FND-AQD-01-Q01']!.answer, isNull);
    expect((await store.bestAttempts('exam'))['FND-FINAL']!.score, 70);
    expect(await store.bestAttempts('lesson_quiz'), isEmpty);
  });

  test('review cards come due oldest first and respect the limit', () async {
    final store = await open();
    for (var i = 0; i < 7; i++) {
      await store.saveCard(
        AcademyReviewCard(
          cardId: 'FND-AQD-01-F0$i',
          lessonId: 'FND-AQD-01',
          level: 0,
          dueAt: DateTime.utc(2026, 12, 7).add(Duration(days: i)),
        ),
      );
    }
    final due = await store.dueCards(DateTime.utc(2026, 12, 12, 9));
    expect(due.map((c) => c.cardId), [
      'FND-AQD-01-F00',
      'FND-AQD-01-F01',
      'FND-AQD-01-F02',
      'FND-AQD-01-F03',
      'FND-AQD-01-F04',
    ]);
    await store.removeCardsOfLesson('FND-AQD-01');
    expect(await store.dueCards(t0.add(const Duration(days: 9))), isEmpty);
  });

  test('achievements are earned once; certificates are kept locally', () async {
    final store = await open();
    expect(await store.earn('first-lesson', now: t0), isTrue);
    expect(await store.earn('first-lesson', now: t0), isFalse);
    await store.saveCertificate(
      AcademyCertificateRecord(
        id: 'cert-1',
        kind: 'level',
        scope: 'FND',
        issuedAt: t0,
        details: const {'score': 70},
      ),
    );
    expect((await store.certificates()).single.details['score'], 70);
  });

  test('export then restore reproduces everything', () async {
    final a = await open();
    await a.savePosition('FND-AQD-01', revision: 1, position: 0.5, now: t0);
    await a.saveActivity(
      'FND-AQD-01-A01',
      'FND-AQD-01',
      result: 'private note',
      now: t0,
    );
    await a.earn('x', now: t0);
    await a.recordAttempt(
      AcademyAttempt(
        kind: 'lesson_quiz',
        assessmentId: 'FND-AQD-01-QUIZ',
        assessmentRevision: 1,
        score: 4,
        total: 5,
        answers: {'FND-AQD-01-Q01': (revision: 1, answer: 'O01')},
        takenAt: t0,
      ),
    );
    final json = await a.exportJson(now: t0);

    final folder2 = await Directory.systemTemp.createTemp('academy-user2');
    addTearDown(() => folder2.delete(recursive: true));
    final b = await AcademyUserStore.open(factory, '${folder2.path}/b.db');
    addTearDown(b.close);
    await b.savePosition('OTHER', revision: 1, position: 1, now: t0);
    await b.restoreJson(json);
    expect((await b.allLessonProgress()).keys, {'FND-AQD-01'});
    expect(
      (await b.activityResults('FND-AQD-01'))['FND-AQD-01-A01'],
      'private note',
    );
    expect((await b.achievements()).keys, {'x'});
    expect((await b.attempts('FND-AQD-01-QUIZ')).single.score, 4);
    expect(await b.exportJson(now: t0), json);
  });

  test('a bad backup changes nothing', () async {
    final store = await open();
    await store.savePosition('FND-AQD-01', revision: 1, position: 0.5, now: t0);
    final good = await store.exportJson(now: t0);
    final cases = <String, String>{
      'not json': '{{',
      'wrong format': '{"format":"other"}',
      'newer schema': good.replaceFirst('"schema":1', '"schema":99'),
      'missing table': '{"format":"academy-progress/1","schema":1,"tables":{}}',
      'bad row': good.replaceFirst('"status":"started"', '"status":"banana"'),
      'unknown column': good.replaceFirst('"lesson_id"', '"surprise"'),
    };
    for (final MapEntry(:key, :value) in cases.entries) {
      await expectLater(
        store.restoreJson(value),
        throwsA(isA<AcademyBackupException>()),
        reason: key,
      );
      expect(
        (await store.lessonProgress('FND-AQD-01'))!.position,
        0.5,
        reason: '$key left data intact',
      );
    }
  });

  test('a corrupt file is set aside, not deleted', () async {
    await File(path).writeAsString('this is not a database');
    final store = await open();
    expect(store.recoveredFrom, isNotNull);
    expect(await File(store.recoveredFrom!).exists(), isTrue);
    expect(await store.allLessonProgress(), isEmpty);
  });

  test('eraseAll removes progress', () async {
    final store = await open();
    await store.completeLesson('FND-AQD-01', revision: 1, now: t0);
    await store.earn('a', now: t0);
    await store.eraseAll();
    expect(await store.allLessonProgress(), isEmpty);
    expect(await store.achievements(), isEmpty);
  });
}

void reviewScheduleTests() {
  late Directory folder;
  late AcademyUserStore store;
  final day = DateTime(2026, 12, 7, 21);

  setUp(() async {
    folder = await Directory.systemTemp.createTemp('academy-review');
    sqfliteFfiInit();
    store = await AcademyUserStore.open(
      databaseFactoryFfiNoIsolate,
      '${folder.path}/r.db',
    );
  });
  tearDown(() async {
    await store.close();
    await folder.delete(recursive: true);
  });

  test('academy ladder is 1, 3, 7, 14, 30 days', () {
    expect(academyReviewIntervals, [1, 3, 7, 14, 30]);
    var level = 0;
    final gaps = <int>[];
    for (var i = 0; i < 6; i++) {
      final r = academyReviewResult(
        level: level,
        lapses: 0,
        remembered: true,
        now: day,
      );
      gaps.add(r.due.difference(DateTime.utc(2026, 12, 7)).inDays);
      level = r.level;
    }
    expect(gaps, [3, 7, 14, 30, 30, 30]);
    expect(
      academyReviewResult(level: 3, lapses: 1, remembered: false, now: day),
      (level: 0, due: DateTime.utc(2026, 12, 8), lapses: 2),
    );
  });

  test(
    'sync adds new cards tomorrow, keeps progress, drops withdrawn ones',
    () async {
      await store.syncLessonCards('FND-AQD-01', [
        'FND-AQD-01-F01',
        'FND-AQD-01-F02',
      ], now: day);
      expect(
        (await store.card('FND-AQD-01-F01'))!.dueAt,
        DateTime.utc(2026, 12, 8),
      );
      // Not due today.
      expect(await store.dueCards(day), isEmpty);

      final next = DateTime(2026, 12, 8, 9);
      await store.recordReview('FND-AQD-01-F01', remembered: true, now: next);
      expect((await store.card('FND-AQD-01-F01'))!.level, 1);

      // F02 was withdrawn, F03 is new; F01 keeps its level.
      await store.syncLessonCards('FND-AQD-01', [
        'FND-AQD-01-F01',
        'FND-AQD-01-F03',
      ], now: next);
      expect(await store.card('FND-AQD-01-F02'), isNull);
      expect((await store.card('FND-AQD-01-F01'))!.level, 1);
      expect((await store.card('FND-AQD-01-F03'))!.level, 0);
    },
  );

  test(
    'a miss resets the card and counts a lapse; unknown cards are ignored',
    () async {
      await store.syncLessonCards('FND-AQD-01', ['FND-AQD-01-F01'], now: day);
      final d1 = DateTime(2026, 12, 8, 9);
      await store.recordReview('FND-AQD-01-F01', remembered: true, now: d1);
      final missed = await store.recordReview(
        'FND-AQD-01-F01',
        remembered: false,
        now: DateTime(2026, 12, 11, 9),
      );
      expect((missed!.level, missed.lapses), (0, 1));
      expect(missed.dueAt, DateTime.utc(2026, 12, 12));
      expect(
        await store.recordReview('nope', remembered: true, now: d1),
        isNull,
      );
    },
  );

  test('a daily session is at most five due cards, oldest first', () async {
    await store.syncLessonCards('FND-AQD-01', [
      for (var i = 1; i <= 8; i++) 'FND-AQD-01-F0$i',
    ], now: day);
    final due = await store.dueCards(
      DateTime(2026, 12, 8, 8),
      limit: academyDailyReviewSize,
    );
    expect(due, hasLength(5));
    expect(
      await store.dueCards(DateTime(2026, 12, 8, 8), limit: 20),
      hasLength(8),
    );
  });
}
