import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/content/app_settings.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/routing/app_sections.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/section_detail_scaffold.dart';
import '../data/academy_data.dart';
import '../data/academy_user_store.dart';
import '../domain/academy_models.dart';
import 'academy_labels.dart';
import 'academy_review_screen.dart';
import 'academy_widgets.dart';

/// The Academy tab.
///
/// It stays on the gated «قيد المراجعة العلمية» page until the owner turns the
/// Academy on in the dashboard. Every lesson is a draft until named
/// reviewers approve it, so the switch alone never publishes anything: the
/// published feed only carries approved lessons.
class AcademyScreen extends ConsumerWidget {
  const AcademyScreen({super.key});

  static const Key switchedOnKey = ValueKey('academy-switched-on');
  static const Key continueKey = ValueKey('academy-continue');

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final enabled = ref.watch(appSettingsProvider).academyEnabled;
    if (!enabled) {
      return const SectionDetailScaffold(section: AppSection.academy);
    }
    final l10n = context.l10n;
    final theme = Theme.of(context);
    return KeyedSubtree(
      key: switchedOnKey,
      child: AcademyPage(
        title: AppSection.academy.title(l10n),
        builder: (context, ref, catalog) {
          final progress =
              ref.watch(academyLessonProgressProvider).asData?.value ??
              const <String, AcademyLessonProgress>{};
          final resume = _resume(catalog, progress);
          return Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(
                AppSection.academy.subtitle(l10n),
                style: theme.textTheme.bodyLarge?.copyWith(
                  color: theme.colorScheme.onSurfaceVariant,
                ),
              ),
              const SizedBox(height: AppSpacing.xl),
              if (resume != null)
                AcademyTile(
                  key: continueKey,
                  title: l10n.academyContinue,
                  subtitle:
                      resume.title?.forLanguage(l10n.localeName) ?? resume.id,
                  route: AppRoutes.academyLesson(resume.id),
                ),
              if (catalog.lessons.values.any((l) => l.cards.isNotEmpty))
                AcademyTile(
                  title: l10n.academyReviewTile,
                  subtitle: l10n.academyReviewDue(
                    ref.watch(academyDueCardsProvider).asData?.value.length ??
                        0,
                  ),
                  route: AppRoutes.academyReview,
                ),
              AcademyTile(
                title: l10n.academyViewProgress,
                subtitle: l10n.academyCertificatesHeading,
                route: AppRoutes.academyProgress,
              ),
              for (final level in academyLevelOrder)
                if (_published(catalog, level) > 0)
                  AcademyTile(
                    title: academyLevelTitle(l10n, level),
                    subtitle: l10n.academyLessonsProgress(
                      _done(catalog, progress, level),
                      _published(catalog, level),
                    ),
                    progress:
                        _done(catalog, progress, level) /
                        _published(catalog, level),
                    route: AppRoutes.academyLevel(level),
                  ),
              if (catalog.exams.containsKey('ACADEMY-FINAL'))
                AcademyTile(
                  title: 'ACADEMY-FINAL',
                  subtitle: l10n.academyPassMarkLine(
                    catalog.exams['ACADEMY-FINAL']!.passMark,
                  ),
                  route: AppRoutes.academyExam('ACADEMY-FINAL'),
                ),
            ],
          );
        },
      ),
    );
  }

  static int _published(AcademyCatalog catalog, String level) =>
      [for (final ids in (catalog.levels[level] ?? const {}).values) ...ids]
          .length;

  static int _done(
    AcademyCatalog catalog,
    Map<String, AcademyLessonProgress> progress,
    String level,
  ) => [
    for (final ids in (catalog.levels[level] ?? const {}).values)
      for (final id in ids)
        if (progress[id]?.status == AcademyLessonStatus.completed) id,
  ].length;

  /// The most recently read unfinished lesson that is still published.
  static AcademyLesson? _resume(
    AcademyCatalog catalog,
    Map<String, AcademyLessonProgress> progress,
  ) {
    final open = [
      for (final p in progress.values)
        if (p.status == AcademyLessonStatus.started &&
            catalog.lessons.containsKey(p.lessonId))
          p,
    ]..sort((a, b) => b.updatedAt.compareTo(a.updatedAt));
    return open.isEmpty ? null : catalog.lessons[open.first.lessonId];
  }
}
