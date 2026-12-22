import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/civil_hijri_date.dart';

void main() {
  test('every month from 2020 to 2035 starts where ICU puts it', () {
    // The same fixture hosting/tests/hijri_calendar_test.php reads.
    final fixture =
        jsonDecode(
              File('../../hosting/tests/fixtures/umm-al-qura-months.json')
                  .readAsStringSync(),
            )
            as Map<String, Object?>;
    final months = (fixture['months']! as List<Object?>).cast<List<Object?>>();
    expect(months.length, greaterThan(190));
    for (var i = 0; i < months.length; i++) {
      final [start, year, month] = months[i];
      final first = DateTime.parse('${start}T00:00:00Z');
      expect(civilHijri(first), (year: year, month: month, day: 1));
      expect(civilHijriDay(year! as int, month! as int, 1), first);
      if (i + 1 == months.length) break;
      final next = DateTime.parse('${months[i + 1][0]}T00:00:00Z');
      final last = next.subtract(const Duration(days: 1));
      expect(civilHijri(last), (
        year: year,
        month: month,
        day: next.difference(first).inDays,
      ));
    }
  });

  test('22 December 2026 is 13 Rajab 1448', () {
    expect(civilHijri(DateTime(2026, 12, 22, 23, 59)), (
      year: 1448,
      month: 7,
      day: 13,
    ));
    expect(civilHijriDate(DateTime(2026, 12, 22), 'en'), '13 Rajab 1448 AH');
    expect(
      civilHijriDate(DateTime(2026, 12, 22), 'en', adjust: -1),
      '12 Rajab 1448 AH',
    );
  });

  test('days run on across both edges of the table', () {
    // Outside 1300–1600 AH the tabular calendar answers; no day is lost.
    for (final edge in [DateTime.utc(1882, 11, 12), DateTime.utc(2174, 11, 26)]) {
      for (var offset = -40; offset <= 40; offset++) {
        final hijri = civilHijri(edge.add(Duration(days: offset)))!;
        expect(hijri.day, inInclusiveRange(1, 30));
        expect(hijri.month, inInclusiveRange(1, 12));
      }
    }
    expect(civilHijri(DateTime.utc(600)), isNull);
  });
}
