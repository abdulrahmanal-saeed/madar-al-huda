import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';

import '../../../core/content/library_defaults.dart';
import '../../../core/localization/civil_hijri_date.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../academy/data/academy_data.dart';
import '../../academy/data/academy_made_data.dart';
import '../../academy/data/academy_user_store.dart';
import '../../academy/domain/academy_made.dart';
import '../../account/application/account_sync.dart';
import '../../account/presentation/account_invite.dart';
import '../../prayer/application/prayer_preferences.dart';
import '../../prayer/domain/prayer_schedule.dart';
import '../../prayer/presentation/next_prayer_card.dart';
import '../../reminders/domain/reminder_plan.dart';
import '../../reminders/domain/reminder_settings.dart';
import '../../stats/presentation/stats_screen.dart';
import '../../worship/application/worship_location.dart';
import '../application/worship_log_controller.dart';
import '../domain/sunnah_now.dart';
import '../domain/worship_log.dart';
import 'log_labels.dart';
import 'mark_prayer.dart';
import 'qada_section.dart';

/// Completed Academy lessons on this device, or null without the store or
/// the lessons. Only lessons published now are counted, as the Academy counts
/// them; progress on a withdrawn one is kept but not shown.
final _completedLessonsProvider = FutureProvider.autoDispose<int?>((ref) async {
  final store = await ref.watch(academyUserStoreProvider.future);
  if (store == null) return null;
  final progress = await store.allLessonProgress();
  final completed = {
    for (final p in progress.values)
      if (p.status == AcademyLessonStatus.completed) p.lessonId,
  };
  if (completed.isEmpty) return 0;
  final catalog = await ref.watch(academyCatalogProvider.future);
  if (catalog.isEmpty) return null;
  final made = await ref.watch(academyMadeProvider.future);
  final published = {
    for (final tracks in catalog.levels.values)
      for (final ids in tracks.values) ...ids,
    for (final node in made.nodes.values)
      if (node.kind == AcademyMadeKind.lesson) node.id,
  };
  return completed.where(published.contains).length;
}, retry: (_, _) => null);

/// «My progress»: the day's prayers, voluntary prayers and fast, the month at
/// a glance, what is left to make up, and the Academy beside them.
class ProgressScreen extends ConsumerStatefulWidget {
  const ProgressScreen({
    this.statistics = false,
    super.key,
    this.clock = DateTime.now,
  });

  final DateTime Function() clock;

  /// Opens on the statistics half of the page.
  final bool statistics;

  @override
  ConsumerState<ProgressScreen> createState() => _ProgressScreenState();
}

class _ProgressScreenState extends ConsumerState<ProgressScreen> {
  /// The chosen day, or null for today.
  DateTime? _day;

  /// The month shown, counted back from the current one.
  int _monthsBack = 0;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final now = widget.clock();
    final place = ref.watch(prayerPlaceProvider);
    final schedule = place == null
        ? null
        : PrayerSchedule.calculate(
            place: place,
            now: now,
            hanafi: ref.watch(hanafiAsrProvider),
          );
    final today = schedule == null
        ? DateTime(now.year, now.month, now.day)
        : logDayAt(schedule, now);
    final day = _day ?? today;
    final log = ref.watch(worshipLogProvider);
    final inAccount = ref.watch(progressInAccountProvider);

