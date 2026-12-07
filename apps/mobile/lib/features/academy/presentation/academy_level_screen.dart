import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_tokens.dart';
import '../data/academy_data.dart';
import '../data/academy_user_store.dart';
import 'academy_labels.dart';
import 'academy_widgets.dart';

/// The tracks of one level that have published lessons.
class AcademyLevelScreen extends ConsumerWidget {
  const AcademyLevelScreen({required this.level, super.key});
  final String level;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    return AcademyPage(
      title: academyLevelTitle(l10n, level),
      builder: (context, ref, catalog) {
        final progress =
            ref.watch(academyLessonProgressProvider).asData?.value ?? const {};
        final tracks = catalog.levels[level] ?? const {};
        final shown = [
          for (final t in academyTrackOrder)
            if ((tracks[t] ?? const []).isNotEmpty) t,
        ];
        final exams = [
          for (final e in catalog.exams.values)
            if (e.id.startsWith('$level-')) e,
        ];
        if (shown.isEmpty && exams.isEmpty) {
          return Text(l10n.academyNoLessonsYet);
        }
        return Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            for (final track in shown)
              AcademyTile(
                title: academyTrackTitle(l10n, track),
                subtitle: l10n.academyLessonsProgress(
                  tracks[track]!
                      .where(
                        (id) =>
                            progress[id]?.status ==
                            AcademyLessonStatus.completed,
                      )
                      .length,
                  tracks[track]!.length,
                ),
                route: AppRoutes.academyTrack(level, track),
              ),
            if (exams.isNotEmpty)
              Padding(
                padding: const EdgeInsets.only(bottom: AppSpacing.sm),
                child: Text(
                  l10n.academyExamsHeading,
                  style: Theme.of(context).textTheme.titleMedium,
                ),
              ),
            for (final exam in exams)
              AcademyTile(
                title: exam.id,
                subtitle: l10n.academyPassMarkLine(exam.passMark),
                route: AppRoutes.academyExam(exam.id),
              ),
          ],
        );
      },
    );
  }
}
