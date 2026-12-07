import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/academy/data/academy_user_store.dart';
import 'package:madar_al_huda/features/academy/domain/academy_models.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_activity_panel.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_review_screen.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../helpers/pump_app.dart';
import 'academy_tab_test.dart' show navTab;

// Synthetic content only.
Map<String, Object?> _lesson(String id) => {
  'revision': 1,
  'lesson': {
    'id': id,
    'title': {'ar': 'درس', 'en': 'Lesson $id'},
    'blocks': [
      {
        'type': 'paragraph',
        'language': 'en',
        'text': {'en': 'Body of $id'},
      },
    ],
  },
  'cards': [
    for (final n in ['R01', 'R02'])
      {
        'id': '$id-$n',
        'revision': 1,
        'front': {'ar': 'سؤال $n', 'en': 'Front $n'},
        'back': {'ar': 'جواب $n', 'en': 'Back $n'},
      },
  ],
  'activities': [
    {
      'id': '$id-A01',
      'revision': 1,
      'type': 'matching',
      'instructions': {'ar': 'طابق', 'en': 'Match each one'},
      'items': [
        {
          'id': 'N1',
          'text': {'ar': 'أ', 'en': 'Alpha'},
        },
        {
          'id': 'N2',
          'text': {'ar': 'ب', 'en': 'Beta'},
        },
        {
          'id': 'D1',
          'text': {'ar': 'ج', 'en': 'Gamma'},
        },
        {
          'id': 'D2',
          'text': {'ar': 'د', 'en': 'Delta'},
        },
      ],
      'key': {
        'N1': ['D1'],
        'N2': ['D2'],
      },
      'feedback': {
        'N1': {
          'correct': {'ar': 'صح', 'en': 'Well done'},
          'incorrect': {'ar': 'خطأ', 'en': 'Look again'},
        },
      },
    },
    {
      'id': '$id-A02',
      'revision': 1,
      'type': 'reflection',
      'instructions': {'ar': 'تأمل', 'en': 'Reflect on this'},
      'items': [
        {
          'id': 'I01',
          'text': {'ar': 'سؤال', 'en': 'A private thought'},
        },
      ],
      'key': <String, Object?>{},
    },
    {
      'id': '$id-A03',
      'revision': 1,
      'type': 'ordering',
      'instructions': {'ar': 'رتب', 'en': 'Put in order'},
      'items': [
        {
          'id': 'S1',
          'text': {'ar': 'أول', 'en': 'First step'},
        },
        {
          'id': 'S2',
          'text': {'ar': 'ثان', 'en': 'Second step'},
        },
        {
          'id': 'S3',
          'text': {'ar': 'ثالث', 'en': 'Third step'},
        },
      ],
      'key': {
        'S1': ['P1'],
        'S2': ['P2'],
        'S3': ['P3'],
      },
    },
    {
      'id': '$id-A04',
      'revision': 1,
      'type': 'classification',
      'title': {'ar': 'صنّف', 'en': 'Sort the statements'},
      'instructions': {'ar': 'صنف', 'en': 'Drag each one to its group'},
      'items': [
        {
          'id': 'I1',
          'text': {'ar': 'عبارة ١', 'en': 'Statement one'},
        },
        {
          'id': 'I2',
          'text': {'ar': 'عبارة ٢', 'en': 'Statement two'},
        },
      ],
      'categories': [
        {
          'id': 'C1',
          'text': {'ar': 'فئة ١', 'en': 'Group one'},
        },
        {
          'id': 'C2',
          'text': {'ar': 'فئة ٢', 'en': 'Group two'},
        },
      ],
      'key': {
        'I1': ['C1'],
        'I2': ['C2'],
      },
      'strings': {
        'complete': {'ar': 'أحسنت', 'en': 'All sorted'},
      },
    },
  ],
};

final _catalog = AcademyCatalog.fromFeed({
  'catalog': {
    'levels': {
      'FND': {
        'AQD': ['FND-AQD-01'],
      },
    },
    'planned': {'FND': 80},
  },
  'lessons': {
    'FND': {
      'AQD': {'FND-AQD-01': _lesson('FND-AQD-01')},
    },
  },
});

