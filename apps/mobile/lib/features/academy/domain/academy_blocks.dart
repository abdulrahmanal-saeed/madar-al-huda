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
