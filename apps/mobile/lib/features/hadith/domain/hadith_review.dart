/// Spaced review of hadiths being memorized.
///
/// A hadith starts at level 0 and is due the next day. Remembering it moves
/// it up a level (a longer gap); forgetting it sends it back to level 0. At
/// the top level it counts as memorized and is still reviewed now and then.
library;

/// Days until the next review at each level.
const hadithReviewIntervals = [1, 3, 7, 14, 30, 60];

int get hadithTopReviewLevel => hadithReviewIntervals.length - 1;

/// The level and due date after a review on [now].
({int level, DateTime due}) hadithNextReview({
  required int level,
  required bool remembered,
  required DateTime now,
}) {
  final next = remembered ? (level + 1).clamp(0, hadithTopReviewLevel) : 0;
  return (level: next, due: dueAfter(next, now));
}

/// The date a hadith at [level] is next due, counted from [from].
DateTime dueAfter(int level, DateTime from) {
  final days = hadithReviewIntervals[level.clamp(0, hadithTopReviewLevel)];
  return DateTime.utc(
    from.year,
    from.month,
    from.day,
  ).add(Duration(days: days));
}

/// Whether a hadith due on [due] is due at [now] (the whole due day counts).
bool hadithIsDue(DateTime? due, DateTime now) {
  if (due == null) return false;
  final today = DateTime.utc(now.year, now.month, now.day);
  return !DateTime.utc(due.year, due.month, due.day).isAfter(today);
}

/// A review date is a calendar day, kept as that day at midnight UTC. This
/// turns any moment into such a value for the day it falls on where it is.
DateTime hadithStoredDay(DateTime moment) =>
    DateTime.utc(moment.year, moment.month, moment.day);

/// The calendar day to show for a stored review date. The stored value is
/// midnight UTC, so converting it to local time would show the previous day in
/// every zone west of Greenwich; the year, month and day are what count.
DateTime hadithShownDay(DateTime stored) =>
    DateTime(stored.year, stored.month, stored.day);
