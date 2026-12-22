/// The order in which the Academy opens to a learner. Pure functions over the
/// published catalog and what the learner has done on this device.
///
/// * Lessons open one after another: a lesson opens once the one before it
///   is cleared, by completing it or by passing its short quiz.
/// * Tracks open one after another inside a level, in curriculum order: a
///   track opens once the one before it is cleared, by clearing all its
///   lessons or by passing the track exam (`FND-AQD-EXAM`). Passing the exam
///   also opens every lesson of that track for reading.
/// * Only an open track's exam can be taken; a locked track's cannot.
/// * Levels open one after another once every track of the level before is
///   cleared.
/// * Nothing the learner has reached is ever taken away: a lesson or track
///   they already worked in stays open, and a track remembered as cleared
///   stays cleared when a lesson is added to it later (the new lesson simply
///   appears open).
///
/// The owner may choose other names, another order, hide a level or a subject,
/// or pick another rule for each step ([AcademyCore]). The defaults are the
/// rules above, and the last one holds whatever they choose.
library;

import 'academy_made.dart' show AcademyCore;
import 'academy_models.dart';

enum AcademyStepStatus {
  /// Cleared through its lessons (a track), or completed / quiz passed (a
  /// lesson).
  done,

  /// A track cleared by passing its exam.
  passedByExam,

  /// The next step to take.
  current,

  /// Open, not cleared, and not the next step (reached earlier, or opened by
  /// a passed track exam).
  open,
  locked,
}

extension AcademyStepStatusX on AcademyStepStatus {
  bool get isOpen => this != AcademyStepStatus.locked;
  bool get isCleared =>
      this == AcademyStepStatus.done || this == AcademyStepStatus.passedByExam;
}

String academyTrackKey(String level, String track) => '$level-$track';
String academyTrackExamId(String level, String track) => '$level-$track-EXAM';

List<String> _ordered(Iterable<String> keys, List<String> order) => [
  for (final k in order)
    if (keys.contains(k)) k,
  ...(keys.where((k) => !order.contains(k)).toList()..sort()),
];

final class AcademyPath {
  AcademyPath._({
    required this.levels,
    required this.tracks,
    required Map<String, AcademyStepStatus> levelStatus,
    required Map<String, AcademyStepStatus> trackStatus,
    required Map<String, AcademyStepStatus> lessonStatus,
    required this._lessonTrack,
    required this._ids,
    required this.currentLessonId,
    required this.currentLevel,
  }) : _level = levelStatus,
       _track = trackStatus,
       _lesson = lessonStatus;

  /// Levels with published lessons, in order.
  final List<String> levels;

  /// level → its tracks with published lessons, in order.
  final Map<String, List<String>> tracks;

  final Map<String, AcademyStepStatus> _level;
  final Map<String, AcademyStepStatus> _track;
  final Map<String, AcademyStepStatus> _lesson;
  final Map<String, String> _lessonTrack;

  /// The next lesson to take across the whole Academy, if any.
  final String? currentLessonId;

  AcademyStepStatus level(String level) =>
      _level[level] ?? AcademyStepStatus.locked;

  AcademyStepStatus track(String level, String track) =>
      _track[academyTrackKey(level, track)] ?? AcademyStepStatus.locked;

  AcademyStepStatus lesson(String lessonId) =>
      _lesson[lessonId] ?? AcademyStepStatus.locked;

  /// Levels (`FND`) and tracks (`FND-AQD`) cleared now, to be remembered.
  Set<String> get cleared => {
    for (final e in _level.entries)
      if (e.value.isCleared) e.key,
    for (final e in _track.entries)
      if (e.value.isCleared) e.key,
  };

  /// The open track of [level] to work on next, if any.
  String? currentTrack(String level) {
    for (final t in tracks[level] ?? const <String>[]) {
      if (track(level, t) == AcademyStepStatus.current) return t;
    }
    return null;
  }

  /// Start at the beginning without a progress store, otherwise at the
  /// highest level reached by the learner.
  final String? currentLevel;

