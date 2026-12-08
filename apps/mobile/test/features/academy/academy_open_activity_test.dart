import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/academy/data/academy_user_store.dart';
import 'package:madar_al_huda/features/academy/domain/academy_activity_engine.dart';
import 'package:madar_al_huda/features/academy/domain/academy_models.dart';
import 'package:madar_al_huda/features/academy/presentation/academy_activity_open.dart';
import 'package:material_ui/material_ui.dart';
import 'package:sqflite_common_ffi/sqflite_ffi.dart';

import '../../helpers/pump_app.dart';

// Synthetic content only: schema-2 activities as the server serves them.
const _lessonId = 'FND-TST-01';

Map<String, Object?> _research() => {
  'id': '$_lessonId-A01',
  'revision': 1,
  'schemaVersion': 2,
  'type': 'research_project',
  'gradingMode': 'self_assessed',
  'completionMode': 'view_model_answer',
  'title': {'ar': 'مشروع بحث', 'en': 'A research project'},
  'blocks': [
    {
      'type': 'heading',
      'text': {'ar': 'خطوات', 'en': 'Steps'},
    },
    {
      'type': 'paragraph',
      // Only English given: the Arabic screen falls back to it.
      'text': {'ar': '', 'en': 'Read the passage twice.'},
    },
    {
      'type': 'list_item',
      'text': {'ar': 'دوّن ملاحظة', 'en': 'Write one note'},
    },
    {
      'type': 'table',
      'rows': [
        [
          {'ar': 'عمود أ', 'en': 'Column A'},
          {'ar': 'عمود ب', 'en': 'Column B'},
        ],
        [
          {'ar': 'خلية', 'en': 'Cell'},
        ],
      ],
    },
  ],
  'prompts': [
    {
      'id': 'P01',
      'text': {'ar': 'ما الفكرة الأولى؟', 'en': 'What is the first idea?'},
      'evidence': ['$_lessonId-E01'],
    },
    {
      'id': 'P02',
      'text': {'ar': 'ما الفكرة الثانية؟', 'en': 'What is the second idea?'},
    },
  ],
  'modelAnswer': {
    'blocks': [
      {
        'type': 'paragraph',
        'text': {'ar': 'خلاصة نموذجية', 'en': 'A model summary'},
      },
    ],
    'byPrompt': {
      'P01': [
        {'ar': 'الفكرة أ', 'en': 'Idea alpha'},
      ],
    },
  },
  'completion': 'Finish both steps.',
};

Map<String, Object?> _privateReflection() => {
  'id': '$_lessonId-A02',
  'revision': 1,
  'schemaVersion': 2,
  'type': 'self_assessment',
  'gradingMode': 'ungraded',
  'completionMode': 'mark_complete',
  'private': true,
  'prompts': [
    {
      'id': 'P01',
      'text': {'ar': 'كيف تقيّم فهمك؟', 'en': 'How well did you follow?'},
    },
  ],
};

Map<String, Object?> _declaredMatching() => {
  'id': '$_lessonId-A03',
  'revision': 1,
  'schemaVersion': 2,
  'type': 'guided_study',
  'declaredType': 'matching',
  'gradingMode': 'ungraded',
  'completionMode': 'mark_complete',
  'blocks': [
    {
      'type': 'list_item',
      'text': {'ar': 'بند أول', 'en': 'First entry'},
    },
  ],
};

Map<String, Object?> _blanks() => {
  'id': '$_lessonId-A04',
  'revision': 1,
  'schemaVersion': 2,
  'type': 'fill_blanks',
  'gradingMode': 'automatic',
  'completionMode': 'submit_answer',
  'items': [
    {
      'id': 'B1',
      'text': {'ar': 'الجملة الأولى ___', 'en': 'First sentence ___'},
    },
    {
      'id': 'B2',
      'text': {'ar': 'الجملة الثانية ___', 'en': 'Second sentence ___'},
    },
  ],
  'key': {
    'B1': ['أمانة'],
    'B2': ['river'],
  },
  'acceptedAlternatives': {
    'B2': ['stream'],
  },
};

AcademyActivity _parse(Map<String, Object?> raw) => AcademyActivity.parse(raw)!;

AcademyCatalog _catalog(List<Map<String, Object?>> activities) =>
    AcademyCatalog.fromFeed({
      'catalog': {
        'levels': {
          'FND': {
            'TST': [_lessonId],
          },
        },
        'planned': {'FND': 80},
      },
      'lessons': {
        'FND': {
          'TST': {
            _lessonId: {
              'revision': 1,
              'lesson': {
                'id': _lessonId,
                'title': {'ar': 'درس', 'en': 'Test lesson'},
                'blocks': [
                  {
                    'type': 'paragraph',
                    'language': 'en',
                    'text': {'en': 'Lesson body'},
                  },
                ],
              },
              'activities': activities,
            },
          },
        },
      },
    });

