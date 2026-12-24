/// The `lesson` document of a journey session: one finished lesson, written
/// as a single connected text, in a small line-based markup
/// (`madar.lesson/1`). The app turns it into blocks it draws itself, so no
/// HTML and no web view is ever used, and a lesson that does not parse is
/// not shown at all: the session falls back to its older documents.
///
/// One directive a line:
///
/// ```text
/// @title Lesson title
/// @subtitle One line under the title
/// ## Section heading
/// ::quran 7:31          (the next line is the verse text, as released)
/// ::hadith bukhari:1957 | Label   (the next line is the hadith text)
/// - list item
/// [^1]: footnote text
/// any other line is a paragraph; [^1] marks a footnote, **x** is bold
/// ```
///
/// A `story` document is a lesson that also shows pictures and asks one or
/// more small questions. It is a kind of its own because an app that does not
/// know the two directives below refuses the whole text:
///
/// ```text
/// ::image 001-ab12cd34.webp | What the picture shows
/// ::quiz The question
/// - an answer
/// * the right answer
/// = said when the right answer is chosen
/// ```
library;

/// The two section headings with a set meaning. A practical step is
/// optional and a summary closes the lesson; both are drawn apart.
const lessonPracticeHeadings = {
  'تطبيق عملي اختياري',
  'Optional practical step',
  'مهمة النهارده',
};
const lessonSummaryHeadings = {'خلاصة الدرس', 'Summary'};

/// Longest lesson text the app draws, matching the server's limit for one
/// session document.
const lessonMaxLength = 100000;

enum LessonSection { body, practice, summary }

/// A run of words inside a paragraph or a list item.
sealed class LessonInline {
  const LessonInline();
}

class LessonText extends LessonInline {
  const LessonText(this.text, {this.bold = false});
  final String text;
  final bool bold;
}

/// A footnote marker, drawn as a small number that jumps to its note.
class LessonNoteRef extends LessonInline {
  const LessonNoteRef(this.number);
  final int number;
}

sealed class LessonBlock {
  const LessonBlock(this.section);
  final LessonSection section;
}

class LessonHeading extends LessonBlock {
  const LessonHeading(this.text, super.section);
  final String text;
}

class LessonParagraph extends LessonBlock {
  const LessonParagraph(this.parts, super.section);
  final List<LessonInline> parts;
}

class LessonList extends LessonBlock {
  const LessonList(this.items, super.section);
  final List<List<LessonInline>> items;
}

class LessonQuran extends LessonBlock {
  const LessonQuran({
    required this.surah,
    required this.ayah,
    required this.text,
    required LessonSection section,
  }) : super(section);
  final int surah;
  final int ayah;
  final String text;
}

class LessonHadith extends LessonBlock {
  const LessonHadith({
    required this.reference,
    required this.label,
    required this.text,
    required LessonSection section,
  }) : super(section);
  final String reference;
  final String label;
  final String text;
}

/// A picture of a story, by its file name in the journey's own folder.
class LessonPicture extends LessonBlock {
  const LessonPicture(this.file, this.description, super.section);
  final String file;

  /// What it shows, read by a screen reader and written in its place when it
  /// cannot be loaded.
  final String description;
}

class LessonQuestion extends LessonBlock {
  const LessonQuestion({
    required this.text,
    required this.answers,
    required this.right,
    required this.praise,
    required LessonSection section,
  }) : super(section);
  final String text;
  final List<String> answers;

  /// Place of the right answer in [answers].
  final int right;
  final String praise;
}

class LessonFootnote {
  const LessonFootnote(this.number, this.parts);
  final int number;
  final List<LessonInline> parts;
}

class LessonDocument {
  const LessonDocument({
    required this.title,
    required this.blocks,
    required this.footnotes,
    this.subtitle,
    this.story = false,
  });

  final String title;
  final String? subtitle;

