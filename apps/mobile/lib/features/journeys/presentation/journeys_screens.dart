import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/civil_hijri_date.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_look.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../tafsir_journey/domain/tafsir_journey_policy.dart';
import '../../tafsir_journey/presentation/journey_design.dart';
import '../application/journeys_catalog.dart';
import '../data/remote_journeys.dart';
import '../domain/journey_definition.dart';
import '../domain/journey_enrollment.dart';
import 'journey_calendar_labels.dart';
import 'journey_device_section.dart';
import 'journey_sections.dart';

const _ramadanJourneyId = 'ramadan-v2';

/// The card picture of [entry]: the owner's choice, then the one built in.
ImageProvider? _cover(JourneyEntry entry) => switch (entry.cover) {
  final url? => NetworkImage(url.toString()),
  null => _bundledCover(entry.id),
};

AssetImage? _bundledCover(String id) => switch (id) {
  tafsirJourneyId ||
  quranJourneyId => const AssetImage('assets/brand/tafsir-journey-hero.webp'),
  _ramadanJourneyId => const AssetImage(
    'assets/brand/ramadan-journey-hero.webp',
  ),
  _ => null,
};

String journeysTitle(BuildContext context) =>
    journeyCopy(context, 'الرحلات الإيمانية', 'Faith journeys');

String _language(BuildContext context) =>
    Localizations.localeOf(context).languageCode;

IconData journeyIcon(JourneyDefinition definition) => switch (definition.icon) {
  'menu_book' => Icons.menu_book_outlined,
  'nightlight' || 'nightlight_round' => Icons.nightlight_round,
  'mosque' => Icons.mosque_outlined,
  'school' => Icons.school_outlined,
  _ => switch (definition.category) {
    JourneyCategory.quran => Icons.menu_book_outlined,
    JourneyCategory.season => Icons.nightlight_round,
    JourneyCategory.worship => Icons.mosque_outlined,
    JourneyCategory.learning => Icons.school_outlined,
    JourneyCategory.character => Icons.favorite_outline,
  },
};

String journeyStateLabel(
  BuildContext context,
  JourneyEnrollmentState state,
) => switch (state) {
  JourneyEnrollmentState.notStarted => journeyCopy(
    context,
    'لم تبدأ بعد',
    'Not started',
  ),
  JourneyEnrollmentState.active => journeyCopy(context, 'جارية', 'In progress'),
  JourneyEnrollmentState.paused => journeyCopy(
    context,
    'متوقفة مؤقتًا',
    'Paused',
  ),
  JourneyEnrollmentState.completed => journeyCopy(
    context,
    'مكتملة',
    'Completed',
  ),
  JourneyEnrollmentState.archived => journeyCopy(context, 'مؤرشفة', 'Archived'),
};

String journeyProgressLabel(BuildContext context, JourneySummary summary) {
  final number = decimalFormat(_language(context)).format;
  return journeyCopy(
    context,
    '${number(summary.completed)} من ${number(summary.total)}',
    '${number(summary.completed)} of ${number(summary.total)}',
  );
}

/// One tint per kind of journey, the same on every screen: green for the
/// Quran, indigo for the seasons such as Ramadan.
Color journeyTint(BuildContext context, JourneyCategory category) {
  final dark = Theme.of(context).brightness == Brightness.dark;
  return switch (category) {
    JourneyCategory.quran =>
      dark ? const Color(0xffa8d8c5) : const Color(0xff125649),
    JourneyCategory.season =>
      dark ? const Color(0xffbcc4ff) : const Color(0xff3c4aa0),
    _ => Theme.of(context).colorScheme.primary,
  };
}