void main() {
  late Directory folder;
  late AcademyUserStore store;

  setUp(() async {
    folder = await Directory.systemTemp.createTemp('academy-practice');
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

  // The schedule is real database work; let it finish, then redraw.
  Future<void> settle(WidgetTester tester) async {
    await tester.runAsync(
      () => Future<void>.delayed(const Duration(milliseconds: 300)),
    );
    await tester.pumpAndSettle();
  }

  Future<void> choose(WidgetTester tester, String item, String text) async {
    final key = AcademyActivityCard.pickKey('FND-AQD-01-A01', item);
    await tester.ensureVisible(find.byKey(key));
    await tester.tap(find.byKey(key));
    await tester.pumpAndSettle();
    await tester.tap(find.text(text).last);
    await tester.pumpAndSettle();
  }

  group('activities', () {
    testWidgets('a matching activity is checked and the result kept', (
      tester,
    ) async {
      await open(tester, '/academy/lesson/FND-AQD-01');
      expect(find.text('Practice'), findsOneWidget);
      expect(
        find.textContaining('never counts toward a certificate'),
        findsOne,
      );
      await choose(tester, 'N1', 'Gamma');
      await choose(tester, 'N2', 'Gamma');
      final check = find.byKey(AcademyActivityCard.checkKey('FND-AQD-01-A01'));
      await tester.ensureVisible(check);
      await tester.tap(check);
      await tester.pumpAndSettle();
      expect(find.text('1 of 2 correct'), findsOneWidget);
      expect(find.text('Well done'), findsOneWidget);
      final saved = await tester.runAsync(
        () => store.activityResults('FND-AQD-01'),
      );
      expect(saved!['FND-AQD-01-A01'], '1/2');
    });

    testWidgets('leaving an item unanswered is wrong, not complete', (
      tester,
    ) async {
      await open(tester, '/academy/lesson/FND-AQD-01');
      await choose(tester, 'N1', 'Gamma');
      final check = find.byKey(AcademyActivityCard.checkKey('FND-AQD-01-A01'));
      await tester.ensureVisible(check);
      await tester.tap(check);
      await tester.pumpAndSettle();
      expect(find.text('1 of 2 correct'), findsOneWidget);
    });

    testWidgets('a reflection is never graded, only marked done', (
      tester,
    ) async {
      await open(tester, '/academy/lesson/FND-AQD-01');
      final done = find.byKey(AcademyActivityCard.checkKey('FND-AQD-01-A02'));
      await tester.ensureVisible(done);
      expect(find.text('Mark as done'), findsOneWidget);
      await tester.tap(done);
      await tester.pumpAndSettle();
      expect(find.text('Done'), findsOneWidget);
      final saved = await tester.runAsync(
        () => store.activityResults('FND-AQD-01'),
      );
      expect(saved!['FND-AQD-01-A02'], 'done');
    });
  });

  group('activity interactions', () {
    testWidgets('items can be dragged onto their group', (tester) async {
      await open(tester, '/academy/lesson/FND-AQD-01');
      const a = 'FND-AQD-01-A04';
      expect(find.text('Sort the statements'), findsOneWidget);
      for (final (item, group) in [('I1', 'C1'), ('I2', 'C2')]) {
        final chip = find.byKey(AcademyActivityCard.dragKey(a, item));
        final target = find.byKey(AcademyActivityCard.dropKey(a, group));
        await tester.ensureVisible(chip);
        await tester.pumpAndSettle();
        final from = tester.getCenter(chip);
        final gesture = await tester.startGesture(from);
        await tester.pump(const Duration(milliseconds: 50));
        await gesture.moveTo(tester.getCenter(target));
        await tester.pump();
        await gesture.up();
        await tester.pumpAndSettle();
      }
      expect(find.byKey(AcademyActivityCard.dragKey(a, 'I1')), findsNothing);
      final check = find.byKey(AcademyActivityCard.checkKey(a));
      await tester.ensureVisible(check);
      await tester.tap(check);
      await tester.pumpAndSettle();
      expect(find.text('All sorted'), findsOneWidget);
      final saved = await tester.runAsync(
        () => store.activityResults('FND-AQD-01'),
      );
      expect(saved!['FND-AQD-01-A04'], '2/2');
    });

    testWidgets('an ordering is put right with the arrow buttons', (
      tester,
    ) async {
      await open(tester, '/academy/lesson/FND-AQD-01');
      const a = 'FND-AQD-01-A03';
      // Starts rotated (S2, S3, S1): never already solved.
      final check = find.byKey(AcademyActivityCard.checkKey(a));
      await tester.ensureVisible(check);
      await tester.tap(check);
      await tester.pumpAndSettle();
      expect(find.text('0 of 3 correct'), findsOneWidget);
      for (var i = 0; i < 2; i++) {
        final up = find.byKey(AcademyActivityCard.upKey(a, 'S1'));
        await tester.ensureVisible(up);
        await tester.tap(up);
        await tester.pumpAndSettle();
      }
      await tester.ensureVisible(check);
      await tester.tap(check);
      await tester.pumpAndSettle();
      expect(find.text('3 of 3 correct'), findsOneWidget);
    });

    testWidgets('a reflection says it stays private and keeps no text', (
      tester,
    ) async {
      await open(tester, '/academy/lesson/FND-AQD-01');
      const a = 'FND-AQD-01-A02';
      final field = find.byKey(AcademyActivityCard.textKey(a));
      await tester.ensureVisible(field);
      expect(find.textContaining('not saved or sent'), findsOneWidget);
      await tester.enterText(field, 'my own private words');
      final done = find.byKey(AcademyActivityCard.checkKey(a));
      await tester.ensureVisible(done);
      await tester.tap(done);
      await tester.pumpAndSettle();
      final saved = await tester.runAsync(
        () => store.activityResults('FND-AQD-01'),
      );
      expect(saved!['FND-AQD-01-A02'], 'done');
      final exported = await tester.runAsync(store.exportJson);
      expect(exported, isNot(contains('my own private words')));
    });
  });

  group('daily review', () {
    // A card enters the schedule due the next day, so these were put in two
    // days ago: they are due now.
    setUp(() async {
      await store.syncLessonCards('FND-AQD-01', [
        'FND-AQD-01-R01',
        'FND-AQD-01-R02',
      ], now: DateTime.now().subtract(const Duration(days: 2)));
    });

    testWidgets('a card that has just entered the schedule is not due yet', (
      tester,
    ) async {
      await store.syncLessonCards('FND-AQD-01', [
        'FND-AQD-01-R01',
        'FND-AQD-01-R02',
        'FND-AQD-01-R03',
      ]);
      final new3 = await store.card('FND-AQD-01-R03');
      expect(new3!.level, 0);
      final due = await store.dueCards(DateTime.now());
      expect(due.map((c) => c.cardId), isNot(contains('FND-AQD-01-R03')));
    });

    testWidgets('the home offers it and counts what is due', (tester) async {
      await open(tester, '/academy');
      await settle(tester);
      expect(find.text('Daily review'), findsOneWidget);
      expect(find.text('2 cards due today'), findsOneWidget);
    });

    testWidgets('flip, recall and miss reschedule the cards', (tester) async {
      await open(tester, '/academy/review');
      await settle(tester);
      expect(find.text('Card 1 of 2'), findsOneWidget);
      expect(find.text('Front R01'), findsOneWidget);
      expect(find.text('Back R01'), findsNothing);
      await tester.tap(find.byKey(AcademyReviewScreen.flipKey));
      await tester.pumpAndSettle();
      expect(find.text('Back R01'), findsOneWidget);
      await tester.tap(find.byKey(AcademyReviewScreen.rememberedKey));
      await tester.pumpAndSettle();
      expect(find.text('Card 2 of 2'), findsOneWidget);
      await tester.tap(find.byKey(AcademyReviewScreen.flipKey));
      await tester.pumpAndSettle();
      await tester.tap(find.byKey(AcademyReviewScreen.forgotKey));
      await tester.pumpAndSettle();
      expect(find.textContaining('Review finished'), findsOneWidget);
      final first = await tester.runAsync(() => store.card('FND-AQD-01-R01'));
      final second = await tester.runAsync(() => store.card('FND-AQD-01-R02'));
      expect(first!.level, 1);
      expect(first.lapses, 0);
      expect(second!.level, 0);
      expect(second.lapses, 1);
      final due = await tester.runAsync(() => store.dueCards(DateTime.now()));
      expect(due, isEmpty);
    });

    testWidgets('with nothing published there is no review tile', (
      tester,
    ) async {
      await pumpMadarApp(
        tester,
        managedLibrary: {
          'app': {
            'features': {'academy': true},
          },
        },
      );
      await tester.tap(navTab('Academy'));
      await tester.pumpAndSettle();
      expect(find.text('Daily review'), findsNothing);
    });
  });
}