void main() {
  group('schema 2 model and engine', () {
    test('an open activity reads its blocks, prompts and model answer', () {
      final a = _parse(_research());
      expect(a.gradingMode, 'self_assessed');
      expect(a.completionMode, 'view_model_answer');
      expect(a.blocks.map((b) => b.type), [
        'heading',
        'paragraph',
        'list_item',
        'table',
      ]);
      expect(a.blocks[3].rows.length, 2);
      expect(a.prompts.map((p) => p.id), ['P01', 'P02']);
      expect(a.prompts.first.evidence, ['$_lessonId-E01']);
      expect(a.modelBlocks, hasLength(1));
      expect(a.modelByPrompt['P01']!.single.en, 'Idea alpha');
      expect(a.completionNote?.forLanguage('en'), 'Finish both steps.');
      expect(a.isOpen, isTrue);
      expect(academyActivityMode(a), AcademyActivityMode.open);
    });

    test('an empty side falls back to the other language', () {
      final p = _parse(_research()).blocks[1].text!;
      expect(p.forLanguage('ar'), 'Read the passage twice.');
    });

    test('a declared graded type without a key stays open, never graded', () {
      final a = _parse(_declaredMatching());
      expect(a.declaredType, 'matching');
      expect(a.key, isEmpty);
      expect(academyActivityMode(a), AcademyActivityMode.open);
    });

    test('older activities keep their modes', () {
      final matching = _parse({
        'id': 'X-A01',
        'revision': 1,
        'type': 'matching',
        'items': [
          {
            'id': 'N1',
            'text': {'en': 'One'},
          },
          {
            'id': 'D1',
            'text': {'en': 'Uno'},
          },
          {
            'id': 'N2',
            'text': {'en': 'Two'},
          },
          {
            'id': 'D2',
            'text': {'en': 'Dos'},
          },
        ],
        'key': {
          'N1': ['D1'],
          'N2': ['D2'],
        },
      });
      expect(matching.isOpen, isFalse);
      expect(academyActivityMode(matching), AcademyActivityMode.assign);
      final reflection = _parse({
        'id': 'X-A02',
        'revision': 1,
        'type': 'reflection',
        'items': <Object?>[],
      });
      expect(academyActivityMode(reflection), AcademyActivityMode.reflect);
    });

    test('blanks are checked only against the accepted answers', () {
      final a = _parse(_blanks());
      expect(academyActivityMode(a), AcademyActivityMode.fill);
      // Diacritics, tatweel, alef forms and case are folded.
      var o = academyActivityCheckBlanks(a, {
        'B1': 'أَمـانَة',
        'B2': ' Stream.',
      });
      expect(o.correct, 2);
      o = academyActivityCheckBlanks(a, {'B1': 'امانة', 'B2': 'lake'});
      expect(o.perItem, {'B1': true, 'B2': false});
      o = academyActivityCheckBlanks(a, {'B1': ''});
      expect(o.correct, 0);
    });

    test('blanks without a complete key are not graded', () {
      final raw = _blanks()
        ..['key'] = {
          'B1': ['أمانة'],
        };
      raw.remove('acceptedAlternatives');
      final a = _parse(raw);
      expect(academyActivityHasBlanks(a), isFalse);
      expect(academyActivityMode(a), AcademyActivityMode.study);
    });

    test('open progress round-trips; a private one keeps no text', () {
      const p = (
        responses: {'P01': 'my words', 'P02': '  '},
        modelShown: true,
        done: false,
      );
      final stored = academyOpenEncode(p, private: false);
      final back = academyOpenDecode(stored);
      expect(back.responses, {'P01': 'my words'});
      expect(back.modelShown, isTrue);
      expect(back.done, isFalse);
      final private = academyOpenEncode(p, private: true);
      expect(private, isNot(contains('my words')));
      expect(academyOpenDecode(private).responses, isEmpty);
      // An older marker reads as done, with nothing invented.
      expect(academyOpenDecode('done').done, isTrue);
      expect(academyOpenDecode('done').responses, isEmpty);
      expect(academyOpenDecode(null).done, isFalse);
    });
  });

  group('open activities on screen', () {
    late Directory folder;
    late AcademyUserStore store;

    setUp(() async {
      folder = await Directory.systemTemp.createTemp('academy-open');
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

    Future<void> open(
      WidgetTester tester,
      List<Map<String, Object?>> activities, {
      List<Locale> locales = const [Locale('en', 'US')],
    }) async {
      await pumpMadarApp(
        tester,
        initialLocation: '/academy/lesson/$_lessonId',
        managedLibrary: {
          'app': {
            'features': {'academy': true},
          },
        },
        academyCatalog: _catalog(activities),
        academyStore: store,
        deviceLocales: locales,
      );
      await tester.pumpAndSettle();
      // Let the saved progress load from the database.
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 200)),
      );
      await tester.pumpAndSettle();
    }

    Future<Map<String, String?>> saved(WidgetTester tester) async =>
        (await tester.runAsync(() => store.activityResults(_lessonId)))!;

    Future<void> type(WidgetTester tester, Key key, String text) async {
      await tester.ensureVisible(find.byKey(key));
      await tester.enterText(find.byKey(key), text);
      // Past the save delay, then let the write finish.
      await tester.pump(const Duration(milliseconds: 700));
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 200)),
      );
      await tester.pumpAndSettle();
    }

    testWidgets('text as written, answers kept, model answer on request', (
      tester,
    ) async {
      const id = '$_lessonId-A01';
      await open(tester, [_research()]);
      expect(find.text('A research project'), findsOneWidget);
      expect(find.text('Steps'), findsOneWidget);
      expect(find.text('Column B'), findsOneWidget);
      expect(find.text('1. What is the first idea?'), findsOneWidget);
      expect(find.textContaining('no automatic grading'), findsOneWidget);
      expect(find.text('A model summary'), findsNothing);

      await type(tester, AcademyOpenKeys.prompt(id, 'P01'), 'My first idea');
      var stored = academyOpenDecode((await saved(tester))[id]);
      expect(stored.responses['P01'], 'My first idea');
      expect(stored.done, isFalse);

      final model = find.byKey(AcademyOpenKeys.model(id));
      await tester.ensureVisible(model);
      await tester.tap(model);
      await tester.pumpAndSettle();
      expect(find.text('A model summary'), findsOneWidget);
      expect(find.text('Idea alpha'), findsOneWidget);
      expect(find.text('Hide the model answer'), findsOneWidget);

      final done = find.byKey(AcademyOpenKeys.done(id));
      await tester.ensureVisible(done);
      await tester.tap(done);
      await tester.pumpAndSettle();
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 200)),
      );
      stored = academyOpenDecode((await saved(tester))[id]);
      expect(stored.done, isTrue);
      expect(stored.modelShown, isTrue);
      // Nothing is scored.
      expect(find.textContaining('correct'), findsNothing);
    });

    testWidgets('a saved answer is there when the learner comes back', (
      tester,
    ) async {
      const id = '$_lessonId-A01';
      await tester.runAsync(
        () => store.saveActivity(
          id,
          _lessonId,
          result: jsonEncode({
            'open': 1,
            'done': false,
            'modelShown': false,
            'responses': {'P02': 'Resumed words'},
          }),
        ),
      );
      await open(tester, [_research()]);
      final box = find.byKey(AcademyOpenKeys.prompt(id, 'P02'));
      await tester.ensureVisible(box);
      expect(tester.widget<TextField>(box).controller!.text, 'Resumed words');
    });

    testWidgets('a private activity keeps only that it was done', (
      tester,
    ) async {
      const id = '$_lessonId-A02';
      await open(tester, [_privateReflection()]);
      expect(find.textContaining('not saved or sent'), findsOneWidget);
      await type(tester, AcademyOpenKeys.prompt(id, 'P01'), 'Private words');
      expect((await saved(tester))[id], isNull);
      final done = find.byKey(AcademyOpenKeys.done(id));
      await tester.ensureVisible(done);
      await tester.tap(done);
      await tester.pumpAndSettle();
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 200)),
      );
      final stored = (await saved(tester))[id]!;
      expect(stored, isNot(contains('Private words')));
      expect(academyOpenDecode(stored).done, isTrue);
    });

    testWidgets('a declared matching without a key is shown open', (
      tester,
    ) async {
      await open(tester, [_declaredMatching()]);
      expect(find.text('First entry'), findsOneWidget);
      expect(find.text('Check my answers'), findsNothing);
      expect(
        find.byKey(AcademyOpenKeys.done('$_lessonId-A03')),
        findsOneWidget,
      );
    });

    testWidgets('blanks are checked and the score kept', (tester) async {
      const id = '$_lessonId-A04';
      await open(tester, [_blanks()]);
      await tester.ensureVisible(find.byKey(AcademyOpenKeys.blank(id, 'B1')));
      await tester.enterText(
        find.byKey(AcademyOpenKeys.blank(id, 'B1')),
        'أمانة',
      );
      await tester.enterText(
        find.byKey(AcademyOpenKeys.blank(id, 'B2')),
        'lake',
      );
      final check = find.byKey(AcademyOpenKeys.check(id));
      await tester.ensureVisible(check);
      await tester.tap(check);
      await tester.pumpAndSettle();
      await tester.runAsync(
        () => Future<void>.delayed(const Duration(milliseconds: 200)),
      );
      expect(find.text('1 of 2 correct'), findsOneWidget);
      expect((await saved(tester))[id], '1/2');
    });

    testWidgets('Arabic: right to left, falling back to English text', (
      tester,
    ) async {
      await open(tester, [_research()], locales: const [Locale('ar')]);
      expect(find.text('مشروع بحث'), findsOneWidget);
      expect(find.text('Read the passage twice.'), findsOneWidget);
      expect(find.text('1. ما الفكرة الأولى؟'), findsOneWidget);
      final box = find.byKey(AcademyOpenKeys.prompt('$_lessonId-A01', 'P01'));
      expect(Directionality.of(tester.element(box)), TextDirection.rtl);
      expect(find.text('إجابتك عن السؤال 1'), findsOneWidget);
    });
  });
}
