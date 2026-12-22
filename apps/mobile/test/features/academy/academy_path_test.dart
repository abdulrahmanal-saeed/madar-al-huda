import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/academy/domain/academy_made.dart';
import 'package:madar_al_huda/features/academy/domain/academy_models.dart';
import 'package:madar_al_huda/features/academy/domain/academy_path.dart';

// Synthetic ids only.
Map<String, Object?> _lesson(String id, {String? quiz}) => {
  'revision': 1,
  'lesson': {
    'id': id,
    'title': {'en': id},
    'blocks': const <Object?>[],
  },
  if (quiz != null)
    'quiz': {'id': quiz, 'passMark': 1, 'questions': const <Object?>[]},
};

AcademyCatalog _catalog() => AcademyCatalog.fromFeed({
  'catalog': {
    'levels': {
      // Out of curriculum order on purpose.
      'INT': {
        'AQD': ['INT-AQD-01'],
      },
      'FND': {
        'PUR': ['FND-PUR-01', 'FND-PUR-02'],
        'AQD': ['FND-AQD-01', 'FND-AQD-02', 'FND-AQD-03'],
        'SAL': ['FND-SAL-01'],
      },
    },
  },
  'lessons': {
    'FND': {
      'AQD': {
        'FND-AQD-01': _lesson('FND-AQD-01', quiz: 'FND-AQD-01-Q'),
        'FND-AQD-02': _lesson('FND-AQD-02'),
        'FND-AQD-03': _lesson('FND-AQD-03'),
      },
      'PUR': {
        'FND-PUR-01': _lesson('FND-PUR-01'),
        'FND-PUR-02': _lesson('FND-PUR-02'),
      },
      'SAL': {'FND-SAL-01': _lesson('FND-SAL-01')},
    },
    'INT': {
      'AQD': {'INT-AQD-01': _lesson('INT-AQD-01')},
    },
  },
});

