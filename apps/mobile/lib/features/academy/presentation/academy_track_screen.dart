import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/generated/app_localizations.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/routing/app_routes.dart';
import '../data/academy_data.dart';
import '../data/academy_user_store.dart';
import '../domain/academy_lesson_state.dart';
import '../domain/academy_models.dart';
import 'academy_labels.dart';
import 'academy_widgets.dart';

/// The published lessons of one track, in order.
class AcademyTrackScreen extends ConsumerWidget {
  const AcademyTrackScreen({
    required this.level,
    required this.track,
    super.key,
  });
  final String level;
  final String track;

  static String _subtitle(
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
    return updated ? '$id • ${l10n.academyLessonUpdated}' : id;
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    return AcademyPage(
      title: academyTrackTitle(l10n, track),
      builder: (context, ref, catalog) {
        final progress =
            ref.watch(academyLessonProgressProvider).asData?.value ?? const {};
        final ids = catalog.levels[level]?[track] ?? const [];
        if (ids.isEmpty) return Text(l10n.academyNoLessonsYet);
        return Column(
          children: [
            for (final id in ids)
              AcademyTile(
                title:
                    catalog.lessons[id]?.title?.forLanguage(l10n.localeName) ??
                    id,
                subtitle: _subtitle(l10n, catalog, progress, id),
                done: progress[id]?.status == AcademyLessonStatus.completed,
                route: AppRoutes.academyLesson(id),
              ),
          ],
        );
      },
    );
  }
}
