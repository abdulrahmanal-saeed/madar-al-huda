import 'package:timezone/timezone.dart' as tz;

import '../../../core/localization/civil_hijri_date.dart';
import '../../../core/routing/app_routes.dart';
import '../../hadith/domain/hadith_day.dart';
import '../../prayer/domain/iqama.dart';
import '../../prayer/domain/night_times.dart';
import '../../prayer/domain/prayer_schedule.dart';
import '../../ramadan/domain/ramadan.dart' show imsakMinutes;
import '../../worship/domain/worship_moment.dart';
import 'reminder_settings.dart';

enum ReminderKind {
  adhan,
  beforePrayer,
  beforeIqama,
  afterPrayer,
  morning,
  evening,
  bedtime,
  kahf,
  dailyDua,
  hadith,
  dua,
  suhoor,
  iftar,
  fasting,
  wird,
  review,
  streak,
  ayah,
  jumuah,
  fridayHour,
  qiyam,
  duha,
  season,
  journey,
  minbar,
}

/// A day of the Hijri year with its own reminder.
enum SeasonDay {
  dhulHijjah,
  arafah,
  eidFitr,
  eidAdha,
  lastTenNight,
  ramadanSoon,
}

/// The season reminder [day] gives, and when on that day (minutes after
/// midnight, or a prayer), from the civil Hijri calendar. Null on other
/// days. The evening of the 20th, 22nd… of Ramadan begins an odd night.
({SeasonDay season, PrayerSlot? slot, int minutes})? seasonOn(
  DateTime day, {
  int hijriAdjust = 0,
}) {
  final hijri = civilHijri(day, adjust: hijriAdjust);
  if (hijri == null) return null;
  final (:month, day: date, year: _) = hijri;
  return switch ((month, date)) {
    (12, 1) => (season: SeasonDay.dhulHijjah, slot: null, minutes: 9 * 60),
    (12, 9) => (season: SeasonDay.arafah, slot: PrayerSlot.dhuhr, minutes: 0),
    (10, 1) => (season: SeasonDay.eidFitr, slot: PrayerSlot.fajr, minutes: 20),
    (12, 10) => (season: SeasonDay.eidAdha, slot: PrayerSlot.fajr, minutes: 20),
    (9, 20 || 22 || 24 || 26 || 28) => (
      season: SeasonDay.lastTenNight,
      slot: PrayerSlot.isha,
      minutes: 60,
    ),
    (8, 28) => (season: SeasonDay.ramadanSoon, slot: null, minutes: 21 * 60),
    _ => null,
  };
}

/// The Android channel a reminder is posted on, so each family can be muted
/// on its own from the system settings.
enum ReminderFamily { prayer, adhkar, quran, learning, dua, fasting }

/// The look of a reminder: the circle colour and its icon (a drawable name
/// in the Android app).
extension ReminderKindStyle on ReminderKind {
  ReminderFamily get family => switch (this) {
    ReminderKind.adhan ||
    ReminderKind.beforePrayer ||
    ReminderKind.beforeIqama => ReminderFamily.prayer,
    ReminderKind.afterPrayer ||
    ReminderKind.morning ||
    ReminderKind.evening ||
    ReminderKind.bedtime => ReminderFamily.adhkar,
    ReminderKind.kahf ||
    ReminderKind.wird ||
    ReminderKind.ayah => ReminderFamily.quran,
    ReminderKind.review ||
    ReminderKind.streak ||
    ReminderKind.minbar ||
    ReminderKind.journey => ReminderFamily.learning,
    ReminderKind.jumuah ||
    ReminderKind.qiyam ||
    ReminderKind.duha => ReminderFamily.prayer,
    ReminderKind.fridayHour => ReminderFamily.dua,
    ReminderKind.season => ReminderFamily.fasting,
    ReminderKind.dailyDua ||
    ReminderKind.hadith ||
    ReminderKind.dua => ReminderFamily.dua,
    ReminderKind.suhoor ||
    ReminderKind.iftar ||
    ReminderKind.fasting => ReminderFamily.fasting,
  };

