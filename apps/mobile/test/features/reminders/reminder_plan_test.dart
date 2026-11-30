import 'package:flutter/services.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_day.dart';
import 'package:madar_al_huda/features/prayer/domain/iqama.dart';
import 'package:madar_al_huda/features/prayer/domain/prayer_schedule.dart';
import 'package:madar_al_huda/features/qibla/domain/qibla_bearing.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_edition.dart';
import 'package:madar_al_huda/features/reminders/application/reminder_sync.dart';
import 'package:madar_al_huda/features/reminders/domain/reminder_plan.dart';
import 'package:madar_al_huda/features/reminders/domain/reminder_settings.dart';

import '../../helpers/places.dart';

final class TestReminderTexts implements ReminderTexts {
  @override
  String prayerName(PrayerSlot slot) => slot.name;
  @override
  String adhanTitle(String prayer) => 'adhan $prayer';
  @override
  String adhanBody(String prayer) => 'body $prayer';
  @override
  String beforePrayerTitle(String prayer, int minutes) => '$minutes $prayer';
  @override
  String beforeIqamaTitle(String prayer) => 'iqama $prayer';
  @override
  String get beforeIqamaBody => 'iqama';
  @override
  String afterPrayerTitle(String prayer) => 'after $prayer';
  @override
  String get afterPrayerBody => 'after';
  @override
  String get morningTitle => 'morning';
  @override
  String get eveningTitle => 'evening';
  @override
  String get bedtimeTitle => 'bedtime';
  @override
  String get adhkarBody => 'adhkar';
  @override
  String get kahfTitle => 'kahf';
  @override
  String get kahfBody => 'kahf body';
  @override
  String get duaTitle => 'dua';
  @override
  String get hadithTitle => 'hadith';
  @override
  String get suhoorTitle => 'suhoor';
  @override
  String get suhoorBody => 'suhoor body';
  @override
  String get iftarTitle => 'iftar';
  @override
  String get iftarBody => 'iftar body';
  @override
  String fastingTitle(FastingDay day) => 'fast ${day.name}';
  @override
  String get fastingBody => 'fast body';
}

PrayerSchedule _dubai(DateTime day) => PrayerSchedule.calculate(
  place: placeOf(ManualCity.dubai),
  now: day,
  hanafi: false,
);

