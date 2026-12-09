/// Turns the published tafsir HTML into renderable runs with a strict
/// allow-list.
///
/// The stored text uses a small tag set (`div`, `p`, `span`, `h2`, `h3`). This
/// parser keeps those and drops every other tag, so no script, style, image,
/// event handler or external URL can reach the widget tree. It never rewrites
/// the words: only the markup is interpreted.
library;

/// One styled run inside a paragraph.
final class TafsirRun {
  const TafsirRun(
    this.text, {
    this.bold = false,
    this.italic = false,
    this.rtl = false,
    this.ltr = false,
  });

  final String text;
  final bool bold;
  final bool italic;

  /// A Qur'an quotation or an Arabic snippet inside an English passage.
  final bool rtl;

  /// An English snippet inside an Arabic passage.
  final bool ltr;
}

/// One paragraph or heading.
final class TafsirBlock {
  const TafsirBlock({
    required this.runs,
    this.level = 0,
    this.listItem = false,
  });

  final List<TafsirRun> runs;

  /// 2 or 3 for a heading, 0 for body text.
  final int level;
  final bool listItem;

  String get text => runs.map((run) => run.text).join();

  bool get isEmpty => text.trim().isEmpty;
}

const _blockTags = {
  'p',
  'div',
  'blockquote',
  'li',
  'ul',
  'ol',
  'table',
  'tr',
  'td',
  'th',
  'section',
  'article',
  'h1',
  'h2',
  'h3',
  'h4',
  'h5',
  'h6',
  'hr',
};

const _boldTags = {'b', 'strong'};
const _italicTags = {'i', 'em'};

/// Parses a stored passage into blocks. Unknown tags are dropped.
List<TafsirBlock> parseTafsirHtml(String html) {
  final blocks = <TafsirBlock>[];
  final runs = <TafsirRun>[];
  var text = StringBuffer();
  var bold = 0;
  var italic = 0;
  var heading = 0;
  var listItem = false;
  var rtl = 0;
  var ltr = 0;
  var skip = 0;

  void emit() {
    if (text.isEmpty) return;
    runs.add(
      TafsirRun(
        text.toString(),
        bold: bold > 0,
        italic: italic > 0,
        rtl: rtl > 0,
        ltr: ltr > 0,
      ),
    );
    text = StringBuffer();
  }

  void flush({int? level}) {
    emit();
    if (runs.isNotEmpty && runs.any((run) => run.text.trim().isNotEmpty)) {
      blocks.add(
        TafsirBlock(
          runs: _mergeRuns(runs),
          level: level ?? heading,
          listItem: listItem,
        ),
      );
    }
    runs.clear();
  }

  final pattern = RegExp(r'<[^>]{0,400}>');
  final head = RegExp(r'^<\s*(/?)\s*([a-zA-Z0-9]+)');
  var offset = 0;
  for (final match in pattern.allMatches(html)) {
    if (match.start > offset && skip == 0) {
      text.write(_decodeEntities(html.substring(offset, match.start)));
    }
    offset = match.end;
    final tag = match.group(0)!;
    final parsed = head.firstMatch(tag);
    if (parsed == null) continue;
    final closing = parsed.group(1) == '/';
    final name = parsed.group(2)!.toLowerCase();
    var attributes = tag.substring(parsed.end);
    if (attributes.endsWith('>')) {
      attributes = attributes.substring(0, attributes.length - 1);
    }

    // Script and style content is never text the reader should see.
    if (name == 'script' || name == 'style') {
      if (!closing) {
        skip++;
      } else if (skip > 0) {
        skip--;
      }
      continue;
    }
    if (skip > 0) continue;

    if (name == 'br') {
      text.write('\n');
      continue;
    }
    if (_boldTags.contains(name)) {
      emit();
      bold += closing ? -1 : 1;
      if (bold < 0) bold = 0;
      continue;
    }
    if (_italicTags.contains(name)) {
      emit();
      italic += closing ? -1 : 1;
      if (italic < 0) italic = 0;
      continue;
    }
    if (name == 'span') {
      final direction = _directionOf(attributes);
      if (direction == null) continue;
      emit();
      if (closing) {
        if (direction == 'rtl') rtl--;
        if (direction == 'ltr') ltr--;
        if (rtl < 0) rtl = 0;
        if (ltr < 0) ltr = 0;
      } else {
        if (direction == 'rtl') rtl++;
        if (direction == 'ltr') ltr++;
      }
      continue;
    }
    if (name == 'hr') {
      flush();
      continue;
    }
    if (_blockTags.contains(name)) {
      if (closing) {
        flush();
        if (heading > 0) heading = 0;
        if (name == 'li') listItem = false;
      } else {
        flush();
        if (RegExp(r'^h([1-6])$').hasMatch(name)) {
          heading = int.parse(name.substring(1));
        }
        if (name == 'li') listItem = true;
      }
      continue;
    }
    // Everything else is dropped; the text around it is kept.
  }
  if (offset < html.length && skip == 0) {
    text.write(_decodeEntities(html.substring(offset)));
  }
  flush();
  return blocks.where((block) => !block.isEmpty).toList(growable: false);
}

