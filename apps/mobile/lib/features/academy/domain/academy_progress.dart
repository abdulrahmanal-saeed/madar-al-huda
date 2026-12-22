/// Progress statistics, achievements and certificate eligibility, computed
/// from what the learner has done on this device. Pure functions.
library;

import 'academy_models.dart';

/// The facts of one assessment attempt that these rules need.
final class AcademyResult {
  const AcademyResult({required this.score, required this.total, this.passed});
  final int score;
  final int total;

  /// Whether the attempt met the pass mark that applied when it was taken.
  final bool? passed;
}

final class AcademyStats {
  const AcademyStats({
    required this.completedLessons,
    required this.publishedLessons,
    required this.completedByLevel,
    required this.publishedByLevel,
    required this.completedTracks,
    required this.completedLevels,
    required this.quizzesPassed,
    required this.examsPassed,
    required this.skills,
  });

  final int completedLessons;
  final int publishedLessons;
  final Map<String, int> completedByLevel;
  final Map<String, int> publishedByLevel;

  /// Tracks (`FND-AQD`) in which every published lesson is completed.
  final Set<String> completedTracks;
  final Set<String> completedLevels;
  final int quizzesPassed;
  final int examsPassed;

  /// Best-attempt totals per skill across every lesson quiz.
  final Map<String, ({int correct, int total})> skills;
}

/// [completed]: ids of completed lessons. [bestQuizzes] and [bestExams]: the
/// best attempt per quiz / exam id. [skillTotals]: correct/total per skill.
AcademyStats computeAcademyStats({
  required AcademyCatalog catalog,
  required Set<String> completed,
  required Map<String, AcademyResult> bestQuizzes,
  required Map<String, AcademyResult> bestExams,
  Map<String, ({int correct, int total})> skillTotals = const {},
}) {
  final completedByLevel = <String, int>{};
  final publishedByLevel = <String, int>{};
  final tracks = <String>{};
  final levels = <String>{};
  var published = 0;
  var done = 0;
  catalog.levels.forEach((level, trackMap) {
    var levelAll = 0;
    var levelDone = 0;
    trackMap.forEach((track, ids) {
      final mine = ids.where(completed.contains).length;
      levelAll += ids.length;
      levelDone += mine;
      if (ids.isNotEmpty && mine == ids.length) tracks.add('$level-$track');
    });
    publishedByLevel[level] = levelAll;
    completedByLevel[level] = levelDone;
    published += levelAll;
    done += levelDone;
    if (levelAll > 0 && levelDone == levelAll) levels.add(level);
  });
  return AcademyStats(
    completedLessons: done,
    publishedLessons: published,
    completedByLevel: completedByLevel,
    publishedByLevel: publishedByLevel,
    completedTracks: tracks,
    completedLevels: levels,
    quizzesPassed: bestQuizzes.values.where((r) => r.passed == true).length,
    examsPassed: bestExams.values.where((r) => r.passed == true).length,
    skills: skillTotals,
  );
}

/// Achievement ids earned by [stats]. Ids are stable; names are interface
/// copy. Nothing here is scored against other people.
Set<String> earnedAchievements(AcademyStats stats) => {
  if (stats.completedLessons >= 1) 'first-lesson',
  if (stats.completedLessons >= 10) 'ten-lessons',
  if (stats.completedLessons >= 50) 'fifty-lessons',
  if (stats.quizzesPassed >= 1) 'first-quiz-passed',
  if (stats.completedTracks.isNotEmpty) 'first-track-complete',
  if (stats.completedLevels.isNotEmpty) 'first-level-complete',
  if (stats.examsPassed >= 1) 'first-exam-passed',
};

const academyLevelFinalIds = ['FND-FINAL', 'INT-FINAL', 'ADV-FINAL'];
const academyFinalId = 'ACADEMY-FINAL';

/// [made]: a level or a subject the owner made in the dashboard.
enum AcademyCertificateKind { track, level, academy, made }

/// A certificate the learner may issue now.
final class AcademyCertificateOffer {
  const AcademyCertificateOffer({
    required this.kind,
    required this.scope,
    required this.examIds,
  });

  final AcademyCertificateKind kind;

  /// `FND-AQD`, `FND` or `ACADEMY`.
  final String scope;

  /// The passed exams that qualify it.
  final List<String> examIds;
}

bool _passed(Map<String, AcademyResult> exams, String id) =>
    exams[id]?.passed == true;

/// Certificates earned by passed exams, each judged against the pass mark of
/// the exam when it was taken (1/0 scoring, no rounding):
///
/// * a track certificate: that track's exam (`FND-AQD-EXAM`);
/// * a level certificate: that level's final;
/// * the comprehensive certificate: the three level finals **and** the
///   Academy final.
///
/// Lessons, quizzes, activities, reflections and research projects are never
/// required, and an unfinished one never blocks a certificate.
List<AcademyCertificateOffer> certificateOffers(
  Map<String, AcademyResult> bestExams,
) {
  final offers = <AcademyCertificateOffer>[];
  for (final id in bestExams.keys.toList()..sort()) {
    final track = RegExp(r'^(FND|INT|ADV)-([A-Z]{3})-EXAM$').firstMatch(id);
    if (track != null && _passed(bestExams, id)) {
      offers.add(
        AcademyCertificateOffer(
          kind: AcademyCertificateKind.track,
          scope: '${track[1]}-${track[2]}',
          examIds: [id],
        ),
      );
    }
  }
  for (final id in academyLevelFinalIds) {
    if (_passed(bestExams, id)) {
      offers.add(
        AcademyCertificateOffer(
          kind: AcademyCertificateKind.level,
          scope: id.substring(0, 3),
          examIds: [id],
        ),
      );
    }
  }
  final all = [...academyLevelFinalIds, academyFinalId];
  if (all.every((id) => _passed(bestExams, id))) {
    offers.add(
      AcademyCertificateOffer(
        kind: AcademyCertificateKind.academy,
        scope: 'ACADEMY',
        examIds: all,
      ),
    );
  }
  return offers;
}
