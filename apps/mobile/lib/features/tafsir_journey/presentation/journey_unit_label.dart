import 'package:material_ui/material_ui.dart';

import '../../../core/localization/numbers.dart';
import '../../quran/data/mushaf_edition.dart';
import '../domain/journey_content.dart';

String journeyText(BuildContext context, String ar, String en) =>
    Localizations.localeOf(context).languageCode == 'ar' ? ar : en;

String journeyNumber(BuildContext context, num value) =>
    decimalFormat(Localizations.localeOf(context).languageCode).format(value);

String journeyUnitNumber(BuildContext context, int order) {
  final number = journeyNumber(context, order);
  return journeyText(context, 'الوحدة $number', 'Unit $number');
}

({String title, String range}) journeyUnitLabel(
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
  return (title: title, range: range);
}
