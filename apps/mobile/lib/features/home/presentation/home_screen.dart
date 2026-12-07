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
import '../../../core/localization/numbers.dart';
import '../../../core/platform/web_app.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/routing/app_sections.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/theme/brand_season.dart';
import '../../../core/widgets/madar_panel.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../../core/widgets/settings_button.dart';
import '../../academy/data/academy_data.dart';
import '../../academy/data/academy_path_data.dart';
import '../../academy/domain/academy_path.dart';
import '../../academy/presentation/academy_labels.dart';
import '../../adhkar/data/quran_dua_index.dart';
import '../../hadith/presentation/hadith_learning.dart';
import '../../library/presentation/library_promo_carousel.dart';
import '../../prayer/application/prayer_preferences.dart';
import '../../prayer/domain/iqama.dart';
import '../../prayer/domain/prayer_schedule.dart';
import '../../prayer/presentation/next_prayer_card.dart';
import '../../quran/data/mushaf_edition.dart';
import '../../quran/data/quran_services.dart';
import '../../ramadan/presentation/ramadan_screen.dart';
import '../../settings/presentation/settings_updates.dart';
import '../../worship/application/cairo_radio_control.dart';
import '../../worship/application/worship_location.dart';
import '../data/daily_duas.dart';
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
                    MadarSectionTitle(l10n.homeContinueTitle),
                    _ContinueRow(
                      edition: edition,
                      showRadio: shows(AppFeature.radio),
                    ),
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
                    if (edition != null &&
                        (!AppSection.adhkar.status.isGated ||
                            managedReleaseEnabled)) ...[
                      const SizedBox(height: AppSpacing.md),
                      _DuaOfDay(day: date),
                    ],
                    if (shows(AppFeature.hadith) &&
                        (!AppSection.hadith.status.isGated ||
                            managedReleaseEnabled))
                      const HadithDayCard(
                        key: Key('home-hadith-day-slot'),
                        showLearning: false,
                      ),
                    MadarSectionTitle(l10n.homeQuickAccess),
                    GridView.count(
                      crossAxisCount: 4,
                      shrinkWrap: true,
                      physics: const NeverScrollableScrollPhysics(),
                      mainAxisSpacing: AppSpacing.sm,
                      crossAxisSpacing: AppSpacing.sm,
                      childAspectRatio: 0.82,
                      children: [
                        _HomeShortcut(
                          Icons.menu_book_outlined,
                          l10n.homeWird,
                          AppRoutes.dailyReading,
                        ),
                        if (shows(AppFeature.qibla))
                          _HomeShortcut(
                            Icons.explore_outlined,
                            l10n.sectionQiblaTitle,
                            AppRoutes.qibla,
                            key: const ValueKey(
                              'quick-access-AppSection.qibla',
                            ),
                          ),
                        if (shows(AppFeature.tasbih))
                          _HomeShortcut(
                            Icons.touch_app_outlined,
                            l10n.tasbihTitle,
                            AppRoutes.tasbih,
                            key: const ValueKey('quick-access-tasbih'),
                          ),
                        if (shows(AppFeature.memorize))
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
                        if (shows(AppFeature.hadith))
                          _HomeShortcut(
                            Icons.format_quote_outlined,
                            l10n.sectionHadithTitle,
                            AppRoutes.hadith,
                          ),
                        if (shows(AppFeature.stories))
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
                      ],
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
                  hijri == null ? gregorian : '$gregorian · $hijri',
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

class _HomeShortcut extends StatelessWidget {
  const _HomeShortcut(this.icon, this.label, this.route, {super.key});

  final IconData icon;
  final String label;
  final String route;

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

/// "Continue where you left off": the Mushaf, the Academy lesson and the
/// radio, side by side.
class _ContinueRow extends ConsumerWidget {
  const _ContinueRow({required this.edition, required this.showRadio});

  final MushafEdition? edition;
  final bool showRadio;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final locale = Localizations.localeOf(context).languageCode;
    final number = decimalFormat(locale).format;
    final book = edition;
    final position = book == null
        ? null
        : ref.watch(lastReadingPositionProvider).asData?.value?.ref;
    final verse = position != null && book!.contains(position)
        ? position
        : null;
    final page = verse == null ? null : book!.pageOf(verse) + 1;
    final academyOn = ref.watch(
      appSettingsProvider.select((s) => s.academyEnabled),
    );
    final catalog = academyOn
        ? ref.watch(academyCatalogProvider).asData?.value
        : null;
    final path = catalog == null || catalog.isEmpty
        ? null
        : ref.watch(academyPathProvider).asData?.value;
    final lessonId = path?.currentLessonId;
    final lesson = lessonId == null ? null : catalog!.lessons[lessonId];
    final trackIds = lesson == null
        ? const <String>[]
        : catalog!.levels[lesson.level]?[lesson.track] ?? const <String>[];
    final cards = <Widget>[
      if (book != null)
        MadarContinueCard(
          key: const ValueKey('home-continue-mushaf'),
          icon: Icons.menu_book_outlined,
          kicker: l10n.homeContinueReading,
          title: verse == null
              ? l10n.homeReadQuran
              : book.surahs[verse.surah - 1].name(locale),
          subtitle: page == null ? null : l10n.homeOpenPage(number(page)),
          progress: page == null ? null : page / book.pageStarts.length,
          onTap: () => context.go(
            verse == null
                ? AppRoutes.quran
                : AppRoutes.verse(verse.surah, verse.ayah),
          ),
        ),
      if (lesson != null && path != null)
        MadarContinueCard(
          key: const ValueKey('home-continue-academy'),
          icon: Icons.school_outlined,
          tone: MadarTone.warm,
          kicker: l10n.navAcademy,
          title: lesson.title?.forLanguage(locale) ?? lesson.id,
          subtitle: academyTrackTitle(l10n, lesson.track),
          progress: trackIds.isEmpty
              ? null
              : trackIds.where((id) => path.lesson(id).isCleared).length /
                    trackIds.length,
          onTap: () => context.push(AppRoutes.academyLesson(lesson.id)),
        ),
      if (showRadio) const _RadioTile(),
    ];
    if (cards.isEmpty) return const SizedBox.shrink();
    return SingleChildScrollView(
      scrollDirection: Axis.horizontal,
      clipBehavior: Clip.none,
      child: IntrinsicHeight(
        child: Row(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            for (final (i, card) in cards.indexed) ...[
              if (i > 0) const SizedBox(width: AppSpacing.sm),
              card,
            ],
          ],
        ),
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
      label: playing ? l10n.radioStop : l10n.radioPlay,
      child: MadarContinueCard(
        key: const ValueKey('home-radio'),
        icon: playing ? Icons.stop_circle_outlined : Icons.play_circle_outline,
        tone: MadarTone.warm,
        kicker: cairoRadioConnecting(playback)
            ? l10n.radioConnecting
            : l10n.radioLive,
        title: l10n.homeRadio,
        width: 150,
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