  /// Whether the exam [examId] may be started now. A track exam follows its
  /// track; a level final follows its level; the Academy final needs every
  /// level open. Exams this path does not know are not restricted.
  bool canTakeExam(String examId) {
    final trackExam = RegExp(r'^([A-Z]{3})-([A-Z]{3})-EXAM$')
        .firstMatch(examId);
    if (trackExam != null) {
      final key = academyTrackKey(trackExam[1]!, trackExam[2]!);
      // A track without published lessons is not on the path.
      return !_track.containsKey(key) || _track[key]!.isOpen;
    }
    final levelFinal = RegExp(r'^([A-Z]{3})-FINAL$').firstMatch(examId);
    if (levelFinal != null) {
      final l = levelFinal[1]!;
      return !_level.containsKey(l) || _level[l]!.isOpen;
    }
    if (examId == 'ACADEMY-FINAL') {
      return levels.every((l) => level(l).isOpen);
    }
    return true;
  }

  /// For a locked lesson: the lesson that must be cleared first, or null
  /// when the whole track is still locked.
  String? blockerOf(String lessonId) {
    final key = _lessonTrack[lessonId];
    if (key == null || !(_track[key]?.isOpen ?? false)) return null;
    String? previous;
    final parts = key.split('-');
    for (final id in _idsOf(parts[0], parts[1])) {
      if (id == lessonId) return previous;
      if (!lesson(id).isCleared) previous = id;
    }
    return previous;
  }

  /// For a locked track: the track before it that must be cleared first.
  String? trackBlockerOf(String level, String track) {
    final list = tracks[level] ?? const <String>[];
    final i = list.indexOf(track);
    if (i > 0) return list[i - 1];
    return null;
  }

  final Map<String, List<String>> _ids;
  List<String> _idsOf(String level, String track) =>
      _ids[academyTrackKey(level, track)] ?? const [];
}

