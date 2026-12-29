import 'dart:async';

import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_tokens.dart';
import '../domain/reminder_settings.dart';
import 'adhan_voice_picker.dart';

/// Every reminder switch, grouped by section. Shown by the reminders screen
/// and by the first-run reminders step, so both always offer the same
/// choices.
class ReminderSettingsSections extends StatelessWidget {
  const ReminderSettingsSections({
    required this.settings,
    required this.onChanged,
    this.showJourneys = false,
    super.key,
  });

  final ReminderSettings settings;
  final Future<void> Function(ReminderSettings next) onChanged;

  /// Offers the faith journey reminder. Only when journeys are on in this
  /// build and at least one is available.
  final bool showJourneys;

  String _clock(BuildContext context, int minutes) =>
      DateFormat.jm(Localizations.localeOf(context).toLanguageTag())
          .format(DateTime(2000, 1, 1, minutes ~/ 60, minutes % 60));

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final minbarArabic = Localizations.localeOf(context).languageCode == 'ar';
    final theme = Theme.of(context);
    final language = Localizations.localeOf(context).languageCode;
    final journeyWhenAr = settings.journeyAfterIsha
        ? 'بعد العشاء بنصف ساعة'
        : _clock(context, settings.journeyMinutes);
    final journeyWhenEn = settings.journeyAfterIsha
        ? 'half an hour after Isha'
        : 'at ${_clock(context, settings.journeyMinutes)}';
    final number = decimalFormat(language).format;

    Widget toggle({
      required String title,
      required String subtitle,
      required bool value,
      required ReminderSettings Function(bool) apply,
      Key? key,
    }) => SwitchListTile(
      key: key,
      title: Text(title),
      subtitle: Text(subtitle),
      value: value,
      onChanged: (on) => unawaited(onChanged(apply(on))),
    );

