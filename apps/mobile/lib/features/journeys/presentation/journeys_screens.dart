import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/civil_hijri_date.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../application/journeys_catalog.dart';
import '../domain/journey_definition.dart';
import '../domain/journey_enrollment.dart';
import 'journey_device_section.dart';
import 'journey_sections.dart';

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
        .where((s) => s.state != JourneyEnrollmentState.archived)
        .toList();
    final summaries = orderJourneysForHome(visible, DateTime.now());
    if (summaries.isEmpty) return const SizedBox.shrink();
    final theme = Theme.of(context);
    final shown = summaries.take(limit).toList();
    final today = summaries
        .where((s) => s.dueToday > 0 && !s.doneToday)
        .firstOrNull;
    // Side by side as in the design; stacked when the text is large.
    final sideBySide =
        shown.length > 1 && MediaQuery.textScalerOf(context).scale(1) <= 1.3;
    final cards = [
      for (final summary in shown)
        JourneyHomeCard(summary: summary, fill: sideBySide),
    ];
    return DecoratedBox(
      key: const ValueKey('home-journeys'),
      decoration: BoxDecoration(
        color: theme.colorScheme.surfaceContainerLow,
        borderRadius: BorderRadius.circular(18),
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
                      Text(journeyCopy(context, 'عرض الكل', 'See all')),
                      const Icon(Icons.chevron_right, size: 18),
                    ],
                  ),
                ),
              ],
            ),
            const SizedBox(height: AppSpacing.sm),
            if (sideBySide)
              IntrinsicHeight(
                child: Row(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    for (final (index, card) in cards.indexed) ...[
                      if (index > 0) const SizedBox(width: AppSpacing.sm),
                      Expanded(child: card),
                    ],
                  ],
                ),
              )
            else
              for (final (index, card) in cards.indexed) ...[
                if (index > 0) const SizedBox(height: AppSpacing.sm),
                card,
              ],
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
  const JourneyHomeCard({required this.summary, this.fill = false, super.key});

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
    final badge = switch (summary.state) {
      JourneyEnrollmentState.notStarted when season => journeyCopy(
        context,
        'قريبًا',
        'Coming soon',
      ),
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
      JourneyEnrollmentState.notStarted when season => journeyCopy(
        context,
        'ابدأ الاستعداد',
        'Start preparing',
      ),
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
    return Material(
      key: ValueKey('journey-home-${definition.id}'),
      color: colors.background,
      borderRadius: BorderRadius.circular(22),
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: () => context.push(
          started ? summary.entry.route : AppRoutes.journey(definition.id),
        ),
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
                              style: theme.textTheme.labelMedium?.copyWith(
                                color: colors.onButton,
                                fontWeight: FontWeight.w800,
                              ),
                            ),
                          ),
                        ),
                      ),
                    const Spacer(),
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
      borderRadius: BorderRadius.circular(18),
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
    return MadarCard(
      key: ValueKey('journey-tile-${definition.id}'),
      onTap: () => context.push(AppRoutes.journey(definition.id)),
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
          Icon(Icons.chevron_right, color: scheme.onSurfaceVariant),
        ],
      ),
    );
  }
}

/// The journey under way, on the academy violet as on the board.
class _CurrentJourneyHero extends StatelessWidget {
  const _CurrentJourneyHero({required this.summary});

