import 'package:intl/intl.dart';

/// The locale used for numbers: Arabic text shows Arabic-Indic digits
/// (٠١٢…), matching the dates and times, instead of intl's default Latin
/// digits for plain `ar`.
String numberLocale(String language) =>
    language == 'ar' || language.startsWith('ar-') || language.startsWith('ar_')
    ? 'ar_EG'
    : language;

/// Grouped decimal numbers in the app's language.
NumberFormat decimalFormat(String language) =>
    NumberFormat.decimalPattern(numberLocale(language));

/// A large figure as it is shown: a lone Arabic zero (٠) is a dot and reads
/// as a fault, so it becomes a dash. Give screen readers [formatted] itself.
String bigFigure(String formatted) =>
    _arabicZero.hasMatch(formatted) ? '—' : formatted;

final _arabicZero = RegExp(
  '^[٪%\\s\u061C\u200E\u200F]*٠[٪%\\s\u061C\u200E\u200F]*\$',
);

/// Joins short labels shown on one line. In Arabic a middle dot next to
/// Arabic-Indic digits reads as a zero (٠): "١٧ · ١٢٠" looks like "١٧٠١٢٠".
/// Arabic text uses the Arabic comma instead; other languages keep the dot.
String joinLabels(String language, Iterable<String> parts) =>
    parts.join(labelSeparator(language));

/// The separator between short labels on one line: an Arabic comma in
/// Arabic, a middle dot elsewhere. See [joinLabels].
String labelSeparator(String language) =>
    numberLocale(language) == 'ar_EG' ? '، ' : ' · ';

/// Replaces Latin digits in [text] with Arabic-Indic ones for Arabic, and
/// the Latin letter that tells apart two narrations of one number («49a») with
/// the Arabic one.
String localizedDigits(String text, String language) =>
    numberLocale(language) == 'ar_EG'
    ? text
          .replaceAllMapped(
            RegExp(r'(?<=[0-9])[a-k](?![A-Za-z0-9])'),
            (match) => _narrationLetters[match[0]!.codeUnitAt(0) - 0x61],
          )
          .replaceAllMapped(
            RegExp('[0-9]'),
            (match) => '٠١٢٣٤٥٦٧٨٩'[int.parse(match[0]!)],
          )
    : text;

/// The letters in the Arabic counting order, for a, b, c and so on.
const _narrationLetters = [
  'أ',
  'ب',
  'ج',
  'د',
  'هـ',
  'و',
  'ز',
  'ح',
  'ط',
  'ي',
  'ك',
];
