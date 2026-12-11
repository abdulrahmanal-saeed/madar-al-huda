import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../core/audio/audio_playback.dart';
import '../../../core/audio/devotional_audio_button.dart';
import '../../../core/content/app_settings.dart';
import '../../../core/content/feature_preview.dart';
import '../../../core/localization/civil_hijri_date.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/platform/web_app.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/routing/app_sections.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/theme/brand_season.dart';
import '../../../core/widgets/madar_media.dart';
import '../../../core/widgets/madar_panel.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../../core/widgets/settings_button.dart';
import '../../adhkar/data/quran_dua_index.dart';
import '../../hadith/presentation/hadith_learning.dart';
import '../../journeys/presentation/journeys_screens.dart';
import '../../library/domain/library_sections.dart';
import '../../library/presentation/library_promo_carousel.dart';
import '../../prayer/application/prayer_preferences.dart';
import '../../prayer/domain/iqama.dart';
import '../../prayer/domain/prayer_schedule.dart';
import '../../prayer/presentation/next_prayer_card.dart';
import '../../quran/data/mushaf_edition.dart';
import '../../ramadan/presentation/ramadan_screen.dart';
import '../../settings/presentation/settings_updates.dart';
import '../../worship/application/cairo_radio_control.dart';
import '../../worship/application/worship_location.dart';
import '../data/daily_duas.dart';
import 'widget_content_screen.dart';
import 'worship_now_card.dart';

class HomeScreen extends ConsumerStatefulWidget {
  const HomeScreen({super.key, this.clock = DateTime.now});

  final DateTime Function() clock;

  @override
  ConsumerState<HomeScreen> createState() => _HomeScreenState();
}

class _HomeScreenState extends ConsumerState<HomeScreen> {
  late final Timer _timer;
  late final AppLifecycleListener _lifecycle;

  @override
  void initState() {
    super.initState();
    _timer = Timer.periodic(const Duration(seconds: 30), (_) {
      if (TickerMode.valuesOf(context).enabled) setState(() {});
    });
    _lifecycle = AppLifecycleListener(onResume: () => setState(() {}));
  }

