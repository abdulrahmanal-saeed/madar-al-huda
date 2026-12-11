import 'package:material_ui/material_ui.dart';

import '../../../core/localization/numbers.dart';
import '../../quran/data/mushaf_edition.dart';
import '../domain/journey_content.dart';

String journeyText(BuildContext context, String ar, String en) =>
    Localizations.localeOf(context).languageCode == 'ar' ? ar : en;

String journeyNumber(BuildContext context, num value) =>
    decimalFormat(Localizations.localeOf(context).languageCode).format(value);

/// Short labels shown on one line, joined so that no middle dot sits next
/// to Arabic-Indic digits (see [joinLabels]).
String journeyJoin(BuildContext context, Iterable<String> parts) =>
    joinLabels(Localizations.localeOf(context).languageCode, parts);

String journeyUnitNumber(BuildContext context, int order) {
  final number = journeyNumber(context, order);
  return journeyText(context, 'الوحدة $number', 'Unit $number');
}

/// A unit's display label: its topic or surah, its verse range, and the
/// opening words of its first verse, which set apart units of one surah.
typedef JourneyUnitLabel = ({String title, String range, String opening});

/// The first [words] words of the verse at [index], taken from the Mushaf
/// text itself, without an opening basmala or waqf marks.
String journeyOpeningWords(MushafEdition edition, int index, {int words = 4}) {
  final verse = edition.verses[index];
  final text = MushafEdition.withoutOpeningBasmala(
    verse.text,
    edition.openingBasmala(verse.ref.surah, verse.ref.ayah),
  );
  final letters = RegExp(r'[\u0621-\u064A\u0671-\u06D3]');
  final tokens = [
    for (final token in text.trim().split(RegExp(r'\s+')))
      if (letters.hasMatch(token)) token,
  ];
  final opening = tokens.take(words).join(' ');
  return tokens.length > words ? '$opening…' : opening;
}

JourneyUnitLabel journeyUnitLabel(
  BuildContext context,
  MushafEdition edition,
  int start,
  int end, {
  JourneyTitle? topic,
}) {
  final first = edition.verses[start].ref;
  final last = edition.verses[end - 1].ref;
  final language = Localizations.localeOf(context).languageCode;
  final firstSurah = edition.surahs[first.surah - 1].name(language);
  final lastSurah = edition.surahs[last.surah - 1].name(language);
  final from = journeyNumber(context, first.ayah);
  final to = journeyNumber(context, last.ayah);
  final sameSurah = first.surah == last.surah;
  final title = topic == null
      ? sameSurah
            ? journeyText(context, 'سورة $firstSurah', firstSurah)
            : journeyText(
                context,
                '$firstSurah إلى $lastSurah',
                '$firstSurah to $lastSurah',
              )
      : journeyText(context, topic.ar, topic.en);
  final range = sameSurah
      ? first.ayah == last.ayah
            ? journeyText(
                context,
                '$firstSurah، الآية $from',
                '$firstSurah · verse $from',
              )
            : journeyText(
                context,
                '$firstSurah، من الآية $from إلى $to',
                '$firstSurah · verses $from–$to',
              )
      : journeyText(
          context,
          'من $firstSurah، الآية $from، إلى $lastSurah، الآية $to',
          'From $firstSurah $from to $lastSurah $to',
        );
  return (
    title: title,
    range: range,
    opening: journeyOpeningWords(edition, start),
  );
}
