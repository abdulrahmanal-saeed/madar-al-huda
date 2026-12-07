/// Spaced review shared by hadith memorization and the Academy's flashcards.
///
/// An item starts at level 0 and is due after the first interval. Remembering
/// it moves it up a level (a longer gap); forgetting it sends it back to level
/// 0. Dates are calendar days, kept as that day at midnight UTC, so an item is
/// never due a day early or late near midnight.
library;

/// A ladder of review gaps, in days.
class ReviewSchedule {
  const ReviewSchedule(this.intervals);

  final List<int> intervals;

  int get topLevel => intervals.length - 1;

  int clampLevel(int level) => level.clamp(0, topLevel);

  /// The level and due date after a review on [now].
  ({int level, DateTime due}) next({
    required int level,
    required bool remembered,
    required DateTime now,
  }) {
    final target = remembered ? clampLevel(level + 1) : 0;
    return (level: target, due: dueAfter(target, now));
  }

  /// The day an item at [level] is next due, counted from [from].
  DateTime dueAfter(int level, DateTime from) => DateTime.utc(
    from.year,
    from.month,
    from.day,
  ).add(Duration(days: intervals[clampLevel(level)]));
}

/// Whether an item due on [due] is due at [now] (the whole due day counts).
bool reviewIsDue(DateTime? due, DateTime now) {
  if (due == null) return false;
  final today = DateTime.utc(now.year, now.month, now.day);
  return !DateTime.utc(due.year, due.month, due.day).isAfter(today);
}

/// A review date is a calendar day at midnight UTC: this turns any moment
/// into such a value for the day it falls on where it is.
DateTime reviewStoredDay(DateTime moment) =>
    DateTime.utc(moment.year, moment.month, moment.day);

/// The calendar day to show for a stored review date. Converting the stored
/// midnight UTC to local time would show the previous day west of Greenwich;
/// the year, month and day are what count.
DateTime reviewShownDay(DateTime stored) =>
    DateTime(stored.year, stored.month, stored.day);
