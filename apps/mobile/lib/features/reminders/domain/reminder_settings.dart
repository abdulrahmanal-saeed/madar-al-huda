import 'dart:convert';

import '../../worship/domain/worship_moment.dart';

/// Which reminders the user turned on. Everything is off until the user
/// opts in, because each one needs Android's notification permission.
class ReminderSettings {
  const ReminderSettings({
    this.adhan = false,
    this.adhanVoice = AdhanVoice.alternate,
    this.adhanOverSilent = false,
    this.fajrOverSilent = true,
    this.prayerStatus = false,
    this.beforePrayer = false,
    this.beforePrayerMinutes = 15,
    this.beforeIqama = false,
    this.morning = false,
    this.evening = false,
    this.afterPrayer = false,
    this.bedtime = false,
    this.bedtimeMinutes = defaultBedtimeMinutes,
    this.kahf = false,
    this.minbar = false,
    this.dailyDua = false,
    this.hadithOfDay = false,
    this.duaEveryHours = 0,
    this.suhoor = false,
    this.iftar = false,
    this.fastMonThu = false,
    this.fastWhiteDays = false,
    this.fastOccasions = false,
    this.wird = false,
    this.wirdMinutes = defaultWirdMinutes,
    this.review = false,
    this.streak = false,
    this.ayahOfDay = false,
    this.friday = false,
    this.qiyam = false,
    this.duha = false,
    this.seasons = false,
    this.journeys = false,
    this.journeyMinutes = defaultJourneyMinutes,
    this.journeyAfterIsha = true,
    this.quietStartMinutes = 23 * 60,
    this.quietEndMinutes = 6 * 60,
  });

  factory ReminderSettings.fromJson(Map<String, Object?> data) {
    bool flag(String key) => data[key] == true;
    int number(String key, int fallback, int min, int max) {
      final value = data[key];
      return value is int && value >= min && value <= max ? value : fallback;
    }

    const day = 24 * 60 - 1;
    final every = data['duaEveryHours'];
    return ReminderSettings(
      adhan: flag('adhan'),
      adhanVoice:
          AdhanVoice.values
              .where((voice) => voice.name == data['adhanVoice'])
              .firstOrNull ??
          AdhanVoice.alternate,
      adhanOverSilent: flag('adhanOverSilent'),
      fajrOverSilent: data['fajrOverSilent'] != false,
      prayerStatus: flag('prayerStatus'),
      beforePrayer: flag('beforePrayer'),
      beforePrayerMinutes: number('beforePrayerMinutes', 15, 5, 60),
      beforeIqama: flag('beforeIqama'),
      morning: flag('morning'),
      evening: flag('evening'),
      afterPrayer: flag('afterPrayer'),
      bedtime: flag('bedtime'),
      bedtimeMinutes: number('bedtimeMinutes', defaultBedtimeMinutes, 0, day),
      kahf: flag('kahf'),
      minbar: flag('minbar'),
      dailyDua: flag('dailyDua'),
      hadithOfDay: flag('hadithOfDay'),
      duaEveryHours: every is int && duaIntervals.contains(every) ? every : 0,
      suhoor: flag('suhoor'),
      iftar: flag('iftar'),
      fastMonThu: flag('fastMonThu'),
      fastWhiteDays: flag('fastWhiteDays'),
      fastOccasions: flag('fastOccasions'),
      wird: flag('wird'),
      wirdMinutes: number('wirdMinutes', defaultWirdMinutes, 0, day),
      review: flag('review'),
      streak: flag('streak'),
      ayahOfDay: flag('ayahOfDay'),
      friday: flag('friday'),
      qiyam: flag('qiyam'),
      duha: flag('duha'),
      seasons: flag('seasons'),
      journeys: flag('journeys'),
      journeyMinutes: number('journeyMinutes', defaultJourneyMinutes, 0, day),
      journeyAfterIsha: data['journeyAfterIsha'] != false,
      quietStartMinutes: number('quietStartMinutes', 23 * 60, 0, day),
      quietEndMinutes: number('quietEndMinutes', 6 * 60, 0, day),
    );
  }

  /// What a user who never saved a reminder setting starts with: the owner's
  /// [times] where they fit. Only times are read, so nothing here can turn a
  /// reminder on.
  factory ReminderSettings.starting(Map<String, int> times) =>
      ReminderSettings.fromJson({
        for (final key in const [
          'beforePrayerMinutes',
          'bedtimeMinutes',
          'wirdMinutes',
          'journeyMinutes',
          'quietStartMinutes',
          'quietEndMinutes',
        ])
          key: ?times[key],
      });