  /// Accent of the icon circle: orange for what happens now, deep violet for
  /// what comes soon, light violet for the rest.
  int get accent => switch (this) {
    ReminderKind.adhan ||
    ReminderKind.kahf ||
    ReminderKind.iftar ||
    ReminderKind.streak ||
    ReminderKind.jumuah ||
    ReminderKind.season => reminderOrange,
    ReminderKind.beforePrayer ||
    ReminderKind.beforeIqama ||
    ReminderKind.suhoor ||
    ReminderKind.review ||
    ReminderKind.qiyam => reminderDeepViolet,
    _ => reminderViolet,
  };

  String get icon => switch (this) {
    ReminderKind.adhan => 'reminder_bell',
    ReminderKind.beforePrayer => 'reminder_clock',
    ReminderKind.beforeIqama => 'reminder_mosque',
    ReminderKind.afterPrayer || ReminderKind.morning => 'reminder_sun',
    ReminderKind.evening || ReminderKind.bedtime => 'reminder_moon',
    ReminderKind.kahf => 'reminder_calendar',
    ReminderKind.dailyDua || ReminderKind.dua => 'reminder_heart',
    ReminderKind.hadith => 'reminder_book',
    ReminderKind.suhoor ||
    ReminderKind.iftar ||
    ReminderKind.fasting => 'reminder_moon',
    ReminderKind.wird => 'reminder_book',
    ReminderKind.review => 'reminder_cards',
    ReminderKind.streak => 'reminder_flame',
    ReminderKind.ayah => 'reminder_heart',
    ReminderKind.jumuah => 'reminder_mosque',
    ReminderKind.fridayHour => 'reminder_heart',
    ReminderKind.qiyam => 'reminder_moon',
    ReminderKind.duha => 'reminder_sun',
    ReminderKind.season => 'reminder_star',
    ReminderKind.minbar || ReminderKind.journey => 'reminder_book',
  };
}

const reminderOrange = 0xFFC43F23;
const reminderViolet = 0xFF6242CD;
const reminderDeepViolet = 0xFF2C2273;

/// Where the user stands in reading and review, read when the plan is made.
///
/// [wirdToday] is what is left of today's pages and [wirdDaily] the pages of
/// a later day (0 when nothing is planned). [reviewsDue] holds the cards due
/// on each day from today. [streak] counts today once something was read.
typedef ReminderProgress = ({
  int wirdToday,
  int wirdDaily,
  int readToday,
  int streak,
  List<int> reviewsDue,
  String reviewRoute,
});

/// A verse with its place in the Mushaf.
typedef ReminderVerse = ({String text, String source, int surah, int ayah});

/// A button on a reminder that opens [route].
typedef ReminderAction = ({String label, String route});

/// One notification to schedule.
class PlannedReminder {
  const PlannedReminder({
    required this.id,
    required this.time,
    required this.kind,
    required this.title,
    required this.body,
    required this.route,
    this.sound,
    this.ringer = false,
    this.actions = const [],
    this.later,
  });

  /// Buttons that open a screen, besides tapping the notification.
  final List<ReminderAction> actions;

  /// Label of a «later» button that shows the reminder again in two hours,
  /// once; null for none.
  final String? later;

  /// Stable per day and slot, so rescheduling replaces rather than duplicates.
  final int id;
  final tz.TZDateTime time;
  final ReminderKind kind;
  final String title;
  final String body;

  /// Screen opened when the notification is tapped.
  final String route;
  final String? sound;

  /// Heard as the ringtone is: at its volume, and not at all on a silent
  /// phone. The others use the alarm volume.
  final bool ringer;
}

