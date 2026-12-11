import 'dart:async';

import 'package:flutter/services.dart';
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
import '../../reminders/application/reminder_settings_controller.dart';
import '../../settings/presentation/settings_updates.dart';
import '../../worship/application/cairo_radio_control.dart';
import '../../worship/application/worship_location.dart';
import '../../worship/domain/worship_moment.dart';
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
    final adhkarOpen =
        !AppSection.adhkar.status.isGated || managedReleaseEnabled;
    final city = ref
        .watch(worshipLocationProvider)
        .place
        ?.label(locale.languageCode);
    // The remembrance due now rides at the foot of the prayer card; between
    // remembrance times the library cards take its place below.
    final moment = schedule == null || !adhkarOpen
        ? null
        : worshipMomentAt(
            schedule,
            now,
            bedtimeMinutes: ref.watch(reminderSettingsProvider).bedtimeMinutes,
          );
    final dateLabel =
        hijri ?? DateFormat.yMMMMEEEEd(locale.toLanguageTag()).format(date);
    var order = 0;
    Widget rise(Widget child) => RiseIn.stagger(index: order++, child: child);
    const gap = SizedBox(height: AppSpacing.lg);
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
              SliverSafeArea(
                bottom: false,
                sliver: SliverResponsiveContent(
                  sliver: SliverList.list(
                    children: [
                      const SizedBox(height: AppSpacing.sm),
                      _HomeHeader(
                        season: season,
                        date: dateLabel,
                        city: city,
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
                      gap,
                      const HomeUpdateBanner(),
                      if (settings.announcement case final announcement?) ...[
                        _AnnouncementCard(announcement: announcement),
                        gap,
                      ],
                      if (schedule != null)
                        rise(
                          PrayerHeroCard(
                            schedule: schedule,
                            now: now,
                            iqama: pendingIqama(
                              schedule,
                              now,
                              ref.watch(iqamaOffsetsProvider),
                            ),
                            onTap: () => context.push(AppRoutes.prayerTimes),
                            footer: moment == null
                                ? null
                                : WorshipNowCard(
                                    schedule: schedule,
                                    now: now,
                                    inHero: true,
                                  ),
                          ),
                        )
                      else if (showPrayer)
                        rise(const _PrayerSetupHero()),
                      if (schedule != null && shows(AppFeature.ramadan)) ...[
                        gap,
                        rise(RamadanHomeCard(now: now)),
                      ],
                      // Hides itself when no journey is open in this build.
                      const JourneysHomeSection(),
                      gap,
                      rise(_QuickAccess(settings: settings)),
                      const WebAppBanner(),
                      if (moment == null) ...[
                        gap,
                        rise(const LibraryPromoCarousel()),
                      ],
                      if (edition != null && adhkarOpen) ...[
                        gap,
                        rise(_DuaOfDay(day: date)),
                      ],
                      if (featured != null) ...[
                        gap,
                        HomeWidgetContentCard(
                          key: const Key('home-featured-content'),
                          item: featured,
                        ),
                      ] else if (shows(AppFeature.hadith) &&
                          (!AppSection.hadith.status.isGated ||
                              managedReleaseEnabled)) ...[
                        gap,
                        const HadithDayCard(
                          key: Key('home-hadith-day-slot'),
                          showLearning: false,
                        ),
                      ],
                      const SizedBox(height: AppSpacing.xl),
                    ],
                  ),
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

/// The top of Today as on the board: the Hijri date and city over a Kufi
/// greeting, with round outlined buttons beside it.
class _HomeHeader extends StatelessWidget {
  const _HomeHeader({
    required this.date,
    required this.season,
    required this.actions,
    this.city,
  });

  final BrandSeason season;
  final String date;
  final String? city;
  final List<Widget> actions;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final ar = Localizations.localeOf(context).languageCode == 'ar';
    return Row(
      children: [
        Expanded(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Tooltip(
                message: l10n.homeApproximateHijriDate,
                child: Text(
                  [date, ?city].join(' · '),
                  key: const ValueKey('home-today-date'),
                  maxLines: 1,
                  overflow: TextOverflow.ellipsis,
                  style: theme.textTheme.bodySmall?.copyWith(
                    fontSize: 13,
                    color: scheme.onSurfaceVariant,
                  ),
                ),
              ),
              Text(
                switch (season) {
                  BrandSeason.regular => l10n.homeGreeting,
                  BrandSeason.ramadan => ar ? 'رمضان كريم' : 'Ramadan Kareem',
                  BrandSeason.eid => ar ? 'عيد مبارك' : 'Eid Mubarak',
                },
                style: TextStyle(
                  fontFamily: AppTheme.displayFontFamily,
                  fontFamilyFallback: const [AppTheme.fontFamily],
                  fontSize: 26,
                  height: 1.4,
                  fontWeight: FontWeight.w600,
                  color: scheme.onSurface,
                ),
              ),
            ],
          ),
        ),
        IconButtonTheme(
          data: IconButtonThemeData(
            style: IconButton.styleFrom(
              fixedSize: const Size.square(44),
              minimumSize: const Size.square(44),
              backgroundColor: scheme.surfaceContainerLow,
              foregroundColor: scheme.onSurface,
              side: BorderSide(color: scheme.outlineVariant),
            ),
          ),
          child: Row(spacing: AppSpacing.sm, children: actions),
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
      ),
      if (settings.shows(AppFeature.qibla))
        _HomeShortcut(
          Icons.explore_outlined,
          l10n.sectionQiblaTitle,
          AppRoutes.qibla,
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
      ),
      if (settings.shows(AppFeature.hadith))
        _HomeShortcut(
          Icons.format_quote_outlined,
          l10n.sectionHadithTitle,
          AppRoutes.hadith,
        ),
      if (settings.shows(AppFeature.stories))
        _HomeShortcut(
          Icons.auto_stories_outlined,
          l10n.sectionStoriesTitle,
          AppRoutes.stories,
        ),
      if (phoneOnlyFeatures)
        _HomeShortcut(
          Icons.notifications_none,
          l10n.remindersTitle,
          AppRoutes.reminders,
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
              spacing: 6,
              children: [
                for (final tile in tiles) SizedBox(width: 72, child: tile),
              ],
            ),
          ),
        ),
      ],
    );
  }
}

