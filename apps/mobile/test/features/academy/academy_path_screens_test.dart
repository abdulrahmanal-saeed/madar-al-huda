import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/academy/data/academy_user_store.dart';
import 'package:madar_al_huda/features/academy/domain/academy_models.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_exam_screen.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_lesson_screen.dart';
import 'package:material_ui/material_ui.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../helpers/pump_app.dart';

// Synthetic content only.
Map<String, Object?> _lesson(String id, String title) => {
  'revision': 1,
  'lesson': {
    'id': id,
    'title': {'en': title},
    'blocks': [
      {
        'type': 'paragraph',
        'language': 'en',
        'text': {'en': 'Body of $id'},
      },
    ],
  },
};

final _catalog = AcademyCatalog.fromFeed({
  'catalog': {
    'levels': {
      'FND': {
        'AQD': ['FND-AQD-01', 'FND-AQD-02'],
        'PUR': ['FND-PUR-01'],
      },
    },
  },
  'exams': {
    'FND-AQD-EXAM': {'questionCount': 2, 'passMark': 2},
    'FND-PUR-EXAM': {'questionCount': 2, 'passMark': 2},
  },
  'lessons': {
    'FND': {
      'AQD': {
        'FND-AQD-01': _lesson('FND-AQD-01', 'Lesson A1'),
        'FND-AQD-02': _lesson('FND-AQD-02', 'Lesson A2'),
      },
      'PUR': {'FND-PUR-01': _lesson('FND-PUR-01', 'Lesson P1')},
    },
  },
});

void main() {
  late Directory folder;
  late AcademyUserStore store;

  setUp(() async {
    folder = await Directory.systemTemp.createTemp('academy-path-ui');
    sqfliteFfiInit();
    store = await AcademyUserStore.open(
      databaseFactoryFfiNoIsolate,
      '${folder.path}/a.db',
    );
  });
  tearDown(() async {
    await store.close();
    await folder.delete(recursive: true);
  });

  Future<void> open(WidgetTester tester, String location) async {
    await pumpMadarApp(
      tester,
      initialLocation: location,
      managedLibrary: {
        'app': {
          'features': {'academy': true},
        },
      },
      academyCatalog: _catalog,
      academyStore: store,
    );
    await tester.pumpAndSettle();
  }

  Future<void> passExam(WidgetTester tester, String examId) => tester.runAsync(
    () => store.recordAttempt(
      AcademyAttempt(
        kind: 'exam',
        assessmentId: examId,
        assessmentRevision: 1,
        score: 2,
        total: 2,
        passMark: 2,
        passed: true,
        answers: const {},
        takenAt: DateTime.utc(2026),
      ),
    ),
  );

  testWidgets('a locked track explains both ways to open it', (tester) async {
    await open(tester, '/academy');
    expect(find.text('You are here · 0 of 2 lessons'), findsOneWidget);
    final purification = find.byKey(const ValueKey('academy-track-FND-PUR'));
    await tester.ensureVisible(purification);
    await tester.tap(purification);
    await tester.pumpAndSettle();
    expect(find.text('Purification is locked'), findsOneWidget);
    expect(find.text('Complete the Creed lessons'), findsOneWidget);
    expect(find.text('Or pass the Creed exam'), findsOneWidget);
    expect(find.text('Take the Creed exam'), findsOneWidget);
  });

  testWidgets('the second lesson stays locked until the first is cleared', (
    tester,
  ) async {
    await open(tester, '/academy/lesson/FND-AQD-02');
    expect(find.text('Lesson 2 is locked'), findsOneWidget);
    expect(find.text('Body of FND-AQD-02'), findsNothing);
    await tester.tap(find.text('Go to lesson 1'));
    await tester.pumpAndSettle();
    expect(find.text('Body of FND-AQD-01'), findsOneWidget);
    expect(
      find.text(
        'Complete this lesson or pass its short quiz to open the next one.',
      ),
      findsOneWidget,
    );
  });

  testWidgets('completing a lesson opens the next and offers it', (
    tester,
  ) async {
    await open(tester, '/academy/lesson/FND-AQD-01');
    await tester.ensureVisible(find.byKey(AcademyLessonScreen.completeKey));
    await tester.tap(find.byKey(AcademyLessonScreen.completeKey));
    await tester.pumpAndSettle();
    expect(find.text('Lesson A2'), findsOneWidget);
    await tester.tap(find.text('Go to lesson 2'));
    await tester.pumpAndSettle();
    expect(find.text('Body of FND-AQD-02'), findsOneWidget);
  });

  testWidgets('only the open track exam can be started', (tester) async {
    await open(tester, '/academy/exam/FND-PUR-EXAM');
    expect(find.byKey(AcademyExamScreen.lockedKey), findsOneWidget);
    expect(find.byKey(AcademyExamScreen.startKey), findsNothing);
  });

  testWidgets('the open track exam explains pass and fail', (tester) async {
    await open(tester, '/academy/exam/FND-AQD-EXAM');
    expect(find.byKey(AcademyExamScreen.startKey), findsOneWidget);
    expect(find.text('If you pass'), findsOneWidget);
    expect(find.text('If you do not pass'), findsOneWidget);
  });

  testWidgets('passing a track exam opens the next track and its lessons', (
    tester,
  ) async {
    await passExam(tester, 'FND-AQD-EXAM');
    await open(tester, '/academy');
    expect(find.text('Passed by exam'), findsOneWidget);
    expect(find.text('You are here · 0 of 1 lessons'), findsOneWidget);
    await open(tester, '/academy/lesson/FND-AQD-02');
    expect(find.text('Body of FND-AQD-02'), findsOneWidget);
    await open(tester, '/academy/exam/FND-PUR-EXAM');
    expect(find.byKey(AcademyExamScreen.startKey), findsOneWidget);
  });
}