    Widget section(String title, List<Widget> children) => Padding(
      padding: const EdgeInsets.only(top: AppSpacing.lg),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Padding(
            padding: const EdgeInsets.symmetric(horizontal: AppSpacing.lg),
            child: Text(
              title,
              style: theme.textTheme.titleSmall?.copyWith(
                color: theme.colorScheme.primary,
              ),
            ),
          ),
          Card(child: Column(children: children)),
        ],
      ),
    );

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        section(l10n.remindersPrayerSection, [
          toggle(
            title: Localizations.localeOf(context).languageCode == 'ar'
                ? 'إشعار الصلاة الثابت'
                : 'Persistent prayer countdown',
            subtitle: Localizations.localeOf(context).languageCode == 'ar'
                ? 'يعرض المدينة والصلاة القادمة والوقت المتبقي'
                : 'Show the city, next prayer and time remaining',
            value: settings.prayerStatus,
            apply: (on) => settings.copyWith(prayerStatus: on),
          ),
          toggle(
            key: const ValueKey('reminder-adhan'),
            title: l10n.remindersAdhan,
            subtitle: l10n.remindersAdhanSubtitle,
            value: settings.adhan,
            apply: (on) => settings.copyWith(adhan: on),
          ),
          AdhanVoicePicker(
            value: settings.adhanVoice,
            onChanged: (voice) =>
                onChanged(settings.copyWith(adhanVoice: voice)),
          ),
          if (settings.adhan) ...[
            toggle(
              key: const ValueKey('reminder-adhan-over-silent'),
              title: l10n.remindersAdhanOverSilent,
              subtitle: settings.adhanOverSilent
                  ? l10n.remindersOverSilentOn
                  : l10n.remindersOverSilentOff,
              value: settings.adhanOverSilent,
              apply: (on) => settings.copyWith(adhanOverSilent: on),
            ),
            toggle(
              key: const ValueKey('reminder-fajr-over-silent'),
              title: l10n.remindersFajrOverSilent,
              subtitle: settings.fajrOverSilent
                  ? l10n.remindersOverSilentOn
                  : l10n.remindersOverSilentOff,
              value: settings.fajrOverSilent,
              apply: (on) => settings.copyWith(fajrOverSilent: on),
            ),
          ],
          toggle(
            title: l10n.remindersBeforePrayer,
            subtitle: l10n.remindersBeforePrayerSubtitle(
              number(settings.beforePrayerMinutes),
            ),
            value: settings.beforePrayer,
            apply: (on) => settings.copyWith(beforePrayer: on),
          ),
          toggle(
            key: const ValueKey('reminder-before-iqama'),
            title: l10n.remindersBeforeIqama,
            subtitle: l10n.remindersBeforeIqamaSubtitle,
            value: settings.beforeIqama,
            apply: (on) => settings.copyWith(beforeIqama: on),
          ),
        ]),
        section(l10n.remindersAdhkarSection, [
          toggle(
            title: l10n.remindersMorning,
            subtitle: l10n.remindersMorningSubtitle,
            value: settings.morning,
            apply: (on) => settings.copyWith(morning: on),
          ),
          toggle(
            title: l10n.remindersEvening,
            subtitle: l10n.remindersEveningSubtitle,
            value: settings.evening,
            apply: (on) => settings.copyWith(evening: on),
          ),
          toggle(
            title: l10n.remindersAfterPrayer,
            subtitle: l10n.remindersAfterPrayerSubtitle,
            value: settings.afterPrayer,
            apply: (on) => settings.copyWith(afterPrayer: on),
          ),
          toggle(
            title: l10n.remindersBedtime,
            subtitle: l10n.remindersBedtimeSubtitle(
              _clock(context, settings.bedtimeMinutes),
            ),
            value: settings.bedtime,
            apply: (on) => settings.copyWith(bedtime: on),
          ),
          ListTile(
            leading: const Icon(Icons.bedtime_outlined),
            title: Text(l10n.remindersBedtimeChange),
            trailing: Text(_clock(context, settings.bedtimeMinutes)),
            onTap: () async {
              final picked = await showTimePicker(
                context: context,
                initialTime: TimeOfDay(
                  hour: settings.bedtimeMinutes ~/ 60,
                  minute: settings.bedtimeMinutes % 60,
                ),
              );
              if (picked == null) return;
              await onChanged(
                settings.copyWith(
                  bedtimeMinutes: picked.hour * 60 + picked.minute,
                ),
              );
            },
          ),
          toggle(
            title: l10n.remindersKahf,
            subtitle: l10n.remindersKahfSubtitle(_clock(context, 10 * 60)),
            value: settings.kahf,
            apply: (on) => settings.copyWith(kahf: on),
          ),
        ]),
        section(l10n.remindersQuranSection, [
          toggle(
            key: const ValueKey('reminder-wird'),
            title: l10n.remindersWird,
            subtitle: l10n.remindersWirdSubtitle(
              _clock(context, settings.wirdMinutes),
            ),
            value: settings.wird,
            apply: (on) => settings.copyWith(wird: on),
          ),
          ListTile(
            leading: const Icon(Icons.schedule_outlined),
            title: Text(l10n.remindersWirdChange),
            trailing: Text(_clock(context, settings.wirdMinutes)),
            onTap: () async {
              final picked = await showTimePicker(
                context: context,
                initialTime: TimeOfDay(
                  hour: settings.wirdMinutes ~/ 60,
                  minute: settings.wirdMinutes % 60,
                ),
              );
              if (picked == null) return;
              await onChanged(
                settings.copyWith(
                  wirdMinutes: picked.hour * 60 + picked.minute,
                ),
              );
            },
          ),
          toggle(
            key: const ValueKey('reminder-ayah'),
            title: l10n.remindersAyahOfDay,
            subtitle: l10n.remindersAyahOfDaySubtitle(_clock(context, 7 * 60)),
            value: settings.ayahOfDay,
            apply: (on) => settings.copyWith(ayahOfDay: on),
          ),
        ]),
        section(l10n.remindersLearningSection, [
          toggle(
            key: const ValueKey('reminder-review'),
            title: l10n.remindersReview,
            subtitle: l10n.remindersReviewSubtitle(_clock(context, 16 * 60)),
            value: settings.review,
            apply: (on) => settings.copyWith(review: on),
          ),
          toggle(
            key: const ValueKey('reminder-streak'),
            title: l10n.remindersStreak,
            subtitle: l10n.remindersStreakSubtitle(
              _clock(context, 20 * 60 + 30),
            ),
            value: settings.streak,
            apply: (on) => settings.copyWith(streak: on),
          ),
          if (showJourneys) ...[
            toggle(
              key: const ValueKey('reminder-journeys'),
              title: language == 'ar'
                  ? 'جلسة الرحلة الإيمانية'
                  : 'Faith journey session',
              subtitle: language == 'ar'
                  ? 'تذكير هادئ $journeyWhenAr في الأيام التي فيها جلسة '
                        'لرحلة بدأتها. لا يظهر فيه اسم الجلسة.'
                  : 'A quiet reminder $journeyWhenEn on days a journey you '
                        'started has a session. It does not name the session.',
              value: settings.journeys,
              apply: (on) => settings.copyWith(journeys: on),
            ),
            if (settings.journeys)
              toggle(
                key: const ValueKey('reminder-journeys-isha'),
                title: language == 'ar'
                    ? 'بعد العشاء بنصف ساعة'
                    : 'Half an hour after Isha',
                subtitle: language == 'ar'
                    ? 'أوقف هذا لتختار وقتًا ثابتًا.'
                    : 'Turn this off to choose a fixed time.',
                value: settings.journeyAfterIsha,
                apply: (on) => settings.copyWith(journeyAfterIsha: on),
              ),
            if (settings.journeys && !settings.journeyAfterIsha)
              ListTile(
                key: const ValueKey('reminder-journeys-time'),
                leading: const Icon(Icons.schedule_outlined),
                title: Text(
                  language == 'ar' ? 'تغيير وقت التذكير' : 'Change the time',
                ),
                trailing: Text(_clock(context, settings.journeyMinutes)),
                onTap: () async {
                  final picked = await showTimePicker(
                    context: context,
                    initialTime: TimeOfDay(
                      hour: settings.journeyMinutes ~/ 60,
                      minute: settings.journeyMinutes % 60,
                    ),
                  );
                  if (picked == null) return;
                  await onChanged(
                    settings.copyWith(
                      journeyMinutes: picked.hour * 60 + picked.minute,
                    ),
                  );
                },
              ),
          ],
        ]),
        section(l10n.remindersWorshipSection, [
          toggle(
            key: const ValueKey('reminder-minbar'),
            title: minbarArabic ? 'منبر الجمعة' : 'Friday sermons',
            subtitle: minbarArabic
                ? 'الخميس الساعة ٧ مساءً'
                : 'Thursday at 7 PM',
            value: settings.minbar,
            apply: (on) => settings.copyWith(minbar: on),
          ),
          toggle(
            key: const ValueKey('reminder-friday'),
            title: l10n.remindersFriday,
            subtitle: l10n.remindersFridaySubtitle,
            value: settings.friday,
            apply: (on) => settings.copyWith(friday: on),
          ),
          toggle(
            key: const ValueKey('reminder-qiyam'),
            title: l10n.remindersQiyam,
            subtitle: l10n.remindersQiyamSubtitle,
            value: settings.qiyam,
            apply: (on) => settings.copyWith(qiyam: on),
          ),
          toggle(
            key: const ValueKey('reminder-duha'),
            title: l10n.remindersDuha,
            subtitle: l10n.remindersDuhaSubtitle,
            value: settings.duha,
            apply: (on) => settings.copyWith(duha: on),
          ),
          toggle(
            key: const ValueKey('reminder-seasons'),
            title: l10n.remindersSeasons,
            subtitle: l10n.remindersSeasonsSubtitle,
            value: settings.seasons,
            apply: (on) => settings.copyWith(seasons: on),
          ),
        ]),
        section(l10n.remindersRamadanSection, [
          toggle(
            key: const ValueKey('reminder-suhoor'),
            title: l10n.remindersSuhoor,
            subtitle: l10n.remindersSuhoorSubtitle,
            value: settings.suhoor,
            apply: (on) => settings.copyWith(suhoor: on),
          ),
          toggle(
            title: l10n.remindersIftar,
            subtitle: l10n.remindersIftarSubtitle,
            value: settings.iftar,
            apply: (on) => settings.copyWith(iftar: on),
          ),
        ]),
        section(l10n.remindersFastingSection, [
          toggle(
            key: const ValueKey('reminder-fast-monthu'),
            title: l10n.remindersFastMonThu,
            subtitle: l10n.remindersFastingSubtitle(_clock(context, 21 * 60)),
            value: settings.fastMonThu,
            apply: (on) => settings.copyWith(fastMonThu: on),
          ),
          toggle(
            title: l10n.remindersFastWhiteDays,
            subtitle: l10n.remindersFastingSubtitle(_clock(context, 21 * 60)),
            value: settings.fastWhiteDays,
            apply: (on) => settings.copyWith(fastWhiteDays: on),
          ),
          toggle(
            title: l10n.remindersFastOccasions,
            subtitle: l10n.remindersFastingSubtitle(_clock(context, 21 * 60)),
            value: settings.fastOccasions,
            apply: (on) => settings.copyWith(fastOccasions: on),
          ),
        ]),
        section(l10n.remindersDuaSection, [
          toggle(
            title: l10n.remindersDailyDua,
            subtitle: l10n.remindersDailyDuaSubtitle(_clock(context, 8 * 60)),
            value: settings.dailyDua,
            apply: (on) => settings.copyWith(dailyDua: on),
          ),
          toggle(
            title: l10n.remindersHadithOfDay,
            subtitle: l10n.remindersHadithOfDaySubtitle(
              _clock(context, 8 * 60 + 30),
            ),
            value: settings.hadithOfDay,
            apply: (on) => settings.copyWith(hadithOfDay: on),
          ),
          Padding(
            padding: const EdgeInsets.fromLTRB(
              AppSpacing.lg,
              AppSpacing.sm,
              AppSpacing.lg,
              AppSpacing.lg,
            ),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(
                  l10n.remindersDuaEvery,
                  style: theme.textTheme.titleMedium,
                ),
                const SizedBox(height: AppSpacing.sm),
                SegmentedButton<int>(
                  key: const ValueKey('reminder-dua-every'),
                  showSelectedIcon: false,
                  segments: [
                    for (final hours in ReminderSettings.duaIntervals)
                      ButtonSegment(
                        value: hours,
                        label: Text(
                          hours == 0
                              ? l10n.remindersDuaOff
                              : l10n.remindersDuaHours(number(hours)),
                        ),
                      ),
                  ],
                  selected: {settings.duaEveryHours},
                  onSelectionChanged: (selection) => onChanged(
                    settings.copyWith(duaEveryHours: selection.first),
                  ),
                ),
                const SizedBox(height: AppSpacing.sm),
                Text(
                  l10n.remindersQuietHours(
                    _clock(context, settings.quietStartMinutes),
                    _clock(context, settings.quietEndMinutes),
                  ),
                  style: theme.textTheme.bodySmall,
                ),
              ],
            ),
          ),
        ]),
      ],
    );
  }
}
