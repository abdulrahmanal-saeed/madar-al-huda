import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/sync/sync_engine.dart';
import 'package:madar_al_huda/core/sync/sync_shadow.dart';
import 'package:madar_al_huda/features/academy/data/academy_user_store.dart';
import 'package:madar_al_huda/features/account/application/account_name.dart';
import 'package:madar_al_huda/features/account/application/sync_sources.dart';
import 'package:madar_al_huda/features/adhkar/data/adhkar_progress.dart';
import 'package:madar_al_huda/features/fiqh/data/fiqh_reading.dart';
import 'package:madar_al_huda/features/hadith/data/hadith_favorites.dart';
import 'package:madar_al_huda/features/hadith/data/local/hadith_user_store.dart';
import 'package:madar_al_huda/features/journeys/data/journeys_store.dart';
import 'package:madar_al_huda/features/prayer/domain/prayer_schedule.dart';
import 'package:madar_al_huda/features/quran/application/memorization.dart';
import 'package:madar_al_huda/features/quran/data/local_quran_bookmarks.dart';
import 'package:madar_al_huda/features/quran/data/quran_services.dart';
import 'package:madar_al_huda/features/quran/domain/quran_storage_contracts.dart';
import 'package:madar_al_huda/features/tasbih/application/tasbih_controller.dart';
import 'package:madar_al_huda/features/worship/data/daily_reading_plan.dart';
import 'package:madar_al_huda/features/worship/data/khatma.dart';
import 'package:madar_al_huda/features/worship_log/data/worship_log_store.dart';
import 'package:madar_al_huda/features/worship_log/domain/worship_log.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../helpers/memory_sync_server.dart';

/// A phone with the app's real stores, sharing an account with others.
class _Phone {
  _Phone(this.log, this.academy, this.hadith, this.shadow, this.server);

  final WorshipLogStore log;
  final AcademyUserStore academy;
  final HadithUserStore hadith;
  final SyncShadow shadow;
  final MemorySyncServer server;
  final kv = InMemoryKeyValueStore();
  bool excuse = false;

  SyncEngine get _engine => SyncEngine(
    shadow: shadow,
    server: server,
    sources: [
      WorshipLogSource(() async => log, excuse: excuse, onWritten: () async {}),
      AcademySource(() async => academy, onWritten: () {}),
      HadithSource(() async => hadith, onWritten: () {}),
      ...preferenceSources(kv, (_) {}),
    ],
  );

  Future<void> sync() => _engine.sync();
  Future<void> look() => _engine.scan();

  Map<String, Object?> json(String key) =>
      jsonDecode(kv.getString(key)!) as Map<String, Object?>;

  Future<void> close() async {
    await log.close();
    await academy.close();
    await hadith.close();
    await shadow.close();
  }
}

