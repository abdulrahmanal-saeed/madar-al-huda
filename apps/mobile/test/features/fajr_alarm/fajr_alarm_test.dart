import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/localization/app_locales.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/fajr_alarm/application/fajr_alarm_controller.dart';
import 'package:madar_al_huda/features/fajr_alarm/domain/fajr_alarm.dart';
import 'package:madar_al_huda/features/prayer/domain/prayer_schedule.dart';
import 'package:madar_al_huda/features/qibla/domain/qibla_bearing.dart';
import 'package:madar_al_huda/features/reminders/data/reminder_scheduler.dart';
import 'package:madar_al_huda/features/reminders/domain/reminder_plan.dart';
import 'package:madar_al_huda/features/worship/application/worship_location.dart';
import 'package:material_ui/material_ui.dart';

import '../../helpers/places.dart';
import '../../helpers/pump_app.dart';

class _Phone implements FajrAlarmDevice {
  _Phone({this.allowed = true, this.volume = 5});

  bool allowed;
  final int volume;
  final plans = <Map<String, Object?>?>[];
  final trials = <Map<String, Object?>>[];

  @override
  Future<void> plan(Map<String, Object?>? plan) async => plans.add(plan);

  @override
  Future<FajrAlarmStatus> status() async => (
    notifications: allowed,
    exact: allowed,
    fullScreen: allowed,
    volume: volume,
  );

  @override
  Future<void> tryNow(Map<String, Object?> plan) async => trials.add(plan);

  @override
  Future<void> openFullScreenSettings() async {}
}

class _Reminders extends Fake implements ReminderScheduler {
  _Reminders(this.phone, {required this.grants});

  final _Phone phone;

  /// Whether the user allows exact alarms in Android's settings.
  final bool grants;
  int exactRequests = 0;

  @override
  Future<String?> start(void Function(String) onOpen) async => null;

  @override
  Future<void> replaceAll(List<PlannedReminder> reminders) async {}

  @override
  Future<bool> requestNotifications() async => true;

  @override
  Future<bool> requestExactAlarms() async {
    exactRequests++;
    return phone.allowed = grants;
  }
}

