import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_day.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_review.dart';

void main() {
  group('hadith of the day', () {
    final ids = [for (var i = 0; i < 42; i++) 'hadeethenc:${66510 + i}'];
    final start = DateTime(2026, 12);

    test('no books, no hadith; one book of one hadith, always that one', () {
      expect(hadithOfTheDay(start, const []), isNull);
      expect(hadithOfTheDay(start, const ['mh:only']), 'mh:only');
      expect(
        hadithOfTheDay(DateTime(2027, 5, 3), const ['mh:only']),
        'mh:only',
      );
    });

    test('the same hadith all day, whatever the time or the time zone', () {
      final morning = hadithOfTheDay(DateTime(2026, 12, 5, 0, 1), ids);
      expect(hadithOfTheDay(DateTime(2026, 12, 5, 23, 59), ids), morning);
      expect(hadithOfTheDay(DateTime.utc(2026, 12, 5, 12), ids), morning);
    });

    test(
      'every hadith once before any repeats, and never two days running',
      () {
        final seen = <String>[];
        for (var d = 0; d < ids.length * 6; d++) {
          seen.add(hadithOfTheDay(DateTime.utc(2026, 12, 1 + d), ids)!);
        }
        for (var cycle = 0; cycle < 6; cycle++) {
          // A cycle starts on a multiple of the list length, not on 1 December,
          // so check windows aligned to it.
          final first = civilDayNumber(DateTime.utc(2026, 12));
          final offset = (ids.length - first % ids.length) % ids.length;
          final from = offset + cycle * ids.length;
          if (from + ids.length > seen.length) break;
          expect(
            seen.sublist(from, from + ids.length).toSet(),
            hasLength(ids.length),
          );
        }
        for (var i = 1; i < seen.length; i++) {
          expect(seen[i], isNot(seen[i - 1]), reason: 'day $i repeats');
        }
      },
    );

    test('the order of the list does not matter, and all devices agree', () {
      final shuffled = [...ids]..shuffle();
      for (var d = 0; d < 100; d++) {
        final day = DateTime.utc(2026, 12, 1 + d);
        expect(hadithOfTheDay(day, shuffled), hadithOfTheDay(day, ids));
      }
    });

    test('duplicates in the list change nothing', () {
      final day = DateTime.utc(2026, 12, 9);
      expect(hadithOfTheDay(day, [...ids, ...ids]), hadithOfTheDay(day, ids));
    });

    test('adding a book never leaves a day empty', () {
      final more = [...ids, for (var i = 0; i < 10; i++) 'mh:new$i'];
      for (var d = 0; d < 200; d++) {
        expect(hadithOfTheDay(DateTime.utc(2026, 12, 1 + d), more), isNotNull);
      }
    });

    test('spread across the list: a year shows most of the hadiths', () {
      final seen = {
        for (var d = 0; d < 365; d++)
          hadithOfTheDay(DateTime.utc(2026, 12, 1 + d), ids),
      };
      expect(seen, hasLength(ids.length));
    });
  });

  group('spaced review', () {
    final now = DateTime.utc(2026, 12, 1, 9);

    test('remembering moves up a level and waits longer', () {
      var level = 0;
      final gaps = <int>[];
      var at = now;
      for (var i = 0; i < 8; i++) {
        final next = hadithNextReview(level: level, remembered: true, now: at);
        gaps.add(
          next.due.difference(DateTime.utc(at.year, at.month, at.day)).inDays,
        );
        level = next.level;
        at = next.due;
      }
      expect(gaps.take(6).toList(), [3, 7, 14, 30, 60, 60]);
      expect(level, hadithTopReviewLevel);
    });

    test('forgetting goes back to tomorrow', () {
      final next = hadithNextReview(level: 4, remembered: false, now: now);
      expect(next.level, 0);
      expect(next.due, DateTime.utc(2026, 12, 2));
    });

    test('a hadith is due for the whole of its due day', () {
      final due = DateTime.utc(2026, 12, 3);
      expect(hadithIsDue(due, DateTime.utc(2026, 12, 2, 23)), isFalse);
      expect(hadithIsDue(due, DateTime.utc(2026, 12, 3, 0, 1)), isTrue);
      expect(hadithIsDue(due, DateTime.utc(2026, 12, 3, 23)), isTrue);
      expect(hadithIsDue(due, DateTime.utc(2026, 12, 9)), isTrue);
      expect(hadithIsDue(null, now), isFalse);
    });
  });
}
