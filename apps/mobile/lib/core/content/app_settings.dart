import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../config/m3_config_controller.dart';
import 'feature_preview.dart';
import 'library_promo.dart';
import 'managed_library.dart';
import 'widget_content.dart';

/// A feature the dashboard can hide («إعدادات التطبيق»).
enum AppFeature {
  search,
  khatma,
  memorize,
  stats,
  zakat,
  tasbih,
  radio,
  ramadan,
  hadith,
  stories,
  qibla,

  /// The faith journeys: the Home section, the journeys pages, the Tafsir
  /// Journey and their reminder. Shown until the dashboard hides them.
  journeys,
}

typedef Announcement = ({String ar, String en, Uri? link});

/// The owner's Ramadan dates («رحلة رمضان» in app settings), each a
/// Gregorian day or null to keep the app's own calculation: the first day of
/// Ramadan, and the days the Ramadan journey starts and stops showing.
typedef RamadanDates = ({
  DateTime? start,
  DateTime? showFrom,
  DateTime? showUntil,
});

const RamadanDates noRamadanDates = (
  start: null,
  showFrom: null,
  showUntil: null,
);

RamadanDates _ramadanDates(Object? raw) {
  if (raw is! Map) return noRamadanDates;
  return (
    start: _day(raw['start']),
    showFrom: _day(raw['show_from']),
    showUntil: _day(raw['show_until']),
  );
}

DateTime? _day(Object? raw) {
  final text = '${raw ?? ''}'.trim();
  if (!RegExp(r'^\d{4}-\d{2}-\d{2}$').hasMatch(text)) return null;
  final day = DateTime.tryParse(text);
  return day == null ? null : DateTime.utc(day.year, day.month, day.day);
}

/// What the published library says about the app's features and the home
/// announcement. Everything stays on until the dashboard says otherwise, so
/// an old or missing feed never hides anything.
class AppSettings {
  const AppSettings({
    this.hidden = const {},
    this.announcement,
    this.radioStream,
    this.prayerVerses = const [],
    this.promo = const LibraryPromo(),
    this.academyEnabled = false,
    this.androidWidgetContent = const WidgetContentPanel.empty(),
    this.homeWidgetContent = const WidgetContentPanel.empty(),
    this.ramadan = noRamadanDates,
  });

  factory AppSettings.fromFeed(Map<String, Object?>? feed, DateTime today) {
    final app = feed?['app'];
    if (app is! Map) return const AppSettings();
    final features = app['features'];
    final hidden = <AppFeature>{
      if (features is Map)
        for (final feature in AppFeature.values)
          if (features[feature.name] == false) feature,
    };
    Announcement? announcement;
    final raw = app['announcement'];
    if (raw is Map) {
      final ar = '${raw['ar'] ?? ''}'.trim();
      final en = '${raw['en'] ?? ''}'.trim();
      final until = DateTime.tryParse('${raw['until'] ?? ''}');
      final link = Uri.tryParse('${raw['link'] ?? ''}');
      final current =
          until == null ||
          !DateTime(today.year, today.month, today.day).isAfter(until);
      if ((ar.isNotEmpty || en.isNotEmpty) && current) {
        announcement = (
          ar: ar.isNotEmpty ? ar : en,
          en: en.isNotEmpty ? en : ar,
          link: link != null && link.scheme == 'https' && link.host.isNotEmpty
              ? link
              : null,
        );
      }
    }
    final radio = Uri.tryParse('${app['radio_url'] ?? ''}'.trim());
    final promo = LibraryPromo.fromJson(app['promo'], today);
    final verses = app['prayer_verses'];
    final widgetContent = app['widget_content'];
    return AppSettings(
      hidden: hidden,
      announcement: announcement,
      radioStream:
          radio != null &&
              radio.scheme == 'https' &&
              radio.host.isNotEmpty &&
              radio.userInfo.isEmpty
          ? radio
          : null,
      prayerVerses: [
        if (verses is List)
          for (final range in verses)
            if (range is List &&
                range.length == 3 &&
                range.every((n) => n is int && n > 0))
              (range[0] as int, range[1] as int, range[2] as int),
      ],
      promo: promo,
      // Off unless the dashboard says `true`: an old or missing feed can
      // never open the Academy (the reverse of the features above).
      academyEnabled: features is Map && features['academy'] == true,
      androidWidgetContent: WidgetContentPanel.fromJson(
        widgetContent is Map ? widgetContent['android'] : null,
      ),
      homeWidgetContent: WidgetContentPanel.fromJson(
        widgetContent is Map ? widgetContent['home'] : null,
      ),
      ramadan: _ramadanDates(app['ramadan']),
    );
  }

  final Set<AppFeature> hidden;

  /// The owner's switch for the Academy («الأكاديمية»), off by default.
  final bool academyEnabled;
  final Announcement? announcement;

  /// The radio stream set in the dashboard, when there is one.
  final Uri? radioStream;

  /// Verses for prayer notifications as (surah, first, last); empty keeps
  /// the app's own list.
  final List<(int, int, int)> prayerVerses;

  /// The library cards between remembrance times («بطاقات المكتبة»).
  final LibraryPromo promo;

  final WidgetContentPanel androidWidgetContent;
  final WidgetContentPanel homeWidgetContent;

  /// The owner's Ramadan dates; each null keeps the app's calculation.
  final RamadanDates ramadan;

  bool shows(AppFeature feature) => !hidden.contains(feature);

  /// Merges effective remote feature decisions with M2 feed visibility.
  AppSettings withHidden(Iterable<AppFeature> extra) {
    final merged = {...hidden, ...extra};
    if (merged.length == hidden.length) return this;
    return AppSettings(
      hidden: merged,
      announcement: announcement,
      radioStream: radioStream,
      prayerVerses: prayerVerses,
      promo: promo,
      academyEnabled: academyEnabled,
      androidWidgetContent: androidWidgetContent,
      homeWidgetContent: homeWidgetContent,
      ramadan: ramadan,
    );
  }
}

String m3FeatureKeyForAppFeature(AppFeature feature) => switch (feature) {
  AppFeature.search => 'search',
  AppFeature.khatma => 'khatma',
  AppFeature.memorize => 'memorize',
  AppFeature.stats => 'stats',
  AppFeature.zakat => 'zakat',
  AppFeature.tasbih => 'tasbih',
  AppFeature.radio => 'radio',
  AppFeature.ramadan => 'ramadan',
  AppFeature.hadith => 'hadith',
  AppFeature.stories => 'stories',
  AppFeature.qibla => 'qibla',
  AppFeature.journeys => 'journeys',
};

final appSettingsProvider = Provider<AppSettings>((ref) {
  if (!managedReleaseEnabled) return const AppSettings();
  final base = AppSettings.fromFeed(
    ref.watch(managedLibraryProvider).asData?.value,
    DateTime.now(),
  );
  final runtime = ref.watch(m3RuntimeConfigProvider);
  final context = ref.watch(m3ClientContextProvider);
  final installId = ref.watch(
    m3ConfigControllerProvider.select((state) => state.installId),
  );
  final now = DateTime.now();
  final hiddenByM3 = <AppFeature>{
    for (final feature in AppFeature.values)
      if (!runtime.isFeatureEnabled(
        m3FeatureKeyForAppFeature(feature),
        context: context,
        now: now,
        installId: installId,
      ))
        feature,
  };
  return base.withHidden(hiddenByM3);
});
