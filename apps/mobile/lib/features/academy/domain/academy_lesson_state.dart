import 'academy_models.dart';

/// Minimal view of what the learner last read, so this stays pure.
typedef AcademyReadMark = ({int revision, bool completed});

/// Whether a lesson was changed (a newer published revision) after the
/// learner last read it. Completion is kept either way.
bool academyLessonUpdated(AcademyReadMark? read, AcademyLesson lesson) =>
    read != null && read.revision < lesson.revision;
