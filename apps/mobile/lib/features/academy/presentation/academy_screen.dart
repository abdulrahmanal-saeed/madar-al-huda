import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/screen_blocks.dart';
import '../../../core/config/m3_layout.dart';
import '../../../core/content/app_settings.dart';
import '../../../core/content/feature_preview.dart';
import '../../../core/content/managed_library.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/routing/app_sections.dart';
import '../../../core/theme/app_look.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/section_detail_scaffold.dart';
import '../../../core/widgets/settings_button.dart';
import '../data/academy_data.dart';
import '../data/academy_made_data.dart';
import '../data/academy_path_data.dart';
import '../data/academy_user_store.dart';
import '../domain/academy_models.dart';
import '../domain/academy_path.dart';
import 'academy_account_prompt.dart';
import 'academy_certificates.dart';
import 'academy_labels.dart';
import 'academy_made_screen.dart';
import 'academy_offline_card.dart';
import 'academy_path_actions.dart';
import 'academy_path_widgets.dart';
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
      final settings = managedReleaseEnabled
          ? ref.watch(managedLibraryProvider)
          : null;
      if (settings != null && settings.asData?.value == null) {
        return Scaffold(
          appBar: AppBar(
            title: Text(AppSection.academy.title(context.l10n)),
            actions: const [SettingsButton()],
          ),
          body: settings.isLoading
              ? const Center(child: MadarLoader())
              : AcademyRetry(
                  onRetry: () => ref.invalidate(managedLibraryProvider),
                ),
        );
      }
      return const SectionDetailScaffold(section: AppSection.academy);
    }
    final l10n = context.l10n;
    return KeyedSubtree(
      key: switchedOnKey,
      child: AcademyPage(
        title: AppSection.academy.title(l10n),
        showWhenEmpty: true,
        background: M3Screen.academy,
        actions: [
          IconButton(
            tooltip: l10n.academyOfflineTitle,
            icon: const Icon(Icons.download_for_offline_outlined),
            onPressed: () => showModalBottomSheet<void>(
              context: context,
              isScrollControlled: true,
              useSafeArea: true,
              showDragHandle: true,
              builder: (_) => const SafeArea(
                child: SingleChildScrollView(
                  padding: EdgeInsets.all(AppSpacing.md),
                  child: AcademyOfflineCard(),
                ),
              ),
            ),
          ),
          const SettingsButton(),
        ],
        builder: (context, ref, catalog) {
          final path = catalog.isEmpty
              ? null
              : ref.watch(academyPathProvider).asData?.value;
          return Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              const ScreenBlocks(M3Screen.academy, BlockSide.before),
              // The next lesson comes first; the account and the
              // certificates follow it.
              if (catalog.isEmpty || path == null) ...[
                const AcademyAccountPrompt(),
                const AcademyCertificates(),
              ],
              if (catalog.isEmpty &&
                  (ref.watch(academyMadeProvider).asData?.value.isEmpty ??
                      true))
                Text(l10n.academyNothingPublished)
              else if (catalog.isEmpty)
                const SizedBox.shrink()
              else if (path == null)
                const Padding(
                  padding: EdgeInsets.all(AppSpacing.xxl),
                  child: Center(child: MadarLoader()),
                )
              else
                AcademyLevelPathView(
                  catalog: catalog,
                  path: path,
                  afterResume: const [
                    AcademyAccountPrompt(),
                    AcademyCertificates(),
                  ],
                ),
              if (catalog.isEmpty || path != null)
                AcademyMadeSection(
                  levels: true,
                  shown: path?.levels ?? const [],
                ),
              const ScreenBlocks(M3Screen.academy, BlockSide.after),
            ],
          );
        },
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
    this.afterResume = const [],
  });

  final AcademyCatalog catalog;
  final AcademyPath path;
  final String? fixedLevel;

  /// Shown between the next lesson and the path.
  final List<Widget> afterResume;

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
    final core = ref.watch(academyCoreProvider);
    final levelIndex = path.levels.indexOf(level);
    final nextLevel = levelIndex + 1 < path.levels.length
        ? path.levels[levelIndex + 1]
        : null;

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (widget.fixedLevel == null) ...[
          _LevelSwitcher(
            levels: path.levels,
            selected: level,
            status: path.level,
            onPick: (l) => path.level(l).isOpen
                ? setState(() => _picked = l)
                : showAcademyLevelLocked(context, path, l),
          ),
          const SizedBox(height: AppSpacing.md),
        ],
        _Hero(
          progress: tracks.isEmpty ? 0 : cleared / tracks.length,
          percent:
              '${number(tracks.isEmpty ? 0 : (cleared * 100 / tracks.length).round())}%',
          headline: l10n.academyTracksCleared(
            number(cleared),
            number(tracks.length),
          ),
          caption: l10n.digits(
            l10n.academyLessonsProgress(lessonsCleared, lessonIds.length),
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
            started:
                lessonsCleared > 0 ||
                progress[resumeLesson.id]?.status ==
                    AcademyLessonStatus.started,
          ),
        ],
        const SizedBox(height: AppSpacing.md),
        ...widget.afterResume,
        Row(
          children: [
            Expanded(
              child: AcademySectionHeading(
                l10n.academyLevelPathHeading(academyLevelTitle(l10n, level)),
              ),
            ),
            if (core.tracksInOrder)
              Text(
                l10n.academyInOrder,
                style: Theme.of(context).textTheme.bodySmall?.copyWith(
                  color: Theme.of(context).colorScheme.onSurfaceVariant,
                ),
              ),
          ],
        ),
        if (core.levelNotes[level]?.forLanguage(l10n.localeName)
            case final note?)
          Padding(
            padding: const EdgeInsets.only(bottom: AppSpacing.md),
            child: Text(note),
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
        AcademyMadeSection(level: level),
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
        '${l10n.academyTrackStatusDone}${context.labelSeparator}${l10n.digits(l10n.academyLessonCount(ids.length))}',
      AcademyStepStatus.passedByExam => l10n.academyTrackStatusByExam,
      AcademyStepStatus.current =>
        '${l10n.academyTrackStatusCurrent}${context.labelSeparator}${l10n.digits(l10n.academyLessonsProgress(done, ids.length))}',
      AcademyStepStatus.open => l10n.digits(
        l10n.academyLessonsProgress(done, ids.length),
      ),
      AcademyStepStatus.locked =>
        '${l10n.academyTrackStatusLocked}${context.labelSeparator}${l10n.digits(l10n.academyLessonCount(ids.length))}',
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
        l10n.digits(l10n.academyPassMarkLine(catalog.exams[id]!.passMark));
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
            subtitle: l10n.digits(
              l10n.academyPassMarkLine(catalog.exams[id]!.passMark),
            ),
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
  });

  final double progress;
  final String percent;
  final String headline;
  final String caption;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    const ink = Colors.white;
    return MadarHero(
      child: Row(
        children: [
          AcademyProgressRing(
            progress: progress,
            label: percent,
            color: ink,
            size: 72,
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
                    fontSize: 20,
                    fontWeight: FontWeight.w700,
                  ),
                ),
                const SizedBox(height: AppSpacing.xxs),
                Text(
                  caption,
                  style: theme.textTheme.bodyMedium?.copyWith(
                    color: ink.withValues(alpha: .86),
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
    final scheme = theme.colorScheme;
    final l10n = context.l10n;
    return Container(
      padding: const EdgeInsets.all(4),
      decoration: BoxDecoration(
        color: scheme.surfaceContainer,
        borderRadius: context.corners(12),
      ),
      child: Row(
        children: [
          for (final l in levels)
            Expanded(
              child: Padding(
                padding: const EdgeInsets.symmetric(horizontal: 2),
                child: Semantics(
                  selected: l == selected,
                  button: true,
                  child: InkWell(
                    borderRadius: BorderRadius.circular(9),
                    onTap: () => onPick(l),
                    child: AnimatedContainer(
                      duration: const Duration(milliseconds: 200),
                      constraints: const BoxConstraints(minHeight: 36),
                      alignment: Alignment.center,
                      padding: const EdgeInsets.symmetric(
                        horizontal: AppSpacing.xs,
                      ),
                      decoration: BoxDecoration(
                        color: l == selected
                            ? scheme.primaryContainer
                            : Colors.transparent,
                        borderRadius: BorderRadius.circular(9),
                        boxShadow: l == selected
                            ? const [
                                BoxShadow(
                                  color: Color(0x1F000000),
                                  blurRadius: 3,
                                  offset: Offset(0, 1),
                                ),
                              ]
                            : null,
                      ),
                      child: Row(
                        mainAxisSize: MainAxisSize.min,
                        children: [
                          if (!status(l).isOpen) ...[
                            Icon(
                              Icons.lock_outline,
                              size: 14,
                              color: scheme.onSurfaceVariant,
                            ),
                            const SizedBox(width: AppSpacing.xxs),
                          ],
                          Flexible(
                            child: Text(
                              academyLevelShortTitle(l10n, l),
                              maxLines: 1,
                              overflow: TextOverflow.ellipsis,
                              style: theme.textTheme.labelLarge?.copyWith(
                                fontSize: 13,
                                fontWeight: l == selected
                                    ? FontWeight.w600
                                    : FontWeight.w500,
                                color: l == selected
                                    ? scheme.onPrimaryContainer
                                    : scheme.onSurfaceVariant,
                              ),
                            ),
                          ),
                        ],
                      ),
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
    required this.started,
    super.key,
  });

  final AcademyCatalog catalog;
  final AcademyPath path;
  final AcademyLesson lesson;

  /// Whether there is anything behind the learner to go on from.
  final bool started;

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
    final academy = MadarCategory.academy.colors(theme.brightness);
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
                    color: academy.background,
                    borderRadius: BorderRadius.circular(99),
                  ),
                  child: Row(
                    mainAxisSize: MainAxisSize.min,
                    children: [
                      Icon(
                        academyTrackIcon(lesson.track),
                        size: 16,
                        color: academy.foreground,
                      ),
                      const SizedBox(width: AppSpacing.xs),
                      Text(
                        trackName,
                        style: theme.textTheme.labelMedium?.copyWith(
                          color: academy.foreground,
                          fontWeight: FontWeight.w600,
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
              label: Text(
                started ? l10n.academyContinueLesson : l10n.academyStartLesson,
              ),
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
        borderRadius: context.corners(AppRadii.xl),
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
