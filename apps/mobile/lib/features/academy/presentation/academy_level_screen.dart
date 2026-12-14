import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../related/presentation/related_content_section.dart';
import '../data/academy_path_data.dart';
import 'academy_labels.dart';
import 'academy_screen.dart';
import 'academy_widgets.dart';

/// One level's tracks as a path that opens in order, with its exams.
class AcademyLevelScreen extends ConsumerWidget {
  const AcademyLevelScreen({required this.level, super.key});
  final String level;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    return AcademyPage(
      title: academyLevelTitle(l10n, level),
      actions: [RelatedButton(type: 'academy_level', id: level)],
      builder: (context, ref, catalog) {
        final path = ref.watch(academyPathProvider).asData?.value;
        if (path == null) {
          return const Padding(
            padding: EdgeInsets.all(AppSpacing.xxl),
            child: Center(child: MadarLoader()),
          );
        }
        if (!path.levels.contains(level)) {
          return Text(l10n.academyNoLessonsYet);
        }
        return AcademyLevelPathView(
          catalog: catalog,
          path: path,
          fixedLevel: level,
        );
      },
    );
  }
}