  final JourneySummary summary;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final definition = summary.definition;
    const violet = Color(0xFF3C2795);
    void open() => context.push(AppRoutes.journey(definition.id));
    final soft = theme.textTheme.bodySmall?.copyWith(
      color: Colors.white.withValues(alpha: .86),
    );
    return MadarHero(
      key: const ValueKey('journeys-current'),
      color: violet,
      onTap: open,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            journeyCopy(context, 'رحلتك الحالية', 'Your current journey'),
            style: soft,
          ),
          const SizedBox(height: 2),
          Text(
            definition.title.of(_language(context)),
            style: theme.textTheme.titleLarge?.copyWith(
              color: Colors.white,
              fontSize: 20,
              fontWeight: FontWeight.w700,
            ),
          ),
          const SizedBox(height: AppSpacing.md),
          MadarBar(
            value: summary.fraction,
            color: Colors.white,
            background: Colors.white.withValues(alpha: .2),
          ),
          const SizedBox(height: 10),
          Row(
            children: [
              Expanded(
                child: Text(
                  journeyProgressLabel(context, summary),
                  style: soft,
                ),
              ),
              FilledButton(
                style: FilledButton.styleFrom(
                  backgroundColor: Colors.white,
                  foregroundColor: violet,
                  minimumSize: const Size(64, 40),
                  shape: const RoundedRectangleBorder(
                    borderRadius: BorderRadius.all(Radius.circular(12)),
                  ),
                ),
                onPressed: open,
                child: Text(journeyCopy(context, 'أكمل', 'Continue')),
              ),
            ],
          ),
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
    final current = summaries
        .where((s) => s.state == JourneyEnrollmentState.active)
        .firstOrNull;
    return Scaffold(
      appBar: AppBar(title: Text(journeysTitle(context))),
      body: ListView(
        padding: const EdgeInsets.symmetric(vertical: AppSpacing.lg),
        children: [
          ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(
                  journeyCopy(
                    context,
                    'برامج قصيرة تمشي معك يومًا بيوم. تقدمك يظهر هنا.',
                    'Short programmes that go with you day by day. '
                        'Your progress shows here.',
                  ),
                  style: theme.textTheme.bodyMedium?.copyWith(
                    color: theme.colorScheme.onSurfaceVariant,
                  ),
                ),
                const SizedBox(height: AppSpacing.lg),
                if (current != null) ...[
                  _CurrentJourneyHero(summary: current),
                  const SizedBox(height: AppSpacing.lg),
                ],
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
                  for (final summary in summaries) ...[
                    JourneyTile(summary: summary),
                    const SizedBox(height: AppSpacing.sm),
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

/// One journey's page: what it is, where the learner stands, and the way
/// into the journey itself.
class JourneyScreen extends ConsumerWidget {
  const JourneyScreen({required this.journeyId, super.key});

  final String journeyId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final summary = readJourneySummaries(ref)
        .where((s) => s.definition.id == journeyId)
        .firstOrNull;
    final theme = Theme.of(context);
    if (summary == null) {
      return Scaffold(
        appBar: AppBar(title: Text(journeysTitle(context))),
        body: Center(
          child: Text(
            journeyCopy(
              context,
              'هذه الرحلة غير متاحة.',
              'This journey is not available.',
            ),
            key: const ValueKey('journey-missing'),
          ),
        ),
      );
    }
    final definition = summary.definition;
    final language = _language(context);
    final number = decimalFormat(language).format;
    final sessions = definition.sessions.length;
    final phases = definition.phases.length;
    final started = summary.state != JourneyEnrollmentState.notStarted;
    final action = switch (summary.state) {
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
      _ => journeyCopy(context, 'تابع الرحلة', 'Continue the journey'),
    };
    return Scaffold(
      appBar: AppBar(title: Text(definition.title.of(language))),
      body: ListView(
        key: ValueKey('journey-page-${definition.id}'),
        padding: const EdgeInsets.symmetric(vertical: AppSpacing.lg),
        children: [
          ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Row(
                  children: [
                    MadarBadge(icon: journeyIcon(definition), size: 56),
                    const SizedBox(width: AppSpacing.md),
                    Expanded(
                      child: Text(
                        definition.title.of(language),
                        style: theme.textTheme.titleLarge?.copyWith(
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                    ),
                  ],
                ),
                if (definition.description case final description?) ...[
                  const SizedBox(height: AppSpacing.md),
                  Text(
                    description.of(language),
                    style: theme.textTheme.bodyLarge,
                  ),
                ],
                const SizedBox(height: AppSpacing.lg),
                MadarCard(
                  padding: const EdgeInsets.all(AppSpacing.lg),
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Text(
                        journeyStateLabel(context, summary.state),
                        key: const ValueKey('journey-state'),
                        style: theme.textTheme.labelLarge,
                      ),
                      const SizedBox(height: AppSpacing.xs),
                      Text(
                        journeyProgressLabel(context, summary),
                        key: const ValueKey('journey-progress'),
                        style: theme.textTheme.headlineSmall,
                      ),
                      const SizedBox(height: AppSpacing.sm),
                      MadarBar(value: started ? summary.fraction : 0),
                      const SizedBox(height: AppSpacing.md),
                      Text(
                        joinLabels(language, [
                          journeyCopy(
                            context,
                            'المراحل: ${number(phases)}',
                            'Stages: ${number(phases)}',
                          ),
                          journeyCopy(
                            context,
                            'الجلسات: ${number(sessions)}',
                            'Sessions: ${number(sessions)}',
                          ),
                        ]),
                        style: theme.textTheme.bodySmall?.copyWith(
                          color: theme.colorScheme.onSurfaceVariant,
                        ),
                      ),
                    ],
                  ),
                ),
                const SizedBox(height: AppSpacing.lg),
                FilledButton.icon(
                  key: const ValueKey('journey-open'),
                  onPressed: () => context.push(summary.entry.route),
                  icon: const Icon(Icons.arrow_forward),
                  label: Text(action),
                ),
                const SizedBox(height: AppSpacing.lg),
                JourneyPrivacyPanel(
                  entry: summary.entry,
                  started: started,
                  onForgotten: () =>
                      ref.read(journeyProgressVersionProvider.notifier).bump(),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