List<TafsirRun> _mergeRuns(List<TafsirRun> runs) {
  final merged = <TafsirRun>[];
  for (final run in runs) {
    if (merged.isNotEmpty &&
        merged.last.bold == run.bold &&
        merged.last.italic == run.italic &&
        merged.last.rtl == run.rtl &&
        merged.last.ltr == run.ltr) {
      final last = merged.removeLast();
      merged.add(
        TafsirRun(
          last.text + run.text,
          bold: run.bold,
          italic: run.italic,
          rtl: run.rtl,
          ltr: run.ltr,
        ),
      );
    } else {
      merged.add(run);
    }
  }
  return merged;
}

String? _directionOf(String attributes) {
  final dir = RegExp(
    r'''\bdir\s*=\s*("([^"]*)"|'([^']*)'|([^\s>]+))''',
    caseSensitive: false,
  ).firstMatch(attributes);
  if (dir != null) {
    final value = (dir.group(2) ?? dir.group(3) ?? dir.group(4) ?? '')
        .toLowerCase();
    if (value == 'rtl' || value == 'ltr') return value;
  }
  final classes = RegExp(
    r'''\bclass\s*=\s*("([^"]*)"|'([^']*)'|([^\s>]+))''',
    caseSensitive: false,
  ).firstMatch(attributes);
  if (classes == null) return null;
  final value = (classes.group(2) ?? classes.group(3) ?? classes.group(4) ?? '')
      .toLowerCase();
  final tokens = value.split(RegExp(r'\s+')).toSet();
  // The source marks Qur'anic quotations with these classes; the rest of an
  // English passage is Latin. A truncated/odd lang attribute is never used to
  // decide direction.
  if (tokens.contains('ar') || tokens.contains('qpc-hafs')) return 'rtl';
  return null;
}

/// Plain text of a stored passage, for copy, share and search excerpts.
String tafsirPlainText(String html) =>
    parseTafsirHtml(html).map((block) => block.text).join('\n\n').trim();

const _namedEntities = {
  'amp': '&',
  'lt': '<',
  'gt': '>',
  'quot': '"',
  'apos': "'",
  'nbsp': '\u00a0',
  'hellip': '…',
  'mdash': '—',
  'ndash': '–',
  'lsquo': '\u2018',
  'rsquo': '\u2019',
  'ldquo': '\u201c',
  'rdquo': '\u201d',
  'shy': '\u00ad',
};

String _decodeEntities(String value) {
  if (!value.contains('&')) return value;
  return value.replaceAllMapped(
    RegExp(r'&(#x[0-9a-fA-F]+|#[0-9]+|[a-zA-Z][a-zA-Z0-9]*);'),
    (match) {
      final body = match.group(1)!;
      if (body.startsWith('#x') || body.startsWith('#X')) {
        final code = int.tryParse(body.substring(2), radix: 16);
        return _fromCodePoint(code) ?? match.group(0)!;
      }
      if (body.startsWith('#')) {
        final code = int.tryParse(body.substring(1));
        return _fromCodePoint(code) ?? match.group(0)!;
      }
      return _namedEntities[body.toLowerCase()] ?? match.group(0)!;
    },
  );
}

String? _fromCodePoint(int? code) {
  if (code == null || code < 0x20 || code > 0x10ffff) return null;
  if (code >= 0xd800 && code <= 0xdfff) return null;
  return String.fromCharCode(code);
}
