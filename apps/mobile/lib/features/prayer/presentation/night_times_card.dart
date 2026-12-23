import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../domain/night_times.dart';

/// The middle and last third of the night, and the times voluntary prayer is
/// not offered, with their source.
class NightTimesCard extends StatelessWidget {
  const NightTimesCard({
    required this.night,
    required this.disapproved,
    super.key,
    this.now,
  });

  final NightTimes night;
  final List<DisapprovedSpan> disapproved;

  /// Marks the span that is running; null for another day's times.
  final DateTime? now;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final clock = DateFormat.jm(
      Localizations.localeOf(context).toLanguageTag(),
    );
    final now = this.now;
    final muted = theme.textTheme.bodySmall?.copyWith(
      color: theme.colorScheme.onSurfaceVariant,
    );
    return MadarCard(
      key: const Key('night-times'),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            spacing: AppSpacing.md,
            children: [
              for (final (key, icon, label, time) in [
                (
                  'night-middle',
                  Icons.bedtime_outlined,
                  l10n.nightMiddle,
                  night.middle,
                ),
                (
                  'night-last-third',
                  Icons.nights_stay_outlined,
                  l10n.nightLastThird,
                  night.lastThird,
                ),
              ])
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Icon(icon, size: 20, color: theme.colorScheme.primary),
                      const SizedBox(height: AppSpacing.xs),
                      Text(label, style: muted),
                      Text(
                        clock.format(time),
                        key: Key(key),
                        style: theme.textTheme.titleMedium?.copyWith(
                          fontWeight: FontWeight.w700,
                          fontFeatures: const [FontFeature.tabularFigures()],
                        ),
                      ),
                    ],
                  ),
                ),
            ],
          ),
          const Divider(height: AppSpacing.xl),
          Text(
            l10n.disapprovedTitle,
            style: theme.textTheme.titleSmall?.copyWith(
              fontWeight: FontWeight.w600,
            ),
          ),
          for (final span in disapproved)
            Padding(
              padding: const EdgeInsets.only(top: AppSpacing.sm),
              child: Wrap(
                alignment: WrapAlignment.spaceBetween,
                crossAxisAlignment: WrapCrossAlignment.center,
                spacing: AppSpacing.md,
                children: [
                  Wrap(
                    spacing: AppSpacing.sm,
                    crossAxisAlignment: WrapCrossAlignment.center,
                    children: [
                      Text(switch (span.kind) {
                        DisapprovedTime.afterSunrise =>
                          l10n.disapprovedAfterSunrise,
                        DisapprovedTime.midday => l10n.disapprovedMidday,
                        DisapprovedTime.beforeSunset =>
                          l10n.disapprovedBeforeSunset,
                      }, style: theme.textTheme.bodyMedium),
                      if (now != null &&
                          !now.isBefore(span.from) &&
                          now.isBefore(span.until))
                        MadarPill(
                          l10n.disapprovedNow,
                          background: MadarCategory.now
                              .colors(theme.brightness)
                              .background,
                          foreground: MadarCategory.now
                              .colors(theme.brightness)
                              .foreground,
                        ),
                    ],
                  ),
                  Text(
                    '${clock.format(span.from)} – ${clock.format(span.until)}',
                    key: Key('disapproved-${span.kind.name}'),
                    style: theme.textTheme.bodyMedium?.copyWith(
                      fontFeatures: const [FontFeature.tabularFigures()],
                    ),
                  ),
                ],
              ),
            ),
          const SizedBox(height: AppSpacing.sm),
          Text(l10n.digits(l10n.disapprovedNote), style: muted),
        ],
      ),
    );
  }
}
