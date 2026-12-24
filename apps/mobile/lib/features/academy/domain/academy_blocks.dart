/// The readable blocks of a lesson, in the learner's language.
library;

enum AcademyBlockKind { heading, paragraph, table, quote, listItem, note }

final class AcademyBlock {
  const AcademyBlock({required this.kind, required this.text, this.level = 2});
  final AcademyBlockKind kind;
  final String text;

  /// Heading depth 1–6 (clamped); unused by other kinds.
  final int level;
}

/// Blocks of [lesson] for [languageCode]. A lesson carries the Arabic and the
/// English article one after the other, each block tagged with its language;
/// only the learner's language is shown, and when the lesson has none in it,
/// the other language rather than nothing. Block types this build does not
/// know, and blocks without text, are skipped. Text is shown exactly as
/// published.
List<AcademyBlock> lessonBlocks(
  Map<String, Object?> lesson,
  String languageCode,
) {
  final raw = lesson['blocks'];
  if (raw is! List) return const [];
  List<AcademyBlock> pick(String language) {
    final out = <AcademyBlock>[];
    for (final block in raw) {
      if (block is! Map) continue;
      final tagged = block['language'];
      if (tagged is String && tagged != language) continue;
      final text = block['text'];
      final value = text is String
          ? text
          : text is Map && text[language] is String
          ? text[language] as String
          : null;
      if (value == null || value.trim().isEmpty) continue;
      final kind = switch (block['type']) {
        'heading' => AcademyBlockKind.heading,
        'paragraph' => AcademyBlockKind.paragraph,
        'table' => AcademyBlockKind.table,
        'quote' => AcademyBlockKind.quote,
        'list_item' => AcademyBlockKind.listItem,
        'note' => AcademyBlockKind.note,
        _ => null,
      };
      if (kind == null) continue;
      final level = block['level'];
      out.add(
        AcademyBlock(
          kind: kind,
          text: value,
          level: level is int ? level.clamp(1, 6) : 2,
        ),
      );
    }
    return out;
  }

  final wanted = pick(languageCode);
  return wanted.isNotEmpty ? wanted : pick(languageCode == 'ar' ? 'en' : 'ar');
}

/// A stretch of a paragraph: the lesson's own words, or a quotation in them.
typedef AcademyPart = ({
  String text,
  bool quotation,
  bool quran,
  String? source,
});

final _quotation = RegExp('﴿[^﴿﴾]+﴾|«[^«»]+»');

/// A saying of the Prophet is introduced by his honorific and a colon.
final _prophetSays = RegExp(r'ﷺ[^«».]{0,20}:$');

/// The place of a quotation, when it follows at once, and its full stop.
final _after = RegExp(
  r'\s*(\[[^\]\n]{2,80}\]|\([^()\n]{0,80}'
  '(?:البخاري|مسلم|رواه|أخرجه|متفق|الترمذي|أبو داود|النسائي|ابن ماجه)'
  r'[^()\n]{0,80}\))?\s*[.،؛]?',
);

/// Splits a paragraph at the verses and the Prophet's sayings it quotes, so
/// each can be set on its own. No word is added, dropped or moved: the parts
/// read in order are the paragraph. A short phrase mentioned in passing
/// stays in its sentence.
List<AcademyPart> splitQuotations(String text) {
  final parts = <AcademyPart>[];
  var taken = 0;
  for (final match in _quotation.allMatches(text)) {
    if (match.start < taken) continue;
    final quoted = match[0]!;
    final quran = quoted.startsWith('﴿');
    final lead = text.substring(taken, match.start).trimRight();
    final words = quoted.substring(1, quoted.length - 1).trim().split(' ');
    final quotes = quran
        ? words.length >= 5 || lead.endsWith(':')
        : words.length >= 3 && _prophetSays.hasMatch(lead);
    if (!quotes) continue;
    if (lead.trim().isNotEmpty) {
      parts.add((
        text: lead.trim(),
        quotation: false,
        quran: false,
        source: null,
      ));
    }
    final after = _after.matchAsPrefix(text, match.end)!;
    final source = after[1];
    // The full stop or comma that follows stays with the quotation.
    final mark = source == null
        ? after[0]!.trim()
        : after[0]!.substring(after[0]!.indexOf(source) + source.length).trim();
    parts.add((
      text: '$quoted$mark',
      quotation: true,
      quran: quran,
      source: source,
    ));
    taken = after.end;
  }
  final rest = text.substring(taken).trim();
  if (parts.isEmpty) {
    return [(text: text, quotation: false, quran: false, source: null)];
  }
  if (rest.isNotEmpty) {
    parts.add((text: rest, quotation: false, quran: false, source: null));
  }
  return parts;
}
