import 'dart:convert';

import '../../prayer/domain/prayer_schedule.dart';

/// What the alarm's time is measured from.
enum FajrAlarmTime { atFajr, beforeFajr, beforeSunrise }

/// What stops the ringing.
enum FajrAlarmTask { none, maths, shake, phrase }

enum FajrAlarmSound {
  loud('alarm_loud'),
  tone('worship_tone'),
  fajrAdhan('adhan_fajr'),
  adhan('adhan_alternate'),
  makkah('adhan_makkah');

  const FajrAlarmSound(this.sound);

  /// The name the phone side knows the recording by.
  final String sound;
}

/// The optional alarm for Fajr. It is off until the user turns it on, and is
/// separate from the adhan reminder.
class FajrAlarm {
  const FajrAlarm({
    this.on = false,
    this.time = FajrAlarmTime.beforeFajr,
    this.minutes = 30,
    this.days = everyDay,
    this.sound = FajrAlarmSound.loud,
    this.fullVolume = true,
    this.gradual = true,
    this.task = FajrAlarmTask.none,
    this.snoozes = 1,
    this.awakeCheck = false,
  });

  factory FajrAlarm.decode(String? raw) {
    try {
      final data = jsonDecode(raw ?? '{}');
      if (data is! Map<String, dynamic>) return const FajrAlarm();
      T named<T extends Enum>(List<T> values, String key, T fallback) =>
          values.where((value) => value.name == data[key]).firstOrNull ??
          fallback;
      int number(String key, int fallback, int min, int max) {
        final value = data[key];
        return value is int && value >= min && value <= max ? value : fallback;
      }

      final days = data['days'];
      return FajrAlarm(
        on: data['on'] == true,
        time: named(FajrAlarmTime.values, 'time', FajrAlarmTime.beforeFajr),
        minutes: number('minutes', 30, minMinutes, maxMinutes),
        days: days is List
            ? {
                for (final day in days)
                  if (day is int && everyDay.contains(day)) day,
              }
            : everyDay,
        sound: named(FajrAlarmSound.values, 'sound', FajrAlarmSound.loud),
        fullVolume: data['fullVolume'] != false,
        gradual: data['gradual'] != false,
        task: named(FajrAlarmTask.values, 'task', FajrAlarmTask.none),
        snoozes: number('snoozes', 1, 0, maxSnoozes),
        awakeCheck: data['awakeCheck'] == true,
      );
    } on FormatException {
      return const FajrAlarm();
    }
  }

  static const everyDay = {1, 2, 3, 4, 5, 6, 7};
  static const minMinutes = 5;
  static const maxMinutes = 90;
  static const maxSnoozes = 3;
  static const snoozeMinutes = 5;

  final bool on;
  final FajrAlarmTime time;

  /// Minutes before Fajr or sunrise; unused when [time] is Fajr itself.
  final int minutes;

  /// Weekdays it rings on, as [DateTime.weekday].
  final Set<int> days;
  final FajrAlarmSound sound;

  /// Raises the phone's alarm volume while it rings, then puts it back.
  final bool fullVolume;
  final bool gradual;
  final FajrAlarmTask task;
  final int snoozes;

  /// Asks «are you up?» five minutes after it was stopped.
  final bool awakeCheck;

  String encode() => jsonEncode({
    'on': on,
    'time': time.name,
    'minutes': minutes,
    'days': days.toList()..sort(),
    'sound': sound.name,
    'fullVolume': fullVolume,
    'gradual': gradual,
    'task': task.name,
    'snoozes': snoozes,
    'awakeCheck': awakeCheck,
  });

  FajrAlarm copyWith({
    bool? on,
    FajrAlarmTime? time,
    int? minutes,
    Set<int>? days,
    FajrAlarmSound? sound,
    bool? fullVolume,
    bool? gradual,
    FajrAlarmTask? task,
    int? snoozes,
    bool? awakeCheck,
  }) => FajrAlarm(
    on: on ?? this.on,
    time: time ?? this.time,
    minutes: minutes ?? this.minutes,
    days: days ?? this.days,
    sound: sound ?? this.sound,
    fullVolume: fullVolume ?? this.fullVolume,
    gradual: gradual ?? this.gradual,
    task: task ?? this.task,
    snoozes: snoozes ?? this.snoozes,
    awakeCheck: awakeCheck ?? this.awakeCheck,
  );

  /// When it rings on the day of [schedule].
  DateTime timeOn(PrayerSchedule schedule) {
    DateTime of(PrayerSlot slot) =>
        schedule.today.firstWhere((event) => event.slot == slot).time;
    final before = Duration(minutes: minutes);
    return switch (time) {
      FajrAlarmTime.atFajr => of(PrayerSlot.fajr),
      FajrAlarmTime.beforeFajr => of(PrayerSlot.fajr).subtract(before),
      FajrAlarmTime.beforeSunrise => of(PrayerSlot.sunrise).subtract(before),
    };
  }

  /// The times it will ring over the next [ahead] days, first one first.
  List<DateTime> upcoming(
    PrayerSchedule Function(DateTime day) scheduleOn,
    DateTime now, {
    int ahead = 45,
  }) {
    if (!on) return const [];
    return [
      for (var day = 0; day <= ahead; day++)
        if (scheduleOn(DateTime(now.year, now.month, now.day + day, 12))
            case final schedule
            when days.contains(timeOn(schedule).weekday) &&
                timeOn(schedule).isAfter(now))
          timeOn(schedule),
    ];
  }
}
