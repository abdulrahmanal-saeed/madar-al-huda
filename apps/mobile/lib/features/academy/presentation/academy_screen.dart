import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/content/app_settings.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/routing/app_sections.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/theme/brand_palette.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/section_detail_scaffold.dart';
import '../data/academy_data.dart';
import '../data/academy_path_data.dart';
import '../data/academy_user_store.dart';
import '../domain/academy_models.dart';
import '../domain/academy_path.dart';
import 'academy_account_prompt.dart';
import 'academy_labels.dart';
import 'academy_path_actions.dart';
import 'academy_path_widgets.dart';
import 'academy_review_screen.dart';
import 'academy_widgets.dart';

/// The Academy tab.
///
/// It stays on the gated «قيد المراجعة العلمية» page until the owner turns the
/// Academy on in the dashboard. Every lesson is a draft until named
/// reviewers approve it, so the switch alone never publishes anything: the
/// published feed only carries approved lessons.
///
/// Once on, it shows one level at a time as a path of tracks that open in
/// order (see `academy_path.dart`), with the lesson to take next on top.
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
    return KeyedSubtree(
      key: switchedOnKey,
      child: AcademyAccountPrompt(
        child: AcademyPage(
          title: AppSection.academy.title(l10n),
          builder: (context, ref, catalog) {
            final path = ref.watch(academyPathProvider).asData?.value;
            if (path == null) {
              return const Padding(
                padding: EdgeInsets.all(AppSpacing.xxl),
                child: Center(child: MadarLoader()),
              );
            }
            return AcademyLevelPathView(catalog: catalog, path: path);
          },
        ),
      ),
    );
  }
}

/// The level switcher, the next lesson and the track path of one level.
/// [fixedLevel] shows that level only, without the switcher.
class AcademyLevelPathView extends ConsumerStatefulWidget {
  const AcademyLevelPathView({
    required this.catalog,
    required this.path,
    super.key,
    this.fixedLevel,
  });

  final AcademyCatalog catalog;
  final AcademyPath path;
  final String? fixedLevel;

  @override
  ConsumerState<AcademyLevelPathView> createState() =>
      _AcademyLevelPathViewState();
}

class _AcademyLevelPathViewState extends ConsumerState<AcademyLevelPathView> {
  String? _picked;

