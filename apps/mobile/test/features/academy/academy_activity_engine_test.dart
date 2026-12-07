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

    test('ordering, scenarios and reflections are study only', () {
      for (final type in [
        'ordering',
        'scenario',
        'short_answer',
        'reflection',
      ]) {
        expect(
          academyActivityMode(AcademyActivity.parse(_raw(type: type))!),
          AcademyActivityMode.study,
          reason: type,
        );
      }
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
}