void main() {
  TestWidgetsFlutterBinding.ensureInitialized();
  // Monday 23 November 2026, 07:00 in Dubai (03:00 UTC).
  final now = DateTime.utc(2026, 11, 23, 3);
  const duas = [
    (text: 'first', source: 'A'),
    (text: 'second', source: 'B'),
    (text: 'third', source: 'C'),
  ];

  List<PlannedReminder> plan(ReminderSettings settings, {int days = 7}) =>
      planReminders(
        settings: settings,
        scheduleOn: _dubai,
        now: now,
        texts: TestReminderTexts(),
        duas: duas,
        days: days,
      );

  test('nothing is planned until the user opts in', () {
    expect(plan(const ReminderSettings()), isEmpty);
  });

  test('adhan reminders fall on prayer times and skip those already past', () {
    final today = _dubai(now);
    final reminders = plan(const ReminderSettings(adhan: true), days: 1);
    // Fajr (about 05:20) has passed at 07:00; four prayers remain today.
    expect(reminders.map((r) => r.title), [
      'adhan dhuhr',
      'adhan asr',
      'adhan maghrib',
      'adhan isha',
    ]);
    final dhuhr = today.today.firstWhere((e) => e.slot == PrayerSlot.dhuhr);
    expect(reminders.first.time, dhuhr.time);
    expect(reminders.every((r) => r.route == AppRoutes.prayerTimes), isTrue);
  });

  test('iqama reminders come two minutes before each iqama', () {
    final today = _dubai(now);
    final offsets = IqamaOffsets.forCountry('AE');
    final reminders = planReminders(
      settings: const ReminderSettings(beforeIqama: true),
      scheduleOn: _dubai,
      now: now,
      texts: TestReminderTexts(),
      iqama: offsets,
      days: 1,
    );
    expect(reminders.map((r) => r.title), [
      'iqama dhuhr',
      'iqama asr',
      'iqama maghrib',
      'iqama isha',
    ]);
    final asr = today.today.firstWhere((e) => e.slot == PrayerSlot.asr);
    expect(reminders[1].time, asr.time.add(const Duration(minutes: 20 - 2)));
    // Without iqama times nothing is planned.
    expect(plan(const ReminderSettings(beforeIqama: true)), isEmpty);
  });

  test('no iqama reminder for the Friday prayer', () {
    // Friday 27 November 2026.
    final friday = DateTime.utc(2026, 11, 27, 3);
    final reminders = planReminders(
      settings: const ReminderSettings(beforeIqama: true),
      scheduleOn: _dubai,
      now: friday,
      texts: TestReminderTexts(),
      iqama: IqamaOffsets.forCountry('AE'),
      days: 1,
    );
    expect(reminders.map((r) => r.title), isNot(contains('iqama dhuhr')));
    expect(reminders.map((r) => r.title), contains('iqama asr'));
  });

  test('prayer reminders carry a verse under the prayer title', () {
    final reminders = planReminders(
      settings: const ReminderSettings(adhan: true, beforePrayer: true),
      scheduleOn: _dubai,
      now: now,
      texts: TestReminderTexts(),
      prayerVerses: const [
        (text: 'verse one', source: 'S 1'),
        (text: 'verse two', source: 'S 2'),
      ],
      days: 1,
    );
    expect(reminders, isNotEmpty);
    for (final reminder in reminders) {
      expect(reminder.title, isNot(contains('verse')));
      expect(reminder.body, matches(RegExp(r'^﴿verse (one|two)﴾ S [12]$')));
    }
    // Without the Mushaf, the plain line stays.
    expect(
      plan(const ReminderSettings(adhan: true), days: 1).first.body,
      'body dhuhr',
    );
  });

  test('prayer verses come from the Mushaf without the basmala', () async {
    final edition = await MushafEdition.load(rootBundle);
    final verses = prayerVerses(edition, 'ar');
    expect(verses, hasLength(prayerVerseRefs.length));
    final believers = verses.firstWhere((v) => v.source.startsWith('المؤمنون'));
    expect(believers.text, startsWith('قَدْ'));
    expect(believers.source, 'المؤمنون ١–٢');
  });

  test('ids stay unique and stable across a week', () {
    const all = ReminderSettings(
      adhan: true,
      beforePrayer: true,
      morning: true,
      evening: true,
      afterPrayer: true,
      bedtime: true,
      kahf: true,
      dailyDua: true,
      duaEveryHours: 3,
    );
    final first = plan(all);
    final ids = first.map((r) => r.id).toList();
    expect(ids.toSet(), hasLength(ids.length));
    expect(plan(all).map((r) => r.id), ids);
  });

  test('supplication reminders respect quiet hours', () {
    final reminders = plan(
      const ReminderSettings(duaEveryHours: 5),
      days: 1,
    ).where((r) => r.kind == ReminderKind.dua);
    // From 09:00 every 5 hours, before 23:00: 09:00, 14:00, 19:00.
    expect(reminders.map((r) => r.time.hour), [9, 14, 19]);
    expect(reminders.map((r) => r.route).toSet(), {AppRoutes.quranDuas});
  });

  test(
    'daily and three-hour dua reminders keep the recording with its text',
    () {
      const ids = ['first', 'second', 'third'];
      const sounds = <String, String>{
        'first': 'Library-11111111111111111111111111111111.mp3',
        'second': 'Library-22222222222222222222222222222222.mp3',
      };
      final reminders = planReminders(
        settings: const ReminderSettings(dailyDua: true, duaEveryHours: 3),
        scheduleOn: _dubai,
        now: now,
        texts: TestReminderTexts(),
        duas: duas,
        duaIds: ids,
        duaSounds: sounds,
        days: 1,
      );
      expect(reminders.map((r) => r.time.hour), [8, 9, 12, 15, 18, 21]);
      for (final reminder in reminders) {
        final route = Uri.parse(reminder.route);
        final id = route.queryParameters['dua']!;
        final dua = duas[ids.indexOf(id)];
        expect(route.path, AppRoutes.listeningDuas);
        expect(reminder.body, '${dua.text} · ${dua.source}');
        expect(reminder.sound, sounds[id]);
      }
      expect(reminders.any((r) => r.sound == null), isTrue);
      expect(reminders.any((r) => r.sound != null), isTrue);
    },
  );

  test('three-hour dua reminders continue overnight outside quiet hours', () {
    final reminders = planReminders(
      settings: const ReminderSettings(
        duaEveryHours: 3,
        quietStartMinutes: 0,
        quietEndMinutes: 0,
      ),
      scheduleOn: _dubai,
      now: DateTime.utc(2026, 11, 22, 20, 1),
      texts: TestReminderTexts(),
      duas: duas,
      days: 2,
    );
    final hours = reminders.map((r) => r.time.hour);
    expect(hours, [3, 6, 9, 12, 15, 18, 21, 0, 3, 6, 9, 12, 15, 18, 21]);
  });

  group('hadith of the day', () {
    final ids = [for (var i = 0; i < 42; i++) 'hadeethenc:${66510 + i}'];
    final titles = {for (final id in ids) id: 'title of $id'};

    List<PlannedReminder> hadithPlan(
      ReminderSettings settings, {
      List<String>? hadithIds,
      Map<String, String>? hadithTitles,
      int days = 10,
    }) => planReminders(
      settings: settings,
      scheduleOn: _dubai,
      now: now,
      texts: TestReminderTexts(),
      duas: duas,
      hadithIds: hadithIds ?? ids,
      hadithTitles: hadithTitles ?? titles,
      days: days,
    );

    test('is off until the user opts in', () {
      expect(hadithPlan(const ReminderSettings()), isEmpty);
      expect(const ReminderSettings(hadithOfDay: true).anyEnabled, isTrue);
      expect(
        ReminderSettings.decode(
          const ReminderSettings(hadithOfDay: true).encode(),
        ).hadithOfDay,
        isTrue,
      );
      expect(ReminderSettings.decode('{}').hadithOfDay, isFalse);
    });

    test('one a day at 08:30, the same hadith the home page shows', () {
      final reminders = hadithPlan(const ReminderSettings(hadithOfDay: true))
          .where((r) => r.kind == ReminderKind.hadith)
          .toList();
      expect(reminders, hasLength(10));
      for (final r in reminders) {
        final day = DateTime(r.time.year, r.time.month, r.time.day);
        final id = hadithOfTheDay(day, ids)!;
        expect(r.title, 'hadith');
        expect(r.body, titles[id]);
        expect(r.time.hour, 8);
        expect(r.time.minute, 30);
        expect(Uri.parse(r.route).path, AppRoutes.hadith);
        expect(Uri.parse(r.route).queryParameters['open'], id);
      }
      // Never the same hadith two days running.
      for (var i = 1; i < reminders.length; i++) {
        expect(reminders[i].route, isNot(reminders[i - 1].route));
      }
    });

    test('follows the device calendar when the plan is in another zone', () {
      // Dubai is ahead of Los Angeles: 08:30 on 5 December in Dubai is the
      // evening of 4 December on a phone set to Los Angeles, where the home
      // card still shows the hadith of the 4th.
      final reminders = planReminders(
        settings: const ReminderSettings(hadithOfDay: true),
        scheduleOn: _dubai,
        deviceZone: PrayerSchedule.zone('America/Los_Angeles'),
        now: now,
        texts: TestReminderTexts(),
        duas: duas,
        hadithIds: ids,
        hadithTitles: titles,
        days: 10,
      ).where((r) => r.kind == ReminderKind.hadith);
      expect(reminders, isNotEmpty);
      for (final r in reminders) {
        final onPhone = r.time.toUtc().subtract(const Duration(hours: 8));
        final card = hadithOfTheDay(
          DateTime(onPhone.year, onPhone.month, onPhone.day),
          ids,
        )!;
        expect(Uri.parse(r.route).queryParameters['open'], card);
      }
    });

    test('nothing is planned without installed books or a readable title', () {
      const on = ReminderSettings(hadithOfDay: true);
      expect(hadithPlan(on, hadithIds: const []), isEmpty);
      expect(hadithPlan(on, hadithTitles: const {}), isEmpty);
    });

    test('quiet hours skip it', () {
      final reminders = hadithPlan(
        const ReminderSettings(
          hadithOfDay: true,
          quietStartMinutes: 8 * 60,
          quietEndMinutes: 9 * 60,
        ),
      );
      expect(reminders, isEmpty);
    });

    test('ids stay unique with the other reminders', () {
      final all = hadithPlan(
        const ReminderSettings(hadithOfDay: true, dailyDua: true, adhan: true),
      );
      expect({for (final r in all) r.id}, hasLength(all.length));
    });
  });

  test('remembrance reminders open their adhkar group', () {
    final routes = {
      for (final r in plan(
        const ReminderSettings(morning: true, evening: true, bedtime: true),
        days: 2,
      ))
        r.kind: r.route,
    };
    expect(routes[ReminderKind.morning], AppRoutes.adhkarGroup('morning'));
    expect(routes[ReminderKind.evening], AppRoutes.adhkarGroup('evening'));
    expect(routes[ReminderKind.bedtime], AppRoutes.adhkarGroup('bedtime'));
  });

  test('Surat Al-Kahf is reminded on Fridays only', () {
    final kahf = plan(const ReminderSettings(kahf: true))
        .where((r) => r.kind == ReminderKind.kahf)
        .toList();
    expect(kahf, hasLength(1));
    expect(kahf.single.time.weekday, DateTime.friday);
    expect(kahf.single.route, AppRoutes.verse(18, 1));
  });

  test('settings survive a round trip and reject bad values', () {
    const settings = ReminderSettings(
      adhan: true,
      duaEveryHours: 5,
      bedtimeMinutes: 23 * 60,
    );
    final decoded = ReminderSettings.decode(settings.encode());
    expect(decoded.adhan, isTrue);
    expect(decoded.duaEveryHours, 5);
    expect(decoded.bedtimeMinutes, 23 * 60);
    expect(
      ReminderSettings.decode('{"duaEveryHours": 4, "adhan": "yes"}')
          .duaEveryHours,
      0,
    );
    expect(ReminderSettings.decode('not json').anyEnabled, isFalse);
  });

  group('when reminders are planned again', () {
    const renew = Duration(hours: 6);
    final planned = DateTime(2026, 12, 5, 22);
    final offset = planned.timeZoneOffset;

    bool stale(DateTime at, {Duration? plannedOffset}) => reminderPlanIsStale(
      plannedAt: planned,
      plannedOffset: plannedOffset ?? offset,
      now: at,
      renewAfter: renew,
    );

    test('not within the same day', () {
      expect(stale(DateTime(2026, 12, 5, 23, 30)), isFalse);
    });

    test('after midnight, even a few minutes after', () {
      expect(stale(DateTime(2026, 12, 6, 0, 5)), isTrue);
    });

    test('after a long time or when the time zone offset changed', () {
      expect(stale(planned.add(const Duration(hours: 7))), isTrue);
      expect(
        stale(
          DateTime(2026, 12, 5, 23),
          plannedOffset: offset + const Duration(hours: 3),
        ),
        isTrue,
      );
    });
  });
}
