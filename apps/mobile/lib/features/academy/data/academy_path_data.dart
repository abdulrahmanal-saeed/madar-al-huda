/// Feeds [computeAcademyPath] from the catalog and this device's records.
library;

import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../domain/academy_made.dart' show AcademyCore;
import '../domain/academy_models.dart';
import '../domain/academy_path.dart';
import 'academy_data.dart';
import 'academy_made_data.dart';
import 'academy_user_store.dart';

/// Tracks and levels remembered as cleared are kept as achievement rows with this
/// prefix, so they travel with the existing backup and restore. They are not
/// shown as achievements.
const academyClearedTrackPrefix = 'cleared:';

bool _quizCleared(AcademyAttempt a) =>
    a.passed ?? (a.passMark == null && a.total > 0);

/// Computes the path from [store] and remembers newly cleared tracks.
Future<AcademyPath> loadAcademyPath(
  AcademyUserStore? store,
  AcademyCatalog catalog, {
  AcademyCore core = AcademyCore.standard,
}) async {
  // Without a store nothing can be recorded, so nothing is locked.
  if (store == null) {
    return computeAcademyPath(catalog: catalog, core: core, openAll: true);
  }
  final progress = await store.allLessonProgress();
  final quizzes = await store.bestAttempts('lesson_quiz');
  final exams = await store.bestAttempts('exam');
  final remembered = {
    for (final id in (await store.achievements()).keys)
      if (id.startsWith(academyClearedTrackPrefix))
        id.substring(academyClearedTrackPrefix.length),
  };
  final path = computeAcademyPath(
    catalog: catalog,
    core: core,
    completed: {
      for (final p in progress.values)
        if (p.status == AcademyLessonStatus.completed) p.lessonId,
    },
    touched: progress.keys.toSet(),
    passedQuizzes: {
      for (final e in quizzes.entries)
        if (_quizCleared(e.value)) e.key,
    },
    passedExams: {
      for (final e in exams.entries)
        if (e.value.passed == true) e.key,
    },
    rememberedTracks: remembered,
  );
  for (final key in path.cleared.difference(remembered)) {
    await store.earn('$academyClearedTrackPrefix$key');
  }
  return path;
}

/// The learner's path. Recomputed after every recorded change.
final academyPathProvider = FutureProvider.autoDispose<AcademyPath>((
  ref,
) async {
  ref.watch(academyProgressVersionProvider);
  // Asked for together with the lessons, not after them.
  final core = ref.watch(academyMadeProvider.selectAsync((made) => made.core));
  final catalog = await ref.watch(academyCatalogProvider.future);
  final store = await ref.watch(academyUserStoreProvider.future);
  return loadAcademyPath(store, catalog, core: await core);
});
