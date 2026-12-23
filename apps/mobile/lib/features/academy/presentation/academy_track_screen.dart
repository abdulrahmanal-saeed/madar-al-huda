import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/generated/app_localizations.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_look.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../data/academy_data.dart';
import '../data/academy_made_data.dart';
import '../data/academy_path_data.dart';
import '../data/academy_user_store.dart';
import '../domain/academy_lesson_state.dart';
import '../domain/academy_models.dart';
import '../domain/academy_path.dart';
import 'academy_labels.dart';
import 'academy_path_actions.dart';
import 'academy_path_widgets.dart';
import 'academy_widgets.dart';

/// The published lessons of one track, in order. Each opens once the one
/// before it is cleared; the track exam skips the whole track.
class AcademyTrackScreen extends ConsumerWidget {
  const AcademyTrackScreen({
    required this.level,
    required this.track,
    super.key,
  });
  final String level;
  final String track;

  static String? _subtitle(
    AppLocalizations l10n,
    AcademyCatalog catalog,
    Map<String, AcademyLessonProgress> progress,
    String id,
  ) {
    final lesson = catalog.lessons[id];
    final mark = progress[id];
    final updated =
        lesson != null &&
        academyLessonUpdated((
          revision: mark?.revision ?? lesson.revision,
          completed: mark?.status == AcademyLessonStatus.completed,
        ), lesson) &&
        mark != null;
    // Lesson ids are for the editors, not the learner.
    return updated ? l10n.academyLessonUpdated : null;
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    return AcademyPage(
      title: academyTrackTitle(l10n, track),
      builder: (context, ref, catalog) {
        final progress =
            ref.watch(academyLessonProgressProvider).asData?.value ?? const {};
        final path = ref.watch(academyPathProvider).asData?.value;
        final ids = catalog.levels[level]?[track] ?? const [];
        if (ids.isEmpty) return Text(l10n.academyNoLessonsYet);
        if (path == null) {
          return const Padding(
            padding: EdgeInsets.all(AppSpacing.xxl),
            child: Center(child: MadarLoader()),
          );
        }
        final number = decimalFormat(l10n.localeName).format;
        final status = path.track(level, track);
        final cleared = ids.where((id) => path.lesson(id).isCleared).length;
        final locked = ids.where((id) => !path.lesson(id).isOpen).length;
        final tracks = path.tracks[level] ?? const <String>[];
        final position = tracks.indexOf(track);
        final next = position >= 0 && position + 1 < tracks.length
            ? tracks[position + 1]
            : null;
        final exam = status.isCleared
            ? null
            : academyAvailableTrackExam(catalog, path, level, track);
        return Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            AcademyTrackHeader(
              icon: academyTrackIcon(track),
              position: l10n.academyTrackPosition(
                academyLevelTitle(l10n, level),
                number(position + 1),
                number(tracks.length),
              ),
              status: academyStatusLabel(context, status),
              facts: [
                l10n.digits(l10n.academyLessonCount(ids.length)),
                l10n.digits(l10n.academyLessonsProgress(cleared, ids.length)),
                if (locked > 0)
                  '${number(locked)} ${l10n.academyTrackStatusLocked}',
              ],
              progress: cleared / ids.length,
            ),
            if (!status.isOpen) ...[
              const SizedBox(height: AppSpacing.md),
              OutlinedButton.icon(
                onPressed: () => showAcademyTrackLocked(
                  context,
                  catalog,
                  path,
                  level,
                  track,
                ),
                icon: const Icon(Icons.lock_outline),
                label: Text(
                  l10n.academyTrackLockedTitle(academyTrackTitle(l10n, track)),
                ),
              ),
            ],
            if (ref
                    .watch(academyCoreProvider)
                    .trackNotes[track]
                    ?.forLanguage(l10n.localeName)
                case final note?) ...[
              const SizedBox(height: AppSpacing.md),
              Text(note),
            ],
            if (exam != null) ...[
              const SizedBox(height: AppSpacing.md),
              AcademySkipExamCard(
                title: l10n.academySkipTrackTitle,
                body: next == null
                    ? l10n.academySkipTrackBodyLast(
                        academyTrackTitle(l10n, track),
                      )
                    : l10n.academySkipTrackBody(
                        academyTrackTitle(l10n, track),
                        academyTrackTitle(l10n, next),
                      ),
                examId: exam,
              ),
            ],
            const SizedBox(height: AppSpacing.md),
            for (final (i, id) in ids.indexed)
              AcademyLessonRow(
                number: number(i + 1),
                title:
                    catalog.lessons[id]?.title?.forLanguage(l10n.localeName) ??
                    id,
                caption: _subtitle(l10n, catalog, progress, id),
                status: path.lesson(id),
                hint:
                    path.lesson(id) == AcademyStepStatus.current &&
                        i + 1 < ids.length
                    ? l10n.academyNextLockedHint
                    : null,
                last: i == ids.length - 1,
                onTap: () => openAcademyLesson(context, catalog, path, id),
              ),
            if (next != null && !path.track(level, next).isOpen) ...[
              const SizedBox(height: AppSpacing.md),
              Material(
                color: Colors.transparent,
                child: InkWell(
                  borderRadius: context.corners(AppRadii.xl),
                  onTap: () => showAcademyTrackLocked(
                    context,
                    catalog,
                    path,
                    level,
                    next,
                  ),
                  child: Ink(
                    padding: const EdgeInsets.all(AppSpacing.md),
                    decoration: BoxDecoration(
                      borderRadius: context.corners(AppRadii.xl),
                      border: Border.all(
                        color: Theme.of(context).colorScheme.outlineVariant,
                      ),
                    ),
                    child: Row(
                      children: [
                        AcademyStatusNode(
                          status: AcademyStepStatus.locked,
                          icon: academyTrackIcon(next),
                          size: 44,
                        ),
                        const SizedBox(width: AppSpacing.md),
                        Expanded(
                          child: Text(
                            l10n.academyTrackLockedTitle(
                              academyTrackTitle(l10n, next),
                            ),
                            style: Theme.of(context).textTheme.titleSmall,
                          ),
                        ),
                        const Icon(Icons.chevron_right),
                      ],
                    ),
                  ),
                ),
              ),
            ],
          ],
        );
      },
    );
  }
}

