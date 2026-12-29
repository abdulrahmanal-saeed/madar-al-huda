import 'package:flutter/services.dart';
import 'package:flutter/widgets.dart';
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/app/season_look_sync.dart';
import 'package:madar_al_huda/core/config/season_look.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/fajr_alarm/application/fajr_alarm_controller.dart';
import 'package:madar_al_huda/features/fajr_alarm/domain/fajr_alarm.dart';
import 'package:madar_al_huda/features/prayer/application/prayer_widget_sync.dart';
import 'package:madar_al_huda/features/qibla/domain/qibla_bearing.dart';
import 'package:madar_al_huda/features/reminders/data/reminder_scheduler.dart';
import 'package:madar_al_huda/features/reminders/domain/reminder_plan.dart';
import 'package:madar_al_huda/features/worship/application/worship_location.dart';

import '../helpers/pump_app.dart';

/// Sends the reminders as the phone does, without the notification plugin.
class _Reminders extends Fake implements ReminderScheduler {
  @override
  Future<String?> start(void Function(String) onOpen) async => null;

  @override
  Future<void> replaceAll(List<PlannedReminder> reminders) =>
      worshipAlarms.invokeMethod<void>('replace', <Object?>[]);
}

class _Widget implements PrayerWidget {
  @override
  Future<void> publish(WidgetSnapshot snapshot) async {}
}

/// audio_service starts the app's Dart code with no activity when the system
/// or a headset asks for its media service. The channels that MadarActivity
/// answers have nobody behind them until the app is opened.
void main() {
  const channels = [
    'madar/worship_alarms',
    'madar/fajr_alarm',
    'madar/season_look',
  ];
  final calls = <String>[];

  void answer(WidgetTester tester, {required bool activity}) {
    for (final name in channels) {
      tester.binding.defaultBinaryMessenger.setMockMessageHandler(name, (
        message,
      ) async {
        if (!activity) return null; // What the engine says with no handler.
        const codec = StandardMethodCodec();
        calls.add('$name ${codec.decodeMethodCall(message).method}');
        return codec.encodeSuccessEnvelope(null);
      });
      addTearDown(
        () => tester.binding.defaultBinaryMessenger.setMockMessageHandler(
          name,
          null,
        ),
      );
    }
  }

  Future<void> start(WidgetTester tester) => pumpMadarApp(
    tester,
    store: InMemoryKeyValueStore({
      WorshipLocationController.cityKey: ManualCity.cairo.id,
      FajrAlarmController.key: const FajrAlarm(on: true).encode(),
    }),
    additionalOverrides: [
      reminderSchedulerProvider.overrideWithValue(_Reminders()),
      fajrAlarmDeviceProvider.overrideWithValue(const PhoneFajrAlarm()),
      prayerWidgetProvider.overrideWithValue(_Widget()),
      seasonLookTargetProvider.overrideWithValue(const PhoneSeasonLooks()),
      seasonLookPlanProvider.overrideWithValue(const <SeasonLookRun>[]),
    ],
  );

  setUp(calls.clear);

  testWidgets('started with no screen, the alarms are planned once the app is '
      'opened, and nothing is reported', (tester) async {
    expect(tester.binding.lifecycleState, isNull);
    answer(tester, activity: false);
    await start(tester);
    await tester.pump(const Duration(seconds: 2));
    expect(tester.takeException(), isNull);

    // The user opens the app: the same Dart code, now with the activity.
    answer(tester, activity: true);
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    await tester.pump();
    await tester.pump(const Duration(seconds: 2));
    await tester.pump();

    expect(tester.takeException(), isNull);
    expect(
      calls,
      unorderedEquals([
        'madar/fajr_alarm plan',
        'madar/season_look plan',
        'madar/worship_alarms replace',
        'madar/worship_alarms status',
      ]),
    );
  });

  testWidgets('with the app on screen, a phone that does not answer is still '
      'reported', (tester) async {
    tester.binding.handleAppLifecycleStateChanged(AppLifecycleState.resumed);
    answer(tester, activity: false);
    await start(tester);
    await tester.pump(const Duration(seconds: 2));
    expect(tester.takeException(), isNotNull);
  });
}
