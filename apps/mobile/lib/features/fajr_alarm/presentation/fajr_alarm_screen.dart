import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../reminders/data/reminder_scheduler.dart';
import '../../reminders/domain/reminder_settings.dart';
import '../../reminders/presentation/exact_alarm_prompt.dart';
import '../../worship/application/worship_location.dart';
import '../../worship/presentation/worship_location_picker.dart';
import '../application/fajr_alarm_controller.dart';
import '../domain/fajr_alarm.dart';

/// The optional Fajr alarm: when it rings, how it sounds and what stops it.
class FajrAlarmScreen extends ConsumerStatefulWidget {
  const FajrAlarmScreen({super.key, this.clock = DateTime.now});

  final DateTime Function() clock;

  @override
  ConsumerState<FajrAlarmScreen> createState() => _FajrAlarmScreenState();
}

class _FajrAlarmScreenState extends ConsumerState<FajrAlarmScreen> {
  FajrAlarmStatus? _status;
  bool _listening = false;
  late final AppLifecycleListener _lifecycle;
  late final DateTime _now = widget.clock();

  @override
  void initState() {
    super.initState();
    unawaited(_refresh());
    // Coming back from Android's settings may have changed a permission.
    _lifecycle = AppLifecycleListener(onResume: _refresh);
  }

  @override
  void dispose() {
    _lifecycle.dispose();
    if (_listening) unawaited(_listen(null));
    super.dispose();
  }

  Future<void> _refresh() async {
    final status = await ref.read(fajrAlarmDeviceProvider)?.status();
    if (mounted && status != null) setState(() => _status = status);
  }