class AcademyTrackHeader extends StatelessWidget {
  const AcademyTrackHeader({
    super.key,
    required this.icon,
    required this.position,
    required this.status,
    required this.facts,
    required this.progress,
  });

  final IconData icon;
  final String position;
  final String status;
  final List<String> facts;
  final double progress;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    return Container(
      padding: const EdgeInsets.all(AppSpacing.lg),
      decoration: BoxDecoration(
        color: scheme.primaryContainer,
        borderRadius: context.corners(AppRadii.xl),
      ),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              Container(
                width: 56,
                height: 56,
                decoration: BoxDecoration(
                  color: scheme.surface,
                  borderRadius: context.corners(AppRadii.lg),
                ),
                child: Icon(icon, color: scheme.primary, size: 28),
              ),
              const SizedBox(width: AppSpacing.md),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      position,
                      style: theme.textTheme.bodySmall?.copyWith(
                        color: scheme.onPrimaryContainer.withValues(alpha: .8),
                      ),
                    ),
                    const SizedBox(height: AppSpacing.xxs),
                    Text(
                      status,
                      style: theme.textTheme.titleSmall?.copyWith(
                        color: scheme.onPrimaryContainer,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                  ],
                ),
              ),
            ],
          ),
          const SizedBox(height: AppSpacing.md),
          Text(
            facts.join(context.labelSeparator),
            style: theme.textTheme.bodySmall?.copyWith(
              color: scheme.onPrimaryContainer,
            ),
          ),
          const SizedBox(height: AppSpacing.sm),
          ClipRRect(
            borderRadius: BorderRadius.circular(99),
            child: LinearProgressIndicator(
              value: progress.clamp(0.0, 1.0),
              minHeight: 8,
              backgroundColor: scheme.surface.withValues(alpha: .6),
            ),
          ),
        ],
      ),
    );
  }
}

/// A lesson on the track's timeline: its status marker, title and caption.
/// The current lesson is drawn as a card.
class AcademyLessonRow extends StatelessWidget {
  const AcademyLessonRow({
    super.key,
    required this.number,
    required this.title,
    required this.caption,
    required this.status,
    required this.onTap,
    required this.last,
    this.hint,
  });

  final String number;
  final String title;
  final String? caption;
  final AcademyStepStatus status;
  final VoidCallback onTap;
  final bool last;
  final String? hint;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final current = status == AcademyStepStatus.current;
    final locked = status == AcademyStepStatus.locked;
    final text = Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(
          title,
          style:
              (current
                      ? theme.textTheme.titleMedium
                      : theme.textTheme.titleSmall)
                  ?.copyWith(
                    fontWeight: current ? FontWeight.w700 : FontWeight.w600,
                    color: locked ? scheme.onSurfaceVariant : scheme.onSurface,
                  ),
        ),
        if (caption != null) ...[
          const SizedBox(height: AppSpacing.xxs),
          Text(
            caption!,
            style: theme.textTheme.bodySmall?.copyWith(
              color: scheme.onSurfaceVariant,
            ),
          ),
        ],
        if (hint != null) ...[
          const SizedBox(height: AppSpacing.sm),
          Text(
            hint!,
            style: theme.textTheme.bodySmall?.copyWith(color: scheme.primary),
          ),
        ],
      ],
    );
    return IntrinsicHeight(
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          SizedBox(
            width: 44,
            child: Stack(
              alignment: Alignment.topCenter,
              children: [
                if (!last)
                  Positioned(
                    top: 22,
                    bottom: 0,
                    child: Container(width: 2, color: scheme.outlineVariant),
                  ),
                Padding(
                  padding: const EdgeInsets.only(top: AppSpacing.md),
                  child: Semantics(
                    label: academyStatusLabel(context, status),
                    child: AcademyStatusNode(
                      status: status,
                      label: number,
                      size: 40,
                    ),
                  ),
                ),
              ],
            ),
          ),
          const SizedBox(width: AppSpacing.md),
          Expanded(
            child: Padding(
              padding: const EdgeInsets.only(bottom: AppSpacing.sm),
              child: current
                  ? Card(
                      margin: EdgeInsets.zero,
                      shape: RoundedRectangleBorder(
                        borderRadius: context.corners(AppRadii.xl),
                        side: BorderSide(
                          color: scheme.primary.withValues(alpha: .4),
                          width: 1.5,
                        ),
                      ),
                      clipBehavior: Clip.antiAlias,
                      child: InkWell(
                        onTap: onTap,
                        child: Padding(
                          padding: const EdgeInsets.all(AppSpacing.lg),
                          child: text,
                        ),
                      ),
                    )
                  : InkWell(
                      onTap: onTap,
                      borderRadius: context.corners(AppRadii.lg),
                      child: Padding(
                        padding: const EdgeInsets.symmetric(
                          vertical: AppSpacing.md,
                          horizontal: AppSpacing.xs,
                        ),
                        child: text,
                      ),
                    ),
            ),
          ),
        ],
      ),
    );
  }
}