void main() {
  final en = lookupAppLocalizations(const Locale('en'));
  final cairo = placeOf(ManualCity.cairo);
  PrayerSchedule on(DateTime day) =>
      PrayerSchedule.calculate(place: cairo, now: day, hanafi: false);
  DateTime slot(DateTime day, PrayerSlot slot) =>
      on(day).today.firstWhere((event) => event.slot == slot).time;

  group('times', () {
    // A Tuesday, before Fajr in Cairo.
    final now = DateTime.utc(2026, 12, 22);

    test('nothing while it is off or has no day', () {
      expect(const FajrAlarm().upcoming(on, now), isEmpty);
      expect(const FajrAlarm(on: true, days: {}).upcoming(on, now), isEmpty);
    });

    test(
      'half an hour before Fajr every day, and never a time that has passed',
      () {
        final times = const FajrAlarm(on: true).upcoming(on, now, ahead: 6);
        expect(times, hasLength(7));
        expect(
          times.first,
          slot(now, PrayerSlot.fajr).subtract(const Duration(minutes: 30)),
        );
        expect(
          const FajrAlarm(time: FajrAlarmTime.atFajr).timeOn(on(now)),
          slot(now, PrayerSlot.fajr),
        );
        final later = times.first.add(const Duration(seconds: 1));
        expect(
          const FajrAlarm(on: true).upcoming(on, later, ahead: 6).first,
          times[1],
        );
      },
    );

    test('before Fajr and before sunrise', () {
      final day = DateTime.utc(2026, 12, 22, 12);
      expect(
        const FajrAlarm(
          time: FajrAlarmTime.beforeFajr,
          minutes: 30,
        ).timeOn(on(day)),
        slot(day, PrayerSlot.fajr).subtract(const Duration(minutes: 30)),
      );
      expect(
        const FajrAlarm(
          time: FajrAlarmTime.beforeSunrise,
          minutes: 45,
        ).timeOn(on(day)),
        slot(day, PrayerSlot.sunrise).subtract(const Duration(minutes: 45)),
      );
    });

    test('only on the chosen days', () {
      final times = const FajrAlarm(
        on: true,
        days: {DateTime.friday},
      ).upcoming(on, now, ahead: 20);
      expect(times, hasLength(3));
      expect(times.map((time) => time.weekday).toSet(), {DateTime.friday});
    });
  });

  test('keeps the choices, and ignores what it cannot read', () {
    const alarm = FajrAlarm(
      on: true,
      time: FajrAlarmTime.beforeSunrise,
      minutes: 40,
      days: {5, 6},
      sound: FajrAlarmSound.makkah,
      fullVolume: false,
      gradual: false,
      task: FajrAlarmTask.shake,
      snoozes: 3,
      awakeCheck: true,
    );
    expect(FajrAlarm.decode(alarm.encode()).encode(), alarm.encode());
    for (final bad in [null, '', 'x', '[]', '{"minutes":900,"days":[9]}']) {
      final read = FajrAlarm.decode(bad);
      expect(read.on, isFalse);
      expect(read.minutes, 30);
      expect(read.fullVolume, isTrue);
    }
  });

  group('page', () {
    Future<InMemoryKeyValueStore> open(
      WidgetTester tester,
      _Phone phone, {
      Map<String, Object> saved = const {},
      ReminderScheduler? reminders,
    }) async {
      final store = InMemoryKeyValueStore({
        WorshipLocationController.cityKey: ManualCity.cairo.id,
        ...saved,
      });
      await pumpMadarApp(
        tester,
        store: store,
        size: const Size(412, 3000),
        initialLocation: AppRoutes.fajrAlarm,
        additionalOverrides: [
          fajrAlarmDeviceProvider.overrideWithValue(phone),
          if (reminders != null)
            reminderSchedulerProvider.overrideWithValue(reminders),
        ],
      );
      return store;
    }

    testWidgets('is off until it is turned on, then plans weeks ahead', (
      tester,
    ) async {
      final phone = _Phone();
      final store = await open(tester, phone);
      expect(phone.plans.whereType<Map<String, Object?>>(), isEmpty);
      await tester.tap(find.byKey(const Key('fajr-alarm-switch')));
      await tester.pumpAndSettle();
      expect(find.byKey(const Key('fajr-alarm-next')), findsOneWidget);
      // A chosen day must stay readable on its marked chip.
      final day = find.byKey(const ValueKey('fajr-day-5'));
      final label = tester.widget<DefaultTextStyle>(
        find
            .ancestor(
              of: find.descendant(of: day, matching: find.byType(Text)),
              matching: find.byType(DefaultTextStyle),
            )
            .first,
      );
      expect(
        label.style.color,
        Theme.of(tester.element(day)).colorScheme.onPrimaryContainer,
      );
      final plan = phone.plans.last!;
      expect(plan['times'], hasLength(greaterThan(40)));
      expect(plan['task'], 'none');
      expect(plan['sound'], 'alarm_loud');
      expect(plan['fullVolume'], isTrue);
      final texts = plan['texts']! as Map<String, String>;
      expect(texts.values.every((text) => text.trim().isNotEmpty), isTrue);
      expect(store.getString(FajrAlarmController.key), contains('"on":true'));

      await tester.tap(find.byKey(const ValueKey('fajr-task-maths')));
      await tester.pumpAndSettle();
      expect(phone.plans.last!['task'], 'maths');
      expect(find.text(en.fajrAlarmTaskNote), findsOneWidget);

      await tester.tap(find.byKey(const Key('fajr-alarm-switch')));
      await tester.pumpAndSettle();
      expect(phone.plans.last, isNull);
    });

    for (final grants in [true, false]) {
      testWidgets('turns on only with exact alarms (allowed: $grants)', (
        tester,
      ) async {
        final phone = _Phone(allowed: false);
        final reminders = _Reminders(phone, grants: grants);
        final store = await open(tester, phone, reminders: reminders);
        await tester.tap(find.byKey(const Key('fajr-alarm-switch')));
        await tester.pumpAndSettle();
        expect(find.byKey(const Key('exact-alarm-prompt')), findsOneWidget);
        await tester.tap(find.byKey(const Key('exact-alarm-allow')));
        await tester.pumpAndSettle();
        expect(reminders.exactRequests, 1);
        expect(
          FajrAlarm.decode(store.getString(FajrAlarmController.key)).on,
          grants,
        );
        expect(
          find.text(en.fajrAlarmNeedsExact),
          grants ? findsNothing : findsOneWidget,
        );
      });
    }

    testWidgets('says what the phone does not allow', (tester) async {
      await open(
        tester,
        _Phone(allowed: false, volume: 0),
        saved: {
          FajrAlarmController.key: const FajrAlarm(
            on: true,
            fullVolume: false,
          ).encode(),
        },
      );
      expect(find.text(en.fajrAlarmNeedsNotices), findsOneWidget);
      expect(find.text(en.fajrAlarmNeedsExact), findsOneWidget);
      expect(find.text(en.fajrAlarmNeedsScreen), findsOneWidget);
      expect(find.text(en.fajrAlarmNoVolume), findsOneWidget);
    });

    testWidgets('can be tried while it is off', (tester) async {
      final phone = _Phone();
      await open(tester, phone);
      await tester.tap(find.byKey(const Key('fajr-alarm-try')));
      await tester.pumpAndSettle();
      expect(phone.trials.single['sound'], 'alarm_loud');
      expect(phone.trials.single['times'], isEmpty);
      expect(phone.plans.whereType<Map<String, Object?>>(), isEmpty);
    });
  });
}
