import '../../../core/localization/civil_hijri_date.dart';
import 'journey_pacing.dart';

/// A day in the Hijri year that calendar sessions are placed around.
enum JourneyCalendarEvent {
  /// The first day of Ramadan.
  ramadanStart('ramadan-start', month: 9),

  /// The day after the last day of Ramadan, which depends on whether the
  /// month has 29 or 30 days.
  eidAlFitr('eid-al-fitr', month: 9),

  /// The first day of Dhu al-Hijjah.
  dhulHijjahStart('dhul-hijjah-start', month: 12);

  const JourneyCalendarEvent(this.id, {required this.month});
  final String id;

  /// The Hijri month whose dates fix this event.
  final int month;

  static JourneyCalendarEvent? parse(Object? raw) =>
      values.where((event) => event.id == raw).firstOrNull;
}

/// When a dated session opens on its day.
enum JourneyUnlock {
  /// At the start of the civil day.
  dayStart('day-start'),

  /// At sunset the evening before, when the Hijri day begins. A Ramadan
  /// night session for day 5 opens at Maghrib on the eve of day 5.
  eve('eve'),

  /// At sunset on the day itself, such as an iftar session.
  maghrib('maghrib');

  const JourneyUnlock(this.id);
  final String id;

  static JourneyUnlock? parse(Object? raw) =>
      values.where((unlock) => unlock.id == raw).firstOrNull;
}

/// A rule that decides whether a dated session applies in a given year.
enum JourneyCondition {
  /// The month of the anchor event has a thirtieth day.
  monthHas30Days('month-has-30-days');

  const JourneyCondition(this.id);
  final String id;

  static JourneyCondition? parse(Object? raw) =>
      values.where((condition) => condition.id == raw).firstOrNull;
}

/// Where a session sits on the calendar: [offsetDays] from [event], opening
/// as [unlock] says, and offered only when [condition] holds.
class JourneyAnchor {
  const JourneyAnchor({
    required this.event,
    this.offsetDays = 0,
    this.unlock = JourneyUnlock.dayStart,
    this.condition,
  });

  /// Sessions may sit up to this many days before or after their event.
  static const maxOffset = 120;

  final JourneyCalendarEvent event;
  final int offsetDays;
  final JourneyUnlock unlock;
  final JourneyCondition? condition;

  static JourneyAnchor? parse(Object? raw) {
    if (raw is! Map<String, dynamic>) return null;
    final event = JourneyCalendarEvent.parse(raw['event']);
    final offset = raw['offsetDays'] ?? 0;
    final unlock = raw['unlock'] == null
        ? JourneyUnlock.dayStart
        : JourneyUnlock.parse(raw['unlock']);
    final condition = raw['condition'];
    final parsedCondition = condition == null
        ? null
        : JourneyCondition.parse(condition);
    if (event == null ||
        offset is! int ||
        offset.abs() > maxOffset ||
        unlock == null ||
        (condition != null && parsedCondition == null)) {
      return null;
    }
    return JourneyAnchor(
      event: event,
      offsetDays: offset,
      unlock: unlock,
      condition: parsedCondition,
    );
  }

  Map<String, Object?> toJson() => {
    'event': event.id,
    if (offsetDays != 0) 'offsetDays': offsetDays,
    if (unlock != JourneyUnlock.dayStart) 'unlock': unlock.id,
    if (condition case final rule?) 'condition': rule.id,
  };
}

/// How sure the app is of a month's dates.
enum JourneyDateSource {
  /// From the tabular civil calendar. Moon sighting can move it a day.
  expected,

  /// The learner moved the start to match where they live.
  adjusted,

  /// The owner set the start in the dashboard, as announced.
  announced,

  /// The learner, or a later server feed, confirmed the start and length.
  confirmed,
}

/// The Gregorian dates of one Hijri month.
class HijriMonthDates {
  const HijriMonthDates({
    required this.hijriYear,
    required this.month,
    required this.start,
    required this.length,
    required this.source,
    required this.lengthConfirmed,
  });

  final int hijriYear;
  final int month;

  /// The first day, as a UTC date.
  final DateTime start;

  /// 29 or 30.
  final int length;
  final JourneyDateSource source;

  /// Whether [length] is known rather than expected. A Ramadan of 29 or 30
  /// days is only known on the evening of the 29th.
  final bool lengthConfirmed;

  DateTime get end => start.add(Duration(days: length - 1));
  DateTime get dayAfter => start.add(Duration(days: length));

  bool contains(DateTime day) {
    final date = journeyDay(day);
    return !date.isBefore(start) && !date.isAfter(end);
  }
}

/// The learner's corrections to one month, kept per Hijri year so a
/// correction made this Ramadan never moves next year's.
class JourneyMonthCorrection {
  const JourneyMonthCorrection({this.shiftDays = 0, this.length});

  /// Days to move the civil start: -1, 0 or 1.
  final int shiftDays;

  /// The confirmed number of days, when known.
  final int? length;

  bool get isEmpty => shiftDays == 0 && length == null;