  /// The most recently read unfinished lesson that is open, else the next
  /// lesson on the path.
  String? _resume(Map<String, AcademyLessonProgress> progress) {
    final path = widget.path;
    final started = [
      for (final p in progress.values)
        if (p.status == AcademyLessonStatus.started &&
            widget.catalog.lessons.containsKey(p.lessonId) &&
            path.lesson(p.lessonId).isOpen &&
            !path.lesson(p.lessonId).isCleared)
          p,
    ]..sort((a, b) => b.updatedAt.compareTo(a.updatedAt));
    return started.isEmpty ? path.currentLessonId : started.first.lessonId;
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final catalog = widget.catalog;
    final path = widget.path;
    final number = decimalFormat(l10n.localeName).format;
    if (path.levels.isEmpty) return Text(l10n.academyNoLessonsYet);
    final level =
        widget.fixedLevel ??
        (_picked != null && path.levels.contains(_picked)
            ? _picked!
            : path.currentLevel ?? path.levels.first);
    final tracks = path.tracks[level] ?? const <String>[];
    final cleared = tracks.where((t) => path.track(level, t).isCleared).length;
    final lessonIds = [for (final t in tracks) ...catalog.levels[level]![t]!];
    final lessonsCleared = lessonIds
        .where((id) => path.lesson(id).isCleared)
        .length;
    final progress =
        ref.watch(academyLessonProgressProvider).asData?.value ??
        const <String, AcademyLessonProgress>{};
    final resume = _resume(progress);
    final resumeLesson = resume == null ? null : catalog.lessons[resume];
    final hasCards = catalog.lessons.values.any((l) => l.cards.isNotEmpty);
    final levelIndex = path.levels.indexOf(level);
    final nextLevel = levelIndex + 1 < path.levels.length
        ? path.levels[levelIndex + 1]
        : null;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        _Hero(
          switcher: widget.fixedLevel != null
              ? null
              : _LevelSwitcher(
                  levels: path.levels,
                  selected: level,
                  status: path.level,
                  onPick: (l) => path.level(l).isOpen
                      ? setState(() => _picked = l)
                      : showAcademyLevelLocked(context, path, l),
                ),
          progress: tracks.isEmpty ? 0 : cleared / tracks.length,
          percent:
              '${number(tracks.isEmpty ? 0 : (cleared * 100 / tracks.length).round())}%',
          headline: l10n.academyTracksCleared(
            number(cleared),
            number(tracks.length),
          ),
          caption: l10n.academyLessonsProgress(
            lessonsCleared,
            lessonIds.length,
          ),
        ),
        if (resumeLesson != null &&
            (widget.fixedLevel == null || resumeLesson.level == level)) ...[
          const SizedBox(height: AppSpacing.lg),
          _ResumeCard(
            key: AcademyScreen.continueKey,
            catalog: catalog,
            path: path,
            lesson: resumeLesson,
          ),
        ],
        if (widget.fixedLevel == null) ...[
          const SizedBox(height: AppSpacing.lg),
          IntrinsicHeight(
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                if (hasCards) ...[
                  Expanded(
                    child: AcademyShortcut(
                      icon: Icons.style_outlined,
                      title: l10n.academyReviewTile,
                      subtitle: l10n.academyReviewDue(
                        ref
                                .watch(academyDueCardsProvider)
                                .asData
                                ?.value
                                .length ??
                            0,
                      ),
                      route: AppRoutes.academyReview,
                    ),
                  ),
                  const SizedBox(width: AppSpacing.md),
                ],
                Expanded(
                  child: AcademyShortcut(
                    icon: Icons.emoji_events_outlined,
                    title: l10n.academyViewProgress,
                    subtitle: l10n.academyCertificatesHeading,
                    route: AppRoutes.academyProgress,
                  ),
                ),
              ],
            ),
          ),
        ],
        const SizedBox(height: AppSpacing.md),
        Row(
          children: [
            Expanded(
              child: AcademySectionHeading(
                l10n.academyLevelPathHeading(academyLevelTitle(l10n, level)),
              ),
            ),
            Text(
              l10n.academyInOrder,
              style: Theme.of(context).textTheme.bodySmall?.copyWith(
                color: Theme.of(context).colorScheme.onSurfaceVariant,
              ),
            ),
          ],
        ),
        if (tracks.isEmpty)
          Text(l10n.academyNoLessonsYet)
        else
          AcademyPathMap(
            stops: [
              for (final t in tracks)
                _stop(context, catalog, path, level, t, number),
            ],
          ),
        if (nextLevel != null && !path.level(nextLevel).isOpen) ...[
          const SizedBox(height: AppSpacing.lg),
          _LockedNote(
            title: academyLevelTitle(l10n, nextLevel),
            body: l10n.academyLevelLockedBody(
              academyLevelTitle(l10n, nextLevel),
              academyLevelTitle(l10n, level),
            ),
          ),
        ],
        ..._exams(context, catalog, path, level),
      ],
    );
  }

  AcademyPathStop _stop(
    BuildContext context,
    AcademyCatalog catalog,
    AcademyPath path,
    String level,
    String track,
    String Function(num) number,
  ) {
    final l10n = context.l10n;
    final status = path.track(level, track);
    final ids = catalog.levels[level]![track]!;
    final done = ids.where((id) => path.lesson(id).isCleared).length;
    final caption = switch (status) {
      AcademyStepStatus.done =>
        '${l10n.academyTrackStatusDone} · ${l10n.academyLessonCount(ids.length)}',
      AcademyStepStatus.passedByExam => l10n.academyTrackStatusByExam,
      AcademyStepStatus.current =>
        '${l10n.academyTrackStatusCurrent} · ${l10n.academyLessonsProgress(done, ids.length)}',
      AcademyStepStatus.open => l10n.academyLessonsProgress(done, ids.length),
      AcademyStepStatus.locked =>
        '${l10n.academyTrackStatusLocked} · ${l10n.academyLessonCount(ids.length)}',
    };
    return AcademyPathStop(
      key: ValueKey('academy-track-$level-$track'),
      title: academyTrackTitle(l10n, track),
      caption: caption,
      status: status,
      icon: academyTrackIcon(track),
      progress: ids.isEmpty ? null : done / ids.length,
      onTap: () => openAcademyTrack(context, catalog, path, level, track),
    );
  }

  /// Level finals of [level] and, on the home path, the Academy final.
  List<Widget> _exams(
    BuildContext context,
    AcademyCatalog catalog,
    AcademyPath path,
    String level,
  ) {
    final l10n = context.l10n;
    // On the level page: the exams of its open tracks, then the finals.
    final trackExams = widget.fixedLevel == null
        ? const <String>[]
        : [
            for (final t in path.tracks[level] ?? const <String>[])
              if (academyAvailableTrackExam(catalog, path, level, t) != null)
                academyTrackExamId(level, t),
          ];
    final finals = [
      if (catalog.exams.containsKey('$level-FINAL')) '$level-FINAL',
      if (widget.fixedLevel == null &&
          catalog.exams.containsKey('ACADEMY-FINAL'))
        'ACADEMY-FINAL',
    ];
    if (trackExams.isEmpty && finals.isEmpty) return const [];
    String passLine(String id) =>
        l10n.academyPassMarkLine(catalog.exams[id]!.passMark);
    return [
      AcademySectionHeading(l10n.academyExamsHeading),
      for (final id in trackExams)
        AcademyTile(
          icon: Icons.fast_forward_rounded,
          title: l10n.academyTakeTrackExam(
            academyTrackTitle(l10n, id.split('-')[1]),
          ),
          subtitle: passLine(id),
          route: AppRoutes.academyExam(id),
        ),
      for (final id in finals)
        if (path.canTakeExam(id))
          AcademyTile(
            icon: Icons.quiz_outlined,
            title: academyExamTitle(l10n, id),
            subtitle: l10n.academyPassMarkLine(catalog.exams[id]!.passMark),
            route: AppRoutes.academyExam(id),
          )
        else
          _LockedNote(
            title: academyExamTitle(l10n, id),
            body: id == 'ACADEMY-FINAL'
                ? l10n.academyFinalLocked
                : l10n.academyExamLockedNote,
          ),
    ];
  }
}

