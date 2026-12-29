import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';

import '../../../core/content/library_defaults.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/fit_longest_word.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../adhkar/data/adhkar_catalog.dart';
import '../../adhkar/presentation/adhkar_widgets.dart';
import '../../adhkar/presentation/merits_screen.dart';
import '../../prayer/application/prayer_preferences.dart';
import '../../prayer/domain/prayer_schedule.dart';
import '../../prayer/presentation/next_prayer_card.dart';
import '../../worship/application/worship_location.dart';
import '../application/worship_log_controller.dart';
import '../domain/sunnah_now.dart';
import '../domain/worship_log.dart';
import 'log_labels.dart';
import 'mark_prayer.dart';

/// Today's five prayers to tick, and one or two voluntary acts of this hour
/// with their source.
class WorshipTodayCard extends ConsumerWidget {
  const WorshipTodayCard({
    required this.schedule,
    required this.now,
    super.key,
  });

  final PrayerSchedule schedule;
  final DateTime now;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final log = ref.watch(worshipLogProvider).value;
    final place = ref.watch(prayerPlaceProvider);
    final merits = {
      for (final entry
          in ref.watch(adhkarCatalogProvider).asData?.value.merits ??
              const <DhikrEntry>[])
        entry.id: entry,
    };
    final day = logDayAt(schedule, now);
    final hints = place == null
        ? const <SunnahHint>[]
        : sunnahsNow(
            schedule: schedule,
            yesterday: PrayerSchedule.calculate(
              place: place,
              now: now.subtract(const Duration(days: 1)),
              hanafi: ref.watch(hanafiAsrProvider),
            ),
            now: now,
            hijriAdjust: ref.watch(hijriAdjustProvider),
          ).where((hint) => merits.containsKey(hint.merit)).take(2).toList();
    if (log == null && hints.isEmpty) return const SizedBox.shrink();
    final excused = log?.excused(day) ?? false;
    // Before Fajr the card still shows yesterday, whose prayers all came in.
    final passed = {
      for (final event in schedule.today)
        if (!event.time.isAfter(now)) event.slot,
    };
    final sameDay = day.day == schedule.today.first.time.day;
    return MadarCard(
      key: const Key('worship-today'),
      margin: const EdgeInsets.only(top: AppSpacing.lg),
      padding: const EdgeInsets.fromLTRB(
        AppSpacing.md,
        AppSpacing.sm,
        AppSpacing.md,
        AppSpacing.md,
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          if (log != null) ...[
            Row(
              children: [
                Expanded(
                  child: Text(
                    l10n.logTodayTitle,
                    style: Theme.of(context).textTheme.titleSmall
                        ?.copyWith(fontWeight: FontWeight.w700),
                  ),
                ),
                TextButton(
                  key: const Key('worship-today-open'),
                  onPressed: () => context.push(AppRoutes.progress),
                  child: Text(l10n.logProgressTitle),
                ),
              ],
            ),
            if (excused)
              Text(l10n.logExcusedToday)
            else
              Row(
                children: [
                  for (final slot in dailyPrayers)
                    Expanded(
                      child: _PrayerDot(
                        day: day,
                        slot: slot,
                        mark: log.prayer(day, slot),
                        enabled: !sameDay || passed.contains(slot),
                      ),
                    ),
                ],
              ),
          ],
          if (hints.isNotEmpty) ...[
            if (log != null) const Divider(height: AppSpacing.lg),
            Text(
              l10n.sunnahNowTitle,
              style: Theme.of(context).textTheme.titleSmall
                  ?.copyWith(fontWeight: FontWeight.w700),
            ),
            for (final hint in hints)
              _SunnahRow(
                hint: hint,
                merit: merits[hint.merit]!,
                day: day,
                log: log,
              ),
          ],
        ],
      ),
    );
  }
}

