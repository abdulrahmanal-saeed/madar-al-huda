import 'hadith_search_text.dart';

/// A stretch of [text], marked when it matches the search.
typedef HadithTextSegment = ({String text, bool match});

/// Splits [text] so the words a search matched can be marked. Matching uses
/// the same folding as the index (tashkeel, hamza forms, attached particles,
/// prefixes), but the segments are always slices of the original text, so
/// what is shown is never altered.
List<HadithTextSegment> highlightSegments(String text, String query) {
  final terms = hadithSearchTerms(query);
  if (terms.isEmpty || text.isEmpty) return [(text: text, match: false)];
  final segments = <HadithTextSegment>[];
  final pending = StringBuffer();
  void flush(bool match) {
    if (pending.isEmpty) return;
    segments.add((text: pending.toString(), match: match));
    pending.clear();
  }

  var plain = StringBuffer();
  for (final part in _words(text)) {
    final isMatch =
        part.trim().isNotEmpty &&
        hadithIndexText(part)
            .split(' ')
            .any((form) => terms.any((term) => form.startsWith(term)));
    if (isMatch) {
      if (plain.isNotEmpty) {
        segments.add((text: plain.toString(), match: false));
        plain = StringBuffer();
      }
      segments.add((text: part, match: true));
    } else {
      plain.write(part);
    }
  }
  if (plain.isNotEmpty) segments.add((text: plain.toString(), match: false));
  flush(false);
  return segments;
}

/// Words and the whitespace between them, in order.
Iterable<String> _words(String text) =>
    RegExp(r'\s+|[^\s]+').allMatches(text).map((m) => m[0]!);

/// A window of [text] around the first match, at most [length] characters,
/// cut at word boundaries. Returns the text unchanged when it is short.
String hadithSnippet(String text, String query, {int length = 160}) {
  if (text.length <= length) return text;
  final segments = highlightSegments(text, query);
  var offset = 0;
  var firstMatch = -1;
  for (final segment in segments) {
    if (segment.match) {
      firstMatch = offset;
      break;
    }
    offset += segment.text.length;
  }
  if (firstMatch < 0) return '${text.substring(0, length).trimRight()}…';
  var start = (firstMatch - length ~/ 4).clamp(0, text.length);
  if (start > 0) {
    final space = text.indexOf(' ', start);
    if (space > 0 && space < firstMatch) start = space + 1;
  }
  var end = (start + length).clamp(0, text.length);
  if (end < text.length) {
    final space = text.lastIndexOf(' ', end);
    if (space > firstMatch) end = space;
  }
  return '${start > 0 ? '…' : ''}${text.substring(start, end).trim()}${end < text.length ? '…' : ''}';
}
