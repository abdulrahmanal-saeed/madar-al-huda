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
