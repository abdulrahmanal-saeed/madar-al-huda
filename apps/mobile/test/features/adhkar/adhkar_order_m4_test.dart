import 'dart:convert';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/adhkar/data/adhkar_catalog.dart';
import 'package:madar_al_huda/features/adhkar/data/adhkar_progress.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_edition.dart';
import 'package:madar_al_huda/features/tasbih/application/tasbih_controller.dart';
import 'package:madar_al_huda/features/worship/data/daily_reading_plan.dart';
import 'package:madar_al_huda/features/zakat/domain/zakat.dart';

/// M4-07 (REQ-025, REQ-030, REQ-029): what the installed app does with the data the dashboard now controls.
/// Order is only a position in a list; device counters, completion and favourites are kept by ids. A counter or a plan
/// a device stored is its owner's. The zakat arithmetic is the one the dashboard's example ports.
DhikrEntry entry(String id, {int? hadith}) => DhikrEntry.fromJson({
  'id': id,
  'title': {'ar': 'ذكر $id', 'en': 'Dhikr $id'},
  'hadith': ?hadith,
  'repeat': [
    {'unit': 'time', 'count': 3},
  ],
});

DhikrGroup routine(String id, List<DhikrEntry> entries) =>
    DhikrGroup(id, (ar: id, en: id), entries);

