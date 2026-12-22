import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/prayer/domain/prayer_schedule.dart';
import 'package:madar_al_huda/features/qibla/domain/qibla_bearing.dart';
import 'package:madar_al_huda/features/worship_log/data/worship_log_store.dart';
import 'package:madar_al_huda/features/worship_log/domain/sunnah_now.dart';
import 'package:madar_al_huda/features/worship_log/domain/worship_log.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../helpers/places.dart';

void main() {
  final day = DateTime(2026, 12, 22);

  group('store', () {
    late Directory folder;
    late String path;
    setUp(() async {
      folder = await Directory.systemTemp.createTemp('worship-log');
      sqfliteFfiInit();
      path = '${folder.path}/worship_log.db';
    });
    tearDown(() => folder.delete(recursive: true));

    Future<WorshipLogStore> open([String? file]) async {
      final store = await WorshipLogStore.open(
        databaseFactoryFfiNoIsolate,
        file ?? path,
      );
      addTearDown(store.close);
      return store;
    }

    final fajr = (
      LogKind.prayer,
      WorshipLog.prayerKey(DateTime(2026, 12, 22), PrayerSlot.fajr),
    );

    test(
      'a mark survives reopening, and a removed one is remembered',
      () async {
        var store = await open();
        await store.put(fajr, PrayerMark.late.name);
        await store.close();
        store = await open();
        expect(
          (await store.load()).prayer(day, PrayerSlot.fajr),
          PrayerMark.late,
        );
        await store.put(fajr, null);
        expect((await store.load()).records, isEmpty);
        expect((await store.records()).single.deleted, isTrue);
      },
    );

    test('the later change wins when two phones meet', () async {
      final mine = await open();
      final other = await open('${folder.path}/other.db');
      final early = DateTime.utc(2026, 12, 22, 8);
      await mine.put(fajr, PrayerMark.missed.name, now: early);
      await other.put(
        fajr,
        PrayerMark.late.name,
        now: early.add(const Duration(minutes: 1)),
      );
      expect(await mine.merge(await other.records()), 1);
      expect((await mine.load()).prayer(day, PrayerSlot.fajr), PrayerMark.late);
      // The older one does not come back, and a second merge does nothing.
      await other.put(fajr, PrayerMark.missed.name, now: early);
      expect(await mine.merge(await other.records()), 0);
      expect((await mine.load()).prayer(day, PrayerSlot.fajr), PrayerMark.late);
    });

    test('make-up counts from two phones add up', () async {
      final mine = await open();
      final other = await open('${folder.path}/other.db');
      await mine.put((LogKind.qada, 'fajr/1'), '3');
      await other.put((LogKind.qada, 'fajr/2'), '2');
      await other.put((LogKind.qada, 'fast/3'), '7');
      await mine.merge(await other.records());
      final log = await mine.load();
      expect((log.owed(Qada.fajr), log.owed(Qada.fast)), (5, 7));
    });

    test('an unreadable file is set aside, not deleted', () async {
      File(path).writeAsStringSync('not a database' * 200);
      final store = await open();
      expect((await store.load()).records, isEmpty);
      expect(File(store.recoveredFrom!).existsSync(), isTrue);
    });
  });

  test('an excused day counts no prayer, and nothing is owed below zero', () {
    var log = WorshipLog.empty;
    for (final slot in dailyPrayers) {
      log = log.withRecord((
        LogKind.prayer,
        WorshipLog.prayerKey(day, slot),
      ), PrayerMark.congregation.name);
    }
    expect(log.prayedOn(day), 5);
    expect(log.summary([day])[PrayerMark.congregation], 5);
    log = log.withRecord((LogKind.excuse, logDay(day)), 'yes');
    expect(log.summary([day])[PrayerMark.congregation], 0);
    log = log.withRecord((LogKind.qada, 'asr/1'), '-4');
    expect(log.owed(Qada.asr), 0);
  });

  test('the estimate counts lunar years without the excused days', () {
    expect(estimateDays(years: 1, months: 0), 354);
    expect(
      estimateDays(years: 1, months: 2, excusedPerMonth: 7),
      354 + 59 - 98,
    );
    expect(estimateDays(years: 0, months: 1, excusedPerMonth: 30), 0);
  });

  group('sunnahs of the time', () {
    final cairo = placeOf(ManualCity.cairo);
    List<String> merits(DateTime utc) => [
      for (final hint in sunnahsNow(
        schedule: PrayerSchedule.calculate(
          place: cairo,
          now: utc,
          hanafi: false,
        ),
        yesterday: PrayerSchedule.calculate(
          place: cairo,
          now: utc.subtract(const Duration(days: 1)),
          hanafi: false,
        ),
        now: utc,
      ))
        hint.merit,
    ];

    // Cairo is at UTC+2 in winter; 22 December 2026 is 13 Rajab.
    test('follow the day', () {
      expect(merits(DateTime.utc(2026, 12, 22, 8)), ['sunnah-duha']);
      expect(merits(DateTime.utc(2026, 12, 22, 11)), ['sunnah-rawatib']);
      expect(merits(DateTime.utc(2026, 12, 22, 19)), [
        'sunnah-rawatib',
        'sunnah-witr',
        'sunnah-fast-white-days',
        'last-verses-at-night',
      ]);
    });

    test('the last third of the night belongs to the day before', () {
      final night = DateTime.utc(2026, 12, 22, 1, 30);
      expect(merits(night).take(2), ['sunnah-night-prayer', 'sunnah-witr']);
      expect(
        logDayAt(
          PrayerSchedule.calculate(place: cairo, now: night, hanafi: false),
          night,
        ),
        DateTime(2026, 12, 21),
      );
    });

    test('Friday brings Al-Kahf and leaves out the Dhuhr sunnah', () {
      final friday = merits(DateTime.utc(2026, 12, 25, 11));
      expect(friday, ['sunnah-kahf', 'salawat-on-friday']);
    });
  });
}