  static ReminderSettings decode(String? raw) {
    if (raw == null) return const ReminderSettings();
    try {
      return ReminderSettings.fromJson(jsonDecode(raw) as Map<String, Object?>);
    } on Object {
      return const ReminderSettings();
    }
  }

  /// Allowed values for [duaEveryHours]; 0 turns the reminder off.
  static const duaIntervals = [0, 3, 5, 8];

  final bool adhan;
  final AdhanVoice adhanVoice;

  /// Whether the adhan is heard on a silent phone, at the alarm volume.
  /// Otherwise it follows the ringtone: its volume, and silent when the phone
  /// is. Fajr has its own switch, since most phones are silent at night.
  final bool adhanOverSilent;
  final bool fajrOverSilent;
  final bool prayerStatus;
  final bool beforePrayer;
  final int beforePrayerMinutes;

  /// Two minutes before each iqama.
  final bool beforeIqama;
  final bool morning;
  final bool evening;
  final bool afterPrayer;
  final bool bedtime;

  /// Minutes after midnight.
  final int bedtimeMinutes;
  final bool kahf;
  final bool minbar;
  final bool dailyDua;

  /// A hadith from the installed books each morning.
  final bool hadithOfDay;

  /// Hours between supplication reminders; 0 when off.
  final int duaEveryHours;

  /// Ramadan only: 30 minutes before imsak, and at Maghrib.
  final bool suhoor;
  final bool iftar;

  /// Voluntary fasting, reminded the evening before: Mondays and Thursdays,
  /// the white days (13-15 of each Hijri month), and Arafah, Tasua and
  /// Ashura.
  final bool fastMonThu;
  final bool fastWhiteDays;
  final bool fastOccasions;

  /// The daily Quran reading (the khatma goal's pages for the day, or the
  /// daily session), at [wirdMinutes]; skipped once today's pages are read.
  final bool wird;

  /// Minutes after midnight.
  final int wirdMinutes;

  /// Hadith and Academy cards due for review, in the afternoon.
  final bool review;

  /// An evening nudge while a reading streak of two days or more is about
  /// to break.
  final bool streak;

  /// A verse each morning.
  final bool ayahOfDay;

  /// Friday: an hour before the Friday prayer, and its last hour before
  /// Maghrib.
  final bool friday;

  /// The last third of the night, from Maghrib to the next Fajr.
  final bool qiyam;

  /// Duha, halfway between sunrise and Dhuhr.
  final bool duha;

  /// The first ten days of Dhul-Hijjah, Arafah, the two Eids, the odd nights
  /// of the last ten of Ramadan and the days before Ramadan (civil Hijri).
  final bool seasons;

  /// One reminder a day while a faith journey has a session due. Its text
  /// names no session, so nothing about the learner shows on the lock
  /// screen.
  final bool journeys;

  /// Minutes after midnight.
  final int journeyMinutes;

  /// The default journey reminder time: 20:00.
  static const defaultJourneyMinutes = 20 * 60;

  /// Whether the journey reminder comes 30 minutes after Isha rather than
  /// at [journeyMinutes]. Isha is the default: it moves with the seasons.
  final bool journeyAfterIsha;

  /// The default wird time: 21:00.
  static const defaultWirdMinutes = 21 * 60;

  /// No supplication reminders between these times (minutes after midnight).
  final int quietStartMinutes;
  final int quietEndMinutes;

  bool get anyEnabled =>
      prayerStatus ||
      adhan ||
      beforePrayer ||
      beforeIqama ||
      morning ||
      evening ||
      afterPrayer ||
      bedtime ||
      kahf ||
      minbar ||
      dailyDua ||
      hadithOfDay ||
      duaEveryHours > 0 ||
      suhoor ||
      iftar ||
      fastMonThu ||
      fastWhiteDays ||
      fastOccasions ||
      wird ||
      review ||
      streak ||
      ayahOfDay ||
      friday ||
      qiyam ||
      duha ||
      seasons ||
      journeys;

