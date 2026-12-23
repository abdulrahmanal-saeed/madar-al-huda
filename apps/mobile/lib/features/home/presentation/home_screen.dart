import 'dart:async';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:intl/intl.dart' show DateFormat;
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../app/app_tabs.dart';
import '../../../app/screen_blocks.dart';
import '../../../app/season_view.dart';
import '../../../core/audio/audio_playback.dart';
import '../../../core/audio/devotional_audio_button.dart';
import '../../../core/config/m3_campaign.dart';
import '../../../core/config/m3_config.dart';
import '../../../core/config/m3_config_controller.dart';
import '../../../core/config/m3_runtime_scope.dart';
import '../../../core/content/app_settings.dart';
import '../../../core/content/feature_preview.dart';
import '../../../core/content/library_defaults.dart';
import '../../../core/localization/civil_hijri_date.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/platform/web_app.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/routing/app_sections.dart';
import '../../../core/theme/app_look.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/theme/brand_season.dart';
import '../../../core/theme/design_contract.dart';
import '../../../core/widgets/app_style.dart';
import '../../../core/widgets/fit_longest_word.dart';
import '../../../core/widgets/madar_media.dart';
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
import 'campaign_banners.dart';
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
    final view = ref.watch(seasonViewProvider);
    final backdrop = view.background(dark: theme.brightness == Brightness.dark);
    final hijri = civilHijriDate(
      date,
      locale.languageCode,
      adjust: ref.watch(
        libraryDefaultsProvider.select((d) => d.calendar.adjust),
      ),
    );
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
    final runtime = M3RuntimeScope.runtimeOf(context);
    final homeLayout = runtime?.home;
    final customHome =
        runtime != null && homeLayout != null && homeLayout.enabled;
    final blocks = runtime?.layouts[M3Screen.home];
    final spacing = MadarDesignExtension.tokensOf(context).spacingScale;
    final m3Client = ref.read(m3ClientContextProvider);
    final m3InstallId = ref.read(m3ConfigControllerProvider).installId;
    bool routeOpen(String route) =>
        runtime == null ||
        runtime.isRouteAllowed(
          route,
          context: m3Client,
          now: now,
          installId: m3InstallId,
        );
    List<M3HomeCard> cardsFor(String slot) => homeLayout == null
        ? const []
        : [
            for (final card in homeLayout.activeCards(slot, now))
              if (routeOpen(card.route)) card,
          ];
    var order = 0;
    Widget rise(Widget child) => RiseIn.stagger(index: order++, child: child);
    final gap = SizedBox(height: AppSpacing.lg * spacing);
    final gapSm = SizedBox(height: AppSpacing.sm * spacing);
    final gapXl = SizedBox(height: AppSpacing.xl * spacing);

    Widget header({String titleOverride = ''}) => _HomeHeader(
      season: view.season,
      greeting: view.greeting(arabic: locale.languageCode == 'ar'),
      date: dateLabel,
      city: city,
      titleOverride: titleOverride,
      actions: [
        if (shows(AppFeature.stats) && routeOpen(AppRoutes.stats))
          IconButton(
            tooltip: l10n.statsTitle,
            onPressed: () => context.push(AppRoutes.stats),
            icon: const Icon(Icons.insights_outlined),
          ),
        if (shows(AppFeature.search) && routeOpen(AppRoutes.search))
          IconButton(
            key: const ValueKey('home-search'),
            tooltip: l10n.searchTitle,
            onPressed: () => context.push(AppRoutes.search),
            icon: const Icon(Icons.search),
          ),
        const SettingsButton(),
      ],
    );

    final banners = [
      for (final banner in view.campaign?.banners ?? const <M3CampaignBanner>[])
        if (routeOpen(banner.route)) banner,
    ];

    List<Widget> legacyChildren() => [
      gapSm,
      header(),
      gap,
      if (banners.isNotEmpty) ...[CampaignBanners(banners: banners), gap],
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
            iqama: pendingIqama(schedule, now, ref.watch(iqamaOffsetsProvider)),
            onTap: () => context.push(AppRoutes.prayerTimes),
            footer: moment == null
                ? null
                : WorshipNowCard(schedule: schedule, now: now, inHero: true),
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
      if (moment == null) ...[gap, rise(const LibraryPromoCarousel())],
      if (edition != null && adhkarOpen) ...[gap, rise(_DuaOfDay(day: date))],
      if (featured != null) ...[
        gap,
        HomeWidgetContentCard(
          key: const Key('home-featured-content'),
          item: featured,
        ),
      ] else if (shows(AppFeature.hadith) &&
          (!AppSection.hadith.status.isGated || managedReleaseEnabled)) ...[
        gap,
        const HadithDayCard(
          key: Key('home-hadith-day-slot'),
          showLearning: false,
        ),
      ],
      gapXl,
    ];

    List<Widget> customSectionWidgets(M3HomeSection item) {
      final title = locale.languageCode == 'ar' ? item.titleAr : item.titleEn;
      Widget titled(Widget child) => title.isEmpty
          ? child
          : Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [MadarSectionTitle(title), child],
            );
      switch (item.component) {
        case 'header':
          return [header(titleOverride: title)];
        case 'update_banner':
          return [
            const HomeUpdateBanner(),
            if (cardsFor('banner').isNotEmpty) ...[
              const SizedBox(height: AppSpacing.md),
              _M3HomeCards(cards: cardsFor('banner'), now: now),
            ],
          ];
        case 'announcement':
          final announcement = settings.announcement;
          if (announcement == null) return const [];
          return [_AnnouncementCard(announcement: announcement)];
        case 'prayer':
          if (!routeOpen(AppRoutes.prayerTimes)) return const [];
          if (schedule != null) {
            return [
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
              ),
            ];
          }
          if (showPrayer) return [rise(const _PrayerSetupHero())];
          return const [];
        case 'ramadan':
          if (schedule == null ||
              !shows(AppFeature.ramadan) ||
              !routeOpen(AppRoutes.ramadan)) {
            return const [];
          }
          return [titled(rise(RamadanHomeCard(now: now)))];
        case 'journeys':
          return [const JourneysHomeSection()];
        case 'quick_access':
          return [
            rise(
              _QuickAccess(
                settings: settings,
                layout: homeLayout,
                runtime: runtime,
                titleOverride: title,
              ),
            ),
          ];
        case 'web_banner':
          return [const WebAppBanner()];
        case 'library_promo':
          return [titled(rise(const LibraryPromoCarousel()))];
        case 'dua_of_day':
          if (edition == null || !adhkarOpen || !routeOpen(AppRoutes.adhkar)) {
            return const [];
          }
          return [titled(rise(_DuaOfDay(day: date)))];
        case 'featured_card':
          final widgets = <Widget>[];
          if (featured != null) {
            widgets.add(
              HomeWidgetContentCard(
                key: const Key('home-featured-content'),
                item: featured,
              ),
            );
          }
          if (cardsFor('featured').isNotEmpty) {
            if (widgets.isNotEmpty) {
              widgets.add(const SizedBox(height: AppSpacing.md));
            }
            widgets.add(_M3HomeCards(cards: cardsFor('featured'), now: now));
          }
          if (widgets.isEmpty) return const [];
          return [
            titled(
              Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: widgets,
              ),
            ),
          ];
        case 'hadith_day':
          if (featured != null ||
              !shows(AppFeature.hadith) ||
              !routeOpen(AppRoutes.hadith) ||
              (AppSection.hadith.status.isGated && !managedReleaseEnabled)) {
            return const [];
          }
          return [
            titled(
              const HadithDayCard(
                key: Key('home-hadith-day-slot'),
                showLearning: false,
              ),
            ),
          ];
        default:
          return const [];
      }
    }

    List<Widget> customChildren() {
      final list = <Widget>[gapSm];
      for (final item in homeLayout!.sections) {
        if (!item.visible) continue;
        final widgets = customSectionWidgets(item);
        if (widgets.isEmpty) continue;
        if (list.length > 1) list.add(gap);
        list.addAll(widgets);
        if (banners.isNotEmpty && item.component == 'header') {
          list.addAll([gap, CampaignBanners(banners: banners)]);
        }
      }
      if (banners.isNotEmpty &&
          !list.any((widget) => widget is CampaignBanners)) {
        list.insertAll(1, [CampaignBanners(banners: banners), gap]);
      }
      list.add(gapXl);
      return list;
    }

    // The published arrangement (M5-06). The parts above keep their own rules
    // about when they have something to show.
    List<Widget> arrangedChildren() {
      final at = layoutNow(ref, now);
      final space = AppSpacing.lg * spacing;
      final list = <Widget>[gapSm];
      for (final block in blocks!) {
        if (!block.isOpen(at)) continue;
        final part = block.type == 'campaign'
            ? [if (banners.isNotEmpty) CampaignBanners(banners: banners)]
            : customSectionWidgets(
                M3HomeSection(
                  id: block.id,
                  component: block.type,
                  visible: true,
                  titleAr: block.titleAr,
                  titleEn: block.titleEn,
                ),
              );
        final child = part.isNotEmpty
            ? KeyedSubtree(
                key: ValueKey('block-${block.id}'),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: part,
                ),
              )
            : screenBlock(context, ref, block, at);
        if (child == null) continue;
        list.add(
          list.length == 1
              ? child
              : GapAbove(
                  key: ValueKey('gap-${block.id}'),
                  gap: space,
                  child: child,
                ),
        );
      }
      list.add(gapXl);
      return list;
    }

    final children = blocks != null
        ? arrangedChildren()
        : customHome
        ? customChildren()
        : legacyChildren();
    if (PagesOutsideBar.of(context).isNotEmpty) {
      children.addAll([const PagesOutsideBar(), gapXl]);
    }

    return Scaffold(
      body: DecoratedBox(
        decoration: BoxDecoration(
          image: backdrop == null
              ? null
              : DecorationImage(
                  image: backdrop,
                  // A picture that cannot be drawn leaves the plain page.
                  onError: (_, _) {},
                  fit: BoxFit.cover,
                  alignment: Alignment.topCenter,
                ),
        ),
        child: ScreenBackground(
          screen: M3Screen.home,
          covered: backdrop != null,
          child: CustomScrollView(
            slivers: [
              SliverSafeArea(
                bottom: false,
                sliver: SliverResponsiveContent(
                  sliver: SliverList.list(children: children),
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
    required this.greeting,
    required this.actions,
    this.city,
    this.titleOverride = '',
  });

  final BrandSeason season;

  /// The open campaign's own words; empty for the ones of the season.
  final String greeting;
  final String date;
  final String? city;
  final List<Widget> actions;
  final String titleOverride;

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
              FitLongestWord(
                child: Text(
                  greeting.isNotEmpty
                      ? greeting
                      : titleOverride.isNotEmpty
                      ? titleOverride
                      : switch (season) {
                          BrandSeason.regular => l10n.homeGreeting,
                          BrandSeason.ramadan =>
                            ar ? 'رمضان كريم' : 'Ramadan Kareem',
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

IconData _m3ShortcutIcon(String name) => switch (name) {
  'menu_book' => Icons.menu_book_outlined,
  'explore' => Icons.explore_outlined,
  'radio' => Icons.radio_outlined,
  'school' => Icons.school_outlined,
  'balance' => Icons.balance_outlined,
  'people' => Icons.people_outline,
  'touch_app' => Icons.touch_app_outlined,
  'psychology' => Icons.psychology_outlined,
  'wb_twilight' => Icons.wb_twilight,
  'format_quote' => Icons.format_quote_outlined,
  'auto_stories' => Icons.auto_stories_outlined,
  'notifications' => Icons.notifications_none,
  'search' => Icons.search,
  'insights' => Icons.insights_outlined,
  'calculate' => Icons.calculate_outlined,
  'nightlight' => Icons.nightlight_outlined,
  'book' => Icons.book_outlined,
  'schedule' => Icons.schedule_outlined,
  'headphones' => Icons.headphones_outlined,
  _ => Icons.apps_outlined,
};

class _QuickAccess extends ConsumerWidget {
  const _QuickAccess({
    required this.settings,
    this.layout,
    this.runtime,
    this.titleOverride = '',
  });

  final AppSettings settings;
  final M3HomeSpec? layout;
  final M3RuntimeConfig? runtime;
  final String titleOverride;

  /// Stable ID of the published Companions collection in the dashboard.
  static const _companionsSectionId = 's-01a2e7096093';

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final language = Localizations.localeOf(context).languageCode;
    final sections = ref.watch(librarySectionsProvider);
    final activeRuntime = runtime ?? M3RuntimeScope.runtimeOf(context);
    final client = ref.read(m3ClientContextProvider);
    final installId = ref.read(m3ConfigControllerProvider).installId;
    final now = DateTime.now();
    bool routeOpen(String route) =>
        activeRuntime == null ||
        activeRuntime.isRouteAllowed(
          route,
          context: client,
          now: now,
          installId: installId,
        );
    final companions = sections
        .whereType<LinksEntry>()
        .where((entry) => entry.id == _companionsSectionId)
        .firstOrNull;
    final List<Widget> tiles;
    if (layout != null && layout!.enabled) {
      tiles = [
        for (final shortcut in layout!.shortcuts)
          if (shortcut.visible && routeOpen(shortcut.route))
            _HomeShortcut(
              _m3ShortcutIcon(shortcut.icon),
              language == 'ar' ? shortcut.labelAr : shortcut.labelEn,
              shortcut.route,
              key: ValueKey('m3-shortcut-${shortcut.id}'),
            ),
      ];
    } else {
      tiles = [
        if (routeOpen(AppRoutes.dailyReading))
          _HomeShortcut(
            Icons.menu_book_outlined,
            l10n.homeWird,
            AppRoutes.dailyReading,
            key: const ValueKey('quick-access-reading'),
          ),
        if (settings.shows(AppFeature.qibla) && routeOpen(AppRoutes.qibla))
          _HomeShortcut(
            Icons.explore_outlined,
            l10n.sectionQiblaTitle,
            AppRoutes.qibla,
            key: const ValueKey('quick-access-AppSection.qibla'),
          ),
        if (settings.shows(AppFeature.radio) && routeOpen(AppRoutes.cairoRadio))
          const _RadioTile(),
        if (routeOpen(AppRoutes.academy))
          _HomeShortcut(
            Icons.school_outlined,
            l10n.navAcademy,
            AppRoutes.academy,
            key: const ValueKey('quick-access-academy'),
          ),
        if (sections.any(
              (entry) => entry is BuiltinEntry && entry.id == 'fiqh',
            ) &&
            routeOpen(AppRoutes.fiqh))
          _HomeShortcut(
            Icons.balance_outlined,
            l10n.sectionFiqhTitle,
            AppRoutes.fiqh,
          ),
        if (companions != null &&
            routeOpen(AppRoutes.librarySection(companions.id)))
          _HomeShortcut(
            Icons.people_outline,
            companions.title.inLanguage(language),
            AppRoutes.librarySection(companions.id),
          ),
        if (settings.shows(AppFeature.tasbih) && routeOpen(AppRoutes.tasbih))
          _HomeShortcut(
            Icons.touch_app_outlined,
            l10n.tasbihTitle,
            AppRoutes.tasbih,
            key: const ValueKey('quick-access-tasbih'),
          ),
        if (settings.shows(AppFeature.memorize) &&
            routeOpen(AppRoutes.memorize))
          _HomeShortcut(
            Icons.psychology_outlined,
            l10n.memorizeTitle,
            AppRoutes.memorize,
          ),
        if (routeOpen(AppRoutes.morningAdhkar))
          _HomeShortcut(
            Icons.wb_twilight,
            l10n.homeMorning,
            AppRoutes.morningAdhkar,
          ),
        if (settings.shows(AppFeature.hadith) && routeOpen(AppRoutes.hadith))
          _HomeShortcut(
            Icons.format_quote_outlined,
            l10n.sectionHadithTitle,
            AppRoutes.hadith,
          ),
        if (settings.shows(AppFeature.stories) && routeOpen(AppRoutes.stories))
          _HomeShortcut(
            Icons.auto_stories_outlined,
            l10n.sectionStoriesTitle,
            AppRoutes.stories,
          ),
        if (phoneOnlyFeatures && routeOpen(AppRoutes.reminders))
          _HomeShortcut(
            Icons.notifications_none,
            l10n.remindersTitle,
            AppRoutes.reminders,
          ),
      ];
    }
    final spacing = MadarDesignExtension.tokensOf(context).spacingScale;
    final title = titleOverride.isNotEmpty
        ? titleOverride
        : l10n.homeQuickAccess;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        MadarSectionTitle(title),
        LayoutBuilder(
          builder: (context, constraints) {
            final width = constraints.maxWidth;
            if (tiles.isEmpty || !width.isFinite || width <= 0) {
              return const SizedBox.shrink();
            }
            // Keep the primary shortcuts on screen at every width and text
            // scale. Up to four columns match the original single-row look;
            // narrower or larger-text layouts wrap onto more rows instead of
            // hiding a primary action outside a horizontal scroll viewport.
            final gap = 6 * spacing;
            final scale = MediaQuery.textScalerOf(context).scale(12) / 12;
            final minTileWidth = (72.0 * spacing * scale)
                .clamp(72.0, 180.0)
                .toDouble();
            final columns = ((width + gap) / (minTileWidth + gap))
                .floor()
                .clamp(1, 4);
            final tileWidth = ((width - gap * (columns - 1)) / columns)
                .floorToDouble();
            return Wrap(
              key: const ValueKey('home-quick-access'),
              spacing: gap,
              runSpacing: 8 * spacing,
              children: [
                for (final tile in tiles)
                  SizedBox(
                    width: tileWidth,
                    child: tile is _HomeShortcut
                        ? Tooltip(
                            message: tile.label,
                            excludeFromSemantics: true,
                            child: tile,
                          )
                        : tile,
                  ),
              ],
            );
          },
        ),
      ],
    );
  }
}

/// Approved remote Home banner/featured cards. Missing remote artwork falls
/// back to the built-in image placeholder; every action passes through the central router gate.
class _M3HomeCards extends StatelessWidget {
  const _M3HomeCards({required this.cards, required this.now});

  final List<M3HomeCard> cards;
  final DateTime now;

  Widget _remoteCard(BuildContext context, M3HomeCard card) {
    final scope = M3RuntimeScope.maybeOf(context);
    final index = scope?.runtime.home.cards.indexWhere(
      (item) => item.id == card.id,
    );
    final bytes = scope?.artwork['card$index'];
    if (bytes == null) {
      return const SizedBox.square(
        dimension: 64,
        child: Icon(Icons.image_outlined),
      );
    }
    return Image.memory(
      bytes,
      width: 64,
      height: 64,
      fit: BoxFit.cover,
      excludeFromSemantics: true,
    );
  }

  @override
  Widget build(BuildContext context) {
    if (cards.isEmpty) return const SizedBox.shrink();
    final ar = Localizations.localeOf(context).languageCode == 'ar';
    final theme = Theme.of(context);
    return Column(
      key: const ValueKey('m3-home-cards'),
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        for (final card in cards)
          if (card.visibleAt(now))
            Padding(
              padding: const EdgeInsets.only(bottom: AppSpacing.md),
              child: MadarCard(
                key: ValueKey('m3-home-card-${card.id}'),
                onTap: () => openHomeRoute(context, card.route),
                child: Row(
                  children: [
                    ClipRRect(
                      borderRadius: context.corners(12),
                      child: card.asset.isRemote
                          ? _remoteCard(context, card)
                          : Image.asset(
                              card.asset.asset!,
                              width: 64,
                              height: 64,
                              fit: BoxFit.cover,
                              excludeFromSemantics: true,
                            ),
                    ),
                    const SizedBox(width: AppSpacing.md),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            ar ? card.titleAr : card.titleEn,
                            style: theme.textTheme.titleSmall,
                          ),
                          if ((ar ? card.bodyAr : card.bodyEn).isNotEmpty) ...[
                            const SizedBox(height: 4),
                            Text(
                              ar ? card.bodyAr : card.bodyEn,
                              maxLines: 2,
                              overflow: TextOverflow.ellipsis,
                              style: theme.textTheme.bodySmall?.copyWith(
                                color: theme.colorScheme.onSurfaceVariant,
                              ),
                            ),
                          ],
                        ],
                      ),
                    ),
                    const SizedBox(width: AppSpacing.sm),
                    Icon(
                      Directionality.of(context) == TextDirection.rtl
                          ? Icons.arrow_back
                          : Icons.arrow_forward,
                      color: theme.colorScheme.primary,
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
              shape: RoundedRectangleBorder(borderRadius: context.corners(12)),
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