String _kindLabel(BuildContext context, JourneyCategory category) =>
    switch (category) {
      JourneyCategory.quran => journeyCopy(
        context,
        'رحلة مع القرآن',
        'A journey with the Quran',
      ),
      JourneyCategory.season => journeyCopy(
        context,
        'رحلة موسمية',
        'A seasonal journey',
      ),
      JourneyCategory.worship => journeyCopy(context, 'عبادة', 'Worship'),
      JourneyCategory.learning => journeyCopy(context, 'تعلّم', 'Learning'),
      JourneyCategory.character => journeyCopy(context, 'أخلاق', 'Character'),
    };

/// Home's order. A seasonal journey comes first while its season is near
/// (Sha'ban and Ramadan by the civil Hijri calendar); then journeys in
/// progress, then those not started; finished ones come last. Ties keep the
/// catalog's order.
List<JourneySummary> orderJourneysForHome(
  List<JourneySummary> summaries,
  DateTime today,
) {
  final month = civilHijri(today)?.month;
  final seasonNear = month == 8 || month == 9;
  int rank(JourneySummary summary) {
    if (seasonNear &&
        summary.definition.category == JourneyCategory.season &&
        summary.state != JourneyEnrollmentState.completed) {
      return 0;
    }
    return switch (summary.state) {
      JourneyEnrollmentState.active => 1,
      JourneyEnrollmentState.paused => 2,
      JourneyEnrollmentState.notStarted => 3,
      _ => 4,
    };
  }

  final indexed = summaries.indexed.toList()
    ..sort((a, b) {
      final byRank = rank(a.$2).compareTo(rank(b.$2));
      return byRank != 0 ? byRank : a.$1.compareTo(b.$1);
    });
  return [for (final (_, summary) in indexed) summary];
}

/// A count with the noun Arabic grammar asks for: "وحدتان", "٣ وحدات",
/// "١٢٠ وحدة". Units for the Quran, sessions for every other journey.
String journeyCountLabel(
  BuildContext context,
  int count,
  JourneyCategory category,
) {
  final number = decimalFormat(_language(context)).format(count);
  final quran = category == JourneyCategory.quran;
  if (_language(context) != 'ar') {
    final noun = quran ? 'unit' : 'session';
    return '$number ${count == 1 ? noun : '${noun}s'}';
  }
  return switch (count) {
    1 => quran ? 'وحدة واحدة' : 'جلسة واحدة',
    2 => quran ? 'وحدتان' : 'جلستان',
    >= 3 && <= 10 => '$number ${quran ? 'وحدات' : 'جلسات'}',
    _ => '$number ${quran ? 'وحدة' : 'جلسة'}',
  };
}

typedef _CardColors = ({
  Color background,
  Color foreground,
  Color muted,
  Color button,
  Color onButton,
});

/// The Home card's colours: soft green for the Quran, deep indigo for the
/// seasons, as in the Home design.
_CardColors _cardColors(BuildContext context, JourneyCategory category) {
  final dark = Theme.of(context).brightness == Brightness.dark;
  final scheme = Theme.of(context).colorScheme;
  const cream = Color(0xfffbedc9);
  const ink = Color(0xff1d1b3a);
  return switch (category) {
    JourneyCategory.quran =>
      dark
          ? (
              background: const Color(0xff173a30),
              foreground: const Color(0xffa8d8c5),
              muted: const Color(0xffcfe7dc),
              button: const Color(0xff2f5c4e),
              onButton: const Color(0xffe6f5ee),
            )
          : (
              background: const Color(0xffe4f0e8),
              foreground: const Color(0xff125649),
              muted: const Color(0xff3f5f55),
              button: cream,
              onButton: ink,
            ),
    JourneyCategory.season => (
      background: dark ? const Color(0xff2a2c63) : const Color(0xff2e2a6e),
      foreground: dark ? const Color(0xffe3e5ff) : Colors.white,
      muted: dark ? const Color(0xffc3c7f0) : const Color(0xffd9d8f2),
      button: cream,
      onButton: ink,
    ),
    _ => (
      background: scheme.primaryContainer,
      foreground: scheme.onPrimaryContainer,
      muted: scheme.onPrimaryContainer.withValues(alpha: .8),
      button: scheme.primary,
      onButton: scheme.onPrimary,
    ),
  };
}

