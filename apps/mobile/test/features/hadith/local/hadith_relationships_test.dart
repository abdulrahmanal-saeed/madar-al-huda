// Verified relationships between a hadith and other content: how packages
// carry them, what the app refuses, and where each target opens.
import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/core/routing/app_routes.dart';
import 'package:madar_al_huda/features/hadith/data/packages/hadith_package.dart';
import 'package:madar_al_huda/features/hadith/domain/hadith_records.dart';
import 'package:madar_al_huda/features/hadith/presentation/hadith_relationships.dart';

import 'fixtures.dart';

Map<String, Object?> _rel({
  String id = 'rel-0123456789abcdef01234567',
  String hadith = 'mh:test-1',
  String type = 'article',
  String target = 'article-1',
  String relation = 'thematic',
  Map<String, Object?>? description,
}) => {
  'id': id,
  'hadithId': hadith,
  'targetType': type,
  'targetId': target,
  'relationType': relation,
  'description': description ?? {'ar': 'يوضح', 'en': 'Explains'},
  'evidence': [
    {
      'reference': 'Ref',
      'note': {'ar': '', 'en': 'Note'},
    },
  ],
};

HadithPackage _parse(List<Map<String, Object?>> relationships) =>
    HadithPackage.parse(testPackage(extra: {'relationships': relationships}));

void main() {
  test('every target and relation type of the contract is understood', () {
    for (final (type, relation) in [
      ('quran_verse', 'supporting_evidence'),
      ('tafsir', 'supporting_evidence'),
      ('fiqh_issue', 'thematic'),
      ('adhkar', 'thematic'),
      ('hisn', 'thematic'),
      ('merit', 'thematic'),
      ('article', 'thematic'),
      ('lesson', 'thematic'),
      ('quiz', 'thematic'),
      ('name_of_allah', 'thematic'),
      ('seerah_episode', 'thematic'),
      ('companion_story', 'thematic'),
      ('hadith', 'exact_narration'),
      ('hadith', 'excerpt'),
      ('hadith', 'related_narration'),
      // A narration can also be an excerpt or a related wording of a remembrance.
      ('adhkar', 'exact_narration'),
      ('adhkar', 'excerpt'),
      ('hisn', 'related_narration'),
      ('hisn', 'excerpt'),
      ('merit', 'exact_narration'),
      ('merit', 'related_narration'),
    ]) {
      final package = _parse([_rel(type: type, relation: relation)]);
      expect(package.relationships.single.targetType.wire, type);
      expect(package.relationships.single.relationType.wire, relation);
    }
  });

  test('a record carries only its own relationships, with their evidence', () {
    final package = _parse([
      _rel(),
      _rel(id: 'rel-aaaaaaaaaaaaaaaaaaaaaaaa', hadith: 'mh:test-2'),
    ]);
    final record = package.recordOf('mh:test-1')!;
    expect(record.relationships.map((r) => r.id), [
      'rel-0123456789abcdef01234567',
    ]);
    expect(record.relationships.single.evidence.single.reference, 'Ref');
    expect(record.relationships.single.description.en, 'Explains');
  });

  test('a type this app does not know is left out, never guessed', () {
    final package = _parse([
      _rel(type: 'podcast'),
      _rel(relation: 'similar_text', id: 'rel-bbbbbbbbbbbbbbbbbbbbbbbb'),
    ]);
    expect(package.relationships, isEmpty);
  });

  test('broken relationships refuse the whole package', () {
    expect(
      () => _parse([_rel(id: 'not-an-id')]),
      throwsA(isA<HadithPackageException>()),
    );
    expect(
      () => _parse([_rel(hadith: 'mh:elsewhere-9')]),
      throwsA(isA<HadithPackageException>()),
    );
    expect(
      () => _parse([
        _rel(description: {'ar': '', 'en': ''}),
      ]),
      throwsA(isA<HadithPackageException>()),
    );
    expect(
      () => _parse([_rel(), _rel()]),
      throwsA(isA<HadithPackageException>()),
    );
  });

  test('a package that declares counts must tell the truth', () {
    final package = testPackage(
      extra: {
        'relationships': [_rel()],
      },
    );
    package['package'] = {
      ...(package['package']! as Map<String, Object?>),
      'counts': {'hadiths': 3, 'relationships': 2},
    };
    expect(
      () => HadithPackage.parse(package),
      throwsA(
        isA<HadithPackageException>().having(
          (e) => e.problem,
          'problem',
          HadithPackageProblem.mismatch,
        ),
      ),
    );
  });

  test('a locator and a target label travel with the relationship', () {
    final package = _parse([
      {
        ..._rel(type: 'seerah_episode', target: 'seerah/ep-1'),
        'targetLocator': {'season': 's1', 'episode': '7'},
        'targetLabel': {'ar': 'حلقة', 'en': 'Episode'},
      },
    ]);
    final r = package.relationships.single;
    expect(r.locator, {'season': 's1', 'episode': '7'});
    expect(r.targetLabel.en, 'Episode');
    expect(
      () => _parse([
        {
          ..._rel(),
          'targetLocator': {for (var i = 0; i < 9; i++) 'k$i': 'v'},
        },
      ]),
      throwsA(isA<HadithPackageException>()),
    );
  });

  test('only a verse, a tafsir and a library episode are opened by route', () {
    HadithRelationship rel(HadithTargetType t, String id) => HadithRelationship(
      id: 'rel-0123456789abcdef01234567',
      hadithId: 'mh:test-1',
      targetType: t,
      targetId: id,
      relationType: HadithRelationType.thematic,
    );
    expect(
      hadithTargetRoute(rel(HadithTargetType.quranVerse, '2:255')),
      AppRoutes.verse(2, 255),
    );
    expect(
      hadithTargetRoute(
        rel(HadithTargetType.tafsir, 'ar-tafsir-ibn-kathir:2:255'),
      ),
      AppRoutes.verse(2, 255),
    );
    for (final t in [
      HadithTargetType.article,
      HadithTargetType.lesson,
      HadithTargetType.quiz,
      HadithTargetType.nameOfAllah,
      HadithTargetType.fiqhIssue,
      HadithTargetType.adhkar,
      HadithTargetType.hisn,
      HadithTargetType.merit,
      HadithTargetType.hadith,
    ]) {
      expect(
        hadithTargetRoute(rel(t, 'x')),
        isNull,
        reason: '${t.wire} opens its exact item, not a route',
      );
    }
  });
}