  @override
  void dispose() {
    _timer.cancel();
    _lifecycle.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final locale = Localizations.localeOf(context);
    final now = widget.clock();
    final hanafi = ref.watch(hanafiAsrProvider);
    final place = ref.watch(prayerPlaceProvider);
    final showPrayer =
        !AppSection.prayerTimes.status.isGated || managedReleaseEnabled;
    final showMushaf =
        !AppSection.mushaf.status.isGated || managedReleaseEnabled;
    final schedule = showPrayer && place != null
        ? PrayerSchedule.calculate(place: place, now: now, hanafi: hanafi)
        : null;
    final date = schedule?.today.first.time ?? now;
    final season = ref.watch(brandSeasonProvider);
    final hijri = civilHijriDate(date, locale.languageCode);
    final edition = showMushaf
        ? ref.watch(mushafEditionProvider).asData?.value
        : null;
    final settings = ref.watch(appSettingsProvider);
    final featured = settings.homeWidgetContent.itemFor(
      now,
      locale.languageCode,
    );
    bool shows(AppFeature feature) => settings.shows(feature);
    return Scaffold(
      body: DecoratedBox(
        decoration: BoxDecoration(
          image: season == BrandSeason.regular
              ? null
              : DecorationImage(
                  image: AssetImage(
                    season.asset(
                      'screen-background',
                      dark: theme.brightness == Brightness.dark,
                    ),
                  ),
                  fit: BoxFit.cover,
                  alignment: Alignment.topCenter,
                ),
        ),
        child: MadarBackdrop(
          child: CustomScrollView(
            slivers: [
              SliverAppBar(
                pinned: true,
                toolbarHeight: 47,
                title: Image.asset(
                  season.asset(
                    'logo',
                    dark: theme.brightness == Brightness.dark,
                  ),
                  width: 34,
                  height: 34,
                  semanticLabel: l10n.appTitle,
                ),
                actions: [
                  if (shows(AppFeature.stats))
                    IconButton(
                      tooltip: l10n.statsTitle,
                      onPressed: () => context.push(AppRoutes.stats),
                      icon: const Icon(Icons.insights_outlined),
                    ),
                  if (shows(AppFeature.search))
                    IconButton(
                      key: const ValueKey('home-search'),
                      tooltip: l10n.searchTitle,
                      onPressed: () => context.push(AppRoutes.search),
                      icon: const Icon(Icons.search),
                    ),
                  const SettingsButton(),
                ],
              ),
              SliverResponsiveContent(
                sliver: SliverList.list(
                  children: [
                    _HomeHeader(
                      season: season,
                      gregorian: DateFormat.yMMMMEEEEd(locale.toLanguageTag())
                          .format(date),
                      hijri: hijri,
                    ),
                    const SizedBox(height: AppSpacing.md),
                    const HomeUpdateBanner(),
                    if (settings.announcement case final announcement?) ...[
                      _AnnouncementCard(announcement: announcement),
                      const SizedBox(height: AppSpacing.md),
                    ],
                    if (schedule != null)
                      PrayerHeroCard(
                        schedule: schedule,
                        now: now,
                        location: ref
                            .watch(worshipLocationProvider)
                            .place
                            ?.label(locale.languageCode),
                        iqama: pendingIqama(
                          schedule,
                          now,
                          ref.watch(iqamaOffsetsProvider),
                        ),
                        onTap: () => context.push(AppRoutes.prayerTimes),
                      )
                    else if (showPrayer)
                      const _PrayerSetupHero(),
                    _QuickAccess(settings: settings),
                    const WebAppBanner(),
                    if (schedule != null &&
                        (!AppSection.adhkar.status.isGated ||
                            managedReleaseEnabled)) ...[
                      const SizedBox(height: AppSpacing.sm),
                      WorshipNowCard(schedule: schedule, now: now),
                      if (shows(AppFeature.ramadan)) RamadanHomeCard(now: now),
                    ] else ...[
                      // No city yet (or the website): the library cards.
                      const SizedBox(height: AppSpacing.sm),
                      const LibraryPromoCarousel(),
                    ],
                    // Under the remembrance card; hides itself when no
                    // journey is available in this build.
                    const JourneysHomeSection(),
                    if (edition != null &&
                        (!AppSection.adhkar.status.isGated ||
                            managedReleaseEnabled)) ...[
                      const SizedBox(height: AppSpacing.md),
                      _DuaOfDay(day: date),
                    ],
                    if (featured != null)
                      HomeWidgetContentCard(
                        key: const Key('home-featured-content'),
                        item: featured,
                      )
                    else if (shows(AppFeature.hadith) &&
                        (!AppSection.hadith.status.isGated ||
                            managedReleaseEnabled))
                      const HadithDayCard(
                        key: Key('home-hadith-day-slot'),
                        showLearning: false,
                      ),
                    const SizedBox(height: AppSpacing.xl),
                  ],
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

class _HomeHeader extends StatelessWidget {
  const _HomeHeader({
    required this.gregorian,
    required this.season,
    this.hijri,
  });

  final BrandSeason season;

  final String gregorian;
  final String? hijri;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    return Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Tooltip(
                message: l10n.homeApproximateHijriDate,
                child: Text(
                  hijri == null
                      ? gregorian
                      : '$gregorian${context.labelSeparator}$hijri',
                  key: const ValueKey('home-today-date'),
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: scheme.onSurfaceVariant,
                  ),
                ),
              ),
              Text(
                switch (season) {
                  BrandSeason.regular => l10n.homeGreeting,
                  BrandSeason.ramadan =>
                    Localizations.localeOf(context).languageCode == 'ar'
                        ? 'رمضان كريم'
                        : 'Ramadan Kareem',
                  BrandSeason.eid =>
                    Localizations.localeOf(context).languageCode == 'ar'
                        ? 'عيد مبارك'
                        : 'Eid Mubarak',
                },
                style: theme.textTheme.headlineLarge?.merge(
                  AppTheme.headingStyle(FontWeight.w800),
                ),
              ),
            ],
          ),
        ),
      ],
    );
  }
}

class _QuickAccess extends ConsumerWidget {
  const _QuickAccess({required this.settings});

  final AppSettings settings;

  /// Stable ID of the published Companions collection in the dashboard.
  static const _companionsSectionId = 's-01a2e7096093';

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final language = Localizations.localeOf(context).languageCode;
    final sections = ref.watch(librarySectionsProvider);
    final companions = sections
        .whereType<LinksEntry>()
        .where((entry) => entry.id == _companionsSectionId)
        .firstOrNull;
    final tiles = [
      _HomeShortcut(
        Icons.menu_book_outlined,
        l10n.homeWird,
        AppRoutes.dailyReading,
        art: 'qa_1_book',
      ),
      if (settings.shows(AppFeature.qibla))
        _HomeShortcut(
          Icons.explore_outlined,
          l10n.sectionQiblaTitle,
          AppRoutes.qibla,
          art: 'qa_2_compass',
          key: const ValueKey('quick-access-AppSection.qibla'),
        ),
      if (settings.shows(AppFeature.radio)) const _RadioTile(),
      _HomeShortcut(Icons.school_outlined, l10n.navAcademy, AppRoutes.academy),
      if (sections.any((entry) => entry is BuiltinEntry && entry.id == 'fiqh'))
        _HomeShortcut(
          Icons.balance_outlined,
          l10n.sectionFiqhTitle,
          AppRoutes.fiqh,
        ),
      if (companions != null)
        _HomeShortcut(
          Icons.people_outline,
          companions.title.inLanguage(language),
          AppRoutes.librarySection(companions.id),
        ),
      if (settings.shows(AppFeature.tasbih))
        _HomeShortcut(
          Icons.touch_app_outlined,
          l10n.tasbihTitle,
          AppRoutes.tasbih,
          art: 'qa_3_hand',
          key: const ValueKey('quick-access-tasbih'),
        ),
      if (settings.shows(AppFeature.memorize))
        _HomeShortcut(
          Icons.psychology_outlined,
          l10n.memorizeTitle,
          AppRoutes.memorize,
        ),
      _HomeShortcut(
        Icons.wb_twilight,
        l10n.homeMorning,
        AppRoutes.morningAdhkar,
        art: 'qa_5_sun',
      ),
      if (settings.shows(AppFeature.hadith))
        _HomeShortcut(
          Icons.format_quote_outlined,
          l10n.sectionHadithTitle,
          AppRoutes.hadith,
          art: 'qa_6_quote',
        ),
      if (settings.shows(AppFeature.stories))
        _HomeShortcut(
          Icons.auto_stories_outlined,
          l10n.sectionStoriesTitle,
          AppRoutes.stories,
          art: 'qa_7_story',
        ),
      if (phoneOnlyFeatures)
        _HomeShortcut(
          Icons.notifications_none,
          l10n.remindersTitle,
          AppRoutes.reminders,
          art: 'qa_8_bell',
        ),
    ];
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        MadarSectionTitle(l10n.homeQuickAccess),
        SingleChildScrollView(
          key: const ValueKey('home-quick-access'),
          scrollDirection: Axis.horizontal,
          child: IntrinsicHeight(
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              spacing: AppSpacing.sm,
              children: [
                for (final (index, tile) in tiles.indexed)
                  RiseIn.stagger(
                    index: index,
                    child: SizedBox(width: 80, child: tile),
                  ),
              ],
            ),
          ),
        ),
      ],
    );
  }
}