class _HomeShortcut extends StatelessWidget {
  const _HomeShortcut(this.icon, this.label, this.route, {super.key});

  final IconData icon;
  final String label;
  final String route;

  @override
  Widget build(BuildContext context) {
    // The design's section tints: Quran and memorising indigo, remembrance
    // amber, the academy violet, reading blue and reminders coral.
    final category = switch (route) {
      AppRoutes.dailyReading || AppRoutes.memorize => MadarCategory.quran,
      AppRoutes.morningAdhkar || AppRoutes.tasbih => MadarCategory.adhkar,
      AppRoutes.academy || AppRoutes.qibla => MadarCategory.academy,
      AppRoutes.reminders => MadarCategory.now,
      _ => MadarCategory.library,
    };
    return MadarToolTile(
      icon: icon,
      label: label,
      category: category,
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
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        spacing: 10,
        children: [
          MadarBadge(
            icon: Icons.explore_outlined,
            size: 56,
            background: colors.ink.withValues(alpha: .14),
            foreground: colors.ink,
          ),
          Text(
            l10n.locationChooseTitle,
            style: TextStyle(
              color: colors.ink,
              fontSize: 20,
              fontWeight: FontWeight.w700,
            ),
          ),
          Text(
            l10n.locationChooseHint,
            style: theme.textTheme.bodyMedium?.copyWith(
              color: colors.ink.withValues(alpha: .86),
            ),
          ),
          FilledButton(
            onPressed: () => context.push(AppRoutes.prayerTimes),
            style: FilledButton.styleFrom(
              backgroundColor: colors.ink,
              foregroundColor: colors.end,
              minimumSize: const Size(64, 40),
              shape: RoundedRectangleBorder(
                borderRadius: BorderRadius.circular(12),
              ),
            ),
            child: Text(l10n.sectionPrayerTimesTitle),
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
        category: MadarCategory.adhkar,
        label: l10n.homeRadio,
        onTap: () => toggleCairoRadio(context, ref),
      ),
    );
  }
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
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final list = ref.watch(dailyDuasProvider).asData?.value ?? bundledDailyDuas;
    final dua = dailyDuaForCivilDay(day, list);
    final recording = ref.watch(dailyDuaRecordingsProvider)[dua.id];
    final ar = Localizations.localeOf(context).languageCode == 'ar';
    final source = ar ? dua.sourceAr : dua.sourceEn;
    final shareText = '${dua.ar}\n$source';
    return Card(
      key: const ValueKey('home-dua-of-day'),
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.lg),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Expanded(
                  child: Text(
                    l10n.homeDuaOfDay,
                    style: theme.textTheme.labelMedium?.copyWith(
                      fontSize: 12,
                      fontWeight: FontWeight.w600,
                      color: scheme.onSurfaceVariant,
                    ),
                  ),
                ),
                IconButton(
                  tooltip: l10n.hadithCopy,
                  visualDensity: VisualDensity.compact,
                  onPressed: () async {
                    await Clipboard.setData(ClipboardData(text: shareText));
                    if (context.mounted) {
                      ScaffoldMessenger.of(context).showSnackBar(
                        SnackBar(content: Text(l10n.hadithCopied)),
                      );
                    }
                  },
                  icon: const Icon(Icons.copy_outlined, size: 20),
                ),
                IconButton(
                  tooltip: l10n.hadithShare,
                  visualDensity: VisualDensity.compact,
                  onPressed: () async {
                    try {
                      await const MethodChannel('madar/share')
                          .invokeMethod<void>('shareText', shareText);
                    } on Exception {
                      if (context.mounted) {
                        ScaffoldMessenger.of(context).showSnackBar(
                          SnackBar(content: Text(l10n.readerShareFailed)),
                        );
                      }
                    }
                  },
                  icon: const Icon(Icons.share_outlined, size: 20),
                ),
              ],
            ),
            const SizedBox(height: AppSpacing.xs),
            Text(
              dua.ar,
              textDirection: TextDirection.rtl,
              style: TextStyle(
                fontFamily: AppTheme.readingFontFamily,
                fontSize: 20,
                height: 1.9,
                color: scheme.onSurface,
              ),
            ),
            if (!ar) Text(dua.en, style: theme.textTheme.bodyMedium),
            const SizedBox(height: AppSpacing.xs),
            Text(
              source,
              style: theme.textTheme.bodySmall?.copyWith(
                color: scheme.onSurfaceVariant,
              ),
            ),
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
