import 'dart:async';
import 'dart:convert';
import 'dart:io';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/localization/civil_hijri_date.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/core/storage/storage_providers.dart';
import 'package:madar_al_huda/core/theme/brand_season.dart';
import 'package:madar_al_huda/features/prayer/application/prayer_preferences.dart';
import 'package:madar_al_huda/features/prayer/domain/iqama.dart';
import 'package:madar_al_huda/features/prayer/domain/prayer_method.dart';
import 'package:madar_al_huda/features/prayer/domain/prayer_schedule.dart';
import 'package:madar_al_huda/features/qibla/domain/qibla_bearing.dart';
import 'package:madar_al_huda/features/qibla/presentation/qibla_screen.dart';
import 'package:madar_al_huda/features/quran/application/reading_preferences.dart';
import 'package:madar_al_huda/features/ramadan/domain/ramadan.dart';
import 'package:madar_al_huda/features/worship/application/worship_location.dart';
import 'package:material_ui/material_ui.dart';

/// M4-06 (REQ-017, REQ-021, REQ-023, REQ-024): what the installed app does with a default and with a choice the user made, the prayer
/// methods against pinned fixtures, midnight and clock changes, the compass without a sensor, and a season change that leaves dates alone.
/// The fixtures are the ones the dashboard side checks too (hosting/tests/fixtures/prayer-method-fixtures.json): they were pinned from
/// the shipped library, so they catch drift on either side; they are not a statement by any prayer authority.
Map<String, dynamic> _fixtures() => jsonDecode(
  File('../../hosting/tests/fixtures/prayer-method-fixtures.json')
      .readAsStringSync(),
) as Map<String, dynamic>;

ProviderContainer _app(InMemoryKeyValueStore store) {
  final container = ProviderContainer(
    overrides: [keyValueStoreProvider.overrideWithValue(store)],
  );
  addTearDown(container.dispose);
  return container;
}