/// Localized wording, supplied by the caller so planning stays testable.
abstract interface class ReminderTexts {
  String prayerName(PrayerSlot slot);
  String adhanTitle(String prayer);
  String adhanBody(String prayer);
  String beforePrayerTitle(String prayer, int minutes);
  String beforeIqamaTitle(String prayer);
  String get beforeIqamaBody;
  String afterPrayerTitle(String prayer);
  String get afterPrayerBody;
  String get morningTitle;
  String get eveningTitle;
  String get bedtimeTitle;
  String get adhkarBody;
  String get kahfTitle;
  String get kahfBody;
  String get duaTitle;
  String get hadithTitle;
  String get suhoorTitle;
  String get suhoorBody;
  String get iftarTitle;
  String get iftarBody;
  String fastingTitle(FastingDay day);
  String get fastingBody;

  /// Joins a supplication and its source: an Arabic comma in Arabic, where a
  /// middle dot next to digits reads as a zero.
  String get separator;

  /// Button labels.
  String get prayerTimesAction;
  String get logPrayerAction;
  String get openMushafAction;
  String get laterAction;
  String get continueReadingAction;
  String get startReviewAction;

  String get wirdTitle;
  String wirdBody(int pages);
  String get reviewTitle;
  String reviewBody(int cards);
  String streakTitle(int days);
  String get streakBody;
  String get ayahTitle;

  String get jumuahTitle;
  String get jumuahBody;
  String get fridayHourTitle;
  String get fridayHourBody;
  String get qiyamTitle;
  String get qiyamBody;
  String get duhaTitle;
  String get duhaBody;
  String seasonTitle(SeasonDay day);
  String seasonBody(SeasonDay day);
}

/// What the journey reminder needs: how many sessions are due on each day
/// from today, and a generic text that names no session, so nothing about
/// the learner's worship shows on the lock screen.
typedef JourneyReminder = ({
  List<int> dueByDay,
  String title,
  String body,
  String route,
});

/// Why a day is a recommended day to fast.
enum FastingDay { arafah, tasua, ashura, whiteDay, monday, thursday }

/// The voluntary fast that [day] offers, or null. Days on which fasting is
/// not allowed (the two Eids and the days of tashreeq) and Ramadan never
/// qualify. Uses the civil Hijri calendar.
FastingDay? fastingDayOn(
  DateTime day,
  ReminderSettings settings, {
  int hijriAdjust = 0,
}) {
  final hijri = civilHijri(day, adjust: hijriAdjust);
  if (hijri == null || hijri.month == 9) return null;
  final month = hijri.month;
  final date = hijri.day;
  final forbidden =
      (month == 10 && date == 1) || (month == 12 && date >= 10 && date <= 13);
  if (forbidden) return null;
  if (settings.fastOccasions) {
    if (month == 12 && date == 9) return FastingDay.arafah;
    if (month == 1 && date == 9) return FastingDay.tasua;
    if (month == 1 && date == 10) return FastingDay.ashura;
  }
  if (settings.fastWhiteDays && date >= 13 && date <= 15) {
    return FastingDay.whiteDay;
  }
  if (settings.fastMonThu) {
    if (day.weekday == DateTime.monday) return FastingDay.monday;
    if (day.weekday == DateTime.thursday) return FastingDay.thursday;
  }
  return null;
}

/// A supplication used in reminders, already in its final wording.
typedef ReminderDua = ({String text, String source});

const _obligatory = [
  PrayerSlot.fajr,
  PrayerSlot.dhuhr,
  PrayerSlot.asr,
  PrayerSlot.maghrib,
  PrayerSlot.isha,
];