/// The Home section under the remembrance card: one framed section with
/// the journeys side by side, and a bar for today's session when one is
/// waiting. It hides itself when the section is switched off or no journey
/// is available in this build.
class JourneysHomeSection extends ConsumerWidget {
  const JourneysHomeSection({super.key, this.limit = 2});

  /// The most journeys shown on Home; the rest are on the journeys page.
  final int limit;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (!journeysHomeEnabled) return const SizedBox.shrink();
    final visible = readJourneySummaries(ref)
        .where(
          (s) =>
              s.entry.homeVisible && s.state != JourneyEnrollmentState.archived,
        )
        .toList();
    final summaries = orderJourneysForHome(visible, DateTime.now());
    if (summaries.isEmpty) return const SizedBox.shrink();
    final theme = Theme.of(context);
    final shown = summaries.take(limit).toList();
    final today = summaries
        .where((s) => s.dueToday > 0 && !s.doneToday)
        .firstOrNull;
    // Keep the two familiar covers in stable reading order after ranking.
    if (shown.length == 2 &&
        shown.first.entry.id == _ramadanJourneyId &&
        isQuranJourney(shown.last.entry.id)) {
      shown.insert(0, shown.removeLast());
    }
    return DecoratedBox(
      key: const ValueKey('home-journeys'),
      decoration: BoxDecoration(
        color: theme.colorScheme.surfaceContainerLow,
        borderRadius: context.corners(18),
        border: Border.all(color: theme.colorScheme.outlineVariant),
      ),
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.md),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Row(
              children: [
                Icon(Icons.tour_outlined, color: theme.colorScheme.secondary),
                const SizedBox(width: AppSpacing.sm),
                Expanded(
                  child: Text(
                    journeysTitle(context),
                    style: theme.textTheme.titleMedium?.copyWith(
                      fontSize: 16,
                      fontWeight: FontWeight.w600,
                    ),
                  ),
                ),
                TextButton(
                  key: const ValueKey('home-journeys-all'),
                  onPressed: () => context.push(AppRoutes.journeys),
                  child: Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Text(journeyCopy(context, 'عرض المزيد', 'See more')),
                      const Icon(Icons.chevron_right, size: 18),
                    ],
                  ),
                ),
              ],
            ),
            const SizedBox(height: AppSpacing.sm),
            LayoutBuilder(
              builder: (context, constraints) {
                final scale = MediaQuery.textScalerOf(context).scale(16) / 16;
                final width = (constraints.maxWidth - AppSpacing.sm) / 2;
                final paired =
                    shown.length == 2 && width >= 124 * scale && scale <= 1.3;
                if (!paired) {
                  return Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    spacing: AppSpacing.sm,
                    children: [
                      for (final summary in shown)
                        JourneyHomeCard(summary: summary),
                    ],
                  );
                }
                return IntrinsicHeight(
                  child: Row(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    spacing: AppSpacing.sm,
                    children: [
                      for (final summary in shown)
                        Expanded(
                          child: JourneyHomeCard(
                            summary: summary,
                            fill: true,
                            portrait: width < 300 * scale,
                          ),
                        ),
                    ],
                  ),
                );
              },
            ),
            if (today != null) ...[
              const SizedBox(height: AppSpacing.sm),
              JourneyTodayBar(summary: today),
            ],
          ],
        ),
      ),
    );
  }
}

/// A journey on Home, in its own colours. A journey in progress opens
/// straight on its sessions; one not started opens its page first. The
/// badge and the button follow where the learner is: not started, today
/// done, days missed or finished.
class JourneyHomeCard extends StatelessWidget {
  const JourneyHomeCard({
    required this.summary,
    this.fill = false,
    this.portrait = false,
    this.catalog = false,
    super.key,
  });

  final bool portrait;
  final bool catalog;

  final JourneySummary summary;

