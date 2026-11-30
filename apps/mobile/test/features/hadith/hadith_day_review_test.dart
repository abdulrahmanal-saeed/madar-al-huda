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

  group('hadith of the day: whole cycles (regression for the swap bug)', () {
    // A catalog of n hadiths; every size the owner may reach, small to large.
    List<String> catalog(int n) => [for (var i = 0; i < n; i++) 'mh:$i'];

    test('the cycle that began on 2028-08-24 with 42 hadiths shows all 42', () {
      final firstDay = civilDayNumber(DateTime.utc(2028, 8, 24));
      // Walk back to the start of the cycle that holds that day.
      final start = firstDay - firstDay % 42;
      final shown = {
        for (var d = 0; d < 42; d++) hadithDayIndex(start + d, 42),
      };
      expect(shown, hasLength(42));
    });

    for (final n in [2, 3, 4, 5, 7, 42, 100, 365, 1000, 5000]) {
      test('$n hadiths: every cycle shows each one once, none twice running, '
          'across years and boundaries', () {
        // About 40 cycles (at least 5 years of days for a small n), starting
        // at different days so boundaries fall everywhere.
        final cycles = n <= 100 ? 40 : 12;
        final firstNumber = civilDayNumber(DateTime.utc(2026, 12, 1));
        final start = firstNumber - firstNumber % n;
        int? previous;
        for (var c = 0; c < cycles; c++) {
          final seen = <int>{};
          for (var d = 0; d < n; d++) {
            final index = hadithDayIndex(start + c * n + d, n);
            expect(index, inInclusiveRange(0, n - 1));
            expect(
              seen.add(index),
              isTrue,
              reason: 'n=$n cycle=$c day=$d repeated $index',
            );
            if (previous != null) {
              expect(
                index,
                isNot(previous),
                reason: 'n=$n cycle=$c day=$d same as the day before',
              );
            }
            previous = index;
          }
          expect(seen, hasLength(n));
        }
      });
    }

    test('consecutive days differ for many sizes and 12 years of days', () {
      for (var n = 2; n <= 60; n++) {
        var previous = hadithDayIndex(20000, n);
        for (var number = 20001; number < 20000 + 4400; number++) {
          final index = hadithDayIndex(number, n);
          expect(index, isNot(previous), reason: 'n=$n day=$number');
          previous = index;
        }
      }
    });

    test('the same date and ids give the same hadith, in any input order', () {
      final ids = catalog(57);
      final reversed = ids.reversed.toList();
      for (var d = 0; d < 400; d++) {
        final day = DateTime.utc(2027, 1, 1 + d);
        expect(hadithOfTheDay(day, reversed), hadithOfTheDay(day, ids));
      }
    });

    test(
      'installing or removing a book still gives a hadith from the list',
      () {
        final base = catalog(42);
        final more = [...base, ...catalog(300).map((e) => 'x$e')];
        for (var d = 0; d < 300; d++) {
          final day = DateTime.utc(2027, 3, 1 + d);
          expect(base, contains(hadithOfTheDay(day, base)));
          expect(more, contains(hadithOfTheDay(day, more)));
        }
        expect(hadithOfTheDay(DateTime.utc(2027, 3, 1), const []), isNull);
      },
    );

    test(
      'a large catalog is cheap: a whole cycle of 50 000 is one shuffle',
      () {
        final clock = Stopwatch()..start();
        final seen = <int>{};
        final start = civilDayNumber(DateTime.utc(2027, 1, 1));
        final base = start - start % 50000;
        for (var d = 0; d < 50000; d++) {
          seen.add(hadithDayIndex(base + d, 50000));
        }
        clock.stop();
        expect(seen, hasLength(50000));
        expect(clock.elapsedMilliseconds, lessThan(5000));
      },
    );

    test('values are pinned so a phone and the web build agree', () {
      // These numbers come from the generator itself; they only change if its
      // maths changes, which would make two devices disagree.
      final picks = [for (var d = 0; d < 6; d++) hadithDayIndex(20800 + d, 42)];
      expect(picks, _pinned42);
    });
  });

  group('calendar days', () {
    test('a stored review date shows as the same calendar day anywhere', () {
      // Midnight UTC converted to local time is the evening before in every
      // zone west of Greenwich; the shown day must not move.
      final stored = DateTime.utc(2026, 12, 5);
      expect(hadithShownDay(stored), DateTime(2026, 12, 5));
      expect(hadithShownDay(stored).hour, 0);
      expect(hadithStoredDay(DateTime(2026, 12, 5, 23, 59)), stored);
      expect(hadithStoredDay(DateTime(2026, 12, 5, 0, 1)), stored);
      expect(
        hadithShownDay(hadithStoredDay(DateTime(2026, 12, 5, 23, 59))),
        DateTime(2026, 12, 5),
      );
    });

    test('the day starts at local midnight and lasts until the next', () {
      expect(
        hadithCalendarDay(DateTime(2026, 12, 5, 23, 59, 59)),
        DateTime(2026, 12, 5),
      );
      expect(
        hadithCalendarDay(DateTime(2026, 12, 6, 0, 0, 1)),
        DateTime(2026, 12, 6),
      );
      expect(
        hadithUntilNextDay(DateTime(2026, 12, 5, 23, 59, 30)),
        const Duration(seconds: 31),
      );
      expect(
        hadithUntilNextDay(DateTime(2026, 12, 5)),
        const Duration(hours: 24, seconds: 1),
      );
      // The real length of the day, including a 23 or 25 hour day when the
      // clocks change (run with a time zone that has one to see it).
      final spring = DateTime(2026, 3, 8);
      expect(
        hadithUntilNextDay(spring),
        DateTime(2026, 3, 9).difference(spring) + const Duration(seconds: 1),
      );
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

const _pinned42 = <int>[24, 8, 17, 36, 11, 4];