class _HomeShortcut extends StatelessWidget {
  const _HomeShortcut(this.icon, this.label, this.route, {super.key, this.art});

  final IconData icon;
  final String label;
  final String route;

  /// The name of the quick access picture, without its theme suffix.
  final String? art;

  @override
  Widget build(BuildContext context) {
    final calm = switch (route) {
      AppRoutes.qibla ||
      AppRoutes.memorize ||
      AppRoutes.morningAdhkar ||
      AppRoutes.stories => false,
      _ => true,
    };
    return MadarToolTile(
      icon: icon,
      label: label,
      tone: calm ? MadarTone.calm : MadarTone.warm,
      image: art == null ? null : _shortcutArt(context, art!),
      artwork: true,
      onTap: () {
        if (route == AppRoutes.dailyReading ||
            route == AppRoutes.qibla ||
            route == AppRoutes.tasbih ||
            route == AppRoutes.memorize ||
            route.startsWith(AppRoutes.settings)) {
          context.push(route);
        } else {
          context.go(route);
        }
      },
    );
  }
}

/// Shown on Home until a location is chosen: prayer times start there.
class _PrayerSetupHero extends StatelessWidget {
  const _PrayerSetupHero();

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final colors = madarHeroColors(context);
    return MadarHero(
      key: const Key('prayer-setup-hero'),
      onTap: () => context.push(AppRoutes.prayerTimes),
      child: Row(
        children: [
          MadarBadge(
            icon: Icons.mosque_outlined,
            size: 52,
            background: colors.ink.withValues(alpha: .12),
            foreground: colors.ink,
          ),
          const SizedBox(width: AppSpacing.md),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  l10n.sectionPrayerTimesTitle,
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: colors.glow,
                    fontWeight: FontWeight.w600,
                  ),
                ),
                Text(
                  l10n.locationChooseTitle,
                  style: theme.textTheme.titleMedium
                      ?.merge(AppTheme.headingStyle(FontWeight.w700))
                      .copyWith(color: colors.ink),
                ),
                Text(
                  l10n.locationChooseHint,
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: colors.ink.withValues(alpha: .8),
                  ),
                ),
              ],
            ),
          ),
          Icon(
            Directionality.of(context) == TextDirection.rtl
                ? Icons.chevron_left
                : Icons.chevron_right,
            color: colors.ink,
          ),
        ],
      ),
    );
  }
}

