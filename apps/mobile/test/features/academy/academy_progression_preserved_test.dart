import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/academy/domain/academy_models.dart';
import 'package:madar_al_huda/features/academy/domain/academy_path.dart';
import 'package:madar_al_huda/features/academy/domain/academy_progress.dart';

// M4-02 / REQ-048 and REQ-046. Synthetic ids only.
//
// A change to a pass mark or to the lesson list must never take back what a
// learner already earned. These tests pin the rules the server-side change
// preview states as facts.
Map<String, Object?> _lesson(String id, {int? passMark}) => {
  'revision': 1,
  'lesson': {
    'id': id,
    'title': const {'en': 'T'},
    'blocks': const <Object?>[],
  },
  if (passMark != null)
    'quiz': {
      'id': '$id-QUIZ',
      'passMark': passMark,
      'questions': const <Object?>[],
    },
};

AcademyCatalog _catalog({
  int? passMark,
  List<String> aqd = const ['FND-AQD-01', 'FND-AQD-02'],
}) => AcademyCatalog.fromFeed({
  'catalog': {
    'levels': {
      'FND': {
        'AQD': aqd,
        'PUR': ['FND-PUR-01'],
      },
    },
  },
  'lessons': {
    'FND': {
      'AQD': {
        for (final id in aqd)
          id: _lesson(id, passMark: id == 'FND-AQD-01' ? passMark : null),
      },
      'PUR': {'FND-PUR-01': _lesson('FND-PUR-01')},
    },
  },
});

void main() {
  test(
    'a quiz passed under the old pass mark stays passed after it is raised',
    () {
      // The stored attempt carries the verdict it had when taken (3 of 4 passed a mark of 3).
      const stored = AcademyResult(score: 3, total: 4, passed: true);
      final before = computeAcademyPath(
        catalog: _catalog(passMark: 3),
        passedQuizzes: {if (stored.passed == true) 'FND-AQD-01-QUIZ'},
        completed: {'FND-AQD-01'},
      );
      final after = computeAcademyPath(
        catalog: _catalog(passMark: 4),
        passedQuizzes: {if (stored.passed == true) 'FND-AQD-01-QUIZ'},
        completed: {'FND-AQD-01'},
      );
      expect(after.lesson('FND-AQD-01'), before.lesson('FND-AQD-01'));
      expect(after.lesson('FND-AQD-02'), before.lesson('FND-AQD-02'));
    },
  );

  test('an exam passed before a stricter mark keeps its certificate', () {
    const old = AcademyResult(score: 7, total: 8, passed: true);
    final offers = certificateOffers({'FND-AQD-EXAM': old});
    expect(offers.map((o) => o.scope), ['FND-AQD']);
    // A retake that would fail under the new mark does not replace the passing best attempt.
    const retake = AcademyResult(score: 6, total: 8, passed: false);
    final best = old.score >= retake.score ? old : retake;
    expect(certificateOffers({'FND-AQD-EXAM': best}).map((o) => o.scope), [
      'FND-AQD',
    ]);
  });

  test('a learner who finished the track before a lesson was added keeps it cleared', () {
    final done = {'FND-AQD-01', 'FND-AQD-02'};
    final grown = _catalog(aqd: ['FND-AQD-01', 'FND-AQD-02', 'FND-AQD-03']);
    final path = computeAcademyPath(
      catalog: grown,
      completed: done,
      touched: done,
      rememberedTracks: {academyTrackKey('FND', 'AQD')},
    );
    expect(path.track('FND', 'AQD').isCleared, isTrue);
    expect(path.track('FND', 'PUR').isOpen, isTrue);
  });
}
