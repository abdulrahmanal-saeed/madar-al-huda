/// Spaced review of hadiths being memorized.
///
/// A hadith starts at level 0 and is due the next day. Remembering it moves
/// it up a level (a longer gap); forgetting it sends it back to level 0. At
/// the top level it counts as memorized and is still reviewed now and then.
library;

import '../../../core/learning/spaced_review.dart';

/// Days until the next review at each level.
const hadithReviewIntervals = [1, 3, 7, 14, 30, 60];

const _schedule = ReviewSchedule(hadithReviewIntervals);

int get hadithTopReviewLevel => _schedule.topLevel;

/// The level and due date after a review on [now].
({int level, DateTime due}) hadithNextReview({
  required int level,
  required bool remembered,
  required DateTime now,
}) => _schedule.next(level: level, remembered: remembered, now: now);

/// The date a hadith at [level] is next due, counted from [from].
DateTime dueAfter(int level, DateTime from) => _schedule.dueAfter(level, from);

/// Whether a hadith due on [due] is due at [now] (the whole due day counts).
bool hadithIsDue(DateTime? due, DateTime now) => reviewIsDue(due, now);

/// A review date is a calendar day, kept as that day at midnight UTC.
DateTime hadithStoredDay(DateTime moment) => reviewStoredDay(moment);

/// The calendar day to show for a stored review date.
DateTime hadithShownDay(DateTime stored) => reviewShownDay(stored);
