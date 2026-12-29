import 'dart:async';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/app_locales.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/platform/app_screen.dart';
import '../../../core/storage/storage_providers.dart';
import '../../prayer/application/prayer_preferences.dart';
import '../../prayer/domain/prayer_schedule.dart';
import '../../worship/application/worship_location.dart';
import '../domain/fajr_alarm.dart';

final fajrAlarmProvider = NotifierProvider<FajrAlarmController, FajrAlarm>(
  FajrAlarmController.new,
);

class FajrAlarmController extends Notifier<FajrAlarm> {
  static const key = 'fajr.alarm.v1';
  Future<void> _save = Future.value();

  @override
  FajrAlarm build() =>
      FajrAlarm.decode(ref.watch(keyValueStoreProvider).getString(key));

  /// Applies [next] at once and saves it in order.
  Future<void> update(FajrAlarm next) {
    state = next;
    final store = ref.read(keyValueStoreProvider);
    final write = _save.then((_) => store.setString(key, next.encode()));
    _save = write.then<void>((_) {}, onError: (Object _, StackTrace _) {});
    return write;
  }
}

/// What the phone allows the alarm to do now.
typedef FajrAlarmStatus = ({
  bool notifications,
  bool exact,
  bool fullScreen,
  int volume,
});

/// The phone side of the alarm. The default does nothing, so tests and the
/// website never touch the channel; `main` installs [PhoneFajrAlarm] on
/// Android.
final fajrAlarmDeviceProvider = Provider<FajrAlarmDevice?>((_) => null);

abstract interface class FajrAlarmDevice {
  /// Replaces what is planned; null turns the alarm off.
  Future<void> plan(Map<String, Object?>? plan);
  Future<FajrAlarmStatus> status();

  /// Rings with [plan] now, for a minute at most.
  Future<void> tryNow(Map<String, Object?> plan);
  Future<void> openFullScreenSettings();
}

final class PhoneFajrAlarm implements FajrAlarmDevice {
  const PhoneFajrAlarm();

  static const _channel = MethodChannel('madar/fajr_alarm');

  @override
  Future<void> plan(Map<String, Object?>? plan) =>
      _channel.invokeMethod<void>('plan', plan);

  @override
  Future<FajrAlarmStatus> status() async {
    final data =
        await _channel.invokeMapMethod<String, Object?>('status') ?? const {};
    return (
      notifications: data['notifications'] == true,
      exact: data['exact'] == true,
      fullScreen: data['fullScreen'] == true,
      volume: data['volume'] as int? ?? 0,
    );
  }

  @override
  Future<void> tryNow(Map<String, Object?> plan) =>
      _channel.invokeMethod<void>('try', plan);

  @override
  Future<void> openFullScreenSettings() =>
      _channel.invokeMethod<void>('fullScreenSettings');
}

/// The times the alarm will ring, or none without a city.
final fajrAlarmTimesProvider = Provider.family<List<DateTime>, DateTime>((
  ref,
  now,
) {
  final place = ref.watch(prayerPlaceProvider);
  if (place == null) return const [];
  final hanafi = ref.watch(hanafiAsrProvider);
  return ref
      .watch(fajrAlarmProvider)
      .upcoming(
        (day) =>
            PrayerSchedule.calculate(place: place, now: day, hanafi: hanafi),
        now,
      );
});

/// Everything the phone needs to ring without the app: times, sound, task and
/// the words on the ringing screen.
Map<String, Object?> fajrAlarmPlan(
  FajrAlarm alarm,
  List<DateTime> times,
  AppLocalizations l10n,
  String language,
) => {
  'times': [for (final time in times) time.millisecondsSinceEpoch],
  'sound': alarm.sound.sound,
  'fullVolume': alarm.fullVolume,
  'gradual': alarm.gradual,
  'task': alarm.task.name,
  'phrase': l10n.fajrAlarmPhrase,
  'snoozes': alarm.snoozes,
  'snoozeMinutes': FajrAlarm.snoozeMinutes,
  'awakeCheck': alarm.awakeCheck,
  'lang': language,
  'texts': {
    'title': l10n.fajrAlarmTitle,
    'body': l10n.fajrAlarmRingingBody,
    'stop': l10n.fajrAlarmStop,
    'openTask': l10n.fajrAlarmOpenTask,
    'snooze': l10n.fajrAlarmSnoozeFor(
      decimalFormat(language).format(FajrAlarm.snoozeMinutes),
    ),
    'stopAnyway': l10n.fajrAlarmStopAnyway,
    'tryAgain': l10n.fajrAlarmTryAgain,
    'delete': l10n.fajrAlarmDelete,
    'confirm': l10n.fajrAlarmConfirm,
    'shake': l10n.fajrAlarmShakeHint,
    'write': l10n.fajrAlarmWriteHint,
    'question': l10n.fajrAlarmQuestion,
    'questionBody': l10n.digits(l10n.fajrAlarmQuestionBody),
    'awake': l10n.fajrAlarmAwake,
  },
};

/// Keeps the phone's plan in step with the alarm, the city, the calculation
/// and the language. Times are planned weeks ahead and renewed when the app
/// comes back on a later day.
class FajrAlarmSync extends ConsumerStatefulWidget {
  const FajrAlarmSync({required this.child, super.key});

  final Widget child;

  @override
  ConsumerState<FajrAlarmSync> createState() => _FajrAlarmSyncState();
}

class _FajrAlarmSyncState extends ConsumerState<FajrAlarmSync> {
  late final AppLifecycleListener _lifecycle;
  DateTime _day = DateUtils.dateOnly(DateTime.now());
  String? _sent;

  @override
  void initState() {
    super.initState();
    _lifecycle = AppLifecycleListener(
      onResume: () {
        final today = DateUtils.dateOnly(DateTime.now());
        if (today != _day && mounted) setState(() => _day = today);
      },
    );
  }

  @override
  void dispose() {
    _lifecycle.dispose();
    super.dispose();
  }

  Future<void> _send(FajrAlarmDevice device, Map<String, Object?>? plan) async {
    try {
      await tellPhone(() => device.plan(plan), again: _sendAgain);
    } on Object catch (error, stack) {
      _sent = null;
      FlutterError.reportError(
        FlutterErrorDetails(exception: error, stack: stack),
      );
    }
  }

  void _sendAgain() {
    if (mounted) setState(() => _sent = null);
  }

  @override
  Widget build(BuildContext context) {
    final device = ref.watch(fajrAlarmDeviceProvider);
    if (device != null) {
      final alarm = ref.watch(fajrAlarmProvider);
      final times = ref.watch(fajrAlarmTimesProvider(_day));
      final plan = !alarm.on || times.isEmpty
          ? null
          : fajrAlarmPlan(
              alarm,
              times,
              context.l10n,
              Localizations.localeOf(context).languageCode,
            );
      final signature = '$plan';
      if (signature != _sent) {
        _sent = signature;
        unawaited(_send(device, plan));
      }
    }
    return widget.child;
  }
}
