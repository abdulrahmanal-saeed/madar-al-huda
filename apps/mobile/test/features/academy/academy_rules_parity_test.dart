import 'dart:convert';
import 'dart:io';

import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/academy/domain/certificate_content.dart';
import 'package:madar_al_huda/features/academy/domain/certificate_template.dart';

// M4-R04-CORRECTIONS item 5. The certificate-template rules exist twice: in
// the admin (hosting/admin/academy-certificates.php, what the owner may
// publish) and here (what the app agrees to print). The fixture is written by
// hosting/tests/academy_rules_parity_test.php from the PHP rules; both sides
// must agree on every case, so a rule changed on one side only fails a test.
void main() {
  final fixture = jsonDecode(
    File('test/fixtures/academy_certificate_rules.json').readAsStringSync(),
  ) as Map<String, dynamic>;
  final cases = (fixture['cases'] as List).cast<Map<String, dynamic>>();
  final values = fixture['values'] as Map<String, dynamic>;
  final scope = values['scope'] as Map<String, dynamic>;

  CertificateContent content() => CertificateContent(
    id: values['id'] as String,
    issuedOn: DateTime(2026, 1, 2),
    scopeAr: scope['ar'] as String,
    scopeEn: scope['en'] as String,
    learnerName: null,
    scoreLines: const [],
  );

  test('the fixture has both kinds of case', () {
    expect(cases.where((c) => c['accepted'] == true).length, greaterThan(4));
    expect(cases.where((c) => c['accepted'] == false).length, greaterThan(11));
  });

  for (final c in cases) {
    test('PHP and Dart agree: ${c['name']}', () {
      final parsed = CertificateTemplate.tryParse(c['template']);
      expect(
        parsed != null,
        c['accepted'],
        reason: 'the admin and the app disagree on "${c['name']}"',
      );
      if (parsed == null) return;
      final applied = parsed.apply(content());
      final render = c['render'] as Map<String, dynamic>;
      final ar = render['ar'] as Map<String, dynamic>;
      final en = render['en'] as Map<String, dynamic>;
      expect(applied.titleAr, ar['title']);
      expect(applied.lineAr, ar['line']);
      expect(applied.titleEn, en['title']);
      expect(applied.lineEn, en['line']);
    });
  }
}