  Map<String, Object?> toJson() => {
    'adhan': adhan,
    'adhanVoice': adhanVoice.name,
    'adhanOverSilent': adhanOverSilent,
    'fajrOverSilent': fajrOverSilent,
    'prayerStatus': prayerStatus,
    'beforePrayer': beforePrayer,
    'beforePrayerMinutes': beforePrayerMinutes,
    'beforeIqama': beforeIqama,
    'morning': morning,
    'evening': evening,
    'afterPrayer': afterPrayer,
    'bedtime': bedtime,
    'bedtimeMinutes': bedtimeMinutes,
    'kahf': kahf,
    'minbar': minbar,
    'dailyDua': dailyDua,
    'hadithOfDay': hadithOfDay,
    'duaEveryHours': duaEveryHours,
    'suhoor': suhoor,
    'iftar': iftar,
    'fastMonThu': fastMonThu,
    'fastWhiteDays': fastWhiteDays,
    'fastOccasions': fastOccasions,
    'wird': wird,
    'wirdMinutes': wirdMinutes,
    'review': review,
    'streak': streak,
    'ayahOfDay': ayahOfDay,
    'friday': friday,
    'qiyam': qiyam,
    'duha': duha,
    'seasons': seasons,
    'journeys': journeys,
    'journeyMinutes': journeyMinutes,
    'journeyAfterIsha': journeyAfterIsha,
    'quietStartMinutes': quietStartMinutes,
    'quietEndMinutes': quietEndMinutes,
  };

  String encode() => jsonEncode(toJson());

  ReminderSettings copyWith({
    bool? adhan,
    AdhanVoice? adhanVoice,
    bool? adhanOverSilent,
    bool? fajrOverSilent,
    bool? prayerStatus,
    bool? beforePrayer,
    int? beforePrayerMinutes,
    bool? beforeIqama,
    bool? morning,
    bool? evening,
    bool? afterPrayer,
    bool? bedtime,
    int? bedtimeMinutes,
    bool? kahf,
    bool? minbar,
    bool? dailyDua,
    bool? hadithOfDay,
    int? duaEveryHours,
    bool? suhoor,
    bool? iftar,
    bool? fastMonThu,
    bool? fastWhiteDays,
    bool? fastOccasions,
    bool? wird,
    int? wirdMinutes,
    bool? review,
    bool? streak,
    bool? ayahOfDay,
    bool? friday,
    bool? qiyam,
    bool? duha,
    bool? seasons,
    bool? journeys,
    int? journeyMinutes,
    bool? journeyAfterIsha,
  }) => ReminderSettings(
    adhan: adhan ?? this.adhan,
    adhanVoice: adhanVoice ?? this.adhanVoice,
    adhanOverSilent: adhanOverSilent ?? this.adhanOverSilent,
    fajrOverSilent: fajrOverSilent ?? this.fajrOverSilent,
    prayerStatus: prayerStatus ?? this.prayerStatus,
    beforePrayer: beforePrayer ?? this.beforePrayer,
    beforePrayerMinutes: beforePrayerMinutes ?? this.beforePrayerMinutes,
    beforeIqama: beforeIqama ?? this.beforeIqama,
    morning: morning ?? this.morning,
    evening: evening ?? this.evening,
    afterPrayer: afterPrayer ?? this.afterPrayer,
    bedtime: bedtime ?? this.bedtime,
    bedtimeMinutes: bedtimeMinutes ?? this.bedtimeMinutes,
    kahf: kahf ?? this.kahf,
    minbar: minbar ?? this.minbar,
    dailyDua: dailyDua ?? this.dailyDua,
    hadithOfDay: hadithOfDay ?? this.hadithOfDay,
    duaEveryHours: duaEveryHours ?? this.duaEveryHours,
    suhoor: suhoor ?? this.suhoor,
    iftar: iftar ?? this.iftar,
    fastMonThu: fastMonThu ?? this.fastMonThu,
    fastWhiteDays: fastWhiteDays ?? this.fastWhiteDays,
    fastOccasions: fastOccasions ?? this.fastOccasions,
    wird: wird ?? this.wird,
    wirdMinutes: wirdMinutes ?? this.wirdMinutes,
    review: review ?? this.review,
    streak: streak ?? this.streak,
    ayahOfDay: ayahOfDay ?? this.ayahOfDay,
    friday: friday ?? this.friday,
    qiyam: qiyam ?? this.qiyam,
    duha: duha ?? this.duha,
    seasons: seasons ?? this.seasons,
    journeys: journeys ?? this.journeys,
    journeyMinutes: journeyMinutes ?? this.journeyMinutes,
    journeyAfterIsha: journeyAfterIsha ?? this.journeyAfterIsha,
    quietStartMinutes: quietStartMinutes,
    quietEndMinutes: quietEndMinutes,
  );
}

enum AdhanVoice {
  alternate('adhan_alternate', 'الأذان الافتراضي', 'Default adhan'),
  makkah('adhan_makkah', 'أذان المسجد الحرام', 'Grand Mosque of Makkah');

  const AdhanVoice(this.sound, this.ar, this.en);
  final String sound;
  final String ar;
  final String en;
}
