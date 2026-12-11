/// Day-by-day pacing shared by every journey that is studied a number of
/// sessions a day (the fixed-duration and flexible strategies).
library;

enum JourneyPaceState {
  notStarted,
  paused,
  flexible,
  onTrack,
  behind,
  ahead,
  complete,
}

/// The pace and, when behind or ahead, by how many sessions.
typedef JourneyPace = ({JourneyPaceState state, int units});

/// A calendar day with no time or zone, so day counts never drift across
/// daylight-saving changes.
DateTime journeyDay(DateTime date) =>
    DateTime.utc(date.year, date.month, date.day);

class JourneyPacing {
  const JourneyPacing({
    required this.total,
    required this.perDay,
    required this.fixed,
    required this.completed,
    required this.completedToday,
    this.started,
    this.paused,
    this.pausedDays = 0,
  });

  /// Sessions that count toward finishing.
  final int total;

  /// The usual number of sessions a day.
  final int perDay;

  /// Whether the plan has a set length ([total] / [perDay] days).
  final bool fixed;
  final int completed;
  final int completedToday;
  final DateTime? started;
  final DateTime? paused;

  /// Days spent paused, which the schedule does not count.
  final int pausedDays;

  /// Study days in a fixed plan, or null for a flexible one.
  int? get days => fixed ? (total + perDay - 1) ~/ perDay : null;
  bool get isComplete => completed >= total;
  int get _completedBefore => completed - completedToday;

  /// The 1-based study day, not counting paused days. Zero before starting.
  int studyDay(DateTime today) => started == null
      ? 0
      : (journeyDay(paused ?? today).difference(started!).inDays +
                1 -
                pausedDays)
            .clamp(1, 1 << 20);

  /// How many sessions today asks for. A fixed plan spreads sessions missed
  /// on earlier days over its remaining days, never more than double the
  /// usual pace. Past the planned end it keeps the usual pace and the finish
  /// moves.
  int dailyQuota(DateTime today) {
    final days = this.days;
    if (days == null) return perDay;
    final left = total - _completedBefore;
    final daysLeft = days - studyDay(today) + 1;
    if (daysLeft <= 0) return perDay;
    final spread = (left + daysLeft - 1) ~/ daysLeft;
    return spread.clamp(perDay, perDay * 2);
  }

  bool isDayDone(DateTime today) =>
      started != null &&
      paused == null &&
      (isComplete || completedToday >= dailyQuota(today));

  JourneyPace pace(DateTime today) {
    if (isComplete) return (state: JourneyPaceState.complete, units: 0);
    if (started == null) return (state: JourneyPaceState.notStarted, units: 0);
    if (paused != null) return (state: JourneyPaceState.paused, units: 0);
    if (!fixed) return (state: JourneyPaceState.flexible, units: 0);
    final day = studyDay(today);
    final dueBefore = ((day - 1) * perDay).clamp(0, total);
    final behind = dueBefore - _completedBefore;
    if (behind > 0) return (state: JourneyPaceState.behind, units: behind);
    final ahead = completed - (day * perDay).clamp(0, total);
    if (ahead > 0) return (state: JourneyPaceState.ahead, units: ahead);
    return (state: JourneyPaceState.onTrack, units: 0);
  }

  DateTime? estimatedFinish(DateTime today) {
    if (started == null || paused != null || isComplete) return null;
    final from = isDayDone(today)
        ? journeyDay(today).add(const Duration(days: 1))
        : journeyDay(today);
    final remainingDays = (total - completed + perDay - 1) ~/ perDay;
    return from.add(Duration(days: remainingDays - 1));
  }

  /// A start date for switching to a fixed plan of [perDay] mid-journey, so
  /// the sessions already done count and the new plan does not open behind.
  static DateTime reanchor({
    required DateTime anchor,
    required int completedBefore,
    required int perDay,
  }) {
    final day = completedBefore ~/ perDay + 1;
    return journeyDay(anchor).subtract(Duration(days: day - 1));
  }
}
