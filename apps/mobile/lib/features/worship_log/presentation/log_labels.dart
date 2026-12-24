import 'package:material_ui/material_ui.dart';

import '../../../core/localization/app_locales.dart';
import '../../prayer/domain/prayer_schedule.dart';
import '../../prayer/presentation/next_prayer_card.dart';
import '../domain/worship_log.dart';

extension PrayerMarkText on PrayerMark {
  String title(AppLocalizations l10n) => switch (this) {
    PrayerMark.onTime => l10n.logOnTime,
    PrayerMark.congregation => l10n.logCongregation,
    PrayerMark.late => l10n.logLate,
    PrayerMark.missed => l10n.logMissed,
  };

  IconData get icon => switch (this) {
    PrayerMark.onTime => Icons.check,
    PrayerMark.congregation => Icons.groups_outlined,
    PrayerMark.late => Icons.schedule,
    PrayerMark.missed => Icons.remove,
  };
}

extension SunnahText on Sunnah {
  /// What it is, in a few words; the hadith and its source are a tap away.
  String hint(AppLocalizations l10n) => switch (this) {
    Sunnah.fajrRawatib => l10n.sunnahHintFajr,
    Sunnah.duha => l10n.sunnahHintDuha,
    Sunnah.dhuhrRawatib => l10n.sunnahHintDhuhr,
    Sunnah.maghribRawatib => l10n.sunnahHintMaghrib,
    Sunnah.ishaRawatib => l10n.sunnahHintIsha,
    Sunnah.witr => l10n.sunnahHintWitr,
    Sunnah.nightPrayer => l10n.sunnahHintNight,
    Sunnah.kahf => l10n.sunnahHintKahf,
  };

  String title(AppLocalizations l10n) => switch (this) {
    Sunnah.fajrRawatib => l10n.sunnahFajrRawatib,
    Sunnah.duha => l10n.sunnahDuha,
    Sunnah.dhuhrRawatib => l10n.sunnahDhuhrRawatib,
    Sunnah.maghribRawatib => l10n.sunnahMaghribRawatib,
    Sunnah.ishaRawatib => l10n.sunnahIshaRawatib,
    Sunnah.witr => l10n.sunnahWitr,
    Sunnah.nightPrayer => l10n.sunnahNightPrayer,
    Sunnah.kahf => l10n.sunnahKahf,
  };
}

extension FastMarkText on FastMark {
  String title(AppLocalizations l10n) => switch (this) {
    FastMark.ramadan => l10n.fastRamadan,
    FastMark.voluntary => l10n.fastVoluntary,
    FastMark.makeUp => l10n.fastMakeUp,
    FastMark.missed => l10n.fastMissed,
  };
}

extension QadaText on Qada {
  String title(AppLocalizations l10n) => switch (this) {
    Qada.fast => l10n.qadaFast,
    _ => prayerName(PrayerSlot.values.byName(name), l10n),
  };
}
