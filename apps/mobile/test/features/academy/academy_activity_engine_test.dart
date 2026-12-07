import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/academy/domain/academy_activity_engine.dart';
import 'package:madar_al_huda/features/academy/domain/academy_models.dart';

Map<String, Object?> _raw({
  String type = 'matching',
  Map<String, Object?>? key,
  List<Object?>? categories,
}) => {
  'id': 'FND-AQD-01-A01',
  'revision': 2,
  'type': type,
  'instructions': {'ar': 'طابق', 'en': 'Match'},
  'items': [
    {
      'id': 'N1',
      'text': {'ar': 'أ', 'en': 'A'},
    },
    {
      'id': 'N2',
      'text': {'ar': 'ب', 'en': 'B'},
    },
    {
      'id': 'D1',
      'text': {'ar': 'ج', 'en': 'C'},
    },
    {
      'id': 'D2',
      'text': {'ar': 'د', 'en': 'D'},
    },
  ],
  'categories': ?categories,
  'key':
      key ??
      {
        'N1': ['D1'],
        'N2': ['D2'],
      },
  'feedback': {
    'N1': {
      'correct': {'ar': 'صح', 'en': 'Right'},
    },
  },
};

void main() {
  group('parsing', () {
    test('reads a published activity', () {
      final a = AcademyActivity.parse(_raw())!;
      expect(a.id, 'FND-AQD-01-A01');
      expect(a.revision, 2);
      expect(a.items, hasLength(4));
      expect(a.key['N1'], ['D1']);
      expect(a.feedback['N1']!.correct!.forLanguage('en'), 'Right');
      expect(a.feedback['N1']!.incorrect, isNull);
    });

    test('drops malformed records instead of half-showing them', () {
      expect(AcademyActivity.parse(null), isNull);
      expect(AcademyActivity.parse({'id': 'x', 'revision': 'one'}), isNull);
      expect(AcademyActivity.parse({..._raw(), 'type': 3}), isNull);
      final tolerant = AcademyActivity.parse({
        ..._raw(),
        'items': [
          'junk',
          {'id': 'N1'},
        ],
        'key': {
          'N1': ['D1', 7],
          4: ['x'],
        },
      })!;
      expect(tolerant.items, isEmpty);
      expect(tolerant.key, {
        'N1': ['D1'],
      });
    });

    test('cards parse and need both sides', () {
      final card = AcademyCard.parse({
        'id': 'FND-AQD-01-R01',
        'revision': 1,
        'front': {'ar': 'س', 'en': 'Q'},
        'back': 'جواب',
      })!;
      expect(card.back.forLanguage('en'), 'جواب');
      expect(
        AcademyCard.parse({'id': 'x', 'revision': 1, 'front': 'a'}),
        isNull,
      );
    });

    test('a lesson carries its cards and activities', () {
      final lesson = AcademyLesson.parse('FND', 'AQD', 'FND-AQD-01', {
        'revision': 1,
        'lesson': {'id': 'FND-AQD-01'},
        'cards': [
          {'id': 'FND-AQD-01-R01', 'revision': 1, 'front': 'a', 'back': 'b'},
          'junk',
        ],
        'activities': [_raw()],
      })!;
      expect(lesson.cards, hasLength(1));
      expect(lesson.activities, hasLength(1));
    });
  });

  group('engine', () {
    test('matching is checked item by item', () {
      final a = AcademyActivity.parse(_raw())!;
      expect(academyActivityMode(a), AcademyActivityMode.assign);
      expect(academyActivityPlaceable(a).map((i) => i.id), ['N1', 'N2']);
      expect(academyActivityTargets(a).map((i) => i.id), ['D1', 'D2']);
      final r = academyActivityCheck(a, {'N1': 'D1', 'N2': 'D1'});
      expect((r.correct, r.total), (1, 2));
      expect(r.perItem, {'N1': true, 'N2': false});
      expect(academyActivityResultText(r), '1/2');
    });

    test('an unanswered item is wrong, never complete', () {
      final a = AcademyActivity.parse(_raw())!;
      final r = academyActivityCheck(a, {'N1': 'D1'});
      expect((r.correct, r.total), (1, 2));
      expect(academyActivityCheck(a, const {}).correct, 0);
      expect(academyActivityCheck(a, {'N1': 'D1', 'N2': 'D2'}).correct, 2);
    });

    test('classification uses the categories as targets', () {
      final a = AcademyActivity.parse(
        _raw(
          type: 'classification',
          categories: [
            {
              'id': 'A',
              'text': {'ar': 'أ', 'en': 'Group A'},
            },
            {
              'id': 'B',
              'text': {'ar': 'ب', 'en': 'Group B'},
            },
          ],
          key: {
            'N1': ['A'],
            'N2': ['B'],
          },
        ),
      )!;
      expect(academyActivityMode(a), AcademyActivityMode.assign);
      expect(academyActivityTargets(a).map((i) => i.id), ['A', 'B']);
      expect(academyActivityCheck(a, {'N1': 'A', 'N2': 'B'}).correct, 2);
    });

    test('scenarios and orderings without positions are study only', () {
      for (final type in ['ordering', 'scenario']) {
        expect(
          academyActivityMode(AcademyActivity.parse(_raw(type: type))!),
          AcademyActivityMode.study,
          reason: type,
        );
      }
      expect(
        academyActivityMode(AcademyActivity.parse(_raw(type: 'short_answer'))!),
        AcademyActivityMode.write,
      );
      expect(
        academyActivityMode(AcademyActivity.parse(_raw(type: 'reflection'))!),
        AcademyActivityMode.reflect,
      );
    });

    test('an empty or one-target key cannot be graded', () {
      expect(
        academyActivityMode(AcademyActivity.parse(_raw(key: const {}))!),
        AcademyActivityMode.study,
      );
      expect(
        academyActivityMode(
          AcademyActivity.parse(
            _raw(
              key: {
                'N1': ['D1'],
              },
            ),
          )!,
        ),
        AcademyActivityMode.study,
      );
    });
  });

  group('per-item choices', () {
    Map<String, Object?> raw() => {
      ..._raw(type: 'scenario'),
      'items': [
        {
          'id': 'I01',
          'text': 'First',
          'options': [
            {'id': 'A', 'text': 'Alpha'},
            {'id': 'B', 'text': 'Beta'},
          ],
        },
        {
          'id': 'I02',
          'text': 'Second',
          'options': [
            {'id': 'X', 'text': 'Ex'},
            {'id': 'Y', 'text': 'Why'},
          ],
        },
      ],
      'key': {
        'I01': ['A'],
        'I02': ['Y'],
      },
    };

    test('each item uses its own explicit choices and key', () {
      final a = AcademyActivity.parse(raw())!;
      expect(academyActivityMode(a), AcademyActivityMode.choice);
      expect(a.itemOptions['I01']!.map((o) => o.id), ['A', 'B']);
      expect(a.itemOptions['I02']!.map((o) => o.id), ['X', 'Y']);
      expect(academyActivityCheck(a, {'I01': 'A', 'I02': 'Y'}).correct, 2);
      expect(academyActivityCheck(a, {'I01': 'A', 'I02': 'A'}).correct, 1);
      expect(academyActivityCheck(a, {'I01': 'A'}).correct, 1);
    });

    test('an invalid or missing item key never enables grading', () {
      final a = AcademyActivity.parse({
        ...raw(),
        'key': {
          'I01': ['A'],
          'I02': ['B'],
        },
      })!;
      expect(academyActivityMode(a), AcademyActivityMode.study);
      final missing = AcademyActivity.parse({
        ...raw(),
        'key': {
          'I01': ['A'],
        },
      })!;
      expect(academyActivityMode(missing), AcademyActivityMode.study);
    });
  });

  group('ordering, short answers and reflections', () {
    AcademyActivity ordering(Map<String, Object?> key) =>
        AcademyActivity.parse({
          ..._raw(type: 'ordering', key: key),
          'items': [
            for (final id in ['S1', 'S2', 'S3'])
              {
                'id': id,
                'text': {'ar': id, 'en': id},
              },
          ],
        })!;

    test('a key with one position per item is graded in order', () {
      final a = ordering({
        'S1': ['P1'],
        'S2': ['P2'],
        'S3': ['P3'],
      });
      expect(academyActivityMode(a), AcademyActivityMode.order);
      expect(academyActivityPositions(a), {'S1': 1, 'S2': 2, 'S3': 3});
      final start = academyActivityStartOrder(a);
      expect(start, isNot(['S1', 'S2', 'S3']));
      expect(start.toSet(), {'S1', 'S2', 'S3'});
      final right = academyActivityCheckOrder(a, ['S1', 'S2', 'S3']);
      expect((right.correct, right.total), (3, 3));
      final wrong = academyActivityCheckOrder(a, ['S2', 'S1', 'S3']);
      expect(wrong.correct, 1);
    });

    test('an ordering without a full position key is study only', () {
      expect(
        academyActivityMode(
          ordering({
            'S1': ['P1'],
            'S2': ['P1'],
            'S3': ['P3'],
          }),
        ),
        AcademyActivityMode.study,
      );
      expect(
        academyActivityMode(
          ordering({
            'S1': ['P1'],
          }),
        ),
        AcademyActivityMode.study,
      );
    });

    test('short answers are written, reflections are private', () {
      final short = AcademyActivity.parse(_raw(type: 'short_answer'))!;
      expect(academyActivityMode(short), AcademyActivityMode.write);
      final reflection = AcademyActivity.parse(_raw(type: 'reflection'))!;
      expect(reflection.isPrivate, isTrue);
      expect(reflection.trackCompletion, isTrue);
      final untracked = AcademyActivity.parse({
        ..._raw(type: 'reflection'),
        'trackCompletion': false,
      })!;
      expect(untracked.trackCompletion, isFalse);
      expect(academyActivityMode(reflection), AcademyActivityMode.reflect);
      final flagged = AcademyActivity.parse({
        ..._raw(type: 'classification'),
        'private': true,
      })!;
      expect(academyActivityMode(flagged), AcademyActivityMode.reflect);
    });

    test('title, objective and source wording are read', () {
      final a = AcademyActivity.parse({
        ..._raw(),
        'title': {'ar': 'عنوان', 'en': 'Title'},
        'objective': {'ar': 'هدف', 'en': 'Goal'},
        'strings': {
          'check': {'ar': 'تحقق', 'en': 'Check'},
          'bad': 3,
        },
      })!;
      expect(a.title?.en, 'Title');
      expect(a.objective?.ar, 'هدف');
      expect(a.strings.keys, ['check']);
    });
  });
}
