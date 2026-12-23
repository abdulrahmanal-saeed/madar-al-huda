import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/config/campaign_schedule.dart';
import 'package:madar_al_huda/core/theme/brand_season.dart';

void main() {
  final cases = jsonDecode(
    File('test/core/config/campaign_schedule_cases.json').readAsStringSync(),
  ) as Map<String, dynamic>;
  final days = (cases['days'] as List).cast<String>();
  List<ScheduledCampaign> set(String name) => [
    for (final raw
        in ((cases['sets'] as Map)[name] as List).cast<Map<String, dynamic>>())
      (
        id: raw['id'] as String,
        priority: raw['priority'] as int,
        window: CampaignWindow.parse(raw['window'])!,
      ),
  ];

  for (final name in (cases['sets'] as Map).keys.cast<String>()) {
    test('the device picks what the dashboard showed: $name', () {
      final expected = (cases['expected'] as Map)[name] as List;
      final campaigns = set(name);
      expect([
        for (final day in days)
          campaignOn(campaigns, DateTime.parse('${day}T12:00:00'))?.id,
      ], expected);
    });
  }

  test('the seasons of the shipped app are the built-in windows', () {
    for (final day in days) {
      final date = DateTime.parse('${day}T00:00:00');
      final season = BrandSeason.on(date);
      expect(
        campaignOn(set('built-in'), date)?.id,
        season == BrandSeason.regular ? null : season.name,
        reason: day,
      );
    }
  });

  test('the change is at the midnight of the device', () {
    final seasons = set('seasons');
    expect(campaignOn(seasons, DateTime(2027, 2, 7, 23, 59, 59)), isNull);
    expect(campaignOn(seasons, DateTime(2027, 2, 8))?.id, 'ramadan');
    expect(campaignOn(seasons, DateTime(2027, 3, 9, 23, 59))?.id, 'ramadan');
    expect(campaignOn(seasons, DateTime(2027, 3, 13)), isNull);
  });

  test('a window this build does not know never shows', () {
    for (final raw in <Object?>[
      null,
      'hijri',
      {'type': 'moon', 'from': '09-01', 'to': '09-30'},
      {'type': 'hijri', 'from': '13-01', 'to': '01-01'},
      {'type': 'hijri', 'from': '09-01', 'to': '09-31'},
      {'type': 'hijri', 'from': '09-01', 'to': '09-30', 'year': '1448'},
      {'type': 'hijri', 'from': '09-01', 'to': '09-30', 'year': 1300},
      {'type': 'dates', 'from': '2027-02-30', 'to': '2027-03-01'},
      {'type': 'dates', 'from': '2027-03-02', 'to': '2027-03-01'},
      {'type': 'dates', 'from': 20270301, 'to': '2027-03-01'},
    ]) {
      expect(CampaignWindow.parse(raw), isNull, reason: '$raw');
    }
  });
}
