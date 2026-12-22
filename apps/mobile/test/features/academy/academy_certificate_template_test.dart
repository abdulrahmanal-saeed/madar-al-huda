import 'package:flutter_test/flutter_test.dart';
import 'package:madar_al_huda/features/academy/domain/academy_progress.dart';
import 'package:madar_al_huda/features/academy/domain/certificate_content.dart';
import 'package:madar_al_huda/features/academy/domain/certificate_template.dart';

// M4-02 / REQ-049. Synthetic names and ids only.
Map<String, Object?> _good() => {
  'schema': 1,
  'title': {'ar': 'شهادة إتمام', 'en': 'Certificate of Completion'},
  'line': {
    'ar': 'أتم {scope} بتاريخ {date}',
    'en': 'Completed {scope} on {date}',
  },
  'criteria': certificateTemplateCriteria,
};

CertificateContent _content({String? name}) => CertificateContent(
  id: 'MAH-TEST-0000-0000',
  issuedOn: DateTime(2026, 1, 2),
  scopeAr: 'المستوى التأسيسي',
  scopeEn: 'Foundation level',
  learnerName: name,
  scoreLines: const [(labelAr: 'اختبار', labelEn: 'Exam', result: '7/8')],
);

void main() {
  test('a good template fills the known fields and keeps everything else', () {
    final template = CertificateTemplate.tryParse(_good())!;
    final c = template.apply(_content(name: 'فلان'));
    expect(c.titleAr, 'شهادة إتمام');
    expect(c.titleEn, 'Certificate of Completion');
    expect(c.lineAr, 'أتم المستوى التأسيسي بتاريخ 2026-01-02');
    expect(c.lineEn, 'Completed Foundation level on 2026-01-02');
    expect(c.learnerName, 'فلان');
    expect(c.scoreLines.single.result, '7/8');
    expect(c.id, 'MAH-TEST-0000-0000');
  });

  test('no template means the app\'s own wording and no extra line', () {
    final c = _content();
    expect(c.titleAr, certificateTitleAr);
    expect(c.titleEn, certificateTitleEn);
    expect(c.lineAr, isEmpty);
  });

  test('the name has no way into the wording', () {
    final withName = CertificateTemplate.tryParse(_good())!
        .apply(_content(name: 'اسم-خاص'));
    for (final text in [
      withName.titleAr,
      withName.titleEn,
      withName.lineAr,
      withName.lineEn,
    ]) {
      expect(text, isNot(contains('اسم-خاص')));
    }
    for (final field in [
      'name',
      'learnerName',
      'email',
      'phone',
      'disclaimer',
      'logoUrl',
    ]) {
      expect(
        CertificateTemplate.tryParse({..._good(), field: 'x'}),
        isNull,
        reason: field,
      );
    }
    for (final token in ['{name}', '{email}', '{learnerName}']) {
      final t = _good()..['line'] = {'ar': 'يا $token', 'en': 'Dear $token'};
      expect(CertificateTemplate.tryParse(t), isNull, reason: token);
    }
  });

  test(
    'anything outside the rules is refused, so the app keeps its own wording',
    () {
      Map<String, Object?> with_(String k, Object? v) => {..._good(), k: v};
      final bad = <String, Map<String, Object?>>{
        'markup': with_('title', {'ar': 'شهادة <b>', 'en': 'Certificate'}),
        'link': with_('line', {
          'ar': 'زر https://example.test',
          'en': 'Visit now',
        }),
        'missing english': with_('title', {'ar': 'شهادة', 'en': ''}),
        'ar not arabic': with_('title', {
          'ar': 'Certificate',
          'en': 'Certificate',
        }),
        'en not latin': with_('title', {'ar': 'شهادة', 'en': 'شهادة'}),
        'one-language line': with_('line', {'ar': 'أتم {scope}', 'en': ''}),
        'too long': with_('title', {'ar': 'ش' * 121, 'en': 'Certificate'}),
        'unbalanced': with_('line', {'ar': 'أتم {scope', 'en': 'Done {scope'}),
        'future criterion': with_('criteria', {
          ...certificateTemplateCriteria,
          'future': 'badge_100_lessons',
        }),
        'other criterion': with_('criteria', {
          'track': 'streak_7_days',
          'level': 'level_final_passed',
          'academy': 'academy_final_passed',
        }),
        'schema 2': with_('schema', 2),
      };
      for (final e in bad.entries) {
        expect(CertificateTemplate.tryParse(e.value), isNull, reason: e.key);
      }
      expect(CertificateTemplate.tryParse('nope'), isNull);
      expect(CertificateTemplate.tryParse(null), isNull);
    },
  );

  test('the disclaimer is a constant no template can reach', () {
    expect(certificateDisclaimerAr, contains('ليست إجازة علمية'));
    expect(certificateDisclaimerEn, contains('not an ijazah'));
    final c = CertificateTemplate.tryParse(_good())!.apply(_content());
    for (final text in [c.titleAr, c.titleEn, c.lineAr, c.lineEn]) {
      expect(text, isNot(contains('ijazah')));
    }
  });

  test('eligibility is the same with or without a template', () {
    const passed = AcademyResult(score: 7, total: 8, passed: true);
    final offers = certificateOffers({
      'FND-AQD-EXAM': passed,
      'FND-FINAL': passed,
    });
    expect(offers.map((o) => o.kind.name), ['track', 'level']);
    CertificateTemplate.tryParse(_good());
    expect(
      certificateOffers({'FND-AQD-EXAM': passed, 'FND-FINAL': passed})
          .map((o) => o.scope),
      offers.map((o) => o.scope),
    );
  });
}