  /// Whether this is a `story`: drawn larger, with its sources folded away.
  final bool story;
  final List<LessonBlock> blocks;
  final List<LessonFootnote> footnotes;

  /// Words in the lesson's own text, footnotes left out.
  int get wordCount {
    var count = 0;
    void add(String text) => count += text
        .split(RegExp(r'\s+'))
        .where((word) => word.isNotEmpty)
        .length;
    void inline(List<LessonInline> parts) {
      for (final part in parts) {
        if (part is LessonText) add(part.text);
      }
    }

    add(title);
    for (final block in blocks) {
      switch (block) {
        case LessonHeading(:final text):
          add(text);
        case LessonParagraph(:final parts):
          inline(parts);
        case LessonList(:final items):
          items.forEach(inline);
        case LessonQuran(:final text):
          add(text);
        case LessonHadith(:final text):
          add(text);
        case LessonPicture():
          break;
        case LessonQuestion(:final text, :final answers):
          add(text);
          answers.forEach(add);
      }
    }
    return count;
  }

  /// Reading minutes at a calm pace: Arabic is read more slowly, word for
  /// word, than English.
  int readingMinutes(String language) {
    final perMinute = language == 'ar' ? 130 : 200;
    final minutes = (wordCount / perMinute).round();
    return minutes < 1 ? 1 : minutes;
  }

  /// Parses [raw], or returns null when it is not a whole, well-formed
  /// lesson: no title, an unknown directive, a footnote marker with no
  /// note, a note no marker points to, or anything shaped like a link or
  /// a tag. A half-drawn lesson is worse than the older session text.
  ///
  /// Pictures and questions are read only when [story] is set.
  static LessonDocument? parse(String raw, {bool story = false}) {
    if (raw.isEmpty || raw.length > lessonMaxLength) return null;
    if (_unsafe.hasMatch(raw)) return null;
    final lines = raw.replaceAll('\r\n', '\n').split('\n');
    String? title;
    String? subtitle;
    final blocks = <LessonBlock>[];
    final notes = <int, List<LessonInline>>{};
    var section = LessonSection.body;
    var i = 0;
    String? nextLine() {
      if (i >= lines.length) return null;
      final line = lines[i++].trim();
      return line.isEmpty ? null : line;
    }

    while (i < lines.length) {
      final line = lines[i++].trimRight();
      if (line.trim().isEmpty) continue;
      if (line.startsWith('@title ')) {
        if (title != null) return null;
        title = line.substring(7).trim();
        continue;
      }
      if (line.startsWith('@subtitle ')) {
        subtitle = line.substring(10).trim();
        continue;
      }
      if (line.startsWith('## ')) {
        final text = line.substring(3).trim();
        if (text.isEmpty) return null;
        section = lessonPracticeHeadings.contains(text)
            ? LessonSection.practice
            : lessonSummaryHeadings.contains(text)
            ? LessonSection.summary
            : LessonSection.body;
        blocks.add(LessonHeading(text, section));
        continue;
      }
      if (_quran.firstMatch(line) case final m?) {
        final text = nextLine();
        final surah = int.parse(m[1]!);
        final ayah = int.parse(m[2]!);
        if (text == null || surah < 1 || surah > 114 || ayah < 1) return null;
        blocks.add(
          LessonQuran(surah: surah, ayah: ayah, text: text, section: section),
        );
        continue;
      }
      if (_hadith.firstMatch(line) case final m?) {
        final text = nextLine();
        if (text == null) return null;
        blocks.add(
          LessonHadith(
            reference: m[1]!,
            label: m[2]!.trim(),
            text: text,
            section: section,
          ),
        );
        continue;
      }
      if (story) {
        if (_image.firstMatch(line) case final m?) {
          blocks.add(LessonPicture(m[1]!, m[2]!.trim(), section));
          continue;
        }
        if (line.startsWith('::quiz ')) {
          final question = _question(line, nextLine, section);
          if (question == null) return null;
          blocks.add(question);
          continue;
        }
      }
      if (line.startsWith('::') || line.startsWith('@')) return null;
      if (_note.firstMatch(line) case final m?) {
        final number = int.parse(m[1]!);
        if (notes.containsKey(number)) return null;
        notes[number] = _inline(m[2]!.trim());
        continue;
      }
      if (line.startsWith('- ')) {
        final item = _inline(line.substring(2).trim());
        if (blocks.lastOrNull case LessonList(:final items, section: final s)
            when s == section) {
          items.add(item);
        } else {
          blocks.add(LessonList([item], section));
        }
        continue;
      }
      blocks.add(LessonParagraph(_inline(line.trim()), section));
    }
    if (title == null || title.isEmpty || blocks.isEmpty) return null;
    final used = <int>{
      for (final block in blocks)
        for (final part in switch (block) {
          LessonParagraph(:final parts) => parts,
          LessonList(:final items) => items.expand((item) => item),
          _ => const <LessonInline>[],
        })
          if (part is LessonNoteRef) part.number,
    };
    if (used.length != notes.length || !used.every(notes.containsKey)) {
      return null;
    }
    final numbers = notes.keys.toList()..sort();
    return LessonDocument(
      title: title,
      subtitle: subtitle,
      story: story,
      blocks: List.unmodifiable(blocks),
      footnotes: List.unmodifiable([
        for (final n in numbers) LessonFootnote(n, notes[n]!),
      ]),
    );
  }

