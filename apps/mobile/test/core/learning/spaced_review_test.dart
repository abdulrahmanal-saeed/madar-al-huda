import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/learning/spaced_review.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_review.dart';

void main() {
  const ladder = ReviewSchedule([1, 3, 7]);
  final now = DateTime(2026, 12, 7, 23, 30);

  test('remembering climbs, forgetting resets, the top level holds', () {
    expect(ladder.next(level: 0, remembered: true, now: now).level, 1);
    expect(ladder.next(level: 2, remembered: true, now: now).level, 2);
    expect(ladder.next(level: 2, remembered: false, now: now).level, 0);
    expect(ladder.topLevel, 2);
  });

  test('dues are whole calendar days at midnight UTC, whatever the hour', () {
    expect(ladder.dueAfter(1, now), DateTime.utc(2026, 12, 10));
    expect(
      ladder.dueAfter(1, DateTime(2026, 12, 7, 0, 5)),
      DateTime.utc(2026, 12, 10),
    );
    // Out-of-range levels are clamped, never an error.
    expect(ladder.dueAfter(99, now), DateTime.utc(2026, 12, 14));
    expect(ladder.dueAfter(-3, now), DateTime.utc(2026, 12, 8));
  });

  test('the whole due day counts as due', () {
    final due = DateTime.utc(2026, 12, 7);
    expect(reviewIsDue(due, DateTime(2026, 12, 7, 23, 59)), isTrue);
    expect(reviewIsDue(due, DateTime(2026, 12, 6, 23, 59)), isFalse);
    expect(reviewIsDue(null, now), isFalse);
  });

  test('hadith keeps its own six-step ladder on the shared core', () {
    expect(hadithReviewIntervals, [1, 3, 7, 14, 30, 60]);
    expect(hadithTopReviewLevel, 5);
    final step = hadithNextReview(level: 4, remembered: true, now: now);
    expect((step.level, step.due), (5, DateTime.utc(2027, 2, 5)));
    expect(hadithNextReview(level: 5, remembered: false, now: now).level, 0);
    expect(dueAfter(0, now), DateTime.utc(2026, 12, 8));
    expect(hadithStoredDay(now), DateTime.utc(2026, 12, 7));
    expect(hadithShownDay(DateTime.utc(2026, 12, 7)), DateTime(2026, 12, 7));
  });
}