class _Hero extends StatelessWidget {
  const _Hero({
    required this.progress,
    required this.percent,
    required this.headline,
    required this.caption,
    this.switcher,
  });

  final Widget? switcher;
  final double progress;
  final String percent;
  final String headline;
  final String caption;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final chrome = theme.extension<BrandChrome>();
    final ink = chrome?.heroInk ?? scheme.onPrimary;
    return ClipRRect(
      borderRadius: AppRadii.xlAll,
      child: DecoratedBox(
        decoration: BoxDecoration(
          gradient: LinearGradient(
            colors: [
              chrome?.heroStart ?? scheme.primary,
              chrome?.heroEnd ?? scheme.primaryContainer,
            ],
            begin: AlignmentDirectional.topStart,
            end: AlignmentDirectional.bottomEnd,
          ),
        ),
        child: Padding(
          padding: const EdgeInsets.all(AppSpacing.lg),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              ?switcher,
              if (switcher != null) const SizedBox(height: AppSpacing.lg),
              Row(
                children: [
                  AcademyProgressRing(
                    progress: progress,
                    label: percent,
                    color: ink,
                    size: 76,
                  ),
                  const SizedBox(width: AppSpacing.lg),
                  Expanded(
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Text(
                          headline,
                          style: theme.textTheme.titleLarge?.copyWith(
                            color: ink,
                            fontWeight: FontWeight.w800,
                          ),
                        ),
                        const SizedBox(height: AppSpacing.xxs),
                        Text(
                          caption,
                          style: theme.textTheme.bodyMedium?.copyWith(
                            color: ink.withValues(alpha: .8),
                          ),
                        ),
                      ],
                    ),
                  ),
                ],
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _LevelSwitcher extends StatelessWidget {
  const _LevelSwitcher({
    required this.levels,
    required this.selected,
    required this.status,
    required this.onPick,
  });

  final List<String> levels;
  final String selected;
  final AcademyStepStatus Function(String) status;
  final void Function(String) onPick;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final chrome = theme.extension<BrandChrome>();
    final ink = chrome?.heroInk ?? theme.colorScheme.onPrimary;
    final dark = chrome?.heroEnd ?? theme.colorScheme.primary;
    final l10n = context.l10n;
    return Container(
      padding: const EdgeInsets.all(AppSpacing.xs),
      decoration: BoxDecoration(
        color: ink.withValues(alpha: .1),
        borderRadius: BorderRadius.circular(99),
      ),
      child: Row(
        children: [
          for (final l in levels)
            Expanded(
              child: Semantics(
                selected: l == selected,
                button: true,
                child: InkWell(
                  borderRadius: BorderRadius.circular(99),
                  onTap: () => onPick(l),
                  child: AnimatedContainer(
                    duration: const Duration(milliseconds: 200),
                    constraints: const BoxConstraints(minHeight: 40),
                    alignment: Alignment.center,
                    padding: const EdgeInsets.symmetric(
                      horizontal: AppSpacing.xs,
                    ),
                    decoration: BoxDecoration(
                      color: l == selected ? ink : Colors.transparent,
                      borderRadius: BorderRadius.circular(99),
                    ),
                    child: Row(
                      mainAxisSize: MainAxisSize.min,
                      children: [
                        if (!status(l).isOpen) ...[
                          Icon(
                            Icons.lock_outline,
                            size: 14,
                            color: ink.withValues(alpha: .65),
                          ),
                          const SizedBox(width: AppSpacing.xxs),
                        ],
                        Flexible(
                          child: Text(
                            academyLevelShortTitle(l10n, l),
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                            style: theme.textTheme.labelLarge?.copyWith(
                              fontWeight: FontWeight.w700,
                              color: l == selected
                                  ? dark
                                  : ink.withValues(alpha: .75),
                            ),
                          ),
                        ),
                      ],
                    ),
                  ),
                ),
              ),
            ),
        ],
      ),
    );
  }
}

class _ResumeCard extends StatelessWidget {
  const _ResumeCard({
    required this.catalog,
    required this.path,
    required this.lesson,
    super.key,
  });

  final AcademyCatalog catalog;
  final AcademyPath path;
  final AcademyLesson lesson;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final number = decimalFormat(l10n.localeName).format;
    final ids = catalog.levels[lesson.level]?[lesson.track] ?? const <String>[];
    final exam = path.track(lesson.level, lesson.track).isCleared
        ? null
        : academyAvailableTrackExam(catalog, path, lesson.level, lesson.track);
    final trackName = academyTrackTitle(l10n, lesson.track);
    return Card(
      margin: EdgeInsets.zero,
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.lg),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Row(
              children: [
                Container(
                  padding: const EdgeInsets.symmetric(
                    horizontal: AppSpacing.md,
                    vertical: AppSpacing.xs,
                  ),
                  decoration: BoxDecoration(
                    color: scheme.secondaryContainer,
                    borderRadius: BorderRadius.circular(99),
                  ),
                  child: Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Icon(
                        academyTrackIcon(lesson.track),
                        size: 16,
                        color: scheme.onSecondaryContainer,
                      ),
                      const SizedBox(width: AppSpacing.xs),
                      Text(
                        trackName,
                        style: theme.textTheme.labelMedium?.copyWith(
                          color: scheme.onSecondaryContainer,
                          fontWeight: FontWeight.w700,
                        ),
                      ),
                    ],
                  ),
                ),
                const SizedBox(width: AppSpacing.sm),
                Expanded(
                  child: Text(
                    l10n.academyLessonOf(
                      number(ids.indexOf(lesson.id) + 1),
                      number(ids.length),
                    ),
                    style: theme.textTheme.bodySmall?.copyWith(
                      color: scheme.onSurfaceVariant,
                    ),
                  ),
                ),
              ],
            ),
            const SizedBox(height: AppSpacing.md),
            Text(
              lesson.title?.forLanguage(l10n.localeName) ?? lesson.id,
              style: theme.textTheme.titleMedium?.copyWith(
                fontWeight: FontWeight.w700,
              ),
            ),
            const SizedBox(height: AppSpacing.md),
            FilledButton.icon(
              onPressed: () => context.push(AppRoutes.academyLesson(lesson.id)),
              icon: const Icon(Icons.play_arrow_rounded),
              label: Text(l10n.academyContinueLesson),
            ),
            if (exam != null) ...[
              const SizedBox(height: AppSpacing.xs),
              TextButton.icon(
                onPressed: () => context.push(AppRoutes.academyExam(exam)),
                icon: const Icon(Icons.fast_forward_rounded, size: 18),
                label: Text(
                  l10n.academySkipByExamLink(trackName),
                  textAlign: TextAlign.center,
                ),
              ),
            ],
          ],
        ),
      ),
    );
  }
}

class _LockedNote extends StatelessWidget {
  const _LockedNote({required this.title, required this.body});
  final String title;
  final String body;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    return Container(
      margin: const EdgeInsets.only(bottom: AppSpacing.md),
      padding: const EdgeInsets.all(AppSpacing.lg),
      decoration: BoxDecoration(
        color: scheme.surfaceContainerHighest.withValues(alpha: .45),
        borderRadius: AppRadii.xlAll,
        border: Border.all(color: scheme.outlineVariant),
      ),
      child: Row(
        children: [
          const AcademyStatusNode(status: AcademyStepStatus.locked, size: 44),
          const SizedBox(width: AppSpacing.md),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  title,
                  style: theme.textTheme.titleSmall?.copyWith(
                    fontWeight: FontWeight.w700,
                  ),
                ),
                const SizedBox(height: AppSpacing.xxs),
                Text(
                  body,
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: scheme.onSurfaceVariant,
                    height: 1.6,
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