  /// Whether the card fills a set height beside another card, so the
  /// buttons of both line up at the bottom.
  final bool fill;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final definition = summary.definition;
    final language = _language(context);
    final colors = _cardColors(context, definition.category);
    final started = summary.state != JourneyEnrollmentState.notStarted;
    final season = definition.category == JourneyCategory.season;
    final quran = definition.category == JourneyCategory.quran;
    // A calendar journey counts down to its first day, then says where
    // today falls (the phase, or the day of Ramadan) under its count.
    final countdown = journeyCountdownBadge(context, summary);
    final calendarLine = summary.calendar?.daysUntil == null
        ? journeyCalendarLine(context, summary)
        : null;
    final beforeEvent =
        summary.calendar == null ||
        summary.calendar!.daysUntil != null ||
        (summary.calendar!.dayOffset ?? 0) < 0;
    final badge = switch (summary.state) {
      JourneyEnrollmentState.notStarted when countdown != null => countdown,
      JourneyEnrollmentState.notStarted
          when season && summary.calendar == null =>
        journeyCopy(context, 'قريبًا', 'Coming soon'),
      JourneyEnrollmentState.completed => journeyCopy(
        context,
        'أتممت الرحلة',
        'Journey finished',
      ),
      _ when summary.behind > 0 => journeyCopy(
        context,
        'فاتتك ${journeyCountLabel(context, summary.behind, definition.category)}',
        '${journeyCountLabel(context, summary.behind, definition.category)} to catch up',
      ),
      _ when summary.doneToday => journeyCopy(
        context,
        'تمّت جلسة اليوم',
        'Today’s session done',
      ),
      _ => null,
    };
    final action = switch (summary.state) {
      JourneyEnrollmentState.notStarted when season && beforeEvent =>
        journeyCopy(context, 'ابدأ الاستعداد', 'Start preparing'),
      JourneyEnrollmentState.notStarted => journeyCopy(
        context,
        'ابدأ الرحلة',
        'Start the journey',
      ),
      JourneyEnrollmentState.completed => journeyCopy(
        context,
        'افتح الرحلة',
        'Open the journey',
      ),
      _ when summary.behind > 0 => journeyCopy(
        context,
        'ارجع للخطة',
        'Back to the plan',
      ),
      _ when summary.doneToday => journeyCopy(
        context,
        'راجع جلستك',
        'Review your session',
      ),
      _ => journeyCopy(context, 'واصل رحلتك', 'Continue your journey'),
    };
    // The Quran card leads with its kind, as in the design ("A journey
    // with the Quran", then the journey's own name); others lead with
    // their name.
    final heading = quran
        ? _kindLabel(context, definition.category)
        : definition.title.of(language);
    final detail = quran ? definition.title.of(language) : null;
    final count = started
        ? journeyProgressLabel(context, summary)
        : journeyCountLabel(context, summary.total, definition.category);
    if (_cover(summary.entry) case final image?) {
      final tafsir = isQuranJourney(definition.id);
      final title = tafsir
          ? journeyCopy(context, 'رحلة مع القرآن', 'Quran Journey')
          : definition.title.of(language);
      final label = tafsir
          ? journeyCopy(context, 'ختمة التفسير', 'Tafsir')
          : _kindLabel(context, definition.category);
      final description = catalog && !started
          ? tafsir
                ? journeyCopy(
                    context,
                    'اقرأ الآيات وتدبّر معانيها في $count.',
                    'Read and reflect across $count.',
                  )
                : ramadanJourney(definition)
                ? journeyCopy(
                    context,
                    '$count من الاستعداد لرمضان حتى ما بعد العيد.',
                    '$count from preparation to the days after Eid.',
                  )
                : definition.description?.of(language) ?? count
          : count;

      void open() => context.push(summary.entry.route);
      final day = calendarLine == null
          ? null
          : Text(
              calendarLine,
              key: ValueKey('journey-calendar-${definition.id}'),
            );
      return GestureDetector(
        key: catalog ? null : ValueKey('journey-home-${definition.id}'),
        onTap: open,
        excludeFromSemantics: true,
        behavior: HitTestBehavior.opaque,
        child: JourneyBanner(
          image: image,
          fallback: _bundledCover(definition.id),
          portrait: portrait,
          label: badge != null
              ? Text(badge, key: ValueKey('journey-badge-${definition.id}'))
              : day ??
                    Text(
                      started
                          ? journeyStateLabel(context, summary.state)
                          : label,
                    ),
          title: title,
          description: Column(
            crossAxisAlignment: portrait
                ? CrossAxisAlignment.center
                : CrossAxisAlignment.start,
            mainAxisSize: MainAxisSize.min,
            children: [
              Text(description),
              if (badge != null && day != null) day,
              if (started) ...[
                const SizedBox(height: AppSpacing.xs),
                MadarBar(
                  value: summary.fraction,
                  color: Colors.white,
                  background: Colors.white24,
                ),
              ],
            ],
          ),
          actionLabel: portrait && language != 'ar'
              ? switch (summary.state) {
                  JourneyEnrollmentState.notStarted =>
                    season && beforeEvent ? 'Prepare' : 'Start',
                  JourneyEnrollmentState.completed => 'Open',
                  _ => summary.doneToday ? 'Review' : 'Continue',
                }
              : action,
          onStart: open,
        ),
      );
    }
    return Material(
      key: ValueKey('journey-home-${definition.id}'),
      color: colors.background,
      borderRadius: context.corners(22),
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: () => context.push(summary.entry.route),
        child: Padding(
          padding: const EdgeInsets.all(AppSpacing.md),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              SizedBox(
                height: MediaQuery.textScalerOf(context).scale(28),
                child: Row(
                  children: [
                    if (badge != null)
                      Flexible(
                        child: DecoratedBox(
                          decoration: BoxDecoration(
                            color: colors.button,
                            borderRadius: BorderRadius.circular(999),
                          ),
                          child: Padding(
                            padding: const EdgeInsets.symmetric(
                              horizontal: 10,
                              vertical: 4,
                            ),
                            child: Text(
                              badge,
                              key: ValueKey('journey-badge-${definition.id}'),
                              maxLines: 1,
                              softWrap: false,
                              overflow: TextOverflow.ellipsis,
                              style: theme.textTheme.labelMedium?.copyWith(
                                color: colors.onButton,
                                fontWeight: FontWeight.w800,
                              ),
                            ),
                          ),
                        ),
                      ),
                  ],
                ),
              ),
              const SizedBox(height: AppSpacing.xs),
              Icon(journeyIcon(definition), size: 44, color: colors.foreground),
              const SizedBox(height: AppSpacing.sm),
              Text(
                heading,
                textAlign: TextAlign.center,
                style: theme.textTheme.titleMedium?.copyWith(
                  color: colors.foreground,
                  fontWeight: FontWeight.w800,
                ),
              ),
              if (detail != null)
                Text(
                  detail,
                  textAlign: TextAlign.center,
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: colors.muted,
                  ),
                ),
              Text(
                count,
                textAlign: TextAlign.center,
                style: theme.textTheme.bodySmall?.copyWith(
                  color: colors.muted,
                  fontWeight: FontWeight.w700,
                ),
              ),
              if (calendarLine != null)
                Text(
                  calendarLine,
                  key: ValueKey('journey-calendar-${definition.id}'),
                  textAlign: TextAlign.center,
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: colors.foreground,
                    fontWeight: FontWeight.w800,
                  ),
                ),
              if (started) ...[
                const SizedBox(height: AppSpacing.xs),
                MadarBar(
                  value: summary.fraction,
                  color: colors.foreground,
                  background: colors.foreground.withValues(alpha: .18),
                ),
              ],
              if (fill) const Spacer(),
              const SizedBox(height: AppSpacing.sm),
              DecoratedBox(
                decoration: BoxDecoration(
                  color: colors.button,
                  borderRadius: BorderRadius.circular(999),
                ),
                child: Padding(
                  padding: const EdgeInsets.symmetric(
                    horizontal: 12,
                    vertical: 9,
                  ),
                  child: Row(
                    mainAxisAlignment: MainAxisAlignment.center,
                    children: [
                      Flexible(
                        child: Text(
                          action,
                          textAlign: TextAlign.center,
                          style: theme.textTheme.labelLarge?.copyWith(
                            color: colors.onButton,
                            fontWeight: FontWeight.w800,
                          ),
                        ),
                      ),
                      Icon(
                        Icons.chevron_right,
                        size: 18,
                        color: colors.onButton,
                      ),
                    ],
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// The bar under the Home cards when today's session is waiting: how much
/// today asks for, and a tap that opens it.
class JourneyTodayBar extends StatelessWidget {
  const JourneyTodayBar({required this.summary, super.key});

  final JourneySummary summary;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final definition = summary.definition;
    final tint = journeyTint(context, definition.category);
    final title = definition.title.of(_language(context));
    final amount = journeyCountLabel(
      context,
      summary.dueToday,
      definition.category,
    );
    return Material(
      key: const ValueKey('journey-today-bar'),
      color: Color.alphaBlend(
        tint.withValues(alpha: .08),
        theme.colorScheme.surface,
      ),
      borderRadius: context.corners(18),
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: () => context.push(summary.entry.route),
        child: Padding(
          padding: const EdgeInsets.symmetric(
            horizontal: AppSpacing.md,
            vertical: AppSpacing.sm,
          ),
          child: Row(
            children: [
              DecoratedBox(
                decoration: BoxDecoration(
                  color: tint.withValues(alpha: .14),
                  shape: BoxShape.circle,
                ),
                child: Padding(
                  padding: const EdgeInsets.all(9),
                  child: Icon(journeyIcon(definition), color: tint, size: 20),
                ),
              ),
              const SizedBox(width: AppSpacing.md),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      journeyCopy(
                        context,
                        'جلسة اليوم جاهزة',
                        'Today’s session is ready',
                      ),
                      style: theme.textTheme.titleSmall?.copyWith(
                        fontWeight: FontWeight.w800,
                      ),
                    ),
                    Text(
                      journeyCopy(
                        context,
                        '$amount في $title',
                        '$amount in $title',
                      ),
                      style: theme.textTheme.bodySmall,
                    ),
                  ],
                ),
              ),
              Icon(Icons.chevron_right, color: tint),
            ],
          ),
        ),
      ),
    );
  }
}

