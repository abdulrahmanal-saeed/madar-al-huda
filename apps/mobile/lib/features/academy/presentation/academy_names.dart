/// The owner's names for the built-in levels and subjects, put where every
/// screen already reads them: the interface labels.
library;

import 'package:flutter/foundation.dart' show SynchronousFuture;
import 'package:flutter/widgets.dart';

import '../../../core/localization/generated/app_localizations.dart';
import '../../../core/localization/generated/app_localizations_ar.dart';
import '../../../core/localization/generated/app_localizations_en.dart';
import '../domain/academy_made.dart';
import '../domain/academy_models.dart';

mixin _AcademyNames on AppLocalizations {
  AcademyCore get core;

  String? _name(Map<String, AcademyText> names, String code) =>
      names[code]?.forLanguage(localeName);

  @override
  String get academyLevelFND =>
      _name(core.levelNames, 'FND') ?? super.academyLevelFND;
  @override
  String get academyLevelINT =>
      _name(core.levelNames, 'INT') ?? super.academyLevelINT;
  @override
  String get academyLevelADV =>
      _name(core.levelNames, 'ADV') ?? super.academyLevelADV;
  @override
  String get academyLevelShortFND =>
      _name(core.levelNames, 'FND') ?? super.academyLevelShortFND;
  @override
  String get academyLevelShortINT =>
      _name(core.levelNames, 'INT') ?? super.academyLevelShortINT;
  @override
  String get academyLevelShortADV =>
      _name(core.levelNames, 'ADV') ?? super.academyLevelShortADV;
  @override
  String get academyTrackAQD =>
      _name(core.trackNames, 'AQD') ?? super.academyTrackAQD;
  @override
  String get academyTrackPUR =>
      _name(core.trackNames, 'PUR') ?? super.academyTrackPUR;
  @override
  String get academyTrackSAL =>
      _name(core.trackNames, 'SAL') ?? super.academyTrackSAL;
  @override
  String get academyTrackFST =>
      _name(core.trackNames, 'FST') ?? super.academyTrackFST;
  @override
  String get academyTrackZAK =>
      _name(core.trackNames, 'ZAK') ?? super.academyTrackZAK;
  @override
  String get academyTrackHAJ =>
      _name(core.trackNames, 'HAJ') ?? super.academyTrackHAJ;
  @override
  String get academyTrackETH =>
      _name(core.trackNames, 'ETH') ?? super.academyTrackETH;
  @override
  String get academyTrackQUR =>
      _name(core.trackNames, 'QUR') ?? super.academyTrackQUR;
  @override
  String get academyTrackHAD =>
      _name(core.trackNames, 'HAD') ?? super.academyTrackHAD;
  @override
  String get academyTrackUSL =>
      _name(core.trackNames, 'USL') ?? super.academyTrackUSL;
}

class _Ar extends AppLocalizationsAr with _AcademyNames {
  _Ar(this.core);
  @override
  final AcademyCore core;
}

class _En extends AppLocalizationsEn with _AcademyNames {
  _En(this.core);
  @override
  final AcademyCore core;
}

/// The app's strings in [languageCode] with the names in [core].
AppLocalizations academyLocalizations(
  String languageCode, [
  AcademyCore core = AcademyCore.standard,
]) => languageCode == 'ar' ? _Ar(core) : _En(core);

/// The app's strings, with the owner's names once the Academy has loaded.
class AcademyNamesDelegate extends LocalizationsDelegate<AppLocalizations> {
  const AcademyNamesDelegate(this.core);
  final AcademyCore core;

  @override
  Future<AppLocalizations> load(Locale locale) =>
      SynchronousFuture(academyLocalizations(locale.languageCode, core));

  @override
  bool isSupported(Locale locale) =>
      AppLocalizations.delegate.isSupported(locale);

  @override
  bool shouldReload(AcademyNamesDelegate old) => !identical(old.core, core);
}
