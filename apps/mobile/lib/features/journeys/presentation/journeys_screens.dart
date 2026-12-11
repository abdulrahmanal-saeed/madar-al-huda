import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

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

/// The Home section under the remembrance card. It hides itself when the
/// section is switched off or no journey is available in this build.
class JourneysHomeSection extends ConsumerWidget {
  const JourneysHomeSection({super.key, this.limit = 2});

  /// The most journeys shown on Home; the rest are on the journeys page.
  final int limit;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (!journeysHomeEnabled) return const SizedBox.shrink();
    final summaries = readJourneySummaries(ref)
        .where((s) => s.state != JourneyEnrollmentState.archived)
        .toList();
    if (summaries.isEmpty) return const SizedBox.shrink();
    return Column(
      key: const ValueKey('home-journeys'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        MadarSectionTitle(
          journeysTitle(context),
          trailing: TextButton(
            key: const ValueKey('home-journeys-all'),
            onPressed: () => context.push(AppRoutes.journeys),
            child: Text(journeyCopy(context, 'عرض الكل', 'See all')),
          ),
        ),
        for (final summary in summaries.take(limit)) ...[
          JourneyTile(summary: summary),
          const SizedBox(height: AppSpacing.sm),
        ],
      ],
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
    final started = summary.state != JourneyEnrollmentState.notStarted;
    return MadarCard(
      key: ValueKey('journey-tile-${definition.id}'),
      onTap: () => context.push(AppRoutes.journey(definition.id)),
      child: Row(
        children: [
          MadarBadge(icon: journeyIcon(definition)),
          const SizedBox(width: AppSpacing.md),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  definition.title.of(language),
                  style: theme.textTheme.titleSmall?.copyWith(
                    fontWeight: FontWeight.w700,
                  ),
                ),
                if (definition.description case final description?)
                  Text(
                    description.of(language),
                    maxLines: 2,
                    overflow: TextOverflow.ellipsis,
                    style: theme.textTheme.bodySmall?.copyWith(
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

/// Every journey available in this build.
class JourneysScreen extends ConsumerWidget {
  const JourneysScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final summaries = readJourneySummaries(ref);
    final theme = Theme.of(context);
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