/// One journey in a list: icon, title, state and progress.
class JourneyTile extends StatelessWidget {
  const JourneyTile({required this.summary, super.key});

  final JourneySummary summary;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final definition = summary.definition;
    final language = _language(context);
    final tint = journeyTint(context, definition.category);
    final started = summary.state != JourneyEnrollmentState.notStarted;
    final key = ValueKey('journey-tile-${definition.id}');
    if (_cover(summary.entry) != null) {
      return Stack(
        key: key,
        children: [
          JourneyHomeCard(summary: summary, catalog: true),
          if (started)
            Positioned(
              left: AppSpacing.sm,
              top: AppSpacing.sm,
              child: Material(
                color: Colors.black54,
                shape: const CircleBorder(),
                child: IconTheme(
                  data: const IconThemeData(color: Colors.white),
                  child: JourneyOptions(entry: summary.entry),
                ),
              ),
            ),
        ],
      );
    }
    return MadarCard(
      key: key,
      onTap: () => context.push(summary.entry.route),
      child: Row(
        children: [
          MadarBadge(
            icon: journeyIcon(definition),
            size: 40,
            foreground: tint,
            background: tint.withValues(alpha: .12),
          ),
          const SizedBox(width: AppSpacing.md),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  definition.title.of(language),
                  style: theme.textTheme.titleSmall?.copyWith(
                    fontSize: 15,
                    fontWeight: FontWeight.w600,
                  ),
                ),
                if (definition.description case final description?)
                  Text(
                    description.of(language),
                    maxLines: 2,
                    overflow: TextOverflow.ellipsis,
                    style: theme.textTheme.bodySmall?.copyWith(
                      fontSize: 12.5,
                      color: scheme.onSurfaceVariant,
                    ),
                  ),
                const SizedBox(height: AppSpacing.xs),
                Text(
                  started
                      ? joinLabels(language, [
                          journeyStateLabel(context, summary.state),
                          journeyProgressLabel(context, summary),
                        ])
                      : journeyStateLabel(context, summary.state),
                  style: theme.textTheme.labelMedium,
                ),
                if (started) ...[
                  const SizedBox(height: AppSpacing.xs),
                  MadarBar(value: summary.fraction),
                ],
              ],
            ),
          ),
          const SizedBox(width: AppSpacing.sm),
          if (started)
            JourneyOptions(entry: summary.entry)
          else
            Icon(Icons.chevron_right, color: scheme.onSurfaceVariant),
        ],
      ),
    );
  }
}