    final record = ListView(
      padding: const EdgeInsets.only(bottom: AppSpacing.xxl),
      children: [
        ResponsiveContent(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              const SizedBox(height: AppSpacing.md),
              ...switch (log) {
                AsyncData(value: final log?) => [
                  Text(
                    inAccount ? l10n.logPrivateAccount : l10n.logPrivate,
                    style: Theme.of(context).textTheme.bodySmall?.copyWith(
                      color: Theme.of(context).colorScheme.onSurfaceVariant,
                    ),
                  ),
                  const SizedBox(height: AppSpacing.md),
                  const AccountInvite(),
                  _DayBar(
                    day: day,
                    today: today,
                    onChange: (day) =>
                        setState(() => _day = day == today ? null : day),
                  ),
                  const SizedBox(height: AppSpacing.md),
                  _DayCard(
                    log: log,
                    day: day,
                    comeIn: schedule == null || day != today
                        ? null
                        : _comeIn(schedule, today, now),
                  ),
                  MadarSectionTitle(l10n.logMonthTitle),
                  _MonthCard(
                    log: log,
                    month: DateTime(today.year, today.month - _monthsBack),
                    today: today,
                    selected: day,
                    onMonth: (step) => setState(() => _monthsBack += step),
                    onDay: (day) =>
                        setState(() => _day = day == today ? null : day),
                  ),
                  MadarSectionTitle(l10n.qadaTitle),
                  QadaSection(log: log),
                ],
                AsyncLoading() => const [
                  Center(child: CircularProgressIndicator()),
                ],
                _ => [
                  MadarCard(
                    key: const Key('log-unavailable'),
                    child: Text(l10n.logUnavailable),
                  ),
                ],
              },
              const _AcademyRow(),
            ],
          ),
        ),
      ],
    );
    // Without a tracker on this device there are only the statistics to show.
    if (widget.statistics && log is AsyncData && log.value == null) {
      return Scaffold(
        appBar: AppBar(title: Text(l10n.statsTitle)),
        body: StatsView(clock: widget.clock),
      );
    }
    return DefaultTabController(
      length: 2,
      initialIndex: widget.statistics ? 1 : 0,
      child: Scaffold(
        appBar: AppBar(
          title: Text(l10n.logProgressTitle),
          bottom: TabBar(
            tabs: [
              Tab(text: l10n.progressLogTab),
              Tab(text: l10n.statsTitle),
            ],
          ),
        ),
        body: TabBarView(
          children: [
            record,
            StatsView(clock: widget.clock),
          ],
        ),
      ),
    );
  }

  /// The prayers of [today] whose time has come. Before Fajr [today] is still
  /// the day before, and all of its prayers have.
  static Set<PrayerSlot>? _comeIn(
    PrayerSchedule schedule,
    DateTime today,
    DateTime now,
  ) => schedule.today.first.time.day != today.day
      ? null
      : {
          for (final event in schedule.today)
            if (!event.time.isAfter(now)) event.slot,
        };
}

class _DayBar extends StatelessWidget {
  const _DayBar({
    required this.day,
    required this.today,
    required this.onChange,
  });

  final DateTime day;
  final DateTime today;
  final ValueChanged<DateTime> onChange;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final locale = numberLocale(Localizations.localeOf(context).languageCode);
    return Row(
      children: [
        IconButton.outlined(
          key: const Key('log-day-before'),
          tooltip: l10n.logDayBefore,
          onPressed: () => onChange(DateTime(day.year, day.month, day.day - 1)),
          icon: const Icon(Icons.chevron_left),
        ),
        Expanded(
          child: Column(
            children: [
              Text(
                day == today
                    ? l10n.logToday
                    : DateFormat.EEEE(locale).format(day),
                style: theme.textTheme.titleMedium,
              ),
              Text(
                DateFormat.yMMMMd(locale).format(day),
                style: theme.textTheme.bodySmall,
              ),
            ],
          ),
        ),
        IconButton.outlined(
          key: const Key('log-day-after'),
          tooltip: l10n.logDayAfter,
          onPressed: day.isBefore(today)
              ? () => onChange(DateTime(day.year, day.month, day.day + 1))
              : null,
          icon: const Icon(Icons.chevron_right),
        ),
      ],
    );
  }
}

class _DayCard extends ConsumerWidget {
  const _DayCard({required this.log, required this.day, required this.comeIn});

  final WorshipLog log;
  final DateTime day;

  /// The prayers that can be noted; null when they all can.
  final Set<PrayerSlot>? comeIn;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final excused = log.excused(day);
    void save(Future<void> Function(WorshipLogController log) change) =>
        unawaited(
          saveLog(
            ScaffoldMessenger.of(context),
            l10n.localSaveFailed,
            () => change(ref.read(worshipLogProvider.notifier)),
          ),
        );
    Widget heading(String text) => Padding(
      padding: const EdgeInsets.fromLTRB(
        AppSpacing.lg,
        AppSpacing.md,
        AppSpacing.lg,
        AppSpacing.xs,
      ),
      child: Text(text, style: theme.textTheme.titleSmall),
    );

