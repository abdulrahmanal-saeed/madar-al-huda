import 'package:flutter_test/flutter_test.dart';
import 'package:intl/date_symbol_data_local.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/prayer/application/prayer_widget_sync.dart';
import 'package:madar_al_huda/features/prayer/domain/iqama.dart';
import 'package:madar_al_huda/features/prayer/domain/prayer_schedule.dart';
import 'package:madar_al_huda/features/qibla/domain/qibla_bearing.dart';
import 'package:madar_al_huda/features/reminders/domain/reminder_plan.dart';
import 'package:madar_al_huda/features/worship/application/worship_location.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/places.dart';
import '../../helpers/pump_app.dart';

PrayerSchedule _dubai(DateTime day) => PrayerSchedule.calculate(
  place: placeOf(ManualCity.dubai),
  now: day,
  hanafi: false,
);

final class _RecordingWidget implements PrayerWidget {
  final published = <WidgetSnapshot>[];

  @override
  Future<void> publish(WidgetSnapshot snapshot) async =>
      published.add(snapshot);
}

void main() {
  final l10n = lookupAppLocalizations(const Locale('en'));
  setUpAll(() => initializeDateFormatting('en'));

  test('lists the rest of today and all of tomorrow, without sunrise', () {
    // 12:00 in Dubai: Dhuhr has started, Asr is next.
    final now = DateTime.utc(2026, 11, 23, 8, 30);
    final prayers = upcomingPrayers(
      scheduleOn: _dubai,
      now: now,
      l10n: l10n,
      language: 'en',
    );
    expect(prayers.first.name, l10n.prayerAsr);
    expect(prayers.map((p) => p.name).toList(), [
      l10n.prayerAsr,
      l10n.prayerMaghrib,
      l10n.prayerIsha,
      l10n.prayerFajr,
      l10n.prayerDhuhr,
      l10n.prayerAsr,
      l10n.prayerMaghrib,
      l10n.prayerIsha,
    ]);
    expect(prayers.every((p) => p.at.isAfter(now)), isTrue);
  });

  test('between the adhan and the iqama the iqama comes first', () {
    final today = _dubai(DateTime.utc(2026, 11, 23, 8));
    final asr = today.today.firstWhere((e) => e.slot == PrayerSlot.asr);
    final now = asr.time.add(const Duration(minutes: 5));
    final prayers = upcomingPrayers(
      scheduleOn: _dubai,
      now: now,
      l10n: l10n,
      language: 'en',
      offsets: IqamaOffsets.forCountry('AE'),
    );
    expect(prayers.first.name, l10n.iqamaOf(l10n.prayerAsr));
    expect(prayers.first.at, asr.time.add(const Duration(minutes: 20)));
    expect(prayers[1].name, l10n.prayerMaghrib);
    expect(prayers[2].name, l10n.iqamaOf(l10n.prayerMaghrib));
  });

  testWidgets('the app publishes the coming prayers with the place', (
    tester,
  ) async {
    final widget = _RecordingWidget();
    await pumpMadarApp(
      tester,
      store: InMemoryKeyValueStore({
        WorshipLocationController.cityKey: ManualCity.dubai.id,
      }),
      additionalOverrides: [prayerWidgetProvider.overrideWithValue(widget)],
    );
    await tester.pump(const Duration(seconds: 2));
    expect(widget.published, isNotEmpty);
    final snapshot = widget.published.last;
    expect(snapshot.place, l10n.cityDubai);
    expect(snapshot.prayers, isNotEmpty);
    expect(snapshot.data['place'], l10n.cityDubai);
    expect(snapshot.data['style'], WidgetStyle.violet.storageValue);
  });

  group('home-screen widget data', () {
    final day = DateTime.utc(2026, 11, 22, 20);
    Map<String, Object?> data({List<ReminderVerse> verses = const []}) =>
        homeWidgetData(
          days: [for (var i = 0; i < 3; i++) day.add(Duration(days: i))],
          scheduleOn: _dubai,
          l10n: l10n,
          language: 'en',
          place: l10n.cityDubai,
          style: WidgetStyle.adaptive,
          offsets: IqamaOffsets.forCountry('AE'),
          verses: verses,
        );

    test('each day has its date and the five prayers, without sunrise', () {
      final days = data()['days']! as List<Map<String, Object?>>;
      expect(days, hasLength(3));
      final prayers = days.first['prayers']! as List<Map<String, Object?>>;
      expect(prayers.map((p) => p['name']), [
        l10n.prayerFajr,
        l10n.prayerDhuhr,
        l10n.prayerAsr,
        l10n.prayerMaghrib,
        l10n.prayerIsha,
      ]);
      expect(days.first['date'], contains('November'));
      expect(days.first['date'], contains('AH'));
    });

    test('the timeline is in order, with each iqama after its prayer', () {
      final timeline = data()['timeline']! as List<Map<String, Object?>>;
      final times = [for (final entry in timeline) entry['at']! as int];
      expect(times, [...times]..sort());
      expect(timeline, hasLength(30));
      expect(timeline[1]['label'], l10n.iqamaOf(l10n.prayerFajr));
      expect(timeline[1]['slot'], 0);
      expect(timeline.last['day'], 2);
    });

    test('the verse changes each day and opens in the Mushaf', () {
      final verses = <ReminderVerse>[
        (text: 'a', source: 'A 1', surah: 1, ayah: 1),
        (text: 'b', source: 'B 2', surah: 2, ayah: 2),
      ];
      final days = data(verses: verses)['days']! as List<Map<String, Object?>>;
      final first = days[0]['verse']! as Map<String, Object?>;
      final second = days[1]['verse']! as Map<String, Object?>;
      expect(first['text'], isNot(second['text']));
      expect(second['route'], contains('surah='));
      expect(data()['days'], everyElement(isNot(contains('verse'))));
    });
  });
}