  Future<void> _change(FajrAlarm next) async {
    final turnedOn = next.on && !ref.read(fajrAlarmProvider).on;
    // Some phones freeze the app while it is locked, and then only an exact
    // alarm wakes it. Without that access the alarm stays off rather than
    // promise a ring that may not come.
    if (turnedOn && _status?.exact == false) {
      await askExactAlarms(context, ref.read(reminderSchedulerProvider));
      await _refresh();
      if (!mounted) return;
      if (_status?.exact == false) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(content: Text(context.l10n.fajrAlarmNeedsExact)),
        );
        return;
      }
    }
    try {
      await ref.read(fajrAlarmProvider.notifier).update(next);
    } on Object {
      if (mounted) {
        ScaffoldMessenger.of(
          context,
        ).showSnackBar(SnackBar(content: Text(context.l10n.localSaveFailed)));
      }
    }
    if (turnedOn && _status?.notifications == false) {
      await ref.read(reminderSchedulerProvider).requestNotifications();
      await _refresh();
    }
  }

  Future<void> _listen(FajrAlarmSound? sound) async {
    if (mounted) setState(() => _listening = sound != null);
    try {
      await worshipAlarms.invokeMethod<void>('preview', sound?.sound);
    } on Object {
      if (mounted) setState(() => _listening = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final locale = Localizations.localeOf(context);
    final number = decimalFormat(locale.languageCode).format;
    final alarm = ref.watch(fajrAlarmProvider);
    final hasCity = ref.watch(prayerPlaceProvider) != null;
    final times = ref.watch(fajrAlarmTimesProvider(_now));
    final device = ref.watch(fajrAlarmDeviceProvider);
    final status = _status;
    final next = times.firstOrNull;
    // 2024-01-01 was a Monday; weeks here begin on Saturday.
    final weekdays = [
      for (final day in const [6, 7, 1, 2, 3, 4, 5])
        (
          day,
          DateFormat.E(locale.toLanguageTag()).format(DateTime(2024, 1, day)),
        ),
    ];

    Widget choices<T>(
      List<(T, String)> values,
      T selected,
      FajrAlarm Function(T) apply, {
      required String name,
    }) => RadioGroup<T>(
      groupValue: selected,
      onChanged: (value) {
        if (value != null) unawaited(_change(apply(value)));
      },
      child: Column(
        children: [
          for (final (value, label) in values)
            RadioListTile<T>(
              key: ValueKey('fajr-$name-${(value as Enum).name}'),
              value: value,
              title: Text(label),
            ),
        ],
      ),
    );

    return Scaffold(
      appBar: AppBar(title: Text(l10n.fajrAlarmTitle)),
      body: ListView(
        padding: const EdgeInsets.only(bottom: AppSpacing.xxl),
        children: [
          ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                const SizedBox(height: AppSpacing.md),
                MadarCard(
                  padding: EdgeInsets.zero,
                  child: Column(
                    children: [
                      SwitchListTile(
                        key: const Key('fajr-alarm-switch'),
                        title: Text(l10n.fajrAlarmOn),
                        subtitle: Text(l10n.fajrAlarmHint),
                        value: alarm.on,
                        onChanged: (on) =>
                            unawaited(_change(alarm.copyWith(on: on))),
                      ),
                      if (alarm.on && hasCity)
                        ListTile(
                          key: const Key('fajr-alarm-next'),
                          leading: const MadarRowIcon(Icons.alarm_outlined),
                          title: Text(
                            next == null
                                ? l10n.fajrAlarmNoDays
                                : l10n.fajrAlarmNext(
                                    DateFormat(
                                      'EEEE',
                                      locale.toLanguageTag(),
                                    ).add_jm().format(next),
                                  ),
                          ),
                        ),
                    ],
                  ),
                ),
                if (!hasCity) ...[
                  _Notice(
                    icon: Icons.location_off_outlined,
                    text: l10n.fajrAlarmNeedsCity,
                  ),
                  const SizedBox(height: AppSpacing.sm),
                  const WorshipLocationPicker(compact: true),
                ],
                if (alarm.on && status != null) ...[
                  if (!status.notifications)
                    _Notice(
                      icon: Icons.notifications_off_outlined,
                      text: l10n.fajrAlarmNeedsNotices,
                      onAllow: () async {
                        await ref
                            .read(reminderSchedulerProvider)
                            .requestNotifications();
                        await _refresh();
                      },
                    ),
                  if (!status.exact)
                    _Notice(
                      icon: Icons.timer_off_outlined,
                      text: l10n.fajrAlarmNeedsExact,
                      onAllow: () async {
                        await ref
                            .read(reminderSchedulerProvider)
                            .requestExactAlarms();
                        await _refresh();
                      },
                    ),
                  if (!status.fullScreen)
                    _Notice(
                      icon: Icons.screen_lock_portrait_outlined,
                      text: l10n.fajrAlarmNeedsScreen,
                      onAllow: () => device?.openFullScreenSettings(),
                    ),
                  if (status.volume == 0 && !alarm.fullVolume)
                    _Notice(
                      key: const Key('fajr-alarm-no-volume'),
                      icon: Icons.volume_off_outlined,
                      text: l10n.fajrAlarmNoVolume,
                    ),
                ],
                MadarSectionTitle(l10n.fajrAlarmWhen),
                MadarCard(
                  padding: EdgeInsets.zero,
                  child: Column(
                    children: [
                      choices(
                        [
                          (FajrAlarmTime.atFajr, l10n.fajrAlarmAtFajr),
                          (FajrAlarmTime.beforeFajr, l10n.fajrAlarmBeforeFajr),
                          (
                            FajrAlarmTime.beforeSunrise,
                            l10n.fajrAlarmBeforeSunrise,
                          ),
                        ],
                        alarm.time,
                        (time) => alarm.copyWith(time: time),
                        name: 'time',
                      ),
                      if (alarm.time != FajrAlarmTime.atFajr)
                        ListTile(
                          title: Text(
                            l10n.fajrAlarmMinutes(number(alarm.minutes)),
                          ),
                          subtitle: Slider(
                            key: const Key('fajr-alarm-minutes'),
                            min: FajrAlarm.minMinutes.toDouble(),
                            max: FajrAlarm.maxMinutes.toDouble(),
                            divisions:
                                (FajrAlarm.maxMinutes - FajrAlarm.minMinutes) ~/
                                5,
                            value: alarm.minutes.toDouble(),
                            label: number(alarm.minutes),
                            semanticFormatterCallback: (value) =>
                                l10n.fajrAlarmMinutes(number(value.round())),
                            onChanged: (value) => unawaited(
                              _change(alarm.copyWith(minutes: value.round())),
                            ),
                          ),
                        ),
                    ],
                  ),
                ),
                MadarSectionTitle(l10n.fajrAlarmDays),
                Wrap(
                  spacing: AppSpacing.sm,
                  runSpacing: AppSpacing.xs,
                  children: [
                    for (final (day, label) in weekdays)
                      FilterChip(
                        key: ValueKey('fajr-day-$day'),
                        label: Text(label),
                        selected: alarm.days.contains(day),
                        onSelected: (on) => unawaited(
                          _change(
                            alarm.copyWith(
                              days: on
                                  ? {...alarm.days, day}
                                  : alarm.days.difference({day}),
                            ),
                          ),
                        ),
                      ),
                  ],
                ),
                MadarSectionTitle(l10n.fajrAlarmSound),
                MadarCard(
                  padding: EdgeInsets.zero,
                  child: Column(
                    children: [
                      RadioGroup<FajrAlarmSound>(
                        groupValue: alarm.sound,
                        onChanged: (sound) =>
                            unawaited(_change(alarm.copyWith(sound: sound))),
                        child: Column(
                          children: [
                            for (final (sound, label) in [
                              (FajrAlarmSound.loud, l10n.fajrAlarmLoud),
                              (FajrAlarmSound.tone, l10n.fajrAlarmTone),
                              (
                                FajrAlarmSound.fajrAdhan,
                                l10n.fajrAlarmAdhanFajr,
                              ),
                              for (final (sound, voice) in const [
                                (FajrAlarmSound.adhan, AdhanVoice.alternate),
                                (FajrAlarmSound.makkah, AdhanVoice.makkah),
                              ])
                                (
                                  sound,
                                  locale.languageCode == 'ar'
                                      ? voice.ar
                                      : voice.en,
                                ),
                            ])
                              RadioListTile<FajrAlarmSound>(
                                key: ValueKey('fajr-sound-${sound.name}'),
                                value: sound,
                                title: Text(label),
                                secondary: IconButton(
                                  tooltip: l10n.fajrAlarmPreview,
                                  icon: const Icon(Icons.play_circle_outline),
                                  onPressed: () => unawaited(_listen(sound)),
                                ),
                              ),
                          ],
                        ),
                      ),
                      if (_listening)
                        TextButton(
                          onPressed: () => unawaited(_listen(null)),
                          child: Text(l10n.fajrAlarmStopPreview),
                        ),
                      SwitchListTile(
                        key: const Key('fajr-alarm-full-volume'),
                        title: Text(l10n.fajrAlarmFullVolume),
                        subtitle: Text(l10n.fajrAlarmFullVolumeHint),
                        value: alarm.fullVolume,
                        onChanged: (on) =>
                            unawaited(_change(alarm.copyWith(fullVolume: on))),
                      ),
                      SwitchListTile(
                        key: const Key('fajr-alarm-gradual'),
                        title: Text(l10n.fajrAlarmGradual),
                        subtitle: Text(l10n.fajrAlarmGradualHint),
                        value: alarm.gradual,
                        onChanged: (on) =>
                            unawaited(_change(alarm.copyWith(gradual: on))),
                      ),
                    ],
                  ),
                ),
                MadarSectionTitle(l10n.fajrAlarmTask),
                MadarCard(
                  padding: EdgeInsets.zero,
                  child: Column(
                    children: [
                      choices(
                        [
                          (FajrAlarmTask.none, l10n.fajrAlarmTaskNone),
                          (FajrAlarmTask.maths, l10n.fajrAlarmTaskMaths),
                          (FajrAlarmTask.shake, l10n.fajrAlarmTaskShake),
                          (FajrAlarmTask.phrase, l10n.fajrAlarmTaskPhrase),
                        ],
                        alarm.task,
                        (task) => alarm.copyWith(task: task),
                        name: 'task',
                      ),
                      if (alarm.task != FajrAlarmTask.none)
                        Padding(
                          padding: const EdgeInsets.fromLTRB(
                            AppSpacing.lg,
                            0,
                            AppSpacing.lg,
                            AppSpacing.md,
                          ),
                          child: Text(
                            l10n.fajrAlarmTaskNote,
                            style: Theme.of(context).textTheme.bodySmall,
                          ),
                        ),
                    ],
                  ),
                ),
                MadarSectionTitle(l10n.fajrAlarmSnoozes),
                Wrap(
                  spacing: AppSpacing.sm,
                  children: [
                    for (var count = 0; count <= FajrAlarm.maxSnoozes; count++)
                      ChoiceChip(
                        key: ValueKey('fajr-snoozes-$count'),
                        label: Text(
                          count == 0 ? l10n.fajrAlarmSnoozeNone : number(count),
                        ),
                        selected: alarm.snoozes == count,
                        onSelected: (_) =>
                            unawaited(_change(alarm.copyWith(snoozes: count))),
                      ),
                  ],
                ),
                if (alarm.snoozes > 0)
                  Padding(
                    padding: const EdgeInsets.only(top: AppSpacing.xs),
                    child: Text(
                      l10n.fajrAlarmSnoozeHint(number(FajrAlarm.snoozeMinutes)),
                      style: Theme.of(context).textTheme.bodySmall,
                    ),
                  ),
                const SizedBox(height: AppSpacing.md),
                MadarCard(
                  padding: EdgeInsets.zero,
                  child: SwitchListTile(
                    key: const Key('fajr-alarm-awake'),
                    title: Text(l10n.fajrAlarmAwakeCheck),
                    subtitle: Text(l10n.digits(l10n.fajrAlarmAwakeCheckHint)),
                    value: alarm.awakeCheck,
                    onChanged: (on) =>
                        unawaited(_change(alarm.copyWith(awakeCheck: on))),
                  ),
                ),
                if (device != null) ...[
                  const SizedBox(height: AppSpacing.lg),
                  OutlinedButton.icon(
                    key: const Key('fajr-alarm-try'),
                    icon: const Icon(Icons.play_arrow_outlined),
                    label: Text(l10n.fajrAlarmTry),
                    onPressed: () async {
                      if (_listening) await _listen(null);
                      await device.tryNow(
                        fajrAlarmPlan(
                          alarm,
                          const [],
                          l10n,
                          locale.languageCode,
                        ),
                      );
                    },
                  ),
                  const SizedBox(height: AppSpacing.xs),
                  Text(
                    l10n.fajrAlarmTryHint,
                    textAlign: TextAlign.center,
                    style: Theme.of(context).textTheme.bodySmall,
                  ),
                ],
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class _Notice extends StatelessWidget {
  const _Notice({
    required this.icon,
    required this.text,
    this.onAllow,
    super.key,
  });

  final IconData icon;
  final String text;
  final VoidCallback? onAllow;

  @override
  Widget build(BuildContext context) => MadarCard(
    margin: const EdgeInsets.only(top: AppSpacing.sm),
    child: Row(
      children: [
        Icon(icon, color: Theme.of(context).colorScheme.primary),
        const SizedBox(width: AppSpacing.md),
        Expanded(child: Text(text)),
        if (onAllow != null)
          TextButton(
            onPressed: onAllow,
            child: Text(context.l10n.fajrAlarmAllow),
          ),
      ],
    ),
  );
}