  /// A question: two to four answers, one of them marked right, then the
  /// words said for it.
  static LessonQuestion? _question(
    String line,
    String? Function() nextLine,
    LessonSection section,
  ) {
    final answers = <String>[];
    int? right;
    while (true) {
      final next = nextLine();
      if (next == null || next.length < 3 || next[1] != ' ') return null;
      final words = next.substring(2).trim();
      if (words.isEmpty) return null;
      switch (next[0]) {
        case '-':
          answers.add(words);
        case '*':
          if (right != null) return null;
          right = answers.length;
          answers.add(words);
        case '=':
          final text = line.substring(7).trim();
          if (text.isEmpty ||
              right == null ||
              answers.length < 2 ||
              answers.length > 4) {
            return null;
          }
          return LessonQuestion(
            text: text,
            answers: List.unmodifiable(answers),
            right: right,
            praise: words,
            section: section,
          );
        default:
          return null;
      }
    }
  }

  static final _image = RegExp(
    r'^::image ([a-z0-9][a-z0-9-]{0,62}\.(?:webp|jpg|png)) \| (.+)$',
  );
  static final _quran = RegExp(r'^::quran (\d{1,3}):(\d{1,3})$');
  static final _hadith = RegExp(r'^::hadith ([a-z]+:[0-9a-z]+) \| (.+)$');
  static final _note = RegExp(r'^\[\^(\d{1,3})\]: (.+)$');

  /// Links and tags have no place in a lesson's words: the related
  /// material comes after the lesson, from the session's own references.
  static final _unsafe = RegExp(
    r'<\s*/?\s*[a-zA-Z]|https?://|javascript:|\]\(',
    caseSensitive: false,
  );

  static final _marks = RegExp(r'\[\^(\d{1,3})\]|\*\*(.+?)\*\*');

  static List<LessonInline> _inline(String text) {
    final parts = <LessonInline>[];
    var at = 0;
    for (final m in _marks.allMatches(text)) {
      if (m.start > at) parts.add(LessonText(text.substring(at, m.start)));
      if (m[1] case final n?) {
        parts.add(LessonNoteRef(int.parse(n)));
      } else {
        parts.add(LessonText(m[2]!, bold: true));
      }
      at = m.end;
    }
    if (at < text.length) parts.add(LessonText(text.substring(at)));
    return List.unmodifiable(parts);
  }
}