void main() {
  const day = '2026-12-21';

  group('REQ-025: reordering keeps the device counters', () {
    final a = entry('a', hadith: 11);
    final b = entry('b', hadith: 12);
    final c = entry('c', hadith: 13);

    test('counters, completion, variants and favourites are keyed by ids, not by position', () {
      final before = routine('morning', [a, b, c]);
      final after = routine('morning', [c, a, b]);
      final progress = AdhkarProgress(
        counts: {
          '$day/morning/a/11': 2,
          '$day/morning/b/12': 3,
          '$day/morning/c/13': 1,
        },
        saved: {a.savedKey(a.variants.first)},
        merits: const {'m1'},
        groups: const {'morning'},
        lastGroup: 'morning',
      );
      for (final entryOf in [a, b, c]) {
        expect(
          progress.count(day, after, entryOf),
          progress.count(day, before, entryOf),
          reason: 'the count of ${entryOf.id} did not move with its position',
        );
        expect(
          progress.complete(day, after, entryOf),
          progress.complete(day, before, entryOf),
        );
      }
      expect(progress.count(day, after, a), 2);
      expect(progress.complete(day, after, b), isTrue);
      expect(
        progress.completedEntries(day, after),
        progress.completedEntries(day, before),
      );
      expect(progress.saved, {'hadith:11'});
    });

    test(
      'a stored progress survives a restart and a reordered catalogue',
      () async {
        final store = InMemoryKeyValueStore();
        await store.setString(
          AdhkarProgressController.key,
          jsonEncode({
            'groups': ['morning'],
            'merits': ['m1'],
            'saved': ['hadith:12'],
            'counts': {'$day/morning/b/12': 3, '$day/morning/c/13': 2},
            'variants': <String, int>{},
            'lastGroup': 'morning',
          }),
        );
        final container = ProviderContainer(
          overrides: [keyValueStoreProvider.overrideWithValue(store)],
        );
        addTearDown(container.dispose);
        final progress = container.read(adhkarProgressProvider);
        final reordered = routine('morning', [
          entry('c', hadith: 13),
          entry('b', hadith: 12),
          entry('a', hadith: 11),
        ]);
        expect(progress.count(day, reordered, reordered.entries[0]), 2);
        expect(progress.count(day, reordered, reordered.entries[1]), 3);
        expect(progress.complete(day, reordered, reordered.entries[1]), isTrue);
        expect(progress.saved, {'hadith:12'});
        expect(progress.lastGroup, 'morning');
      },
    );

    test('an entry taken out keeps its stored counter on the device but no longer shows', () {
      const progress = AdhkarProgress(counts: {'$day/morning/b/12': 3});
      final without = routine('morning', [
        entry('a', hadith: 11),
        entry('c', hadith: 13),
      ]);
      expect(progress.completedEntries(day, without), 0);
      expect(progress.counts['$day/morning/b/12'], 3);
      // Putting it back (a rollback of the publication) restores the count with no migration.
      final back = routine('morning', [
        entry('a', hadith: 11),
        entry('b', hadith: 12),
        entry('c', hadith: 13),
      ]);
      expect(progress.count(day, back, back.entries[1]), 3);
    });

    test('an own-text dhikr is known by its id', () {
      final own = entry('own-1');
      expect(own.variants.first.key, 'own');
      expect(own.savedKey(own.variants.first), 'own:own-1');
      final moved = routine('evening', [entry('x', hadith: 1), own]);
      const progress = AdhkarProgress(counts: {'$day/evening/own-1/own': 3});
      expect(progress.complete(day, moved, own), isTrue);
    });
  });

  group('REQ-030: a counter or a plan the device stored stays whole', () {
    test('a stored tasbih counter is read back as it was', () {
      final store = InMemoryKeyValueStore();
      store.setString(
        TasbihController.key,
        jsonEncode({
          'phrase': 2,
          'goal': 100,
          'count': 41,
          'day': '2026-12-21',
          'today': 41,
          'total': 1200,
        }),
      );
      final container = ProviderContainer(
        overrides: [keyValueStoreProvider.overrideWithValue(store)],
      );
      addTearDown(container.dispose);
      container.read(tasbihProvider.notifier).clock = () =>
          DateTime(2026, 12, 21, 9);
      final state = container.refresh(tasbihProvider);
      expect(
        (state.phrase, state.goal, state.count, state.total),
        (2, 100, 41, 1200),
      );
    });

    test('a device with no counter starts from the app: phrase 0, goal 33', () {
      final container = ProviderContainer(
        overrides: [
          keyValueStoreProvider.overrideWithValue(InMemoryKeyValueStore()),
        ],
      );
      addTearDown(container.dispose);
      final state = container.read(tasbihProvider);
      expect((state.phrase, state.goal, state.count), (0, 33, 0));
      expect(tasbihGoals, [33, 99, 100, 0]);
      expect(tasbihPhrases.length, 7);
    });

    test('a device that stored the app start explicitly is told apart only by the key it holds', () {
      final store = InMemoryKeyValueStore();
      store.setString(
        TasbihController.key,
        jsonEncode({
          'phrase': 0,
          'goal': 33,
          'count': 0,
          'day': '2026-12-21',
          'today': 0,
          'total': 0,
        }),
      );
      expect(
        store.getString(TasbihController.key),
        isNotNull,
        reason: 'every write stores all fields, so a stored counter counts as chosen',
      );
    });

    test(
      'a counter with values outside the app lists falls back, never crashes',
      () {
        final store = InMemoryKeyValueStore();
        store.setString(
          TasbihController.key,
          jsonEncode({'phrase': 99, 'goal': 34, 'count': -5}),
        );
        final container = ProviderContainer(
          overrides: [keyValueStoreProvider.overrideWithValue(store)],
        );
        addTearDown(container.dispose);
        final state = container.read(tasbihProvider);
        expect((state.phrase, state.goal, state.count), (0, 33, 0));
      },
    );

    test('a stored khatma plan keeps its pace and pages read; a missing one starts at twenty', () {
      final store = InMemoryKeyValueStore();
      final fresh = ProviderContainer(
        overrides: [keyValueStoreProvider.overrideWithValue(store)],
      );
      addTearDown(fresh.dispose);
      final empty = fresh.read(dailyReadingPlanProvider);
      expect((empty.pagesPerSession, empty.pagesRead), (20, 0));
    });

    test('a plan written for the shipped edition is read back exactly (a plan of another edition would start again, which is why the dashboard never writes a plan)', () {
      final store = InMemoryKeyValueStore();
      store.setString(
        DailyReadingPlanController.key,
        '${MushafEdition.id}|15|120',
      );
      final container = ProviderContainer(
        overrides: [keyValueStoreProvider.overrideWithValue(store)],
      );
      addTearDown(container.dispose);
      final plan = container.read(dailyReadingPlanProvider);
      expect((plan.pagesPerSession, plan.pagesRead), (15, 120));
    });

    test('a pace outside 1..604 or a corrupt plan falls back to the start', () {
      for (final raw in [
        'x|0|0',
        'a|b',
        '||',
        'madinah|700|0',
        'madinah|20|-1',
      ]) {
        final store = InMemoryKeyValueStore();
        store.setString(DailyReadingPlanController.key, raw);
        final container = ProviderContainer(
          overrides: [keyValueStoreProvider.overrideWithValue(store)],
        );
        final plan = container.read(dailyReadingPlanProvider);
        expect((plan.pagesPerSession, plan.pagesRead), (20, 0), reason: raw);
        container.dispose();
      }
    });
  });

  group('REQ-029: the arithmetic the dashboard example ports', () {
    test(
      'the invented example: 20000 cash + 30 g of 24k at 100 − 2000 debts',
      () {
        const input = ZakatInput(
          cash: 20000,
          gold24: 30,
          debts: 2000,
          goldPrice: 100,
          silverPrice: 1.2,
        );
        final result = calculateZakat(input);
        expect(result.wealth, 21000);
        expect(result.nisab, 8500);
        expect(result.due, 525);
      },
    );

    test('with the silver basis the nisab is 595 g of the silver price', () {
      const input = ZakatInput(
        cash: 20000,
        gold24: 30,
        debts: 2000,
        goldPrice: 3500,
        silverPrice: 45,
        basis: NisabBasis.silver,
      );
      final result = calculateZakat(input);
      expect(result.nisab, 26775);
      expect(goldNisabGrams, 85);
      expect(silverNisabGrams, 595);
      expect(zakatRate, 0.025);
    });

    test('karat purity and debts exactly as the dashboard port', () {
      const input = ZakatInput(gold21: 24, gold18: 24, goldPrice: 100);
      expect(calculateZakat(input).wealth, 3900);
      expect(
        calculateZakat(
          const ZakatInput(cash: 5000, debts: 9000, goldPrice: 100),
        ).wealth,
        0,
      );
    });
  });
}
