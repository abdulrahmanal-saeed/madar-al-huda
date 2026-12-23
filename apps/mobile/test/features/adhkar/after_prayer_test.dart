import 'dart:convert';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/generated/app_localizations.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/adhkar/data/adhkar_catalog.dart';
import 'package:madar_al_huda/features/adhkar/data/adhkar_progress.dart';
import 'package:madar_al_huda/features/adhkar/presentation/dhikr_reader.dart';
import 'package:madar_al_huda/features/prayer/domain/prayer_schedule.dart';
import 'package:madar_al_huda/features/worship/application/current_worship_moment.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/pump_app.dart';

/// Placeholder entries: one for every prayer, one for Fajr alone and one for
/// Fajr and Maghrib.
AdhkarCatalog _catalog() => AdhkarCatalog.fromJson({
  'sections': {
    for (final id in ['daily', 'routine', 'hisn', 'merits', 'quranDuas'])
      id: {'ar': id, 'en': id},
  },
  'daily': {
    'entries': [
      for (final (id, prayers) in [
        ('every', null),
        ('fajr-only', ['fajr']),
        ('fajr-maghrib', ['fajr', 'maghrib', 'someday']),
      ])
        {
          'id': id,
          'title': {'ar': 'ذكر $id', 'en': 'Dhikr $id'},
          'wording': {'ar': 'نص $id', 'en': 'Text $id'},
          'repeat': [
            {'unit': 'dhikr', 'count': 1},
          ],
          'prayers': ?prayers,
        },
    ],
    'groups': [
      {
        'id': 'morning',
        'title': {'ar': 'الصباح', 'en': 'Morning'},
        'entries': ['every'],
      },
      {
        'id': 'after-prayer',
        'title': {'ar': 'بعد الصلاة', 'en': 'After prayer'},
        'entries': ['every', 'fajr-only', 'fajr-maghrib'],
      },
    ],
  },
  'merits': <Object?>[],
  'hisn': {'topics': <Object?>[], 'chapterTitles': <Object?>[]},
});

void main() {
  final group = _catalog().groups.last;
  List<String> of(String prayer) => [
    for (final entry in group.prayerSession(prayer).entries) entry.id,
  ];

  test('each prayer shows its own adhkar, in the group order', () {
    expect(of('fajr'), ['every', 'fajr-only', 'fajr-maghrib']);
    expect(of('maghrib'), ['every', 'fajr-maghrib']);
    for (final prayer in ['dhuhr', 'asr', 'isha']) {
      expect(of(prayer), ['every']);
    }
  });

  test('a prayer counts as finished by its own adhkar alone', () {
    const day = '2026-12-22';
    const progress = AdhkarProgress(
      counts: {
        '$day/after-prayer-dhuhr/every/own': 1,
        '$day/after-prayer-fajr/every/own': 1,
      },
    );
    expect(progress.completedInGroup(day, group), 1);
    expect(progress.groupGoal(group), 5);
  });

  testWidgets('opens on the last prayer, and the strip changes it', (
    tester,
  ) async {
    final yesterday = DateTime.now().subtract(const Duration(days: 1));
    final store = InMemoryKeyValueStore();
    await pumpMadarApp(
      tester,
      store: store,
      deviceLocales: const [Locale('en')],
      initialLocation: AppRoutes.adhkarGroup('after-prayer'),
      adhkarCatalog: _catalog(),
      additionalOverrides: [
        lastPrayerProvider.overrideWithValue((
          slot: PrayerSlot.isha,
          day: yesterday,
        )),
      ],
    );
    final l10n = lookupAppLocalizations(const Locale('en'));
    DhikrReader reader() => tester.widget(find.byType(DhikrReader));
    bool chosen(PrayerSlot slot) => tester
        .widget<ChoiceChip>(
          find.byKey(ValueKey('after-prayer-choice-${slot.name}')),
        )
        .selected;

    expect(reader().group.id, 'after-prayer-isha');
    expect(chosen(PrayerSlot.isha), isTrue);
    expect(find.byType(ChoiceChip), findsNWidgets(5));

    // Past midnight, Isha's count stays on its evening's day.
    await tester.tap(find.text(l10n.adhkarCountOnce));
    await tester.pumpAndSettle();
    final counts =
        (jsonDecode(store.getString(AdhkarProgressController.key)!)
                as Map<String, Object?>)['counts']!
            as Map<String, Object?>;
    expect(counts, {
      '${adhkarDayKey(yesterday)}/after-prayer-isha/every/own': 1,
    });

    await tester.tap(find.byKey(const ValueKey('after-prayer-choice-fajr')));
    await tester.pumpAndSettle();
    expect(reader().group.id, 'after-prayer-fajr');
    expect(reader().group.entries, hasLength(3));
    expect(chosen(PrayerSlot.isha), isFalse);
    expect(find.text(l10n.adhkarCountOnce), findsOneWidget);
    expect(tester.takeException(), isNull);
  });
}