void main() {
  final fixtures = _fixtures();

  group('prayer methods and regions', () {
    test('every method the app ships keeps the pinned angles', () {
      final methods = fixtures['methods'] as Map<String, dynamic>;
      expect(
        PrayerMethod.values.map((m) => m.name).toSet(),
        methods.keys.toSet(),
        reason: 'a method added or removed needs a new fixture and review',
      );
      for (final method in PrayerMethod.values) {
        final pinned = methods[method.name] as Map<String, dynamic>;
        final p = method.parameters();
        expect(
          p.fajrAngle,
          (pinned['fajrAngle'] as num).toDouble(),
          reason: method.name,
        );
        expect(
          p.ishaAngle,
          (pinned['ishaAngle'] as num).toDouble(),
          reason: method.name,
        );
        expect(
          p.ishaInterval,
          (pinned['ishaInterval'] as num).toInt(),
          reason: method.name,
        );
      }
    });

    test('the country each method follows matches the dashboard list', () {
      final countries = fixtures['countries'] as Map<String, dynamic>;
      expect(countries, isNotEmpty);
      for (final MapEntry(:key, :value) in countries.entries) {
        expect(PrayerMethod.forCountry(key).name, value, reason: key);
      }
      // A place outside the list follows the Muslim World League.
      expect(PrayerMethod.forCountry('ZZ'), PrayerMethod.muslimWorldLeague);
    });

    test('iqama gaps by country match the dashboard list', () {
      Map<String, int> gaps(String country) => {
        for (final slot in iqamaPrayers)
          slot.name: IqamaOffsets.forCountry(country).of(slot),
      };
      expect(gaps('AE'), (fixtures['iqamaAE'] as Map).cast<String, int>());
      expect(gaps('EG'), (fixtures['iqamaDefault'] as Map).cast<String, int>());
    });

    test('pinned schedules hold at midnight and across clock changes', () {
      final samples = (fixtures['samples'] as List)
          .cast<Map<String, dynamic>>();
      expect(samples.length, greaterThanOrEqualTo(10));
      for (final sample in samples) {
        final result = PrayerSchedule.calculate(
          place: PrayerPlace(
            point: GeoCoordinate(
              (sample['latitude'] as num).toDouble(),
              (sample['longitude'] as num).toDouble(),
            ),
            timeZone: sample['zone'] as String,
            method: PrayerMethod.values.byName(sample['method'] as String),
          ),
          now: DateTime.parse(sample['now'] as String),
          hanafi: false,
        );
        final label = '${sample['place']} ${sample['now']}';
        final times = sample['times'] as Map<String, dynamic>;
        expect(
          {for (final e in result.today) e.slot.name: e.time.toIso8601String()},
          times,
          reason: label,
        );
        for (var i = 1; i < result.today.length; i++) {
          expect(
            result.today[i - 1].time.isBefore(result.today[i].time),
            isTrue,
            reason: '$label stays in order',
          );
        }
      }
    });

    test('the local day flips at local midnight, not at UTC midnight', () {
      PrayerSchedule at(String iso) => PrayerSchedule.calculate(
        place: const PrayerPlace(
          point: GeoCoordinate(48.8566, 2.3522),
          timeZone: 'Europe/Paris',
          method: PrayerMethod.france,
        ),
        now: DateTime.parse(iso),
        hanafi: false,
      );
      // 2027-03-27 23:30 UTC is already 00:30 on the 28th in Paris. The clocks go forward at 02:00 that day, before Fajr.
      final before = at('2027-03-27T22:30:00Z');
      final after = at('2027-03-27T23:30:00Z');
      expect(before.today.first.time.day, 27);
      expect(after.today.first.time.day, 28);
      expect(before.today.first.time.timeZoneOffset, const Duration(hours: 1));
      expect(
        after.today.first.time.timeZoneOffset,
        const Duration(hours: 2),
        reason: 'the whole change day is on summer time',
      );
      expect(after.today.last.time.timeZoneOffset, const Duration(hours: 2));
    });

    test('two regions at one instant stay independent', () {
      PrayerSchedule in_(String zone, double lat, double lng, PrayerMethod m) =>
          PrayerSchedule.calculate(
            place: PrayerPlace(
              point: GeoCoordinate(lat, lng),
              timeZone: zone,
              method: m,
            ),
            now: DateTime.utc(2027, 3, 10, 12),
            hanafi: false,
          );
      final cairo = in_(
        'Africa/Cairo',
        30.0626,
        31.2497,
        PrayerMethod.egyptian,
      );
      final dubai = in_('Asia/Dubai', 25.0772, 55.3093, PrayerMethod.dubai);
      expect(
        cairo.today.first.time.toUtc() == dubai.today.first.time.toUtc(),
        isFalse,
      );
      expect(cairo.today.first.time.location.name, 'Africa/Cairo');
      expect(dubai.today.first.time.location.name, 'Asia/Dubai');
    });
  });

  group('a choice the user made stays theirs', () {
    test(
      'no saved method follows the country, and a saved one survives a restart',
      () async {
        final store = InMemoryKeyValueStore();
        var app = _app(store);
        expect(
          app.read(prayerMethodProvider),
          isNull,
          reason: 'null = the country\'s own',
        );
        // The user picks the very method that is the country default.
        await app
            .read(prayerMethodProvider.notifier)
            .select(PrayerMethod.egyptian);
        expect(store.getString(PrayerMethodChoice.key), 'egyptian');
        app = _app(store); // restart, no network involved
        expect(app.read(prayerMethodProvider), PrayerMethod.egyptian);
        await app.read(prayerMethodProvider.notifier).select(null);
        expect(store.getString(PrayerMethodChoice.key), isNull);
        expect(_app(store).read(prayerMethodProvider), isNull);
      },
    );

    test(
      'a saved iqama gap and Hanafi Asr are kept, the rest follow the country',
      () async {
        final store = InMemoryKeyValueStore();
        var app = _app(store);
        expect(app.read(hanafiAsrProvider), isFalse);
        await app.read(hanafiAsrProvider.notifier).select(true);
        await app
            .read(iqamaOverridesProvider.notifier)
            .set(PrayerSlot.fajr, 30);
        app = _app(store);
        expect(app.read(hanafiAsrProvider), isTrue);
        expect(app.read(iqamaOverridesProvider), {PrayerSlot.fajr: 30});
        final merged = IqamaOffsets.forCountry('EG')
            .merge(app.read(iqamaOverridesProvider));
        expect(merged.of(PrayerSlot.fajr), 30);
        expect(
          merged.of(PrayerSlot.dhuhr),
          IqamaOffsets.forCountry('EG').of(PrayerSlot.dhuhr),
        );
      },
    );

    test('reading preferences: defaults, a saved value equal to the default, an older partial value, a damaged one', () async {
      // New user.
      final fresh = InMemoryKeyValueStore();
      expect(_app(fresh).read(readingPreferencesProvider), (
        fontSize: defaultReadingFontSize,
        paper: ReadingPaper.auto,
        mode: ReadingMode.page,
      ));
      // A user who saved the very default value: the stored value stays, and survives a restart.
      await _app(fresh)
          .read(readingPreferencesProvider.notifier)
          .setFontSize(defaultReadingFontSize);
      final saved = jsonDecode(
        fresh.getString(ReadingPreferencesController.key)!,
      ) as Map<String, Object?>;
      expect(saved['fontSize'], defaultReadingFontSize);
      expect(
        saved.keys,
        containsAll(['fontSize', 'paper', 'mode']),
        reason: 'one change writes every field: a stored group cannot be told from a choice',
      );
      // An older save with one field: the others fall back to defaults, the saved one is kept.
      final partial = InMemoryKeyValueStore({
        ReadingPreferencesController.key: '{"fontSize":33}',
      });
      final read = _app(partial).read(readingPreferencesProvider);
      expect(read.fontSize, 33);
      expect(read.paper, ReadingPaper.auto);
      expect(read.mode, ReadingMode.scroll);
      // Out of range and damaged values never crash and never leave the range.
      expect(
        _app(
          InMemoryKeyValueStore({
            ReadingPreferencesController.key: '{"fontSize":999}',
          }),
        ).read(readingPreferencesProvider).fontSize,
        maxReadingFontSize,
      );
      expect(
        _app(
          InMemoryKeyValueStore({ReadingPreferencesController.key: 'not json'}),
        ).read(readingPreferencesProvider).fontSize,
        defaultReadingFontSize,
      );
    });
  });

  group('qibla guidance', () {
    test(
      'the direction is geometry only and does not depend on any setting',
      () {
        const cairo = GeoCoordinate(30.0626, 31.2497);
        final first = QiblaBearing.calculate(cairo);
        expect(QiblaBearing.calculate(cairo), first);
        expect(
          first,
          closeTo(136.2, 0.6),
          reason: 'Cairo faces south-east to Makkah',
        );
      },
    );

    testWidgets(
      'without a compass sensor the direction stays and no heading is claimed',
      (tester) async {
        const declination = MethodChannel('madar/geomagnetic');
        final messenger =
            TestDefaultBinaryMessengerBinding.instance.defaultBinaryMessenger;
        messenger.setMockMethodCallHandler(declination, (_) async => 5.0);
        addTearDown(
          () => messenger.setMockMethodCallHandler(declination, null),
        );
        const locale = Locale('en');
        final l10n = lookupAppLocalizations(locale);
        tester.view.physicalSize = const Size(412, 915);
        tester.view.devicePixelRatio = 1;
        addTearDown(tester.view.reset);
        await tester.pumpWidget(
          ProviderScope(
            overrides: [
              keyValueStoreProvider.overrideWithValue(
                InMemoryKeyValueStore({
                  WorshipLocationController.cityKey: 'dubai-ae',
                }),
              ),
              magneticHeadingProvider.overrideWith(
                (_) => Stream<MagneticHeading>.error(
                  PlatformException(code: 'NO_SENSOR'),
                ),
              ),
            ],
            child: const MaterialApp(
              locale: locale,
              localizationsDelegates: AppLocalizations.localizationsDelegates,
              supportedLocales: AppLocalizations.supportedLocales,
              home: QiblaScreen(),
            ),
          ),
        );
        for (var i = 0; i < 10; i++) {
          await tester.pump(const Duration(milliseconds: 300));
        }
        expect(tester.takeException(), isNull);
        // Riverpod retries a failed sensor stream, so the screen honestly says it is waiting; it never claims a heading or an alignment.
        expect(
          find.text('Qibla angle 258°'),
          findsOneWidget,
          reason: 'the direction does not need the sensor',
        );
        expect(find.text(l10n.compassHoldFlat), findsNothing);
        expect(find.text(l10n.compassAligned), findsNothing);
      },
    );
  });

  group('calendar and season', () {
    test('the Hijri dates match the pinned fixtures', () {
      final hijri = fixtures['hijri'] as Map<String, dynamic>;
      for (final MapEntry(:key, :value) in hijri.entries) {
        final h = civilHijri(DateTime.parse(key))!;
        expect(
          {'year': h.year, 'month': h.month, 'day': h.day},
          value,
          reason: key,
        );
      }
    });

    test(
      'the Ramadan season starts the day Ramadan starts and changes no date',
      () {
        final eve = DateTime(2027, 2, 7);
        final first = DateTime(2027, 2, 8);
        expect(BrandSeason.on(eve), BrandSeason.regular);
        expect(BrandSeason.on(first), BrandSeason.ramadan);
        // The dates are the calendar's, whatever the season decoration is.
        final upcomingOnEve = ramadanDates(eve, upcoming: true)!;
        final upcomingOnFirst = ramadanDates(first, upcoming: true)!;
        expect(upcomingOnEve, upcomingOnFirst);
        expect(upcomingOnEve.first, DateTime.utc(2027, 2, 8));
        expect(upcomingOnEve.length, 29);
        expect(
          ramadanDates(eve),
          isNull,
          reason: 'not Ramadan yet: no countdown',
        );
        expect(ramadanDates(first)!.first, DateTime.utc(2027, 2, 8));
      },
    );

    test(
      'each day belongs to one Hijri day, so a day is never counted twice',
      () {
        DateTime d(int n) => DateTime.utc(2027, 2, 8).add(Duration(days: n));
        final days = [for (var i = 0; i < 31; i++) civilHijri(d(i))!];
        for (var i = 1; i < days.length; i++) {
          final a = days[i - 1];
          final b = days[i];
          expect(
            (b.month == a.month && b.day == a.day + 1) ||
                (b.month == a.month + 1 && b.day == 1),
            isTrue,
            reason: 'day $i follows day ${i - 1}',
          );
        }
      },
    );
  });
}
