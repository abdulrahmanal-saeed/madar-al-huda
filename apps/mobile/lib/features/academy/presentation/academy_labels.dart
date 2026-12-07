import 'package:material_ui/material_ui.dart';

import '../../../core/localization/generated/app_localizations.dart';

/// Names of the three levels and ten subjects. These are interface labels;
/// lesson text always comes from the published lesson itself.
String academyLevelTitle(AppLocalizations l10n, String level) =>
    switch (level) {
      'FND' => l10n.academyLevelFND,
      'INT' => l10n.academyLevelINT,
      'ADV' => l10n.academyLevelADV,
      _ => level,
    };

/// The level name without the word «level», for tight places.
String academyLevelShortTitle(AppLocalizations l10n, String level) =>
    switch (level) {
      'FND' => l10n.academyLevelShortFND,
      'INT' => l10n.academyLevelShortINT,
      'ADV' => l10n.academyLevelShortADV,
      _ => level,
    };

String academyTrackTitle(AppLocalizations l10n, String track) =>
    switch (track) {
      'AQD' => l10n.academyTrackAQD,
      'PUR' => l10n.academyTrackPUR,
      'SAL' => l10n.academyTrackSAL,
      'FST' => l10n.academyTrackFST,
      'ZAK' => l10n.academyTrackZAK,
      'HAJ' => l10n.academyTrackHAJ,
      'ETH' => l10n.academyTrackETH,
      'QUR' => l10n.academyTrackQUR,
      'HAD' => l10n.academyTrackHAD,
      'USL' => l10n.academyTrackUSL,
      _ => track,
    };

const academyLevelOrder = ['FND', 'INT', 'ADV'];
const academyTrackOrder = [
  'AQD',
  'PUR',
  'SAL',
  'FST',
  'ZAK',
  'HAJ',
  'ETH',
  'QUR',
  'HAD',
  'USL',
];

String academyLanguageName(AppLocalizations l10n, String language) =>
    language == 'ar' ? l10n.languageArabic : l10n.languageEnglish;

/// Icon for each subject, so a learner can tell the tracks apart at a glance.
IconData academyTrackIcon(String track) => switch (track) {
  'AQD' => Icons.lightbulb_outline,
  'PUR' => Icons.water_drop_outlined,
  'SAL' => Icons.mosque_outlined,
  'FST' => Icons.nights_stay_outlined,
  'ZAK' => Icons.payments_outlined,
  'HAJ' => Icons.explore_outlined,
  'ETH' => Icons.favorite_border,
  'QUR' => Icons.menu_book_outlined,
  'HAD' => Icons.format_quote_outlined,
  'USL' => Icons.balance_outlined,
  _ => Icons.school_outlined,
};

/// Icon for each level: a first step, a widening path, then mastery.
IconData academyLevelIcon(String level) => switch (level) {
  'FND' => Icons.school_outlined,
  'INT' => Icons.insights_outlined,
  'ADV' => Icons.emoji_events_outlined,
  _ => Icons.school_outlined,
};

/// The name of an exam in words, never its internal id: a track exam
/// (`FND-AQD-EXAM`), a level final (`FND-FINAL`) or the Academy final.
String academyExamTitle(AppLocalizations l10n, String examId) {
  final track = RegExp(r'^([A-Z]{3})-([A-Z]{3})-EXAM$').firstMatch(examId);
  if (track != null) {
    return l10n.academyTrackExamName(academyTrackTitle(l10n, track[2]!));
  }
  final level = RegExp(r'^([A-Z]{3})-FINAL$').firstMatch(examId);
  if (level != null) {
    return l10n.academyLevelFinalName(academyLevelTitle(l10n, level[1]!));
  }
  if (examId == 'ACADEMY-FINAL') return l10n.academyFinalName;
  return l10n.academyExamGenericName;
}
