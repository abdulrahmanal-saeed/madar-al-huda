import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_look.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/fit_longest_word.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../adhkar/data/adhkar_catalog.dart';
import '../../adhkar/data/adhkar_progress.dart';
import '../../library/presentation/library_promo_carousel.dart';
import '../../prayer/domain/prayer_schedule.dart';
import '../../reminders/application/reminder_settings_controller.dart';
import '../../worship/domain/worship_moment.dart';

/// Suggests the remembrance that fits the time of day — morning, after the
/// prayer, evening or before sleep — and opens it in one tap.
class WorshipNowCard extends ConsumerWidget {
  const WorshipNowCard({
    required this.schedule,
    required this.now,
    super.key,
    this.inHero = false,
  });

  final PrayerSchedule schedule;
  final DateTime now;

  /// As the foot of the prayer card on Today: a hairline, then one row in
  /// the card's own white ink. Shows nothing between remembrance times.
  final bool inHero;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final settings = ref.watch(reminderSettingsProvider);
    final moment = worshipMomentAt(
      schedule,
      now,
      bedtimeMinutes: settings.bedtimeMinutes,
    );
    // Between remembrance times the library fills the card.
    if (moment == null) {
      return inHero ? const SizedBox.shrink() : const LibraryPromoCarousel();
    }
    final catalog = ref.watch(adhkarCatalogProvider).asData?.value;
    final group = catalog?.groups
        .where((group) => group.id == moment.groupId)
        .firstOrNull;
    if (group == null) return const SizedBox.shrink();

    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = Localizations.localeOf(context).languageCode;
    final number = decimalFormat(language).format;
    final progress = ref.watch(adhkarProgressProvider);
    final day = adhkarDayKey(now);
    final done = progress.completedInGroup(day, group);
    final goal = progress.groupGoal(group);
    final kicker = switch (moment) {
      WorshipMoment.morning => l10n.homeNowMorning,
      WorshipMoment.afterPrayer => l10n.homeNowAfterPrayer,
      WorshipMoment.evening => l10n.homeNowEvening,
      WorshipMoment.bedtime => l10n.homeNowBedtime,
    };
    void open() => context.go(AppRoutes.adhkarGroup(group.id));
    final action = done == 0 ? l10n.homeNowStart : l10n.homeNowContinue;
    if (inHero) {
      final colors = madarHeroColors(context);
      return Column(
        key: ValueKey('worship-now-${moment.name}'),
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          const SizedBox(height: AppSpacing.md),
          Divider(height: 1, color: colors.ink.withValues(alpha: .16)),
          const SizedBox(height: AppSpacing.md),
          Row(
            children: [
              Tooltip(
                message: kicker,
                child: MadarBadge(
                  icon: moment == WorshipMoment.morning
                      ? Icons.wb_twilight
                      : Icons.nights_stay_outlined,
                  size: 44,
                  background: colors.ink.withValues(alpha: .14),
                  foreground: colors.ink,
                ),
              ),
              const SizedBox(width: 10),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    FitLongestWord(
                      child: Text(
                        group.title.inLanguage(language),
                        style: TextStyle(
                          color: colors.ink,
                          fontSize: 14,
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                    ),
                    Text(
                      l10n.adhkarPosition(number(done), number(goal)),
                      style: theme.textTheme.bodySmall?.copyWith(
                        color: colors.ink.withValues(alpha: .86),
                      ),
                    ),
                  ],
                ),
              ),
              const SizedBox(width: AppSpacing.sm),
              FilledButton(
                onPressed: open,
                style: FilledButton.styleFrom(
                  backgroundColor: colors.ink,
                  foregroundColor: colors.end,
                  minimumSize: const Size(64, 40),
                  padding: const EdgeInsets.symmetric(horizontal: 14),
                  shape: RoundedRectangleBorder(
                    borderRadius: context.corners(12),
                  ),
                ),
                child: Text(action),
              ),
            ],
          ),
        ],
      );
    }
    return MadarCard(
      key: ValueKey('worship-now-${moment.name}'),
      onTap: open,
      child: Row(
        children: [
          Tooltip(
            message: kicker,
            child: MadarBadge(
              icon: moment == WorshipMoment.morning
                  ? Icons.wb_twilight
                  : Icons.nights_stay_outlined,
              size: 46,
              tone: MadarTone.warm,
            ),
          ),
          const SizedBox(width: AppSpacing.sm),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                FitLongestWord(
                  child: Text(
                    group.title.inLanguage(language),
                    style: theme.textTheme.titleMedium,
                  ),
                ),
                const SizedBox(height: AppSpacing.xs),
                Text(
                  l10n.adhkarPosition(number(done), number(goal)),
                  style: theme.textTheme.bodySmall,
                ),
              ],
            ),
          ),
          const SizedBox(width: AppSpacing.md),
          FilledButton(
            onPressed: open,
            style: FilledButton.styleFrom(
              minimumSize: const Size(68, 42),
              padding: const EdgeInsets.symmetric(horizontal: 10),
            ),
            child: Text(action, textAlign: TextAlign.center),
          ),
        ],
      ),
    );
  }
}