class _RadioTile extends ConsumerWidget {
  const _RadioTile();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final playback = ref.watch(audioPlaybackProvider);
    final playing = cairoRadioOn(playback);
    return Semantics(
      label: cairoRadioConnecting(playback)
          ? l10n.radioConnecting
          : playing
          ? l10n.radioStop
          : l10n.radioPlay,
      child: MadarToolTile(
        key: const ValueKey('home-radio'),
        icon: playing ? Icons.stop_circle_outlined : Icons.play_circle_outline,
        tone: MadarTone.warm,
        image: playing ? null : _shortcutArt(context, 'qa_4_radio'),
        artwork: true,
        label: l10n.homeRadio,
        onTap: () => toggleCairoRadio(context, ref),
      ),
    );
  }
}

/// The quick access picture called [name] for the current theme.
String _shortcutArt(BuildContext context, String name) {
  final dark = Theme.of(context).brightness == Brightness.dark;
  return 'assets/brand/shortcuts/${name}_${dark ? 'dark' : 'light'}.png';
}

/// Counts calendar days in UTC so a short or long local DST day still advances once.
DuaRange? duaForCivilDay(DateTime day, Iterable<List<DuaRange>> groups) {
  final unique = {for (final group in groups) ...group}.toList();
  if (unique.isEmpty) return null;
  final offset = DateTime.utc(
    day.year,
    day.month,
    day.day,
  ).difference(DateTime.utc(2026, 1, 1)).inDays;
  return unique[offset % unique.length];
}

class _DuaOfDay extends ConsumerWidget {
  const _DuaOfDay({required this.day});

  final DateTime day;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final list = ref.watch(dailyDuasProvider).asData?.value ?? bundledDailyDuas;
    final dua = dailyDuaForCivilDay(day, list);
    final recording = ref.watch(dailyDuaRecordingsProvider)[dua.id];
    final ar = Localizations.localeOf(context).languageCode == 'ar';
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.lg),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              context.l10n.homeDuaOfDay,
              style: Theme.of(context).textTheme.titleMedium,
            ),
            const SizedBox(height: AppSpacing.sm),
            Text(
              dua.ar,
              textDirection: TextDirection.rtl,
              style: const TextStyle(
                fontFamily: AppTheme.quranFontFamily,
                fontSize: 22,
                height: 1.65,
              ),
            ),
            if (!ar) Text(dua.en),
            Text(ar ? dua.sourceAr : dua.sourceEn),
            if (recording != null)
              DevotionalAudioButton(
                recording: recording,
                title: ar ? dua.ar : dua.en,
              ),
          ],
        ),
      ),
    );
  }
}

/// The dashboard's announcement, shown until its end date.
class _AnnouncementCard extends StatelessWidget {
  const _AnnouncementCard({required this.announcement});

  final Announcement announcement;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final ar = Localizations.localeOf(context).languageCode == 'ar';
    final link = announcement.link;
    return Card(
      key: const ValueKey('home-announcement'),
      margin: EdgeInsets.zero,
      color: scheme.tertiaryContainer,
      child: ListTile(
        leading: Icon(
          Icons.campaign_outlined,
          color: scheme.onTertiaryContainer,
        ),
        title: Text(
          ar ? announcement.ar : announcement.en,
          style: TextStyle(color: scheme.onTertiaryContainer),
        ),
        trailing: link == null
            ? null
            : Icon(Icons.open_in_new, color: scheme.onTertiaryContainer),
        onTap: link == null
            ? null
            : () => launchUrl(link, mode: LaunchMode.externalApplication),
      ),
    );
  }
}