    return MadarCard(
      padding: const EdgeInsets.symmetric(vertical: AppSpacing.sm),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          if (!excused) ...[
            for (final slot in dailyPrayers)
              _PrayerRow(
                day: day,
                slot: slot,
                mark: log.prayer(day, slot),
                enabled: comeIn?.contains(slot) ?? true,
              ),
            const Divider(),
            heading(l10n.logSunnahHeading),
            Padding(
              padding: const EdgeInsets.symmetric(horizontal: AppSpacing.lg),
              child: Wrap(
                spacing: AppSpacing.sm,
                runSpacing: AppSpacing.xs,
                children: [
                  for (final sunnah in Sunnah.values)
                    if (sunnah != Sunnah.kahf || day.weekday == DateTime.friday)
                      FilterChip(
                        key: ValueKey('log-sunnah-${sunnah.name}'),
                        label: Text(sunnah.title(l10n)),
                        selected: log.sunnah(day, sunnah),
                        onSelected: (done) => save(
                          (log) => log.markSunnah(day, sunnah, done: done),
                        ),
                      ),
                ],
              ),
            ),
            const SizedBox(height: AppSpacing.sm),
            const Divider(),
          ],
          heading(l10n.logFastHeading),
          _FastChips(log: log, day: day, excused: excused),
          const Divider(),
          SwitchListTile(
            key: const Key('log-excused'),
            title: Text(l10n.logExcused),
            subtitle: Text(
              ref.watch(excusesInAccountProvider)
                  ? l10n.logExcusedHintAccount
                  : l10n.logExcusedHint,
            ),
            value: excused,
            onChanged: (value) =>
                save((log) => log.markExcused(day, excused: value)),
          ),
        ],
      ),
    );
  }
}

class _PrayerRow extends ConsumerWidget {
  const _PrayerRow({
    required this.day,
    required this.slot,
    required this.mark,
    required this.enabled,
  });

  final DateTime day;
  final PrayerSlot slot;
  final PrayerMark? mark;
  final bool enabled;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final scheme = Theme.of(context).colorScheme;
    final mark = this.mark;
    return ListTile(
      key: ValueKey('log-prayer-${slot.name}'),
      enabled: enabled,
      leading: Icon(
        mark?.icon ?? Icons.radio_button_unchecked,
        color: mark?.prayed ?? false ? scheme.primary : null,
      ),
      title: Text(prayerName(slot, l10n)),
      trailing: Text(
        mark?.title(l10n) ?? (enabled ? l10n.logNotNoted : l10n.logNotYet),
      ),
      onTap: () => unawaited(choosePrayerMark(context, ref, day, slot)),
    );
  }
}

class _FastChips extends ConsumerWidget {
  const _FastChips({
    required this.log,
    required this.day,
    required this.excused,
  });

  final WorshipLog log;
  final DateTime day;
  final bool excused;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final adjust = ref.watch(hijriAdjustProvider);
    final ramadan = civilHijri(day, adjust: adjust)?.month == 9;
    final current = log.fast(day);
    final offer = ramadan
        ? {FastMark.ramadan, FastMark.missed}
        : {FastMark.voluntary, FastMark.makeUp};
    final recommended = fastingDayOn(
      day,
      const ReminderSettings(
        fastMonThu: true,
        fastWhiteDays: true,
        fastOccasions: true,
      ),
      hijriAdjust: adjust,
    );

