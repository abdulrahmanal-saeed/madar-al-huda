/// Reads a published hadith grade into a structured level.
///
/// The publisher's wording is kept exactly as given ([HadithGradeReading.original])
/// and is what the app shows. The level only decides the chip's colour and
/// filters, so the rules below are explicit phrase matches, never substring
/// checks: «غير صحيح» or "not authentic" must never read as authentic, and
/// «إسناده صحيح» judges the chain, not the whole hadith.
library;

enum HadithGradeLevel {
  sahih,
  hasanSahih,
  sahihLighayrihi,
  hasan,
  hasanLighayrihi,
  daif,
  daifJiddan,
  mawdu,

  /// Scholars' gradings conflict, or the text says the grade is disputed.
  disputed,

  /// No grade was given (empty, or only a takhrij such as «متفق عليه»).
  unspecified,

  /// Wording the app does not recognise, a negation, or a chain-only
  /// judgement. Shown as written, with a neutral colour.
  needsReview,
}

/// The colour family a grade chip uses.
enum HadithGradeTone { authentic, good, weak, neutral }

final class HadithGradeReading {
  const HadithGradeReading(this.original, this.level, {this.isnadOnly = false});

  /// The grade exactly as the source published it.
  final String original;
  final HadithGradeLevel level;

  /// The wording judges the chain («إسناده صحيح»), not the hadith itself.
  final bool isnadOnly;

  HadithGradeTone get tone => switch (level) {
    HadithGradeLevel.sahih ||
    HadithGradeLevel.hasanSahih ||
    HadithGradeLevel.sahihLighayrihi => HadithGradeTone.authentic,
    HadithGradeLevel.hasan ||
    HadithGradeLevel.hasanLighayrihi => HadithGradeTone.good,
    HadithGradeLevel.daif ||
    HadithGradeLevel.daifJiddan ||
    HadithGradeLevel.mawdu => HadithGradeTone.weak,
    HadithGradeLevel.disputed ||
    HadithGradeLevel.unspecified ||
    HadithGradeLevel.needsReview => HadithGradeTone.neutral,
  };

  @override
  String toString() =>
      'HadithGradeReading($level${isnadOnly ? ', isnad' : ''}: $original)';
}

/// Whole phrases, after [_fold], that name one grade.
const Map<String, HadithGradeLevel> _phrases = {
  // صحيح
  'صحيح': HadithGradeLevel.sahih,
  'sahih': HadithGradeLevel.sahih,
  'saheeh': HadithGradeLevel.sahih,
  'authentic': HadithGradeLevel.sahih,
  // حسن صحيح
  'حسن صحيح': HadithGradeLevel.hasanSahih,
  'hasan sahih': HadithGradeLevel.hasanSahih,
  'hasan saheeh': HadithGradeLevel.hasanSahih,
  // صحيح لغيره
  'صحيح لغيره': HadithGradeLevel.sahihLighayrihi,
  'sahih li ghayrihi': HadithGradeLevel.sahihLighayrihi,
  'sahih lighayrihi': HadithGradeLevel.sahihLighayrihi,
  'sahih li ghairihi': HadithGradeLevel.sahihLighayrihi,
  'sahih lighairihi': HadithGradeLevel.sahihLighayrihi,
  // حسن
  'حسن': HadithGradeLevel.hasan,
  'hasan': HadithGradeLevel.hasan,
  'good': HadithGradeLevel.hasan,
  'sound': HadithGradeLevel.hasan,
  // حسن لغيره
  'حسن لغيره': HadithGradeLevel.hasanLighayrihi,
  'hasan li ghayrihi': HadithGradeLevel.hasanLighayrihi,
  'hasan lighayrihi': HadithGradeLevel.hasanLighayrihi,
  'hasan li ghairihi': HadithGradeLevel.hasanLighayrihi,
  'hasan lighairihi': HadithGradeLevel.hasanLighayrihi,
  // ضعيف
  'ضعيف': HadithGradeLevel.daif,
  'weak': HadithGradeLevel.daif,
  'daif': HadithGradeLevel.daif,
  'daeef': HadithGradeLevel.daif,
  'dhaif': HadithGradeLevel.daif,
  'dhaeef': HadithGradeLevel.daif,
  // ضعيف جدا
  'ضعيف جدا': HadithGradeLevel.daifJiddan,
  'very weak': HadithGradeLevel.daifJiddan,
  'daif jiddan': HadithGradeLevel.daifJiddan,
  'daif jidda': HadithGradeLevel.daifJiddan,
  // موضوع
  'موضوع': HadithGradeLevel.mawdu,
  'mawdu': HadithGradeLevel.mawdu,
  'mawdoo': HadithGradeLevel.mawdu,
  'fabricated': HadithGradeLevel.mawdu,
  'forged': HadithGradeLevel.mawdu,
  // مختلف في درجته
  'مختلف في درجته': HadithGradeLevel.disputed,
  'مختلف فيه': HadithGradeLevel.disputed,
  'disputed': HadithGradeLevel.disputed,
  'grade disputed': HadithGradeLevel.disputed,
};