  static JourneyMonthCorrection? parse(Object? raw) {
    if (raw is! Map<String, dynamic>) return null;
    final shift = raw['shift'] ?? 0;
    final length = raw['length'];
    if (shift is! int || shift < -1 || shift > 1) return null;
    if (length != null && length != 29 && length != 30) return null;
    return JourneyMonthCorrection(shiftDays: shift, length: length as int?);
  }

  Map<String, Object?> toJson() => {
    if (shiftDays != 0) 'shift': shiftDays,
    if (length != null) 'length': length,
  };
}

/// Month dates with the learner's corrections. A month has the key
/// `yyyy-mm` of its Hijri year and month.
class JourneyCalendar {
  const JourneyCalendar({
    this.corrections = const {},
    this.announced = const {},
  });

  final Map<String, JourneyMonthCorrection> corrections;

  /// Month starts the owner set in the dashboard, by month key, as UTC
  /// dates. A learner's own move of the start comes before them.
  final Map<String, DateTime> announced;

  /// The same corrections over the owner's month starts.
  JourneyCalendar withAnnounced(Map<String, DateTime> starts) =>
      JourneyCalendar(corrections: corrections, announced: starts);

  /// The owner's Ramadan start as a month start: [start] is the Gregorian
  /// day Ramadan begins. A day that is not near the civil Ramadan gives
  /// nothing.
  static Map<String, DateTime> announcedRamadan(DateTime? start) {
    if (start == null) return const {};
    final day = DateTime.utc(start.year, start.month, start.day);
    final hijri = civilHijri(day.add(const Duration(days: 10)));
    if (hijri == null || hijri.month != 9) return const {};
    return {key(hijri.year, 9): day};
  }

  static String key(int hijriYear, int month) =>
      '$hijriYear-${month.toString().padLeft(2, '0')}';

  /// The civil-calendar dates of [month] in [hijriYear], corrected.
  HijriMonthDates? month(int hijriYear, int month) {
    final civil = _civilStart(hijriYear, month);
    if (civil == null) return null;
    final next = month == 12
        ? _civilStart(hijriYear + 1, 1)
        : _civilStart(hijriYear, month + 1);
    if (next == null) return null;
    final civilLength = next.difference(civil).inDays;
    final correction = corrections[key(hijriYear, month)];
    final shift = correction?.shiftDays ?? 0;
    final length = correction?.length;
    final owner = shift == 0 ? announced[key(hijriYear, month)] : null;
    return HijriMonthDates(
      hijriYear: hijriYear,
      month: month,
      start: owner ?? civil.add(Duration(days: shift)),
      length: length ?? civilLength,
      source: length != null
          ? JourneyDateSource.confirmed
          : shift != 0
          ? JourneyDateSource.adjusted
          : owner != null
          ? JourneyDateSource.announced
          : JourneyDateSource.expected,
      lengthConfirmed: length != null,
    );
  }

  /// The civil day of [event] in [hijriYear].
  DateTime? eventDay(JourneyCalendarEvent event, int hijriYear) {
    final dates = month(hijriYear, event.month);
    if (dates == null) return null;
    return switch (event) {
      JourneyCalendarEvent.eidAlFitr => dates.dayAfter,
      JourneyCalendarEvent.ramadanStart ||
      JourneyCalendarEvent.dhulHijjahStart => dates.start,
    };
  }

  JourneyCalendar correct(
    int hijriYear,
    int month,
    JourneyMonthCorrection correction,
  ) => JourneyCalendar(
    corrections: {
      for (final entry in corrections.entries)
        if (entry.key != key(hijriYear, month)) entry.key: entry.value,
      if (!correction.isEmpty) key(hijriYear, month): correction,
    },
    announced: announced,
  );

  static JourneyCalendar parse(Object? raw) {
    if (raw is! Map<String, dynamic>) return const JourneyCalendar();
    return JourneyCalendar(
      corrections: {
        for (final entry in raw.entries)
          if (_monthKey.hasMatch(entry.key))
            if (JourneyMonthCorrection.parse(entry.value) case final value?)
              if (!value.isEmpty) entry.key: value,
      },
    );
  }

  Map<String, Object?> toJson() => {
    for (final entry in corrections.entries) entry.key: entry.value.toJson(),
  };
}

final _monthKey = RegExp(r'^[0-9]{4}-(0[1-9]|1[0-2])$');

/// The civil date of the first day of [month] in [hijriYear], searched near
/// the date the mean month length gives.
DateTime? _civilStart(int hijriYear, int month) {
  if (hijriYear < 1 || month < 1 || month > 12) return null;
  // Days from the civil epoch to the month's start, by the same 30-year
  // cycle civilHijri uses, then checked against it.
  final elapsed =
      (hijriYear - 1) * 354 +
      (3 + 11 * hijriYear) ~/ 30 +
      (59 * (month - 1) + 1) ~/ 2;
  final estimate = DateTime.utc(622, 7, 19).add(Duration(days: elapsed));
  for (final delta in const [0, -1, 1, -2, 2]) {
    final date = estimate.add(Duration(days: delta));
    final hijri = civilHijri(date);
    if (hijri != null &&
        hijri.year == hijriYear &&
        hijri.month == month &&
        hijri.day == 1) {
      return date;
    }
  }
  return null;
}