    Future<void> choose(FastMark mark, {required bool on}) async {
      final messenger = ScaffoldMessenger.of(context);
      final notifier = ref.read(worshipLogProvider.notifier);
      await saveLog(messenger, l10n.localSaveFailed, () async {
        await notifier.markFast(day, on ? mark : null);
        // Nothing owed changes by itself: the user is only asked.
        final change = switch (mark) {
          FastMark.missed when on => 1,
          FastMark.makeUp when on && log.owed(Qada.fast) > 0 => -1,
          _ => 0,
        };
        messenger.hideCurrentSnackBar();
        if (change == 0) return;
        messenger.showSnackBar(
          SnackBar(
            content: Text(
              change > 0 ? l10n.logMissedSaved : l10n.logMakeUpSaved,
            ),
            action: SnackBarAction(
              label: change > 0 ? l10n.logAddToQada : l10n.logTakeFromQada,
              onPressed: () => unawaited(
                saveLog(
                  messenger,
                  l10n.localSaveFailed,
                  () => notifier.changeOwed(Qada.fast, change),
                ),
              ),
            ),
          ),
        );
      });
    }

    return Padding(
      padding: const EdgeInsets.fromLTRB(
        AppSpacing.lg,
        0,
        AppSpacing.lg,
        AppSpacing.sm,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Wrap(
            spacing: AppSpacing.sm,
            runSpacing: AppSpacing.xs,
            children: [
              for (final mark in FastMark.values)
                if (mark == current ||
                    (offer.contains(mark) && !(excused && !ramadan)))
                  ChoiceChip(
                    key: ValueKey('log-fast-${mark.name}'),
                    label: Text(mark.title(l10n)),
                    selected: mark == current,
                    onSelected: (on) => unawaited(choose(mark, on: on)),
                  ),
            ],
          ),
          if (recommended != null && !excused) ...[
            const SizedBox(height: AppSpacing.xs),
            Text(
              l10n.logFastRecommended,
              style: Theme.of(context).textTheme.bodySmall,
            ),
          ],
        ],
      ),
    );
  }
}

class _MonthCard extends StatelessWidget {
  const _MonthCard({
    required this.log,
    required this.month,
    required this.today,
    required this.selected,
    required this.onMonth,
    required this.onDay,
  });

  final WorshipLog log;
  final DateTime month;
  final DateTime today;
  final DateTime selected;

  /// Moves the month back by the given number.
  final ValueChanged<int> onMonth;
  final ValueChanged<DateTime> onDay;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = Localizations.localeOf(context).languageCode;
    final locale = numberLocale(language);
    final number = decimalFormat(language).format;
    final count = DateTime(month.year, month.month + 1, 0).day;
    final days = [
      for (var i = 1; i <= count; i++) DateTime(month.year, month.month, i),
    ];
    // Weeks begin on Saturday in Arabic and on Sunday in English.
    final first = language == 'ar' ? DateTime.saturday : DateTime.sunday;
    final lead = (days.first.weekday - first) % 7;
    final summary = log.summary(days);
    final fasts = log.fasts(days);

    return MadarCard(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              IconButton(
                key: const Key('log-month-before'),
                tooltip: l10n.logMonthBefore,
                onPressed: () => onMonth(1),
                icon: const Icon(Icons.chevron_left),
              ),
              Expanded(
                child: Text(
                  DateFormat.yMMMM(locale).format(month),
                  textAlign: TextAlign.center,
                  style: theme.textTheme.titleSmall,
                ),
              ),
              IconButton(
                key: const Key('log-month-after'),
                tooltip: l10n.logMonthAfter,
                onPressed:
                    month.year == today.year && month.month == today.month
                    ? null
                    : () => onMonth(-1),
                icon: const Icon(Icons.chevron_right),
              ),
            ],
          ),
          for (var row = 0; row * 7 < lead + count; row++)
            Row(
              children: [
                for (var column = 0; column < 7; column++)
                  Expanded(
                    child: switch (row * 7 + column - lead) {
                      final i when i < 0 || i >= count =>
                        const SizedBox.shrink(),
                      final i => _DayCell(
                        log: log,
                        day: days[i],
                        selected: days[i] == selected,
                        onTap: days[i].isAfter(today)
                            ? null
                            : () => onDay(days[i]),
                      ),
                    },
                  ),
              ],
            ),
          const SizedBox(height: AppSpacing.sm),
          // What the shapes above mean.
          Wrap(
            key: const Key('log-legend'),
            spacing: AppSpacing.md,
            runSpacing: AppSpacing.xs,
            children: [
              for (final (icon, color, label) in [
                (
                  Icons.circle_outlined,
                  theme.colorScheme.primary,
                  l10n.logLegendPrayers,
                ),
                (Icons.circle, theme.colorScheme.tertiary, l10n.logLegendFast),
                (
                  Icons.square_rounded,
                  theme.colorScheme.secondaryContainer,
                  l10n.logLegendSelected,
                ),
              ])
                Row(
                  mainAxisSize: MainAxisSize.min,
                  spacing: AppSpacing.xs,
                  children: [
                    Icon(icon, size: 12, color: color),
                    Text(label, style: theme.textTheme.labelSmall),
                  ],
                ),
            ],
          ),
          const SizedBox(height: AppSpacing.sm),
          Text(
            [
              for (final mark in PrayerMark.values)
                if (summary[mark]! > 0)
                  '${mark.title(l10n)}: ${number(summary[mark])}',
              if (fasts > 0) l10n.logFastDays(number(fasts)),
            ].join(context.labelSeparator),
            style: theme.textTheme.bodySmall,
          ),
        ],
      ),
    );
  }
}

