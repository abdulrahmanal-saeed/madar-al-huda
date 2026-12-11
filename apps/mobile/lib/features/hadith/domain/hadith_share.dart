import '../../../core/localization/numbers.dart';
import 'hadith_records.dart';

/// The line naming where a hadith's explanation, benefits, words and
/// translation come from, with the source's version when it has one.
/// [versionLabel] turns a version into words in the app's language.
List<String> hadithCreditLines(
  HadithRecord record,
  String language,
  String Function(String version) versionLabel,
) {
  final ids = <String>{
    if (record.text.exactly('en').isNotEmpty) record.translationSourceId,
    if (record.explanation.isNotEmpty) record.explanationSourceId,
    for (final b in record.benefits) b.sourceId,
    for (final w in record.words) w.sourceId,
  }..remove('');
  return [
    for (final source in record.sources)
      if (ids.contains(source.id))
        [
          source.credit.pick(language).isNotEmpty
              ? source.credit.pick(language)
              : source.name.pick(language),
          if (source.version.isNotEmpty) versionLabel(source.version),
        ].join(labelSeparator(language)),
  ];
}

/// Text for copy and share: the Arabic narration, the translation in the
/// app's language, the takhrij and references, and the credit lines. It
/// names the classical sources only; the publisher is credited as its terms
/// ask, in [credits].
String hadithShareText(
  HadithRecord record,
  String language, {
  required List<String> credits,
  String? number,
}) {
  final arabic = record.text.ar;
  final translation = language == 'ar' ? '' : record.text.exactly(language);
  final references = [
    for (final r in record.references)
      [
        r.book.pick(language),
        r.number,
        if (r.volume.isNotEmpty) r.volume,
        if (r.page.isNotEmpty) r.page,
      ].where((part) => part.isNotEmpty).join(' '),
  ].where((line) => line.isNotEmpty);
  final grades = [
    for (final g in record.gradings)
      [
        g.grade.pick(language),
        g.scholar.pick(language),
      ].where((part) => part.isNotEmpty).join(' — '),
  ].where((line) => line.isNotEmpty);
  return [
    ?number,
    arabic,
    translation,
    record.takhrij.pick(language),
    ...references,
    ...grades,
    if (translation.isNotEmpty) ...credits,
  ].where((part) => part.isNotEmpty).join('\n\n');
}

/// "1.4 MB" style sizes. Arabic gets Arabic-Indic digits, the Arabic decimal
/// mark and Arabic unit names.
String hadithByteSize(int bytes, String language) {
  final arabic = language == 'ar';
  String number(double value, int digits) {
    final text = value.toStringAsFixed(digits);
    if (!arabic) return text;
    return text
        .replaceAll('.', '٫')
        .replaceAllMapped(
          RegExp('[0-9]'),
          (m) => '٠١٢٣٤٥٦٧٨٩'[int.parse(m[0]!)],
        );
  }

  if (bytes < 1024) {
    return '${number(bytes.toDouble(), 0)} ${arabic ? 'بايت' : 'B'}';
  }
  if (bytes < 1024 * 1024) {
    return '${number(bytes / 1024, 0)} ${arabic ? 'ك.ب' : 'KB'}';
  }
  return '${number(bytes / (1024 * 1024), 1)} ${arabic ? 'م.ب' : 'MB'}';
}
