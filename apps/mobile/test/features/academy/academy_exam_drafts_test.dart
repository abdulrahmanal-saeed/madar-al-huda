import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/storage/key_value_store.dart';
import 'package:madar_al_huda/features/academy/data/academy_exam_drafts.dart';
import 'package:madar_al_huda/features/academy/domain/academy_models.dart';
import 'package:madar_al_huda/main.dart' show storageAllowList;

// Synthetic content only.
Map<String, Object?> attemptJson({
  String? attemptId = 'a1.FND-FINAL.1.1.ab.cd',
}) => {
  'examId': 'FND-FINAL',
  'examRevision': 1,
  'questionCount': 1,
  'passMark': 1,
  'attemptId': ?attemptId,
  'questions': [
    {
      'id': 'FND-FINAL-Q001',
      'revision': 1,
      'type': 'single_choice',
      'prompt': {'ar': 'س', 'en': 'Q'},
      'options': [
        {
          'id': 'a',
          'text': {'ar': 'أ', 'en': 'A'},
        },
        {
          'id': 'b',
          'text': {'ar': 'ب', 'en': 'B'},
        },
      ],
    },
  ],
};

void main() {
  test('the drafts key is allowed in the platform store', () {
    expect(storageAllowList, contains(AcademyExamDrafts.key));
  });

  test('an attempt and its answers survive, then are cleared', () async {
    var now = DateTime.utc(2026, 12, 8, 10);
    final kv = InMemoryKeyValueStore();
    final drafts = AcademyExamDrafts(kv, now: () => now);
    final attempt = AcademyExamAttempt.parse(attemptJson())!;
    await drafts.save(attempt, {'FND-FINAL-Q001': 'b'});
    final back = drafts.read('FND-FINAL')!;
    expect(back.attempt.attemptId, attempt.attemptId);
    expect(back.answers, {'FND-FINAL-Q001': 'b'});
    expect(kv.getString(AcademyExamDrafts.key), isNot(contains('answerKey')));

    // Past the server's grading window the draft is not offered.
    now = now.add(AcademyExamDrafts.maxAge + const Duration(minutes: 1));
    expect(drafts.read('FND-FINAL'), isNull);
    now = DateTime.utc(2026, 12, 8, 11);
    await drafts.clear('FND-FINAL');
    expect(drafts.read('FND-FINAL'), isNull);
  });

  test(
    'attempts without a server id are not kept; damage is ignored',
    () async {
      final kv = InMemoryKeyValueStore();
      final drafts = AcademyExamDrafts(kv);
      await drafts.save(
        AcademyExamAttempt.parse(attemptJson(attemptId: null))!,
        {'FND-FINAL-Q001': 'a'},
      );
      expect(drafts.read('FND-FINAL'), isNull);
      await kv.setString(AcademyExamDrafts.key, 'not json');
      expect(drafts.read('FND-FINAL'), isNull);
    },
  );
}
