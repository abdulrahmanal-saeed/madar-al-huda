/// An excerpt for the daily card, without the source's footnote numbers. The
/// reader still uses the full source.
String hadithMatnPreview(String published) {
  final source = published.replaceAll(_footnoteMark, '');
  final matching = StringBuffer();
  final offsets = <int>[];
  for (var i = 0; i < source.length; i++) {
    final char = source[i];
    if (_matchingMarks.hasMatch(char)) continue;
    matching.write(char);
    offsets.add(i);
  }
  final text = matching.toString();
  var start = 0;
  final narrator = _narrator.matchAsPrefix(text);
  if (narrator != null) {
    start = _skipIntroducerEnd(text, narrator.end);
    start = _narratorAside.matchAsPrefix(text, start)?.end ?? start;
    start = _skipIntroducerEnd(text, start);
    start = _narratorSaid.matchAsPrefix(text, start)?.end ?? start;
    start = _skipIntroducerEnd(text, start);
    start = _propheticAttribution.matchAsPrefix(text, start)?.end ?? start;
    start = _skipIntroducerEnd(text, start);
  }

  final divine = _divineAttribution.matchAsPrefix(text, start);
  if (divine != null) start = _skipIntroducerEnd(text, divine.end);

  if (start == 0 || start >= offsets.length) return source;
  // Locate the excerpt in the source so the diacritics and wording survive.
  return source.substring(offsets[start]);
}

// «(1)» or «(١)» points at a footnote the card does not show.
final _footnoteMark = RegExp(r'\s*\(\s*[0-9٠-٩]{1,3}\s*\)');

// Some published text includes U+F020 from a legacy font before a blessing.
final _matchingMarks = RegExp(r'[\p{M}\p{Cf}\uF020ـ]', unicode: true);

// Start of a companion's report, ending at the narrator's blessing or speech
// punctuation. The bounded name also admits titles and parenthetical aliases.
final _narrator = RegExp(
  r'[\s:]*عن\s+[^«“"\r\n]{1,170}?\s+'
  r'(?:رضي\s+الله\s+عنه(?:ما|م|ن|ا)?(?=[\s،:.,–—-]|$)|(?:قالت?|يقول)\s*:)',
);

int _skipIntroducerEnd(String text, int start) =>
    _introPunctuation.matchAsPrefix(text, start)!.end;

final _introPunctuation = RegExp(r'[\s،,.:"«“(]*');
final _narratorSaid = RegExp(r'(?:(?:قالت?|يقول)\s*:\s*)+');

const _prophet = r'(?:رسول\s+الله|النب[يى])';
const _blessing = r'(?:[\s،,]*(?:صل[ىي]\s+الله\s+عليه\s+و\s*سلم|ﷺ))';
const _honor = r'(?:تبارك\s+و\s*تعالى|عز\s+و\s*جل|تعالى)';
const _fromLord =
    r'(?:[\s،,]+فيما\s+(?:يرويه?|يحكي|روى)\s+عن\s+(?:ربه|الله)'
    '(?:\\s+$_honor)?)?';

final _narratorAside = RegExp('-\\s*خادم\\s+$_prophet$_blessing?\\s*-');

// These forms must immediately follow the narrator, so a later speaker in a
// story can never displace the opening of its matn.
final _propheticAttribution = RegExp(
  '(?:(?:قال|سمعت|حدثنا|حدثني|حفظت\\s+من)\\s+$_prophet$_blessing?'
  r'(?:[\s،,]+(?:يقول|وهو\s+الصادق\s+المصدوق))?'
  '|(?:عن\\s+|أن\\s+)?$_prophet$_blessing?$_fromLord'
  r'[\s،,]+(?:أنه\s+)?(?:قال|يقول|حدث)'
  '|$_prophet$_blessing(?=\\s*(?::|كان\\s+فيمن\\s+كان\\s+قبلكم\\s)))'
  r'(?=[\s،:.,«“"(]|$)',
);

final _divineAttribution = RegExp(
  '(?:(?:قال|يقول)\\s+الله(?:\\s+$_honor)?'
  '|إن\\s+الله(?:\\s+$_honor)?\\s+(?:قال|يقول))\\s*:'
  '|قال\\s+الله\\s+(?!(?:$_honor|في|يوم)(?:\\s|\$))'
  r'(?=\p{L})',
  unicode: true,
);
