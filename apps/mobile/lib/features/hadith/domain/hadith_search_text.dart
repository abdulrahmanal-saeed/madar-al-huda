/// Search keys for hadith text. Only index columns use these; the original
/// text is never changed.
library;

import '../../../core/localization/search_text.dart';

final _marks = RegExp(r'\p{M}', unicode: true);
final _nonWord = RegExp(r'[^\p{L}\p{N}\s]', unicode: true);
final _space = RegExp(r'\s+');
final _apostrophes = RegExp("['’‘`ʿʾ]");
const _transliteration = {
  'ṣ': 's', 'ḥ': 'h', 'ḍ': 'd', 'ṭ': 't', 'ẓ': 'z', 'ḳ': 'k', 'ġ': 'g', //
  'Ṣ': 's', 'Ḥ': 'h', 'Ḍ': 'd', 'Ṭ': 't', 'Ẓ': 'z',
};

/// Folds tashkeel, tatweel, alef and hamza forms, ى/ي, ة/ه, Latin case and
/// accents, and the Arabic article, then keeps letters and digits only.
String normalizeHadithSearch(String text) {
  final latin = StringBuffer();
  for (final rune in text.runes) {
    final char = String.fromCharCode(rune);
    latin.write(_transliteration[char] ?? char);
  }
  final bare = latin
      .toString()
      .replaceAll(_apostrophes, '')
      .replaceAll(_marks, '')
      .replaceAll('ـ', '')
      .replaceAll('ی', 'ي')
      .replaceAll('ک', 'ك')
      .replaceAll(_nonWord, ' ')
      .replaceAll(_space, ' ');
  return normalizeSearch(bare)
      .replaceAll(_nonWord, ' ')
      .replaceAll(_space, ' ')
      .trim();
}

/// Words of a query, normalised, without duplicates.
List<String> hadithSearchTerms(String query) => [
  ...{
    for (final word in normalizeHadithSearch(query).split(' '))
      if (word.isNotEmpty) word,
  },
];

/// An FTS4 MATCH expression: every term must appear, each as a prefix.
/// Returns null when the query has no searchable words.
String? hadithFtsQuery(String query, {String? column}) {
  final terms = hadithSearchTerms(query);
  if (terms.isEmpty) return null;
  return terms
      .map((term) => column == null ? '$term*' : '$column:$term*')
      .join(' ');
}

/// Arabic proclitics that join the next word: «وال», «فال», «بال», «كال»,
/// «لل», and a leading «و» or «ف».
final _articlePrefix = RegExp('^(?:[وف]?[بك]?ال|[وف]?لل)');
final _conjunction = RegExp('^[وف]');

/// Index text: [normalizeHadithSearch] plus each Arabic word without its
/// joined particles, so «النيات» finds «بالنيات» and «الرحمن» finds
/// «والرحمن». Used for index columns only, never for display.
String hadithIndexText(String text) {
  final normalized = normalizeHadithSearch(text);
  final extra = <String>{};
  for (final word in normalized.split(' ')) {
    if (word.length < 4) continue;
    final article = _articlePrefix.firstMatch(word);
    if (article != null && word.length - article.end >= 2) {
      extra.add(word.substring(article.end));
    }
    if (_conjunction.hasMatch(word) && word.length > 3) {
      extra.add(word.substring(1));
    }
  }
  extra.removeAll(normalized.split(' '));
  return extra.isEmpty ? normalized : '$normalized ${extra.join(' ')}';
}
