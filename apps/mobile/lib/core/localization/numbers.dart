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

/// Joins short labels shown on one line. In Arabic a middle dot next to
/// Arabic-Indic digits reads as a zero (٠): "١٧ · ١٢٠" looks like "١٧٠١٢٠".
/// Arabic text uses the Arabic comma instead; other languages keep the dot.
String joinLabels(String language, Iterable<String> parts) =>
    parts.join(labelSeparator(language));

/// The separator between short labels on one line: an Arabic comma in
/// Arabic, a middle dot elsewhere. See [joinLabels].
String labelSeparator(String language) =>
    numberLocale(language) == 'ar_EG' ? '، ' : ' · ';

/// Replaces Latin digits in [text] with Arabic-Indic ones for Arabic.
String localizedDigits(String text, String language) =>
    numberLocale(language) == 'ar_EG'
    ? text.replaceAllMapped(
        RegExp('[0-9]'),
        (match) => '٠١٢٣٤٥٦٧٨٩'[int.parse(match[0]!)],
      )
    : text;