/// Words that turn a grade into its opposite or into doubt.
const _negations = {
  'غير', 'ليس', 'لا', 'لم', 'not', 'non', 'no', 'isnt', 'unauthentic', //
  'inauthentic', 'unsound', 'unreliable',
};

/// Words that judge the chain only.
const _isnadWords = {
  'اسناده', 'اسنادها', 'اسناد', 'سنده', 'سندها', 'اسانيده', //
  'isnad', 'chain', 'sanad',
};

/// Takhrij wording: where the hadith is recorded, not how strong it is.
const _takhrij = {
  'متفق عليه',
  'agreed upon',
  'muttafaq alayh',
  'muttafaqun alayh',
};
const _takhrijStarts = [
  'رواه ',
  'اخرجه ',
  'اخرجاه ',
  'رواه',
  'narrated by ',
  'reported by ',
  'recorded by ',
  'collected by ',
];

final _diacritics = RegExp(
  '[\\u0610-\\u061A\\u064B-\\u065F\\u0670\\u06D6-\\u06ED\\u0640]',
);
final _punctuation = RegExp('[.,;:!?؟،؛«»“”"\\[\\]{}*]');

/// Apostrophes inside transliterations: "da'if" is "daif".
final _apostrophes = RegExp('[\'’‘`ʿʾ]');
final _space = RegExp(r'\s+');

String _fold(String text) {
  var value = text
      .toLowerCase()
      .replaceAll(_diacritics, '')
      .replaceAll(_apostrophes, '')
      .replaceAll(RegExp('[أإآٱ]'), 'ا')
      .replaceAll('ى', 'ي')
      .replaceAll('ة', 'ه')
      .replaceAll(_punctuation, ' ')
      .replaceAll('ā', 'a')
      .replaceAll('ī', 'i')
      .replaceAll('ū', 'u')
      .replaceAll('ḥ', 'h')
      .replaceAll('ḍ', 'd')
      .replaceAll('ṣ', 's');
  value = value.replaceAll(_space, ' ').trim();
  return value;
}

bool _isTakhrij(String part) =>
    _takhrij.contains(part) ||
    _takhrijStarts.any((start) => part.startsWith(start));

/// Reads [original] as a grade. Never throws.
HadithGradeReading readHadithGrade(String original) {
  final folded = _fold(original);
  if (folded.isEmpty) {
    return HadithGradeReading(original, HadithGradeLevel.unspecified);
  }
  final words = folded.split(' ').toSet();
  if (words.any(_isnadWords.contains)) {
    return HadithGradeReading(
      original,
      HadithGradeLevel.needsReview,
      isnadOnly: true,
    );
  }
  if (words.any(_negations.contains)) {
    return HadithGradeReading(original, HadithGradeLevel.needsReview);
  }
  final whole = _phrases[folded];
  if (whole != null) return HadithGradeReading(original, whole);

  // Compound wording: «صحيح - متفق عليه», "Sahih (Authentic)", «صحيح / حسن».
  final parts = folded
      .split(RegExp(r'\s*(?:[-–—/()|]|\band\b)\s*'))
      .map((part) => part.trim())
      .where((part) => part.isNotEmpty && !_isTakhrij(part))
      .toList();
  if (parts.isEmpty) {
    return HadithGradeReading(original, HadithGradeLevel.unspecified);
  }
  final levels = <HadithGradeLevel>{};
  for (final part in parts) {
    final level = _phrases[part];
    if (level == null) {
      return HadithGradeReading(original, HadithGradeLevel.needsReview);
    }
    levels.add(level);
  }
  return HadithGradeReading(
    original,
    levels.length == 1 ? levels.single : HadithGradeLevel.disputed,
  );
}