/// A day of the month: a ring that fills with its noted prayers, and a dot
/// under it for a fast.
class _DayCell extends StatelessWidget {
  const _DayCell({
    required this.log,
    required this.day,
    required this.selected,
    required this.onTap,
  });

  final WorshipLog log;
  final DateTime day;
  final bool selected;
  final VoidCallback? onTap;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final language = Localizations.localeOf(context).languageCode;
    final number = decimalFormat(language).format;
    final prayed = log.prayedOn(day);
    final excused = log.excused(day);
    final fast = log.fasts([day]) > 0;
    return Semantics(
      button: onTap != null,
      selected: selected,
      label: [
        DateFormat.MMMMd(numberLocale(language)).format(day),
        if (excused) l10n.logExcused else l10n.logDayPrayers(number(prayed)),
        if (fast) l10n.logFastHeading,
      ].join(context.labelSeparator),
      excludeSemantics: true,
      onTap: onTap,
      child: InkWell(
        key: ValueKey('log-cell-${logDay(day)}'),
        borderRadius: AppRadii.lgAll,
        onTap: onTap,
        child: Container(
          constraints: const BoxConstraints(minHeight: 48),
          decoration: BoxDecoration(
            borderRadius: AppRadii.lgAll,
            color: selected ? scheme.secondaryContainer : null,
          ),
          child: Column(
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              SizedBox.square(
                dimension: 32,
                child: Stack(
                  fit: StackFit.expand,
                  children: [
                    if (onTap != null && !excused)
                      CircularProgressIndicator(
                        value: prayed / dailyPrayers.length,
                        strokeWidth: 2.5,
                        backgroundColor: scheme.outlineVariant,
                      ),
                    Center(
                      child: MediaQuery.withClampedTextScaling(
                        maxScaleFactor: 1.2,
                        child: Text(
                          number(day.day),
                          style: theme.textTheme.bodySmall?.copyWith(
                            color: onTap == null || excused
                                ? scheme.onSurfaceVariant.withValues(alpha: .6)
                                : null,
                          ),
                        ),
                      ),
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 3),
              Container(
                width: 5,
                height: 5,
                decoration: BoxDecoration(
                  shape: BoxShape.circle,
                  color: fast ? scheme.tertiary : null,
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _AcademyRow extends ConsumerWidget {
  const _AcademyRow();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final done = ref.watch(_completedLessonsProvider).value;
    if (done == null) return const SizedBox.shrink();
    final l10n = context.l10n;
    final number = decimalFormat(Localizations.localeOf(context).languageCode)
        .format;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        MadarSectionTitle(l10n.navAcademy),
        MadarCard(
          padding: EdgeInsets.zero,
          child: ListTile(
            key: const Key('log-academy'),
            leading: const MadarRowIcon(Icons.school_outlined),
            title: Text(l10n.logAcademyLessons(done, number(done))),
            trailing: const Icon(Icons.chevron_right),
            onTap: () => context.push(AppRoutes.academyProgress),
          ),
        ),
      ],
    );
  }
}
