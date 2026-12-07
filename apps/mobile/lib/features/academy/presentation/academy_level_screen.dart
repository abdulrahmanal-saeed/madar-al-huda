import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/routing/app_routes.dart';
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
        if (shown.isEmpty) return Text(l10n.academyNoLessonsYet);
        return Column(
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
          ],
        );
      },
    );
  }
}
