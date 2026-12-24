/// Opening a lesson, track or level on the learner's path: it opens when it is
/// open, otherwise a sheet says what opens it and offers the way there.
library;

import 'dart:async';

import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../domain/academy_models.dart';
import '../domain/academy_path.dart';
import 'academy_labels.dart';
import 'academy_path_widgets.dart';

/// The track exam of [level]/[track], when it is published and may be taken.
String? academyAvailableTrackExam(
  AcademyCatalog catalog,
  AcademyPath path,
  String level,
  String track,
) {
  final id = academyTrackExamId(level, track);
  return catalog.exams.containsKey(id) && path.canTakeExam(id) ? id : null;
}

void openAcademyLesson(
  BuildContext context,
  AcademyCatalog catalog,
  AcademyPath path,
  String lessonId, {
  bool replace = false,
}) {
  if (path.lesson(lessonId).isOpen) {
    final route = AppRoutes.academyLesson(lessonId);
    if (replace) {
      context.pushReplacement(route);
    } else {
      unawaited(context.push(route));
    }
    return;
  }
  showAcademyLessonLocked(context, catalog, path, lessonId);
}

void showAcademyLessonLocked(
  BuildContext context,
  AcademyCatalog catalog,
  AcademyPath path,
  String lessonId,
) {
  final lesson = catalog.lessons[lessonId];
  if (lesson == null) return;
  if (!path.track(lesson.level, lesson.track).isOpen) {
    showAcademyTrackLocked(context, catalog, path, lesson.level, lesson.track);
    return;
  }
  final l10n = context.l10n;
  final number = decimalFormat(l10n.localeName).format;
  final ids = catalog.levels[lesson.level]?[lesson.track] ?? const <String>[];
  final blocker = path.blockerOf(lessonId);
  final blockerLesson = blocker == null ? null : catalog.lessons[blocker];
  final exam = academyAvailableTrackExam(
    catalog,
    path,
    lesson.level,
    lesson.track,
  );
  unawaited(
    showAcademyLockSheet(
      context,
      header: const AcademyLockHeader(),
      title: l10n.academyLessonLockedTitle(number(ids.indexOf(lessonId) + 1)),
      body: l10n.academyLessonLockedBody,
      ways: [
        if (blockerLesson != null)
          AcademyWayCard(
            icon: Icons.play_arrow_rounded,
            title:
                blockerLesson.title?.forLanguage(l10n.localeName) ??
                blockerLesson.id,
            subtitle: l10n.academyNeededNow,
          ),
      ],
      primaryLabel: blocker == null
          ? null
          : l10n.academyGoToLesson(number(ids.indexOf(blocker) + 1)),
      primaryRoute: blocker == null ? null : AppRoutes.academyLesson(blocker),
      secondaryLabel: exam == null ? null : l10n.academyOrTakeTrackExam,
      secondaryRoute: exam == null ? null : AppRoutes.academyExam(exam),
    ),
  );
}

void openAcademyTrack(
  BuildContext context,
  AcademyCatalog catalog,
  AcademyPath path,
  String level,
  String track,
) {
  if (path.track(level, track).isOpen) {
    unawaited(context.push(AppRoutes.academyTrack(level, track)));
    return;
  }
  showAcademyTrackLocked(context, catalog, path, level, track);
}

void showAcademyTrackLocked(
  BuildContext context,
  AcademyCatalog catalog,
  AcademyPath path,
  String level,
  String track,
) {
  final l10n = context.l10n;
  if (!path.level(level).isOpen) {
    showAcademyLevelLocked(context, path, level);
    return;
  }
  final previous = path.trackBlockerOf(level, track);
  if (previous == null) return;
  final name = academyTrackTitle(l10n, track);
  final previousName = academyTrackTitle(l10n, previous);
  // What to work on now: the open, uncleared track of this level.
  final now = path.currentTrack(level) ?? previous;
  final nowName = academyTrackTitle(l10n, now);
  final ids = catalog.levels[level]?[now] ?? const <String>[];
  final cleared = ids.where((id) => path.lesson(id).isCleared).length;
  final exam = academyAvailableTrackExam(catalog, path, level, now);
  final resume = ids.firstWhere(
    (id) => path.lesson(id) == AcademyStepStatus.current,
    orElse: () => ids.firstWhere(
      (id) => path.lesson(id).isOpen && !path.lesson(id).isCleared,
      orElse: () => ids.isEmpty ? '' : ids.first,
    ),
  );
  unawaited(
    showAcademyLockSheet(
      context,
      header: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          AcademyStatusNode(
            status: AcademyStepStatus.current,
            icon: academyTrackIcon(previous),
            size: 52,
          ),
          const SizedBox(width: 12),
          Icon(
            Icons.arrow_forward,
            color: Theme.of(context).colorScheme.onSurfaceVariant,
          ),
          const SizedBox(width: 12),
          AcademyStatusNode(
            status: AcademyStepStatus.locked,
            icon: academyTrackIcon(track),
            size: 52,
          ),
        ],
      ),
      title: l10n.academyTrackLockedTitle(name),
      body: l10n.academyTrackLockedBody(name, previousName),
      ways: [
        AcademyWayCard(
          icon: Icons.format_list_numbered_rounded,
          title: l10n.academyWayFinishLessons(nowName),
          subtitle: l10n.digits(
            l10n.academyLessonsProgress(cleared, ids.length),
          ),
          progress: ids.isEmpty ? 0 : cleared / ids.length,
        ),
        if (exam != null)
          AcademyWayCard(
            icon: Icons.fast_forward_rounded,
            title: l10n.academyWayPassExam(nowName),
            subtitle: l10n.digits(
              l10n.academyPassMarkLine(catalog.exams[exam]!.passMark),
            ),
            secondary: true,
          ),
      ],
      primaryLabel: resume.isEmpty
          ? null
          : cleared == 0
          ? l10n.academyStartTrack(nowName)
          : l10n.academyContinueTrack(nowName),
      primaryRoute: resume.isEmpty ? null : AppRoutes.academyLesson(resume),
      secondaryLabel: exam == null ? null : l10n.academyTakeTrackExam(nowName),
      secondaryRoute: exam == null ? null : AppRoutes.academyExam(exam),
    ),
  );
}

void showAcademyLevelLocked(
  BuildContext context,
  AcademyPath path,
  String level,
) {
  final l10n = context.l10n;
  final i = path.levels.indexOf(level);
  final previous = i > 0 ? path.levels[i - 1] : null;
  showAcademyNote(
    context,
    academyLevelTitle(l10n, level),
    previous == null
        ? l10n.academyTrackStatusLocked
        : l10n.academyLevelLockedBody(
            academyLevelTitle(l10n, level),
            academyLevelTitle(l10n, previous),
          ),
  );
}
