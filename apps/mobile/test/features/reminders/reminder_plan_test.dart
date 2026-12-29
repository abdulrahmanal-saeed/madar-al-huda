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
import 'package:madar_al_huda/features/worship/data/khatma.dart';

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
  String get separator => ' · ';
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
  @override
  String get prayerTimesAction => 'times';
  @override
  String get logPrayerAction => 'log';
  @override
  String get openMushafAction => 'mushaf';
  @override
  String get laterAction => 'later';
  @override
  String get continueReadingAction => 'continue';
  @override
  String get startReviewAction => 'review';
  @override
  String get wirdTitle => 'wird';
  @override
  String wirdBody(int pages) => '$pages pages';
  @override
  String get reviewTitle => 'review';
  @override
  String reviewBody(int cards) => '$cards cards';
  @override
  String streakTitle(int days) => 'streak $days';
  @override
  String get streakBody => 'streak body';
  @override
  String get ayahTitle => 'ayah';
  @override
  String get jumuahTitle => 'jumuah';
  @override
  String get jumuahBody => 'jumuah body';
  @override
  String get fridayHourTitle => 'friday hour';
  @override
  String get fridayHourBody => 'friday hour body';
  @override
  String get qiyamTitle => 'qiyam';
  @override
  String get qiyamBody => 'qiyam body';
  @override
  String get duhaTitle => 'duha';
  @override
  String get duhaBody => 'duha body';
  @override
  String seasonTitle(SeasonDay day) => 'season ${day.name}';
  @override
  String seasonBody(SeasonDay day) => 'season body';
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

  test('Friday sermons opt-in opens Minbar on Thursday evening', () {
    final event = plan(const ReminderSettings(minbar: true)).single;
    expect(event.kind, ReminderKind.minbar);
    expect(event.time.weekday, DateTime.thursday);
    expect(event.time.hour, 19);
    expect(event.route, AppRoutes.minbar);
  });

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

  test('every verse of the day is in the Mushaf', () async {
    final edition = await MushafEdition.load(rootBundle);
    final verses = mushafVerses(edition, 'ar', dailyVerseRefs);
    expect(verses, hasLength(dailyVerseRefs.length));
    final hijr = verses.first;
    expect(hijr.source, 'الحجر ٩');
    // Letters only: the Mushaf orders some marks differently.
    final letters = hijr.text.replaceAll(
      RegExp('[\u064B-\u065F\u0670\u06D6-\u06ED\u0640]'),
      '',
    );
    expect(letters, startsWith('إنا نحن نزلنا'));
    expect((hijr.surah, hijr.ayah), (15, 9));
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

  test('each kind has a channel family, a colour and an icon', () {
    for (final kind in ReminderKind.values) {
      expect(kind.icon, startsWith('reminder_'));
      expect([
        reminderOrange,
        reminderViolet,
        reminderDeepViolet,
      ], contains(kind.accent));
    }
    expect(ReminderKind.adhan.family, ReminderFamily.prayer);
    expect(ReminderKind.morning.family, ReminderFamily.adhkar);
    expect(ReminderKind.kahf.family, ReminderFamily.quran);
    expect(ReminderKind.hadith.family, ReminderFamily.dua);
    expect(ReminderKind.iftar.family, ReminderFamily.fasting);
  });

  test(
    'the adhan follows the ringtone, and Fajr is heard on a silent phone',
    () {
      Map<String, bool> ringer(ReminderSettings settings) => {
        for (final reminder in plan(settings, days: 2))
          if (reminder.kind == ReminderKind.adhan)
            reminder.title: reminder.ringer,
      };
      expect(ringer(const ReminderSettings(adhan: true)), {
        'adhan dhuhr': true,
        'adhan asr': true,
        'adhan maghrib': true,
        'adhan isha': true,
        'adhan fajr': false,
      });
      final swapped = ringer(
        const ReminderSettings(
          adhan: true,
          adhanOverSilent: true,
          fajrOverSilent: false,
        ),
      );
      expect(swapped['adhan fajr'], isTrue);
      expect(swapped['adhan dhuhr'], isFalse);
      // Settings saved before the choice existed take the defaults.
      final old = ReminderSettings.decode('{"adhan": true}');
      expect((old.adhanOverSilent, old.fajrOverSilent), (false, true));
      final saved = ReminderSettings.fromJson(
        old.copyWith(adhanOverSilent: true, fajrOverSilent: false).toJson(),
      );
      expect((saved.adhanOverSilent, saved.fajrOverSilent), (true, false));
      // The other reminders keep the alarm volume.
      expect(
        plan(
          const ReminderSettings(beforePrayer: true, morning: true),
          days: 1,
        ).any((reminder) => reminder.ringer),
        isFalse,
      );
    },
  );

  test('the adhan offers the prayer times and the prayer log', () {
    final adhan = plan(const ReminderSettings(adhan: true), days: 1).first;
    expect(adhan.actions, [
      (label: 'times', route: AppRoutes.prayerTimes),
      (label: 'log', route: AppRoutes.progress),
    ]);
    expect(adhan.later, isNull);
    final before = plan(const ReminderSettings(beforePrayer: true)).first;
    expect(before.actions, isEmpty);
    expect(before.later, isNull);
  });

  test('Surat Al-Kahf opens the Mushaf and can come back later', () {
    final kahf = plan(const ReminderSettings(kahf: true)).single;
    expect(kahf.actions, [(label: 'mushaf', route: AppRoutes.verse(18, 1))]);
    expect(kahf.later, 'later');
  });

  group('Quran and learning', () {
    ReminderProgress progress({
      int wirdToday = 0,
      int wirdDaily = 0,
      int readToday = 0,
      int streak = 0,
      List<int> reviewsDue = const [],
    }) => (
      wirdToday: wirdToday,
      wirdDaily: wirdDaily,
      readToday: readToday,
      streak: streak,
      reviewsDue: reviewsDue,
      reviewRoute: AppRoutes.academyReview,
    );

    List<PlannedReminder> learning(
      ReminderSettings settings,
      ReminderProgress state, {
      List<ReminderVerse> verses = const [],
      int days = 3,
    }) => planReminders(
      settings: settings,
      scheduleOn: _dubai,
      now: now,
      texts: TestReminderTexts(),
      progress: state,
      dailyVerses: verses,
      days: days,
    );

    test('the wird skips today once its pages are read', () {
      final done = learning(
        const ReminderSettings(wird: true),
        progress(wirdToday: 0, wirdDaily: 20),
      );
      expect(done, hasLength(2));
      expect(done.first.time.day, now.day + 1);
      expect(done.first.time.hour, 21);
      expect(done.first.body, '20 pages');
      final left = learning(
        const ReminderSettings(wird: true),
        progress(wirdToday: 3, wirdDaily: 20),
      );
      expect(left.first.time.day, now.day);
      expect(left.first.body, '3 pages');
      expect(left.first.route, AppRoutes.dailyReading);
      expect(left.first.later, 'later');
    });

    test('the wird follows the chosen time', () {
      final reminders = learning(
        const ReminderSettings(wird: true, wirdMinutes: 18 * 60 + 15),
        progress(wirdToday: 5, wirdDaily: 5),
        days: 1,
      );
      expect(reminders.single.time.hour, 18);
      expect(reminders.single.time.minute, 15);
    });

    test('reviews come only on days with due cards', () {
      final reminders = learning(
        const ReminderSettings(review: true),
        progress(reviewsDue: [0, 4, 6]),
      );
      expect(reminders.map((r) => r.body), ['4 cards', '6 cards']);
      expect(reminders.first.time.hour, 16);
      expect(reminders.first.route, AppRoutes.academyReview);
    });

    test('the streak nudge waits for a streak worth keeping', () {
      expect(
        learning(const ReminderSettings(streak: true), progress(streak: 1)),
        isEmpty,
      );
      final unread = learning(
        const ReminderSettings(streak: true),
        progress(streak: 5),
      );
      expect(unread.single.title, 'streak 5');
      expect(unread.single.time.day, now.day);
      final read = learning(
        const ReminderSettings(streak: true),
        progress(streak: 6, readToday: 4),
      );
      expect(read.single.time.day, now.day + 1);
    });

    test('a verse each morning that opens the Mushaf', () {
      const verses = [
        (text: 'one', source: 'S 1', surah: 15, ayah: 9),
        (text: 'two', source: 'S 2', surah: 2, ayah: 152),
      ];
      final reminders = learning(
        const ReminderSettings(ayahOfDay: true),
        progress(),
        verses: verses,
        days: 3,
      ).where((r) => r.kind == ReminderKind.ayah).toList();
      // 07:00 today has passed at 07:00, so two mornings remain.
      expect(reminders, hasLength(2));
      expect(reminders.first.body, isNot(reminders.last.body));
      expect(reminders.first.actions.single.label, 'mushaf');
    });

    test('progress comes from the khatma goal or the daily session', () {
      final today = DateTime(2026, 11, 23, 10);
      final noGoal = reminderProgress(
        plan: (pagesPerSession: 10, pagesRead: 100),
        khatma: null,
        log: {'2026-11-23': 4},
        now: today,
        reviewsDue: const [],
        reviewRoute: AppRoutes.hadith,
      );
      expect(noGoal.wirdToday, 6);
      expect(noGoal.wirdDaily, 10);
      final goal = reminderProgress(
        plan: (pagesPerSession: 10, pagesRead: 0),
        khatma: KhatmaGoal(days: 30, start: DateTime(2026, 11, 23)),
        log: const {},
        now: today,
        reviewsDue: const [],
        reviewRoute: AppRoutes.hadith,
      );
      expect(goal.wirdToday, 21);
      expect(goal.wirdDaily, 21);
      final finished = reminderProgress(
        plan: (pagesPerSession: 10, pagesRead: 604),
        khatma: null,
        log: const {},
        now: today,
        reviewsDue: const [],
        reviewRoute: AppRoutes.hadith,
      );
      expect(finished.wirdToday, 0);
      expect(finished.wirdDaily, 0);
    });
  });

  group('Friday, night and seasons', () {
    test('Friday: an hour before the prayer and before Maghrib', () {
      final reminders = plan(const ReminderSettings(friday: true));
      final jumuah = reminders.where((r) => r.kind == ReminderKind.jumuah);
      final hour = reminders.where((r) => r.kind == ReminderKind.fridayHour);
      expect(jumuah, hasLength(1));
      expect(hour, hasLength(1));
      final friday = _dubai(jumuah.single.time);
      PrayerEvent slot(PrayerSlot s) =>
          friday.today.firstWhere((e) => e.slot == s);
      expect(jumuah.single.time.weekday, DateTime.friday);
      expect(
        jumuah.single.time,
        slot(PrayerSlot.dhuhr).time.subtract(const Duration(hours: 1)),
      );
      expect(
        hour.single.time,
        slot(PrayerSlot.maghrib).time.subtract(const Duration(minutes: 45)),
      );
    });

    test('qiyam falls in the last third between Maghrib and Fajr', () {
      final qiyam = plan(const ReminderSettings(qiyam: true), days: 1).single;
      final today = _dubai(now);
      final maghrib = today.today
          .firstWhere((e) => e.slot == PrayerSlot.maghrib)
          .time;
      final fajr = _dubai(now.add(const Duration(days: 1))).today
          .firstWhere((e) => e.slot == PrayerSlot.fajr)
          .time;
      expect(qiyam.time.isAfter(maghrib), isTrue);
      expect(qiyam.time.isBefore(fajr), isTrue);
      final night = fajr.difference(maghrib);
      expect(
        qiyam.time.difference(maghrib).inMinutes,
        closeTo(night.inMinutes * 2 / 3, 1),
      );
    });

    test('duha comes between sunrise and Dhuhr', () {
      final duha = plan(const ReminderSettings(duha: true), days: 1).single;
      final today = _dubai(now).today;
      final sunrise = today.firstWhere((e) => e.slot == PrayerSlot.sunrise);
      final dhuhr = today.firstWhere((e) => e.slot == PrayerSlot.dhuhr);
      expect(duha.time.isAfter(sunrise.time), isTrue);
      expect(duha.time.isBefore(dhuhr.time), isTrue);
    });

    test('seasons follow the civil Hijri calendar', () {
      SeasonDay? on(int y, int m, int d) => seasonOn(DateTime(y, m, d))?.season;
      // Civil Hijri 1448: 1 Dhul-Hijjah and its days, and 1 Shawwal.
      final days = {
        for (
          var d = DateTime(2027, 1, 1);
          d.isBefore(DateTime(2028, 1, 1));
          d = d.add(const Duration(days: 1))
        )
          d: seasonOn(d)?.season,
      }..removeWhere((_, season) => season == null);
      expect(
        days.values.where((s) => s == SeasonDay.lastTenNight),
        hasLength(5),
      );
      for (final season in [
        SeasonDay.dhulHijjah,
        SeasonDay.arafah,
        SeasonDay.eidFitr,
        SeasonDay.eidAdha,
        SeasonDay.ramadanSoon,
      ]) {
        expect(days.values.where((s) => s == season), hasLength(1));
      }
      final arafah = days.entries
          .firstWhere((e) => e.value == SeasonDay.arafah)
          .key;
      expect(on(arafah.year, arafah.month, arafah.day + 1), SeasonDay.eidAdha);
      final soon = days.entries
          .firstWhere((e) => e.value == SeasonDay.ramadanSoon)
          .key;
      final firstNight = days.entries
          .firstWhere((e) => e.value == SeasonDay.lastTenNight)
          .key;
      expect(firstNight.isAfter(soon), isTrue);
    });

    test('a season reminder is planned on its day', () {
      // 1 Dhul-Hijjah 1448 in the civil calendar.
      final start = DateTime.utc(2027, 5, 1, 3);
      final reminders = planReminders(
        settings: const ReminderSettings(seasons: true),
        scheduleOn: _dubai,
        now: start,
        texts: TestReminderTexts(),
        days: 60,
      );
      expect(
        reminders.map((r) => r.title),
        containsAll(['season dhulHijjah', 'season arafah', 'season eidAdha']),
      );
      final eid = reminders.firstWhere((r) => r.title == 'season eidAdha');
      final fajr = _dubai(eid.time).today
          .firstWhere((e) => e.slot == PrayerSlot.fajr)
          .time;
      expect(eid.time, fajr.add(const Duration(minutes: 20)));
    });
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

  group('journey reminder', () {
    const journey = (
      dueByDay: [1, 0, 2],
      title: 'journey title',
      body: 'journey body',
      route: '/journeys',
    );

    test('is off by default', () {
      expect(const ReminderSettings().journeys, isFalse);
      expect(
        planReminders(
          settings: const ReminderSettings(adhan: true),
          scheduleOn: _dubai,
          now: now,
          texts: TestReminderTexts(),
          journey: journey,
          days: 3,
        ).where((r) => r.kind == ReminderKind.journey),
        isEmpty,
      );
    });

    test('comes half an hour after Isha by default', () {
      final reminders = planReminders(
        settings: const ReminderSettings(journeys: true),
        scheduleOn: _dubai,
        now: now,
        texts: TestReminderTexts(),
        journey: journey,
        days: 3,
      );
      expect(reminders, hasLength(2));
      for (final reminder in reminders) {
        final schedule = _dubai(reminder.time).today;
        final isha = schedule.firstWhere((e) => e.slot == PrayerSlot.isha);
        expect(
          reminder.time.isAtSameMomentAs(
            isha.time.add(const Duration(minutes: 30)),
          ),
          isTrue,
        );
      }
    });

    test('comes only on days with a session due', () {
      final reminders = planReminders(
        settings: const ReminderSettings(
          journeys: true,
          journeyAfterIsha: false,
        ),
        scheduleOn: _dubai,
        now: now,
        texts: TestReminderTexts(),
        journey: journey,
        days: 3,
      );
      expect(reminders, hasLength(2));
      expect(reminders.map((r) => r.time.day), [23, 25]);
      expect(reminders.map((r) => r.time.hour), everyElement(20));
      expect(reminders.first.title, 'journey title');
      expect(reminders.first.body, 'journey body');
      expect(reminders.first.kind.family, ReminderFamily.learning);
    });

    test('respects quiet hours', () {
      final reminders = planReminders(
        settings: const ReminderSettings(
          journeys: true,
          journeyMinutes: 23 * 60 + 30,
          journeyAfterIsha: false,
        ),
        scheduleOn: _dubai,
        now: now,
        texts: TestReminderTexts(),
        journey: journey,
        days: 3,
      );
      expect(reminders, isEmpty);
    });

    test('keeps its time through a save', () {
      const settings = ReminderSettings(
        journeys: true,
        journeyMinutes: 600,
        journeyAfterIsha: false,
      );
      final decoded = ReminderSettings.decode(settings.encode());
      expect(decoded.journeys, isTrue);
      expect(decoded.journeyMinutes, 600);
      expect(decoded.journeyAfterIsha, isFalse);
      expect(decoded.anyEnabled, isTrue);
      // Settings saved before the choice existed follow Isha.
      expect(const ReminderSettings().journeyAfterIsha, isTrue);
    });
  });
}
