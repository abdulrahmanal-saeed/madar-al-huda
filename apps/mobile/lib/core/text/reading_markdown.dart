import 'package:material_ui/material_ui.dart';

/// Safe textual Markdown subset for articles and episode texts: `#` headings,
/// `> ` quotes, `- ` bullets, `**bold**` and `*italic*`. No HTML, remote
/// embeds or executable links.
/// The entire body remains selectable, including quotes and list markers.
List<InlineSpan> readingSpans(String text, TextStyle base) {
  final spans = <InlineSpan>[];
  final emphasis = RegExp(r'(\*\*[^*\n]+\*\*|\*[^*\n]+\*)');
  final lines = text.split('\n');
  for (var index = 0; index < lines.length; index++) {
    var line = lines[index];
    var style = base;
    final heading = RegExp(r'^(#{1,6})\s+').firstMatch(line);
    if (heading != null) {
      line = line.substring(heading.end);
      style = base.copyWith(
        fontWeight: FontWeight.bold,
        fontSize:
            (base.fontSize ?? 16) + (heading.group(1)!.length < 3 ? 5 : 2),
      );
    } else if (line.startsWith('> ')) {
      line = '❝ ${line.substring(2)}';
      style = base.copyWith(fontStyle: FontStyle.italic);
    } else if (line.startsWith('- ') || line.startsWith('* ')) {
      line = '• ${line.substring(2)}';
    }
    var start = 0;
    for (final match in emphasis.allMatches(line)) {
      spans.add(
        TextSpan(text: line.substring(start, match.start), style: style),
      );
      final value = match.group(0)!;
      final bold = value.startsWith('**');
      final count = bold ? 2 : 1;
      spans.add(
        TextSpan(
          text: value.substring(count, value.length - count),
          style: bold
              ? style.copyWith(fontWeight: FontWeight.bold)
              : style.copyWith(fontStyle: FontStyle.italic),
        ),
      );
      start = match.end;
    }
    spans.add(
      TextSpan(
        text: line.substring(start) + (index == lines.length - 1 ? '' : '\n'),
        style: style,
      ),
    );
  }
  return spans;
}