/// Every journey available in this build.
class JourneysScreen extends ConsumerWidget {
  const JourneysScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final summaries = readJourneySummaries(ref);
    final theme = Theme.of(context);
    final ordered = [
      ...summaries.where((s) => s.state == JourneyEnrollmentState.active),
      ...summaries.where((s) => s.state != JourneyEnrollmentState.active),
    ];
    return Scaffold(
      appBar: AppBar(title: Text(journeysTitle(context))),
      body: ListView(
        padding: const EdgeInsets.symmetric(vertical: AppSpacing.lg),
        children: [
          ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (summaries.isEmpty)
                  Text(
                    journeyCopy(
                      context,
                      'لا توجد رحلات متاحة بعد.',
                      'No journeys are available yet.',
                    ),
                    key: const ValueKey('journeys-empty'),
                    style: theme.textTheme.bodyLarge,
                  )
                else
                  for (final summary in ordered) ...[
                    JourneyTile(summary: summary),
                    const SizedBox(height: AppSpacing.lg),
                  ],
                const JourneyStorageSection(),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

/// The address of a journey that is not available. A journey that is
/// available never shows this page: its address opens the journey itself.
class JourneyScreen extends ConsumerWidget {
  const JourneyScreen({required this.journeyId, super.key});

  final String journeyId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    // A notification can start the app here, before the journeys are read.
    final route = journeyEntryRoute(
      ref.watch(journeyCatalogProvider),
      journeyId,
    );
    // It also lies under the pages of its sessions, which it must not close.
    final onTop = ModalRoute.isCurrentOf(context) ?? true;
    if (route != null && onTop) {
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (context.mounted) GoRouter.maybeOf(context)?.go(route);
      });
    }
    final waiting =
        route != null ||
        (journeysHomeEnabled && ref.watch(remoteJourneysProvider).isLoading);
    return Scaffold(
      appBar: AppBar(title: Text(journeysTitle(context))),
      body: Center(
        child: waiting
            ? const MadarLoader()
            : Column(
                mainAxisSize: MainAxisSize.min,
                children: [
                  Text(
                    journeyCopy(
                      context,
                      'هذه الرحلة غير متاحة.',
                      'This journey is not available.',
                    ),
                    key: const ValueKey('journey-missing'),
                  ),
                  const SizedBox(height: AppSpacing.lg),
                  FilledButton(
                    onPressed: () => context.go(
                      journeysHomeEnabled ? AppRoutes.journeys : AppRoutes.home,
                    ),
                    child: Text(
                      journeysHomeEnabled
                          ? journeyCopy(context, 'كل الرحلات', 'All journeys')
                          : journeyCopy(context, 'الرئيسية', 'Home'),
                    ),
                  ),
                ],
              ),
      ),
    );
  }
}