void main() {
  final catalog = _catalog();

  group('the owner’s rules on the built-in path', () {
    test('lessons, subjects and levels open without an order', () {
      final lessons = computeAcademyPath(
        catalog: catalog,
        core: const AcademyCore(lessonsInOrder: false),
      );
      expect(lessons.lesson('FND-AQD-03'), AcademyStepStatus.open);
      expect(lessons.track('FND', 'PUR'), AcademyStepStatus.locked);
      final subjects = computeAcademyPath(
        catalog: catalog,
        core: const AcademyCore(tracksInOrder: false),
      );
      expect(subjects.track('FND', 'SAL'), AcademyStepStatus.open);
      expect(subjects.level('INT'), AcademyStepStatus.locked);
      final levels = computeAcademyPath(
        catalog: catalog,
        core: const AcademyCore(levelsInOrder: false),
      );
      expect(levels.level('INT'), isNot(AcademyStepStatus.locked));
    });

    test('hiding and ordering subjects and levels', () {
      final path = computeAcademyPath(
        catalog: catalog,
        core: const AcademyCore(
          hiddenTracks: {'PUR'},
          trackOrder: ['SAL', 'AQD', 'PUR'],
          hiddenLevels: {'INT'},
        ),
      );
      expect(path.levels, ['FND']);
      expect(path.tracks['FND'], ['SAL', 'AQD']);
      expect(path.currentLessonId, 'FND-SAL-01');
    });

    test('a stricter rule closes nothing the learner reached or finished', () {
      // Reached while the subjects were free; the owner then orders them.
      final path = computeAcademyPath(
        catalog: catalog,
        touched: {'FND-SAL-01'},
        completed: {'FND-PUR-01'},
        rememberedTracks: {'FND-AQD'},
        core: const AcademyCore(trackDone: 'lessons_and_exam'),
      );
      expect(path.track('FND', 'AQD'), AcademyStepStatus.done);
      expect(path.track('FND', 'SAL'), isNot(AcademyStepStatus.locked));
      expect(path.lesson('FND-SAL-01'), isNot(AcademyStepStatus.locked));
      expect(path.lesson('FND-PUR-01'), AcademyStepStatus.done);
    });

    test('a finished subject stays finished behind one that is not', () {
      final path = computeAcademyPath(
        catalog: catalog,
        rememberedTracks: {'FND-SAL'},
      );
      expect(path.track('FND', 'PUR'), AcademyStepStatus.locked);
      expect(path.track('FND', 'SAL'), AcademyStepStatus.done);
      expect(path.lesson('FND-SAL-01'), isNot(AcademyStepStatus.locked));
    });
  });

  test('a new learner can open only the first lesson of the first track', () {
    final path = computeAcademyPath(catalog: catalog);
    expect(path.levels, ['FND', 'INT']);
    expect(path.tracks['FND'], ['AQD', 'PUR', 'SAL']);
    expect(path.lesson('FND-AQD-01'), AcademyStepStatus.current);
    expect(path.lesson('FND-AQD-02'), AcademyStepStatus.locked);
    expect(path.track('FND', 'AQD'), AcademyStepStatus.current);
    expect(path.track('FND', 'PUR'), AcademyStepStatus.locked);
    expect(path.level('INT'), AcademyStepStatus.locked);
    expect(path.currentLessonId, 'FND-AQD-01');
    expect(path.blockerOf('FND-AQD-03'), 'FND-AQD-02');
    expect(path.trackBlockerOf('FND', 'PUR'), 'AQD');
  });

  test('completing a lesson opens the next one', () {
    final path = computeAcademyPath(
      catalog: catalog,
      completed: {'FND-AQD-01'},
    );
    expect(path.lesson('FND-AQD-01'), AcademyStepStatus.done);
    expect(path.lesson('FND-AQD-02'), AcademyStepStatus.current);
    expect(path.lesson('FND-AQD-03'), AcademyStepStatus.locked);
  });

  test('passing the short quiz clears the lesson without completing it', () {
    final path = computeAcademyPath(
      catalog: catalog,
      passedQuizzes: {'FND-AQD-01-Q'},
    );
    expect(path.lesson('FND-AQD-01'), AcademyStepStatus.done);
    expect(path.lesson('FND-AQD-02'), AcademyStepStatus.current);
  });

  test('clearing every lesson of a track opens the next track', () {
    final path = computeAcademyPath(
      catalog: catalog,
      completed: {'FND-AQD-01', 'FND-AQD-02', 'FND-AQD-03'},
    );
    expect(path.track('FND', 'AQD'), AcademyStepStatus.done);
    expect(path.track('FND', 'PUR'), AcademyStepStatus.current);
    expect(path.lesson('FND-PUR-01'), AcademyStepStatus.current);
    expect(path.track('FND', 'SAL'), AcademyStepStatus.locked);
    expect(path.cleared, {'FND-AQD'});
  });

  test('passing the track exam skips it and opens all of its lessons', () {
    final path = computeAcademyPath(
      catalog: catalog,
      passedExams: {'FND-AQD-EXAM'},
    );
    expect(path.track('FND', 'AQD'), AcademyStepStatus.passedByExam);
    expect(path.lesson('FND-AQD-03'), AcademyStepStatus.open);
    expect(path.track('FND', 'PUR'), AcademyStepStatus.current);
    expect(path.currentLessonId, 'FND-PUR-01');
  });

  test('only an open track exam can be taken', () {
    final path = computeAcademyPath(catalog: catalog);
    expect(path.canTakeExam('FND-AQD-EXAM'), isTrue);
    expect(path.canTakeExam('FND-PUR-EXAM'), isFalse);
    expect(path.canTakeExam('INT-AQD-EXAM'), isFalse);
    expect(path.canTakeExam('INT-FINAL'), isFalse);
    expect(path.canTakeExam('FND-FINAL'), isTrue);
    expect(path.canTakeExam('ACADEMY-FINAL'), isFalse);
    // Not on the path: no published lessons for that track.
    expect(path.canTakeExam('FND-ZAK-EXAM'), isTrue);
  });

  test('clearing every track of a level opens the next level', () {
    final path = computeAcademyPath(
      catalog: catalog,
      passedExams: {'FND-AQD-EXAM', 'FND-PUR-EXAM', 'FND-SAL-EXAM'},
    );
    expect(path.level('FND'), AcademyStepStatus.done);
    expect(path.level('INT'), AcademyStepStatus.current);
    expect(path.lesson('INT-AQD-01'), AcademyStepStatus.current);
    expect(path.canTakeExam('ACADEMY-FINAL'), isTrue);
    expect(path.currentLevel, 'INT');
  });

  test('a track passed by exam still says so once remembered', () {
    final path = computeAcademyPath(
      catalog: catalog,
      passedExams: {'FND-AQD-EXAM'},
      rememberedTracks: {'FND-AQD'},
    );
    expect(path.track('FND', 'AQD'), AcademyStepStatus.passedByExam);
  });

  test('a remembered track stays cleared when a lesson is added', () {
    final path = computeAcademyPath(
      catalog: catalog,
      completed: {'FND-AQD-01', 'FND-AQD-02'},
      rememberedTracks: {'FND-AQD'},
    );
    expect(path.track('FND', 'AQD'), AcademyStepStatus.done);
    expect(path.lesson('FND-AQD-03'), AcademyStepStatus.open);
    expect(path.track('FND', 'PUR'), AcademyStepStatus.current);
  });

  test('progress made before the locks existed stays reachable', () {
    final path = computeAcademyPath(
      catalog: catalog,
      touched: {'FND-SAL-01', 'FND-AQD-03'},
    );
    expect(path.lesson('FND-AQD-03'), AcademyStepStatus.open);
    expect(path.track('FND', 'SAL'), AcademyStepStatus.open);
    expect(path.lesson('FND-SAL-01'), AcademyStepStatus.current);
    expect(path.track('FND', 'PUR'), AcademyStepStatus.locked);
  });

  test('where progress cannot be kept, nothing is locked', () {
    final path = computeAcademyPath(catalog: catalog, openAll: true);
    expect(path.currentLevel, 'FND');
    expect(path.lesson('FND-AQD-01'), AcademyStepStatus.current);
    expect(path.lesson('FND-AQD-03'), AcademyStepStatus.open);
    expect(path.track('FND', 'SAL').isOpen, isTrue);
    expect(path.lesson('INT-AQD-01').isOpen, isTrue);
    expect(path.canTakeExam('INT-AQD-EXAM'), isTrue);
  });
}
