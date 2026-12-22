/// Owner-chosen wording for a certificate (M4-02 / REQ-049).
///
/// A template only chooses a title and an optional completion line in Arabic
/// and English, built from three known fields. It cannot carry the learner's
/// name or any contact detail, a link or markup, and it cannot change the
/// disclaimer, which stays in certificate_content.dart and is always printed.
/// Anything outside these rules makes [CertificateTemplate.tryParse] return
/// null and the app keeps its own wording. The rules are the same ones the
/// server enforces (hosting/admin/academy-certificates.php).
library;

import 'certificate_content.dart';

/// The only fields a line of wording may use.
const certificateTemplateTokens = {'scope', 'date', 'id'};

/// The eligibility rules every reader applies; a template may restate exactly
/// these and nothing else.
const certificateTemplateCriteria = {
  'track': 'track_exam_passed',
  'level': 'level_final_passed',
  'academy': 'academy_final_passed',
};

const _maxText = 120;
final _arabic = RegExp(r'[\u0600-\u06FF\u0750-\u077F]');
final _latin = RegExp(r'[A-Za-z]');
final _forbidden = RegExp(
  r'[<>]|https?:|www\.|mailto:|[\x00-\x08\x0B-\x1F]',
  caseSensitive: false,
);
final _braces = RegExp(r'\{([^{}]*)\}');

final class CertificateTemplate {
  const CertificateTemplate._({
    required this.titleAr,
    required this.titleEn,
    required this.lineAr,
    required this.lineEn,
  });

  final String titleAr;
  final String titleEn;
  final String lineAr;
  final String lineEn;

  /// A template from its JSON, or null when any rule is broken.
  static CertificateTemplate? tryParse(Object? json) {
    if (json is! Map) return null;
    const allowed = {'schema', 'title', 'line', 'criteria'};
    if (!json.keys.every(allowed.contains)) return null;
    if (json.containsKey('schema') && json['schema'] != 1) return null;
    final criteria = json['criteria'];
    if (criteria is! Map ||
        criteria.length != certificateTemplateCriteria.length ||
        !certificateTemplateCriteria.entries.every(
          (e) => criteria[e.key] == e.value,
        )) {
      return null;
    }
    final title = _pair(json['title']);
    final line = _pair(json['line']);
    if (title == null || line == null) return null;
    final (titleAr, titleEn) = title;
    final (lineAr, lineEn) = line;
    if (titleAr.isEmpty || titleEn.isEmpty) return null;
    if ((lineAr.isEmpty) != (lineEn.isEmpty)) return null;
    if (!_valid(titleAr, arabic: true) || !_valid(titleEn, arabic: false)) {
      return null;
    }
    if (lineAr.isNotEmpty &&
        (!_valid(lineAr, arabic: true) || !_valid(lineEn, arabic: false))) {
      return null;
    }
    return CertificateTemplate._(
      titleAr: titleAr,
      titleEn: titleEn,
      lineAr: lineAr,
      lineEn: lineEn,
    );
  }

  /// The published wording as the curriculum feed carries it: numbered by its
  /// version, and without the criteria, which no template can change.
  static CertificateTemplate? fromFeed(Object? json) {
    if (json is! Map ||
        json['version'] is! int ||
        json.containsKey('criteria')) {
      return null;
    }
    return tryParse({
      for (final e in json.entries)
        if (e.key != 'version') e.key: e.value,
      'criteria': certificateTemplateCriteria,
    });
  }

  /// [content] with this wording and its fields filled in. The name, scores,
  /// date and id come from [content]; the template adds nothing else.
  CertificateContent apply(CertificateContent content) => CertificateContent(
    id: content.id,
    issuedOn: content.issuedOn,
    scopeAr: content.scopeAr,
    scopeEn: content.scopeEn,
    learnerName: content.learnerName,
    scoreLines: content.scoreLines,
    titleAr: _fill(titleAr, content.scopeAr, content),
    titleEn: _fill(titleEn, content.scopeEn, content),
    lineAr: _fill(lineAr, content.scopeAr, content),
    lineEn: _fill(lineEn, content.scopeEn, content),
  );
}

(String, String)? _pair(Object? value) {
  if (value == null) return ('', '');
  if (value is! Map) return null;
  final ar = value['ar'], en = value['en'];
  if ((ar != null && ar is! String) || (en != null && en is! String)) {
    return null;
  }
  String tidy(Object? s) =>
      ((s as String?) ?? '').replaceAll(RegExp(r'\s+'), ' ').trim();
  return (tidy(ar), tidy(en));
}

bool _valid(String text, {required bool arabic}) {
  if (text.runes.length > _maxText || _forbidden.hasMatch(text)) return false;
  if (!(arabic ? _arabic : _latin).hasMatch(text)) return false;
  for (final m in _braces.allMatches(text)) {
    if (!certificateTemplateTokens.contains(m[1])) return false;
  }
  return !text.replaceAll(_braces, '').contains(RegExp(r'[{}]'));
}

String _fill(String text, String scope, CertificateContent content) =>
    text.replaceAllMapped(
      _braces,
      (m) => switch (m[1]) {
        'scope' => scope,
        'date' => content.dateText,
        'id' => content.id,
        _ => '',
      },
    );
