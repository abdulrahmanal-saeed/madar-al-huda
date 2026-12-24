import 'dart:io';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/app/first_run.dart';
import 'package:madar_al_huda/core/audio/audio_progress.dart';
import 'package:madar_al_huda/core/content/content_news.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/features/journeys/data/journey_calendar_store.dart';
import 'package:madar_al_huda/features/journeys/data/journey_text_scale.dart';
import 'package:madar_al_huda/features/journeys/data/journeys_store.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_calendar.dart';
import 'package:madar_al_huda/features/journeys/domain/journey_enrollment.dart';
import 'package:madar_al_huda/features/prayer/application/prayer_preferences.dart';
import 'package:madar_al_huda/features/prayer/application/prayer_widget_sync.dart';
import 'package:madar_al_huda/features/prayer/domain/prayer_schedule.dart';
import 'package:madar_al_huda/features/quran/data/mushaf_source.dart';
import 'package:madar_al_huda/main.dart';
import 'package:shared_preferences_platform_interface/in_memory_shared_preferences_async.dart';
import 'package:shared_preferences_platform_interface/shared_preferences_async_platform_interface.dart';

void main() {
  test('the real store accepts the first-run flag', () async {
    // Regression: a key missing from the allow list made the platform store
    // throw at startup, leaving a grey screen after the splash.
    SharedPreferencesAsyncPlatform.instance =
        InMemorySharedPreferencesAsync.empty();
    final store = await SharedPreferencesKeyValueStore.create(
      allowList: storageAllowList,
    );
    expect(firstRunDone(store), isFalse);
    await store.setBool(firstRunDoneKey, value: true);
    expect(firstRunDone(store), isTrue);
  });

  test('the production store accepts the widget style', () async {
    // Regression: the widget style was read at startup on Android without
    // being in the allow list, so the app never got past the splash.
    SharedPreferencesAsyncPlatform.instance =
        InMemorySharedPreferencesAsync.empty();
    final store = await SharedPreferencesKeyValueStore.create(
      allowList: storageAllowList,
    );
    final container = ProviderContainer(
      overrides: [keyValueStoreProvider.overrideWithValue(store)],
    );
    addTearDown(container.dispose);
    expect(container.read(widgetStyleProvider), WidgetStyle.violet);
    await container
        .read(widgetStyleProvider.notifier)
        .select(WidgetStyle.adaptive);
    expect(container.read(widgetStyleProvider), WidgetStyle.adaptive);
  });

  test('the production store keeps an added Mushaf edition', () async {
    SharedPreferencesAsyncPlatform.instance =
        InMemorySharedPreferencesAsync.empty();
    final store = await SharedPreferencesKeyValueStore.create(
      allowList: storageAllowList,
    );
    for (final key in [
      MushafSourceController.key,
      MushafSourceController.hostedKey,
    ]) {
      expect(store.getString(key), isNull);
      await store.setString(key, '{}');
      expect(store.getString(key), '{}');
    }
  });

  test('the production store accepts journey progress', () async {
    SharedPreferencesAsyncPlatform.instance =
        InMemorySharedPreferencesAsync.empty();
    final store = await SharedPreferencesKeyValueStore.create(
      allowList: storageAllowList,
    );
    final journeys = JourneysStore(store);
    await journeys.write(const JourneyEnrollment(journeyId: 'quran-tafsir'));
    expect(journeys.read('quran-tafsir'), isNotNull);
  });

  test('the production store keeps journey date corrections', () async {
    SharedPreferencesAsyncPlatform.instance =
        InMemorySharedPreferencesAsync.empty();
    final store = await SharedPreferencesKeyValueStore.create(
      allowList: storageAllowList,
    );
    final calendar = JourneyCalendarStore(store);
    await calendar.write(
      const JourneyCalendar().correct(
        1448,
        9,
        const JourneyMonthCorrection(shiftDays: 1, length: 29),
      ),
    );
    expect(calendar.read().month(1448, 9)!.length, 29);
    await calendar.write(const JourneyCalendar());
    expect(store.getString(journeyCalendarStorageKey), isNull);
  });

  test('every versioned key in the app is in the allow list', () {
    // Regression: a journey lesson would not open, and episode progress was
    // never saved, because their keys were missing. Tests that use the
    // in-memory store cannot see that, so the sources are read instead.
    final literal = RegExp(r"'([a-z][A-Za-z0-9_.-]*\.v\d+)'");
    final missing = <String>{
      for (final file in Directory(
        'lib',
      ).listSync(recursive: true).whereType<File>())
        if (file.path.endsWith('.dart') && !file.path.contains('pilot'))
          for (final match in literal.allMatches(file.readAsStringSync()))
            if (!storageAllowList.contains(match[1])) match[1]!,
    };
    expect(missing, isEmpty);
  });

  test('the production store keeps the lesson size and progress', () async {
    SharedPreferencesAsyncPlatform.instance =
        InMemorySharedPreferencesAsync.empty();
    final store = await SharedPreferencesKeyValueStore.create(
      allowList: storageAllowList,
    );
    final container = ProviderContainer(
      overrides: [keyValueStoreProvider.overrideWithValue(store)],
    );
    addTearDown(container.dispose);

    expect(container.read(journeyTextScaleProvider), 1);
    await container.read(journeyTextScaleProvider.notifier).set(1.3);
    expect(store.getString(JourneyTextScale.key), '1.30');

    await store.setString(AudioProgress.key, '{}');
    expect(store.getString(AudioProgress.key), '{}');
  });

  test('a store that cannot answer never blocks startup', () async {
    SharedPreferencesAsyncPlatform.instance =
        InMemorySharedPreferencesAsync.empty();
    final store = await SharedPreferencesKeyValueStore.create(
      allowList: const {'something.else.v1'},
    );
    expect(firstRunDone(store), isTrue);
  });

  test(
    'the production store accepts the news and Mushaf preferences',
    () async {
      SharedPreferencesAsyncPlatform.instance =
          InMemorySharedPreferencesAsync.empty();
      final store = await SharedPreferencesKeyValueStore.create(
        allowList: storageAllowList,
      );
      final container = ProviderContainer(
        overrides: [keyValueStoreProvider.overrideWithValue(store)],
      );
      addTearDown(container.dispose);

      expect(container.read(contentNewsProvider), isTrue);
      await container.read(contentNewsProvider.notifier).set(false);
      expect(store.getBool(ContentNewsPreference.key), isFalse);

      expect(container.read(mushafSourceProvider), MushafSource.tajweed);
      const edition = MushafSource.madinah;
      await container.read(mushafSourceProvider.notifier).select(edition);
      expect(store.getString(MushafSourceController.key), edition.name);

      expect(container.read(tajweedColorsProvider), isFalse);
      await container.read(tajweedColorsProvider.notifier).select(true);
      expect(store.getBool(TajweedColors.key), isTrue);

      await container
          .read(iqamaOverridesProvider.notifier)
          .set(PrayerSlot.isha, 30);
      expect(store.getString(IqamaOverrides.key), isNotNull);
    },
  );
}