/// Computes the path. [completed]: completed lesson ids. [touched]: lessons
/// with any saved progress. [passedQuizzes]: lesson quiz ids whose best
/// attempt passed (or that have no pass mark and were taken).
/// [passedExams]: exam ids whose best attempt passed. [rememberedTracks]:
/// track and level keys cleared before, kept cleared. [core]: the owner's
/// order, visibility and rules. [openAll]: nothing is locked,
/// for where progress cannot be kept (the web build), so a learner is never
/// held at a step they cannot record.
AcademyPath computeAcademyPath({
  required AcademyCatalog catalog,
  Set<String> completed = const {},
  Set<String> touched = const {},
  Set<String> passedQuizzes = const {},
  Set<String> passedExams = const {},
  Set<String> rememberedTracks = const {},
  AcademyCore core = AcademyCore.standard,
  bool openAll = false,
}) {
  bool lessonCleared(String id) {
    if (completed.contains(id)) return true;
    final quizId = catalog.lessons[id]?.quiz?.id;
    return quizId != null && passedQuizzes.contains(quizId);
  }

  bool reached(String id) => touched.contains(id) || lessonCleared(id);

  bool visible(MapEntry<String, List<String>> track) =>
      track.value.isNotEmpty && !core.hiddenTracks.contains(track.key);

  final levels = _ordered(
    catalog.levels.entries
        .where((e) => !core.hiddenLevels.contains(e.key))
        .where((e) => e.value.entries.any(visible))
        .map((e) => e.key),
    core.levelOrder,
  );
  final tracks = <String, List<String>>{
    for (final level in levels)
      level: _ordered(
        catalog.levels[level]!.entries.where(visible).map((e) => e.key),
        core.trackOrder,
      ),
  };

  final levelStatus = <String, AcademyStepStatus>{};
  final trackStatus = <String, AcademyStepStatus>{};
  final lessonStatus = <String, AcademyStepStatus>{};
  final lessonTrack = <String, String>{};
  final idsByTrack = <String, List<String>>{};
  String? currentLesson;
  var previousLevelCleared = true;

  for (final level in levels) {
    final levelTracks = tracks[level]!;
    final levelReached = levelTracks.any(
      (t) => catalog.levels[level]![t]!.any(reached),
    );
    final levelOpen =
        openAll || !core.levelsInOrder || previousLevelCleared || levelReached;
    var previousTrackCleared = true;
    var currentAssigned = false;
    var allTracksCleared = true;

    for (final track in levelTracks) {
      final key = academyTrackKey(level, track);
      final ids = catalog.levels[level]![track]!;
      idsByTrack[key] = ids;
      for (final id in ids) {
        lessonTrack[id] = key;
      }
      final allCleared = ids.every(lessonCleared);
      final examId = academyTrackExamId(level, track);
      final examPassed = passedExams.contains(examId);
      final byExam = core.trackDone == 'lessons_or_exam' && examPassed;
      // A track without a published exam cannot ask for it.
      final needsExam =
          core.trackDone == 'lessons_and_exam' &&
          !examPassed &&
          catalog.exams.containsKey(examId);
      final remembered = rememberedTracks.contains(key);
      final trackReached = ids.any(reached);
      final open =
          levelOpen &&
          (openAll ||
              !core.tracksInOrder ||
              previousTrackCleared ||
              trackReached);

      final AcademyStepStatus status;
      if (!open && !remembered) {
        status = AcademyStepStatus.locked;
      } else if (allCleared && !needsExam) {
        status = AcademyStepStatus.done;
      } else if (byExam) {
        status = AcademyStepStatus.passedByExam;
      } else if (remembered) {
        status = AcademyStepStatus.done;
      } else if (!currentAssigned) {
        status = AcademyStepStatus.current;
        currentAssigned = true;
      } else {
        status = AcademyStepStatus.open;
      }
      trackStatus[key] = status;
      final cleared = status.isCleared;
      previousTrackCleared = cleared;
      if (!cleared) allTracksCleared = false;

      // Lessons.
      var previousLessonCleared = true;
      var currentLessonInTrack = false;
      for (final id in ids) {
        final AcademyStepStatus ls;
        if (status == AcademyStepStatus.locked) {
          ls = AcademyStepStatus.locked;
        } else if (lessonCleared(id)) {
          ls = AcademyStepStatus.done;
        } else if (openAll ||
            cleared ||
            !core.lessonsInOrder ||
            previousLessonCleared ||
            reached(id)) {
          if (!cleared && !currentLessonInTrack) {
            ls = AcademyStepStatus.current;
            currentLessonInTrack = true;
          } else {
            ls = AcademyStepStatus.open;
          }
        } else {
          ls = AcademyStepStatus.locked;
        }
        lessonStatus[id] = ls;
        previousLessonCleared = ls == AcademyStepStatus.done;
      }
      if (status == AcademyStepStatus.current && currentLesson == null) {
        // None when only the track exam is left.
        currentLesson =
            ids
                .where((id) => lessonStatus[id] == AcademyStepStatus.current)
                .firstOrNull ??
            ids.where((id) => !lessonCleared(id)).firstOrNull;
      }
    }

    final finalId = '$level-FINAL';
    final levelCleared =
        rememberedTracks.contains(level) ||
        (levelOpen &&
            allTracksCleared &&
            (core.levelDone != 'tracks_and_final' ||
                passedExams.contains(finalId) ||
                !catalog.exams.containsKey(finalId)));
    levelStatus[level] = !levelOpen && !levelCleared
        ? AcademyStepStatus.locked
        : levelCleared
        ? AcademyStepStatus.done
        : AcademyStepStatus.current;
    previousLevelCleared = levelCleared;
  }

  // Hiding a level or a subject takes it off the path, not away from a
  // learner who had started it.
  for (final id in catalog.lessons.keys) {
    if (!lessonStatus.containsKey(id) && reached(id)) {
      lessonStatus[id] = lessonCleared(id)
          ? AcademyStepStatus.done
          : AcademyStepStatus.open;
    }
  }

  return AcademyPath._(
    levels: levels,
    tracks: tracks,
    levelStatus: levelStatus,
    trackStatus: trackStatus,
    lessonStatus: lessonStatus,
    lessonTrack: lessonTrack,
    ids: idsByTrack,
    currentLessonId: currentLesson,
    currentLevel: openAll
        ? levels.firstOrNull
        : levels.where((level) => levelStatus[level]!.isOpen).lastOrNull,
  );
}