class _PrayerDot extends ConsumerWidget {
  const _PrayerDot({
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
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final name = prayerName(slot, l10n);
    final mark = this.mark;
    final prayed = mark?.prayed ?? false;

    // The first tap says «on time»; a tap on a noted prayer offers the rest.
    void tap() {
      if (mark != null) {
        unawaited(choosePrayerMark(context, ref, day, slot));
        return;
      }
      final log = ref.read(worshipLogProvider.notifier);
      unawaited(
        saveLog(
          ScaffoldMessenger.of(context),
          l10n.localSaveFailed,
          () => log.markPrayer(day, slot, PrayerMark.onTime),
        ),
      );
    }

    return Semantics(
      button: true,
      enabled: enabled,
      checked: prayed,
      label: [name, ?mark?.title(l10n)].join(context.labelSeparator),
      excludeSemantics: true,
      onTap: enabled ? tap : null,
      child: InkWell(
        key: ValueKey('worship-today-${slot.name}'),
        borderRadius: AppRadii.lgAll,
        onTap: enabled ? tap : null,
        child: Opacity(
          opacity: enabled ? 1 : .45,
          child: Padding(
            padding: const EdgeInsets.symmetric(vertical: AppSpacing.xs),
            child: Column(
              children: [
                Container(
                  width: 38,
                  height: 38,
                  decoration: BoxDecoration(
                    shape: BoxShape.circle,
                    color: prayed ? scheme.primary : null,
                    border: Border.all(
                      width: 1.5,
                      color: prayed ? scheme.primary : scheme.outline,
                    ),
                  ),
                  child: mark == null
                      ? null
                      : Icon(
                          mark.icon,
                          size: 20,
                          color: prayed
                              ? scheme.onPrimary
                              : scheme.onSurfaceVariant,
                        ),
                ),
                const SizedBox(height: AppSpacing.xs),
                FittedBox(
                  fit: BoxFit.scaleDown,
                  child: Text(name, style: theme.textTheme.bodySmall),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

class _SunnahRow extends ConsumerWidget {
  const _SunnahRow({
    required this.hint,
    required this.merit,
    required this.day,
    required this.log,
  });

  final SunnahHint hint;
  final DhikrEntry merit;
  final DateTime day;
  final WorshipLog? log;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = Localizations.localeOf(context).languageCode;
    final verseRoute = switch (hint.merit) {
      'sunnah-kahf' => AppRoutes.verse(18, 1),
      'last-verses-at-night' => AppRoutes.verse(2, 285),
      _ => null,
    };
    void details() => openAdhkarPage(context, MeritDetailScreen(entry: merit));
    final sunnah = hint.sunnah;
    final done = sunnah != null && (log?.sunnah(day, sunnah) ?? false);
    return InkWell(
      key: ValueKey('sunnah-${hint.merit}'),
      borderRadius: AppRadii.lgAll,
      onTap: verseRoute == null ? details : () => context.push(verseRoute),
      child: Padding(
        padding: const EdgeInsets.symmetric(vertical: AppSpacing.sm),
        child: Row(
          children: [
            Expanded(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  FitLongestWord(
                    child: Text(
                      sunnah?.title(l10n) ??
                          switch (hint.fast) {
                            final day? => l10n.sunnahFastDay(
                              DateFormat.EEEE(language).format(day),
                            ),
                            null => merit.title.inLanguage(language),
                          },
                      style: theme.textTheme.bodyLarge?.copyWith(
                        fontWeight: FontWeight.w600,
                      ),
                    ),
                  ),
                  if (sunnah != null)
                    Text(
                      sunnah.hint(l10n),
                      style: theme.textTheme.bodySmall?.copyWith(
                        color: theme.colorScheme.onSurfaceVariant,
                      ),
                    ),
                ],
              ),
            ),
            if (verseRoute != null)
              IconButton(
                key: ValueKey('sunnah-source-${hint.merit}'),
                tooltip: l10n.sunnahSourceTitle,
                icon: const Icon(Icons.info_outline, size: 20),
                onPressed: details,
              )
            else if (merit.source case final source?)
              IconButton(
                key: ValueKey('sunnah-source-${hint.merit}'),
                tooltip: l10n.sunnahSourceTitle,
                visualDensity: VisualDensity.compact,
                icon: const Icon(Icons.info_outline, size: 20),
                onPressed: () => showDialog<void>(
                  context: context,
                  builder: (dialog) => AlertDialog(
                    title: Text(l10n.sunnahSourceTitle),
                    content: SelectableText(
                      l10n.digits(source.inLanguage(language)),
                    ),
                    actions: [
                      TextButton(
                        onPressed: () => Navigator.of(dialog).pop(),
                        child: Text(
                          MaterialLocalizations.of(dialog).closeButtonLabel,
                        ),
                      ),
                    ],
                  ),
                ),
              ),
            if (sunnah != null && log != null)
              FilterChip(
                key: ValueKey('sunnah-done-${sunnah.name}'),
                label: Text(l10n.sunnahDone),
                selected: done,
                onSelected: (value) {
                  final log = ref.read(worshipLogProvider.notifier);
                  unawaited(
                    saveLog(
                      ScaffoldMessenger.of(context),
                      l10n.localSaveFailed,
                      () => log.markSunnah(day, sunnah, done: value),
                    ),
                  );
                },
              )
            else
              const Icon(Icons.chevron_right),
          ],
        ),
      ),
    );
  }
}