void main() {
  late Directory folder;
  late MemorySyncServer server;
  late _Phone a, b;
  final day = DateTime(2026, 12, 23);
  final t = DateTime.utc(2026, 12, 23, 6);

  setUpAll(sqfliteFfiInit);
  Future<_Phone> phone(String name) async {
    final f = databaseFactoryFfiNoIsolate;
    return _Phone(
      await WorshipLogStore.open(f, '${folder.path}/$name-log.db'),
      await AcademyUserStore.open(f, '${folder.path}/$name-academy.db'),
      await HadithUserStore.open(f, '${folder.path}/$name-hadith.db'),
      await SyncShadow.open(f, '${folder.path}/$name-sync.db'),
      server,
    );
  }

  setUp(() async {
    folder = await Directory.systemTemp.createTemp('sources');
    server = MemorySyncServer();
    a = await phone('a');
    b = await phone('b');
  });
  tearDown(() async {
    await a.close();
    await b.close();
    await folder.delete(recursive: true);
  });

  Future<void> meet() async {
    await a.sync();
    await b.sync();
    await a.sync();
  }

  group('the prayer log', () {
    (LogKind, String) fajr() =>
        (LogKind.prayer, WorshipLog.prayerKey(day, PrayerSlot.fajr));

    test('the last edit of a prayer stays, and a removal travels', () async {
      await a.log.put(fajr(), PrayerMark.onTime.name, now: t);
      await b.log.put(
        fajr(),
        PrayerMark.late.name,
        now: t.add(const Duration(minutes: 1)),
      );
      await meet();
      for (final phone in [a, b]) {
        expect(
          (await phone.log.load()).prayer(day, PrayerSlot.fajr),
          PrayerMark.late,
        );
      }
      await b.log.put(fajr(), null, now: t.add(const Duration(minutes: 2)));
      await b.sync();
      await a.sync();
      expect((await a.log.load()).prayer(day, PrayerSlot.fajr), isNull);
    });

    test('make-up counts from two phones add up', () async {
      await a.log.put((LogKind.qada, 'fajr/1'), '3');
      await b.log.put((LogKind.qada, 'fajr/2'), '2');
      await meet();
      expect((await a.log.load()).owed(Qada.fajr), 5);
      expect((await b.log.load()).owed(Qada.fajr), 5);
    });

    test('excused days leave the phone only when asked, and can be taken '
        'back', () async {
      await a.log.put((LogKind.excuse, logDay(day)), 'yes', now: t);
      await a.sync();
      expect('${server.rows}', isNot(contains('excuse')));
      a.excuse = b.excuse = true;
      await a.sync();
      await b.sync();
      expect((await b.log.load()).excused(day), isTrue);
      await a._engine.forget(excuseKind);
      a.excuse = false;
      await a.sync();
      expect('${server.rows}', isNot(contains('excuse')));
      expect((await a.log.load()).excused(day), isTrue);
    });
  });

  group('the Academy', () {
    test('a finished lesson never goes back', () async {
      await a.academy.completeLesson('l1', revision: 1, now: t);
      await b.academy.savePosition(
        'l1',
        revision: 2,
        position: .3,
        now: t.add(const Duration(hours: 1)),
      );
      await meet();
      for (final phone in [a, b]) {
        final progress = (await phone.academy.lessonProgress('l1'))!;
        expect(progress.status, AcademyLessonStatus.completed);
        expect(progress.completedAt, t);
        expect((progress.revision, progress.position), (2, .3));
      }
    });

    test('attempts, answers, cards and certificates arrive once', () async {
      AcademyAttempt attempt(int score, DateTime at) => AcademyAttempt(
        kind: 'exam',
        assessmentId: 'e1',
        assessmentRevision: 1,
        score: score,
        total: 10,
        passMark: 6,
        passed: score >= 6,
        answers: const {'q1': (revision: 1, answer: 'a')},
        takenAt: at,
      );
      await a.academy.recordAttempt(attempt(4, t));
      await b.academy.recordAttempt(
        attempt(8, t.add(const Duration(hours: 1))),
      );
      await a.academy.saveActivity('act', 'l1', result: 'تأملي');
      await a.academy.saveCard(
        AcademyReviewCard(cardId: 'c', lessonId: 'l1', level: 2, dueAt: t),
      );
      await a.academy.earn('first', now: t);
      await a.academy.saveCertificate(
        AcademyCertificateRecord(
          id: 'cert',
          kind: 'level',
          scope: 'x',
          issuedAt: t,
          details: const {'name': 'أحمد'},
        ),
      );
      await meet();
      await meet();
      for (final phone in [a, b]) {
        final attempts = await phone.academy.attempts('e1');
        expect(attempts.map((x) => x.score).toSet(), {4, 8});
        expect(attempts, hasLength(2));
        expect(attempts.first.answers['q1']!.answer, 'a');
        expect(await phone.academy.activityResults('l1'), {'act': 'تأملي'});
        expect((await phone.academy.card('c'))!.level, 2);
        expect((await phone.academy.achievements())['first'], t);
        expect(
          (await phone.academy.certificates()).single.details['name'],
          'أحمد',
        );
      }
    });
  });

  test('hadith marks from both phones are kept', () async {
    await a.hadith.setFavorite('h1', value: true);
    await b.hadith.setBookmarked('h1', value: true);
    await b.hadith.setReadingPosition('bukhari', 'h9');
    await meet();
    for (final phone in [a, b]) {
      final progress = await phone.hadith.progress('h1');
      expect((progress.favorite, progress.bookmarked), (true, true));
      expect((await phone.hadith.latestReadingPosition())!.stableId, 'h9');
    }
    await b.hadith.setFavorite('h1', value: false);
    await b.sync();
    await a.sync();
    expect((await a.hadith.progress('h1')).favorite, isFalse);
  });

  group('preferences', () {
    test('Quran bookmarks, position and memorized verses', () async {
      AyahRef ayah(int surah, int ayah) =>
          AyahRef(editionId: 'hafs', surah: surah, ayah: ayah);
      final mine = LocalQuranBookmarks(a.kv), other = LocalQuranBookmarks(b.kv);
      await mine.add(ayah(2, 255), note: 'ملاحظة');
      await other.add(ayah(18, 10));
      await LocalReadingPosition(a.kv).saveLastRead(ayah(3, 1));
      await b.kv.setString(Memorized.key, '{"112":[1,2]}');
      await a.kv.setString(Memorized.key, '{"112":[2,3],"113":[1]}');
      await meet();
      for (final phone in [a, b]) {
        final marks = await LocalQuranBookmarks(phone.kv).watchAll().first;
        expect(marks.map((mark) => mark.ref.surah).toSet(), {2, 18});
        expect(
          (await LocalReadingPosition(phone.kv).lastRead())!.ref,
          ayah(3, 1),
        );
        expect(phone.json(Memorized.key), {
          '112': [1, 2, 3],
          '113': [1],
        });
      }
      await mine.remove('hafs:18:10');
      await a.sync();
      await b.sync();
      expect(
        (await LocalQuranBookmarks(b.kv).watchAll().first).single.note,
        'ملاحظة',
      );
    });

    test('a new phone does not set the khatma back', () async {
      await a.kv.setString(DailyReadingPlanController.key, 'm|20|300');
      await b.kv.setString(DailyReadingPlanController.key, 'm|10|0');
      await meet();
      expect(a.kv.getString(DailyReadingPlanController.key), 'm|20|300');
      expect(b.kv.getString(DailyReadingPlanController.key), 'm|20|300');
      // Starting again later is the user's own choice and does travel.
      await b.kv.setString(DailyReadingPlanController.key, 'm|20|0');
      await b.sync();
      await a.sync();
      expect(a.kv.getString(DailyReadingPlanController.key), 'm|20|0');
    });

    test('pages and tasbih counted on both phones add up', () async {
      await a.kv.setString(ReadingLog.key, '{"2026-12-23":5}');
      await a.kv.setString(
        TasbihController.key,
        '{"phrase":1,"goal":33,"count":3,"day":"2026-12-23","today":3,"total":100}',
      );
      await meet();
      await a.kv.setString(ReadingLog.key, '{"2026-12-23":7}');
      await b.kv.setString(ReadingLog.key, '{"2026-12-23":9}');
      for (final (phone, total) in [(a, 110), (b, 105)]) {
        await phone.kv.setString(
          TasbihController.key,
          jsonEncode({...phone.json(TasbihController.key), 'total': total}),
        );
      }
      await meet();
      for (final phone in [a, b]) {
        expect(phone.json(ReadingLog.key), {'2026-12-23': 11});
        expect(phone.json(TasbihController.key)['total'], 115);
      }
    });

    test('a day of adhkar keeps the further count of each dhikr', () async {
      Map<String, Object?> adhkar(
        Map<String, int> counts,
        List<String> saved,
      ) => {
        'groups': <String>[],
        'merits': <String>[],
        'saved': saved,
        'counts': counts,
        'variants': <String, int>{},
        'lastGroup': 'morning',
      };
      await a.kv.setString(
        AdhkarProgressController.key,
        jsonEncode(
          adhkar({'2026-12-23/m/x/v': 3, '2026-12-23/m/y/v': 1}, ['p']),
        ),
      );
      await b.kv.setString(
        AdhkarProgressController.key,
        jsonEncode(
          adhkar({'2026-12-23/m/x/v': 1, '2026-12-22/m/x/v': 2}, ['q']),
        ),
      );
      await meet();
      for (final phone in [a, b]) {
        final saved = phone.json(AdhkarProgressController.key);
        expect(saved['counts'], {
          '2026-12-23/m/x/v': 3,
          '2026-12-23/m/y/v': 1,
          '2026-12-22/m/x/v': 2,
        });
        expect({...saved['saved']! as List}, {'p', 'q'});
        expect(saved['lastGroup'], 'morning');
      }
    });

    test('sessions finished on either phone stay finished', () async {
      String journey(Map<String, Object?> sessions) => jsonEncode({
        'version': 1,
        'journeys': {
          'j': {'journey': 'j', 'started': '2026-12-01', 'sessions': sessions},
        },
      });
      await a.kv.setString(
        journeysStorageKey,
        journey({
          's1': {'completed': true},
          's2': {
            'steps': ['read'],
          },
        }),
      );
      await b.kv.setString(
        journeysStorageKey,
        journey({
          's2': {
            'steps': ['listened'],
          },
        }),
      );
      await meet();
      for (final phone in [a, b]) {
        final j = (phone.json(journeysStorageKey)['journeys']! as Map)['j'];
        expect((j as Map)['sessions'], {
          's1': {'completed': true},
          's2': {
            'steps': ['listened', 'read'],
          },
        });
      }
    });

    test('favorites travel; the text size stays on its phone', () async {
      await a.kv.setString(HadithFavorites.key, '10,20');
      await b.kv.setString(HadithFavorites.key, '30');
      await a.kv.setString(
        FiqhReadingController.key,
        '{"favorites":["a"],"history":["a","b"],"fontScale":1.4}',
      );
      await b.kv.setString(
        FiqhReadingController.key,
        '{"favorites":[],"history":["c"],"fontScale":1.0}',
      );
      await meet();
      for (final (phone, scale) in [(a, 1.4), (b, 1.0)]) {
        expect(HadithFavorites.parse(phone.kv.getString(HadithFavorites.key)), {
          '10',
          '20',
          '30',
        });
        final fiqh = phone.json(FiqhReadingController.key);
        expect(fiqh['favorites'], ['a']);
        expect({...fiqh['history']! as List}, {'a', 'b', 'c'});
        expect(fiqh['fontScale'], scale);
      }
    });

    test('the name chosen earlier replaces the one Google gave', () async {
      await a.kv.setString(AccountName.key, 'أبو أحمد');
      await a.sync();
      await b.kv.setString(AccountName.key, 'From Google');
      await b.sync();
      await a.sync();
      expect(a.kv.getString(AccountName.key), 'أبو أحمد');
      expect(b.kv.getString(AccountName.key), 'أبو أحمد');
    });

    test('text that cannot be read is neither uploaded nor replaced', () async {
      await a.kv.setString(LocalQuranBookmarks.key, 'broken');
      await LocalQuranBookmarks(b.kv)
          .add(AyahRef(editionId: 'hafs', surah: 1, ayah: 1));
      await b.sync();
      await a.sync();
      expect(a.kv.getString(LocalQuranBookmarks.key), 'broken');
      await a.sync();
      expect(server.rows.values.where((row) => row.data == null), isEmpty);
    });

    test('a removal noticed offline keeps its time', () async {
      await a.kv.setString(HadithFavorites.key, '10');
      await meet();
      await a.kv.setString(HadithFavorites.key, '');
      server.offline = true;
      await a.look();
      await expectLater(a.sync(), throwsStateError);
      server.offline = false;
      await a.sync();
      await b.sync();
      expect(b.kv.getString(HadithFavorites.key), '');
    });
  });

  test('nothing private to the phone is ever uploaded', () async {
    await a.kv.setString('worship.city.v1', 'cairo');
    await a.kv.setString(DailyReadingPlanController.key, 'm|20|3');
    await a.sync();
    expect('${server.rows}', isNot(contains('cairo')));
    expect(server.rows.keys.map((key) => key.kind), ['khatma_plan']);
  });

  test('a compound first name is greeted whole', () {
    expect(givenName('عبد الرحمن السعيد'), 'عبد الرحمن');
    expect(givenName('محمد علي'), 'محمد');
    expect(givenName('Abdul Rahman'), 'Abdul Rahman');
  });
}
