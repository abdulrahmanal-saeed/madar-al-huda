import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/academy/domain/academy_made.dart';

/// The same examples PHP is held to (academy_catalog_fixtures_test.php).
Map<String, Object?> fixtures() => jsonDecode(
  File('../../docs/academy/catalog-fixtures.json').readAsStringSync(),
) as Map<String, Object?>;

Map<String, Object?> outlineJson([
  void Function(Map<String, Object?> outline)? change,
]) {
  final raw = {'version': 3, ...fixtures()['outline']! as Map<String, Object?>};
  change?.call(raw);
  return raw;
}

void main() {
  test('every learner example stands where the server says', () {
    final outline = AcademyMadeOutline.parse(outlineJson());
    final cases = fixtures()['standing']! as List;
    expect(cases.length, greaterThan(10));
    for (final item in cases.cast<Map<String, Object?>>()) {
      final progress = item['progress']! as Map<String, Object?>;
      Set<String> ids(String name) =>
          (progress[name]! as List).cast<String>().toSet();
      final standing = computeAcademyMadeStanding(
        outline,
        AcademyMadeProgress(
          read: ids('read'),
          passed: ids('passed'),
          touched: ids('touched'),
          kept: ids('kept'),
          core: ids('core'),
        ),
      );
      final expected = item['expect']! as Map<String, Object?>;
      final reason = '${item['name']}';
      expect(
        {for (final e in standing.status.entries) e.key: e.value.name},
        expected['status'],
        reason: reason,
      );
      final blockers = expected['blockers'];
      expect(
        standing.blockers,
        blockers is Map ? blockers : isEmpty,
        reason: reason,
      );
      expect(standing.next, expected['next'], reason: reason);
    }
  });

  test('the attempt limit counts as the server says', () {
    final cases = fixtures()['attempts']! as List;
    expect(cases.length, greaterThan(8));
    for (final item in cases.cast<Map<String, Object?>>()) {
      final result = academyMadeAttempts(
        maxAttempts: item['maxAttempts']! as int,
        cooldownHours: item['cooldownHours']! as int,
        starts: (item['starts']! as List).cast<int>(),
        now: item['now']! as int,
      );
      expect(
        {
          'allowed': result.allowed,
          'left': result.left,
          'retryAt': result.retryAt,
        },
        item['expect'],
        reason: '$item',
      );
    }
  });

  group('an outline this build cannot read is refused whole', () {
    void refused(String why, void Function(Map<String, Object?>) change) {
      test(why, () {
        expect(
          () => AcademyMadeOutline.parse(outlineJson(change)),
          throwsA(anything),
        );
      });
    }

    refused('a newer shape', (o) => o['schema'] = 2);
    refused('a newer reader', (o) => o['minReader'] = 2);
    refused(
      'a core id in place of a new one',
      (o) => ((o['levels']! as List).first as Map)['id'] = 'FND',
    );
    refused('a repeated id', (o) {
      final levels = o['levels']! as List;
      levels.add(levels.first);
    });
    refused('an unknown level name', (o) {
      ((o['core']! as Map)['levels'] as Map)['NEW'] = {
        'title': {'ar': 'جديد', 'en': 'New'},
      };
    });
    refused(
      'an order that loses a subject',
      (o) => ((o['core']! as Map)['subjectOrder'] as List).removeLast(),
    );
    refused(
      'an unknown rule',
      (o) => ((o['core']! as Map)['rules'] as Map)['trackDone'] = 'half',
    );
  });

  test('certificate wording that breaks a rule is dropped, not printed', () {
    final outline = AcademyMadeOutline.parse(
      outlineJson((o) => o['certificate'] = {'title': '<b>x</b>'}),
    );
    expect(outline.certificate, isNull);
    expect(outline.isEmpty, isFalse);
  });

  test('ids are told apart by kind', () {
    expect(isAcademyMadeId('X-LS-00000001'), isTrue);
    expect(isAcademyMadeId('X-LS-00000001', AcademyMadeKind.exam), isFalse);
    for (final id in [
      'FND-AQD-01',
      'X-LS-1',
      'X-LS-0000000I',
      'x-ls-00000001',
    ]) {
      expect(isAcademyMadeId(id), isFalse, reason: id);
    }
  });
}