/// Plans every enabled reminder from [now] for [days] days.
///
/// [scheduleOn] returns the prayer schedule for the local day containing the
/// given instant. Only reminders after [now] are returned, sorted by time.
/// [hijriAdjust] is the owner's shift of the Hijri calendar, in days.
List<PlannedReminder> planReminders({
  required ReminderSettings settings,
  required PrayerSchedule Function(DateTime day)? scheduleOn,
  tz.Location? deviceZone,
  required DateTime now,
  required ReminderTexts texts,
  List<ReminderDua> duas = const [],
  List<String> duaIds = const [],
  List<String> hadithIds = const [],
  Map<String, String> hadithTitles = const {},
  Map<String, String> duaSounds = const {},
  List<ReminderDua> prayerVerses = const [],
  ReminderProgress? progress,
  List<ReminderVerse> dailyVerses = const [],
  IqamaOffsets? iqama,
  JourneyReminder? journey,
  bool arabicMinbar = true,
  int hijriAdjust = 0,
  int days = 7,
}) {
  final planned = <PlannedReminder>[];
  if (!settings.anyEnabled) return planned;
  var dayStart =
      scheduleOn?.call(now).today.first.time ??
      tz.TZDateTime.from(now, deviceZone ?? tz.local);
  dayStart = tz.TZDateTime(
    dayStart.location,
    dayStart.year,
    dayStart.month,
    dayStart.day,
  );

  for (var day = 0; day < days; day++) {
    final date = tz.TZDateTime(
      dayStart.location,
      dayStart.year,
      dayStart.month,
      dayStart.day + day,
      12,
    );
    final schedule = scheduleOn?.call(date);
    final base = (day % 30) * 100 + 1000;
    tz.TZDateTime at(PrayerSlot slot) =>
        schedule!.today.firstWhere((event) => event.slot == slot).time;
    tz.TZDateTime clock(int minutes) => tz.TZDateTime(
      date.location,
      date.year,
      date.month,
      date.day,
      minutes ~/ 60,
      minutes % 60,
    );
    void add(
      int slot,
      tz.TZDateTime time,
      ReminderKind kind,
      String title,
      String body,
      String route, {
      String? sound,
      bool ringer = false,
      List<ReminderAction> actions = const [],
      String? later,
    }) {
      if (time.isAfter(now)) {
        planned.add(
          PlannedReminder(
            id: base + slot,
            time: time,
            kind: kind,
            title: title,
            body: body,
            route: route,
            sound: sound,
            ringer: ringer,
            actions: actions,
            later: later,
          ),
        );
      }
    }

    final prayerTimes = [
      (label: texts.prayerTimesAction, route: AppRoutes.prayerTimes),
    ];
    final logPrayer = (label: texts.logPrayerAction, route: AppRoutes.progress);

    // A verse about prayer under the title, different for each reminder;
    // without the Mushaf, a line that opens the prayer times.
    String prayerBody(String name, int seed) {
      if (prayerVerses.isEmpty) return texts.adhanBody(name);
      final verse = prayerVerses[seed % prayerVerses.length];
      return '﴿${verse.text}﴾ ${verse.source}';
    }

    if (schedule != null) {
      for (var i = 0; i < _obligatory.length; i++) {
        final slot = _obligatory[i];
        final name = texts.prayerName(slot);
        final time = at(slot);
        if (settings.adhan) {
          add(
            i,
            time,
            ReminderKind.adhan,
            texts.adhanTitle(name),
            prayerBody(name, day * 5 + i),
            AppRoutes.prayerTimes,
            sound: slot == PrayerSlot.fajr
                ? 'adhan_fajr'
                : settings.adhanVoice.sound,
            ringer: slot == PrayerSlot.fajr
                ? !settings.fajrOverSilent
                : !settings.adhanOverSilent,
            actions: [...prayerTimes, logPrayer],
          );
        }
        if (settings.beforePrayer) {
          add(
            10 + i,
            time.subtract(Duration(minutes: settings.beforePrayerMinutes)),
            ReminderKind.beforePrayer,
            texts.beforePrayerTitle(name, settings.beforePrayerMinutes),
            prayerBody(name, day * 5 + i + 3),
            AppRoutes.prayerTimes,
          );
        }
        if (settings.beforeIqama && iqama != null) {
          final event = schedule.today.firstWhere((e) => e.slot == slot);
          if (iqamaTime(event, iqama) case final at?) {
            add(
              50 + i,
              tz.TZDateTime.from(
                at.subtract(const Duration(minutes: 2)),
                time.location,
              ),
              ReminderKind.beforeIqama,
              texts.beforeIqamaTitle(name),
              texts.beforeIqamaBody,
              AppRoutes.prayerTimes,
            );
          }
        }
        if (settings.afterPrayer) {
          add(
            20 + i,
            time.add(const Duration(minutes: 10)),
            ReminderKind.afterPrayer,
            texts.afterPrayerTitle(name),
            texts.afterPrayerBody,
            AppRoutes.adhkarGroup(WorshipMoment.afterPrayer.groupId),
            actions: [logPrayer],
          );
        }
      }
      if (settings.morning) {
        add(
          30,
          at(PrayerSlot.fajr).add(const Duration(minutes: 30)),
          ReminderKind.morning,
          texts.morningTitle,
          texts.adhkarBody,
          AppRoutes.adhkarGroup(WorshipMoment.morning.groupId),
        );
      }
      if (settings.evening) {
        add(
          31,
          eveningReminderFor(schedule),
          ReminderKind.evening,
          texts.eveningTitle,
          texts.adhkarBody,
          AppRoutes.adhkarGroup(WorshipMoment.evening.groupId),
        );
      }
      if (settings.bedtime) {
        add(
          32,
          bedtimeFor(schedule, settings.bedtimeMinutes),
          ReminderKind.bedtime,
          texts.bedtimeTitle,
          texts.adhkarBody,
          AppRoutes.adhkarGroup(WorshipMoment.bedtime.groupId),
        );
      }
    }
    if (settings.minbar &&
        date.weekday == DateTime.thursday &&
        !_quiet(19 * 60, settings)) {
      add(
        98,
        clock(19 * 60),
        ReminderKind.minbar,
        arabicMinbar ? 'منبر الجمعة' : 'Friday sermons',
        arabicMinbar
            ? 'تصفّح خطب الجمعة واختر المنبر الذي تتابعه'
            : 'Browse Friday sermons and choose a source',
        AppRoutes.minbar,
      );
    }
    if (settings.kahf && date.weekday == DateTime.friday) {
      add(
        33,
        clock(10 * 60),
        ReminderKind.kahf,
        texts.kahfTitle,
        texts.kahfBody,
        AppRoutes.verse(18, 1),
        actions: [
          (label: texts.openMushafAction, route: AppRoutes.verse(18, 1)),
        ],
        later: texts.laterAction,
      );
    }
    if (schedule != null &&
        (settings.suhoor || settings.iftar) &&
        civilHijri(date, adjust: hijriAdjust)?.month == 9) {
      if (settings.suhoor) {
        add(
          35,
          at(PrayerSlot.fajr)
              .subtract(const Duration(minutes: imsakMinutes + 30)),
          ReminderKind.suhoor,
          texts.suhoorTitle,
          texts.suhoorBody,
          AppRoutes.ramadan,
        );
      }
      if (settings.iftar) {
        add(
          36,
          at(PrayerSlot.maghrib),
          ReminderKind.iftar,
          texts.iftarTitle,
          texts.iftarBody,
          AppRoutes.ramadan,
        );
      }
    }
    if (settings.fastMonThu ||
        settings.fastWhiteDays ||
        settings.fastOccasions) {
      final tomorrow = DateTime.utc(date.year, date.month, date.day + 1);
      final fast = fastingDayOn(tomorrow, settings, hijriAdjust: hijriAdjust);
      if (fast != null) {
        add(
          37,
          clock(21 * 60),
          ReminderKind.fasting,
          texts.fastingTitle(fast),
          texts.fastingBody,
          AppRoutes.home,
        );
      }
    }
    final dayNumber = DateTime.utc(
      date.year,
      date.month,
      date.day,
    ).difference(DateTime.utc(2026)).inDays;
    String duaRoute(int index) => index < duaIds.length
        ? Uri(
            path: AppRoutes.listeningDuas,
            queryParameters: {'dua': duaIds[index]},
          ).toString()
        : AppRoutes.quranDuas;
    String? duaSound(int index) =>
        index < duaIds.length ? duaSounds[duaIds[index]] : null;
    if (settings.dailyDua && duas.isNotEmpty && !_quiet(8 * 60, settings)) {
      final selection = dayNumber % duas.length;
      final dua = duas[selection];
      add(
        34,
        clock(8 * 60),
        ReminderKind.dailyDua,
        texts.duaTitle,
        '${dua.text}${texts.separator}${dua.source}',
        duaRoute(selection),
        sound: duaSound(selection),
      );
    }
    if (settings.hadithOfDay &&
        hadithIds.isNotEmpty &&
        !_quiet(8 * 60 + 30, settings)) {
      // The hadith the home page shows at the moment the notification
      // arrives: the page follows the device's calendar, while this plan may
      // be laid out in the prayer place's time zone, so the fire time is
      // read on the device's calendar.
      final fires = tz.TZDateTime.from(
        clock(8 * 60 + 30),
        deviceZone ?? tz.local,
      );
      final id = hadithOfTheDay(fires, hadithIds);
      final title = id == null ? null : hadithTitles[id];
      if (id != null && title != null && title.isNotEmpty) {
        add(
          38,
          clock(8 * 60 + 30),
          ReminderKind.hadith,
          texts.hadithTitle,
          title,
          Uri(path: AppRoutes.hadith, queryParameters: {'open': id}).toString(),
        );
      }
    }
    final duaInterval = settings.duaEveryHours;
    if (duaInterval > 0 && duas.isNotEmpty) {
      var index = 0;
      // Keep the 09:00 slot and extend its cadence before then. Quiet hours
      // decide which slots are skipped.
      for (
        var minutes = (9 % duaInterval) * 60;
        minutes < 24 * 60 && index < 10;
        minutes += duaInterval * 60
      ) {
        if (_quiet(minutes, settings)) continue;
        // Offset from the daily supplication so they differ on the same day.
        final selection = (dayNumber * 7 + index + 1) % duas.length;
        final dua = duas[selection];
        add(
          40 + index,
          clock(minutes),
          ReminderKind.dua,
          texts.duaTitle,
          '${dua.text}${texts.separator}${dua.source}',
          duaRoute(selection),
          sound: duaSound(selection),
        );
        index++;
      }
    }

    if (progress != null) {
      final pages = day == 0 ? progress.wirdToday : progress.wirdDaily;
      if (settings.wird && pages > 0) {
        add(
          60,
          clock(settings.wirdMinutes),
          ReminderKind.wird,
          texts.wirdTitle,
          texts.wirdBody(pages),
          AppRoutes.dailyReading,
          actions: [
            (label: texts.continueReadingAction, route: AppRoutes.dailyReading),
          ],
          later: texts.laterAction,
        );
      }
      final due = day < progress.reviewsDue.length
          ? progress.reviewsDue[day]
          : 0;
      if (settings.review && due > 0 && !_quiet(16 * 60, settings)) {
        add(
          61,
          clock(16 * 60),
          ReminderKind.review,
          texts.reviewTitle,
          texts.reviewBody(due),
          progress.reviewRoute,
          actions: [
            (label: texts.startReviewAction, route: progress.reviewRoute),
          ],
        );
      }
      // Today while nothing is read yet; tomorrow once today counts.
      final streakDay = progress.readToday == 0 ? 0 : 1;
      if (settings.streak &&
          progress.streak >= 2 &&
          day == streakDay &&
          !_quiet(20 * 60 + 30, settings)) {
        add(
          62,
          clock(20 * 60 + 30),
          ReminderKind.streak,
          texts.streakTitle(progress.streak),
          texts.streakBody,
          AppRoutes.dailyReading,
        );
      }
    }
    if (schedule != null) {
      if (settings.friday && date.weekday == DateTime.friday) {
        add(
          64,
          at(PrayerSlot.dhuhr).subtract(const Duration(hours: 1)),
          ReminderKind.jumuah,
          texts.jumuahTitle,
          texts.jumuahBody,
          AppRoutes.prayerTimes,
          actions: prayerTimes,
        );
        add(
          65,
          at(PrayerSlot.maghrib).subtract(const Duration(minutes: 45)),
          ReminderKind.fridayHour,
          texts.fridayHourTitle,
          texts.fridayHourBody,
          AppRoutes.quranDuas,
        );
      }
      if (settings.duha) {
        final sunrise = at(PrayerSlot.sunrise);
        add(
          67,
          sunrise.add(at(PrayerSlot.dhuhr).difference(sunrise) ~/ 2),
          ReminderKind.duha,
          texts.duhaTitle,
          texts.duhaBody,
          AppRoutes.prayerTimes,
        );
      }
      final nextDay = settings.qiyam
          ? scheduleOn?.call(date.add(const Duration(days: 1)))
          : null;
      if (nextDay != null) {
        add(
          66,
          NightTimes.between(schedule, nextDay).lastThird,
          ReminderKind.qiyam,
          texts.qiyamTitle,
          texts.qiyamBody,
          AppRoutes.quranDuas,
        );
      }
      if (settings.seasons) {
        if (seasonOn(date, hijriAdjust: hijriAdjust) case (
          :final season,
          :final slot,
          :final minutes,
        )) {
          add(
            68,
            slot == null
                ? clock(minutes)
                : at(slot).add(Duration(minutes: minutes)),
            ReminderKind.season,
            texts.seasonTitle(season),
            texts.seasonBody(season),
            switch (season) {
              SeasonDay.lastTenNight || SeasonDay.arafah => AppRoutes.quranDuas,
              SeasonDay.eidFitr || SeasonDay.eidAdha => AppRoutes.prayerTimes,
              SeasonDay.dhulHijjah || SeasonDay.ramadanSoon => AppRoutes.home,
            },
          );
        }
      }
    }
    // Half an hour after Isha by default, or the learner's fixed time.
    final journeyAt = settings.journeyAfterIsha && schedule != null
        ? at(PrayerSlot.isha).add(const Duration(minutes: 30))
        : clock(settings.journeyMinutes);
    if (journey != null &&
        settings.journeys &&
        day < journey.dueByDay.length &&
        journey.dueByDay[day] > 0 &&
        !_quiet(journeyAt.hour * 60 + journeyAt.minute, settings)) {
      add(
        70,
        journeyAt,
        ReminderKind.journey,
        journey.title,
        journey.body,
        journey.route,
      );
    }
    if (settings.ayahOfDay &&
        dailyVerses.isNotEmpty &&
        !_quiet(7 * 60, settings)) {
      final verse = dailyVerses[dayNumber % dailyVerses.length];
      final route = AppRoutes.verse(verse.surah, verse.ayah);
      add(
        63,
        clock(7 * 60),
        ReminderKind.ayah,
        texts.ayahTitle,
        '﴿${verse.text}﴾ ${verse.source}',
        route,
        actions: [(label: texts.openMushafAction, route: route)],
      );
    }
  }
  planned.sort((a, b) => a.time.compareTo(b.time));
  return planned;
}

bool _quiet(int minutes, ReminderSettings settings) {
  final start = settings.quietStartMinutes;
  final end = settings.quietEndMinutes;
  return start <= end
      ? minutes >= start && minutes < end
      : minutes >= start || minutes < end;
}
