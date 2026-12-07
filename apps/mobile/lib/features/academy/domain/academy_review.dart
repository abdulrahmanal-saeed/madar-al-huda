/// The Academy's flashcard schedule: 1, 3, 7, 14 and 30 days. A correct
/// recall moves a card up a step; a miss sends it back to the first step and
/// counts a lapse, so cards the learner keeps forgetting come back soonest.
library;

import '../../../core/learning/spaced_review.dart';

const academyReviewIntervals = [1, 3, 7, 14, 30];

const academyReviewSchedule = ReviewSchedule(academyReviewIntervals);

/// Cards per daily review session.
const academyDailyReviewSize = 5;

/// A card after one review on [now].
({int level, DateTime due, int lapses}) academyReviewResult({
  required int level,
  required int lapses,
  required bool remembered,
  required DateTime now,
}) {
  final step = academyReviewSchedule.next(
    level: level,
    remembered: remembered,
    now: now,
  );
  return (
    level: step.level,
    due: step.due,
    lapses: remembered ? lapses : lapses + 1,
  );
}
