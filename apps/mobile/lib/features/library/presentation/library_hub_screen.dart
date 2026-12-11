import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/audio/audio_playback.dart';
import '../../../core/content/app_settings.dart';
import '../../../core/content/feature_preview.dart';
import '../../../core/content/managed_library.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/platform/web_app.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/routing/app_sections.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/madar_media.dart';
import '../../../core/widgets/madar_panel.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../../core/widgets/settings_button.dart';
import '../../names/names_screen.dart';
import '../../worship/application/cairo_radio_control.dart';
import '../domain/library_sections.dart';

class LibraryHubScreen extends ConsumerWidget {
  const LibraryHubScreen({super.key});

  static const sections = [
    AppSection.hadith,
    AppSection.fiqh,
    AppSection.articles,
  ];

  /// Sections whose content comes only from the published library feed.
  static const _managed = {AppSection.fiqh, AppSection.articles};

  /// Hides a managed section once the feed is known and has nothing
  /// published for it, so the library never opens onto an empty screen.
  /// Without a feed (offline, first launch) the entry stays and its screen
  /// explains that the content could not be loaded.
  static bool _published(AppSection section, Map<String, Object?>? feed) {
    if (!managedReleaseEnabled || feed == null) return true;
    if (!_managed.contains(section)) return true;
    final library = feed['library'];
    final rows = library is Map ? library[section.name] : null;
    return rows is List && rows.isNotEmpty;
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final feed = managedReleaseEnabled
        ? ref.watch(managedLibraryProvider).asData?.value
        : null;
    // Order and visibility come from the dashboard's «أقسام المكتبة» page;
    // the app's own order applies until then.
    final entries = ref.watch(librarySectionsProvider);
    final radio =
        ref.watch(appSettingsProvider).shows(AppFeature.radio) &&
        entries.any((entry) => entry is BuiltinEntry && entry.id == 'radio');
    final settings = ref.watch(appSettingsProvider);
    final tiles = [
      for (final entry in entries)
        if (!(entry is BuiltinEntry &&
            ((entry.id == 'hadith' && !settings.shows(AppFeature.hadith)) ||
                (entry.id == 'stories' &&
                    !settings.shows(AppFeature.stories)))))
          ?_tile(context, entry, feed),
      if (settings.shows(AppFeature.zakat))
        _LibraryTile(
          key: const ValueKey('library-zakat'),
          route: AppRoutes.zakat,
          push: true,
          icon: Icons.calculate_outlined,
          title: l10n.zakatTitle,
          subtitle: l10n.zakatSubtitle,
          tone: 1,
        ),
      if (managedReleaseEnabled && phoneOnlyFeatures)
        _LibraryTile(
          key: const ValueKey('library-downloads'),
          route: AppRoutes.downloads,
          push: true,
          icon: Icons.download_for_offline_outlined,
          title: l10n.downloadsTitle,
          subtitle: l10n.downloadsSettingsSubtitle,
          tone: 2,
        ),
    ];
    return Scaffold(
      appBar: AppBar(
        title: Text(l10n.navLibrary),
        actions: const [SettingsButton()],
      ),
      body: MadarBackdrop(
        child: CustomScrollView(
          slivers: [
            SliverResponsiveContent(
              sliver: SliverList.list(
                children: [
                  if (settings.shows(AppFeature.search)) ...[
                    const _SearchField(),
                    const SizedBox(height: AppSpacing.md),
                  ],
                  if (radio) const _RadioBanner(),
                  MadarSectionTitle(l10n.libraryBrowse),
                ],
              ),
            ),
            SliverResponsiveContent(
              sliver: SliverGrid.builder(
                gridDelegate: SliverGridDelegateWithMaxCrossAxisExtent(
                  maxCrossAxisExtent: 220,
                  mainAxisSpacing: AppSpacing.sm,
                  crossAxisSpacing: AppSpacing.sm,
                  mainAxisExtent: MediaQuery.textScalerOf(context).scale(160),
                ),
                itemCount: tiles.length,
                itemBuilder: (context, index) => tiles[index],
              ),
            ),
            const SliverToBoxAdapter(child: SizedBox(height: AppSpacing.xl)),
          ],
        ),
      ),
    );
  }
}

Widget? _tile(
  BuildContext context,
  LibraryEntry entry,
  Map<String, Object?>? feed,
) {
  final l10n = context.l10n;
  final language = Localizations.localeOf(context).languageCode;
  Widget section(AppSection section, int tone, String image) => _LibraryTile(
    key: ValueKey('section-card-$section'),
    route: section.path,
    icon: section.icon,
    title: section.title(l10n),
    subtitle: section.subtitle(l10n),
    tone: tone,
    image: image,
  );
  return switch (entry) {
    LinksEntry(:final id, :final title, :final subtitle) => _LibraryTile(
      key: ValueKey('library-section-$id'),
      route: AppRoutes.librarySection(id),
      icon: Icons.video_library_outlined,
      title: title.inLanguage(language),
      subtitle: subtitle?.inLanguage(language) ?? '',
      tone: 1,
      image: MadarImages.libraryLessons,
    ),
    BuiltinEntry(id: 'duas') => _LibraryTile(
      route: AppRoutes.quranDuas,
      icon: Icons.volunteer_activism_outlined,
      title: l10n.duaTitle,
      subtitle: l10n.sectionAdhkarTitle,
      tone: 0,
      image: MadarImages.articleDhikr,
    ),
    // Shown once the dashboard publishes the names.
    BuiltinEntry(id: 'names') when divineNamesFrom(feed).isNotEmpty =>
      _LibraryTile(
        key: const ValueKey('library-names'),
        route: AppRoutes.names,
        icon: Icons.auto_awesome_outlined,
        title: l10n.namesTitle,
        subtitle: l10n.namesSubtitle,
        tone: 2,
        image: MadarImages.namePageBackground,
      ),
    BuiltinEntry(id: 'hadith') => section(
      AppSection.hadith,
      1,
      MadarImages.libraryCompanions,
    ),
    BuiltinEntry(id: 'fiqh')
        when LibraryHubScreen._published(AppSection.fiqh, feed) =>
      section(AppSection.fiqh, 2, MadarImages.articleIlm),
    BuiltinEntry(id: 'articles')
        when LibraryHubScreen._published(AppSection.articles, feed) =>
      section(AppSection.articles, 0, MadarImages.articleFeatured),
    BuiltinEntry(id: 'stories') => section(
      AppSection.stories,
      1,
      MadarImages.libraryProphetStories,
    ),
    _ => null,
  };
}

/// A field that opens the app-wide search.
class _SearchField extends StatelessWidget {
  const _SearchField();

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    return Semantics(
      button: true,
      label: l10n.searchTitle,
      excludeSemantics: true,
      child: Material(
        key: const ValueKey('library-search'),
        color: scheme.surfaceContainerLowest,
        shape: StadiumBorder(
          side: BorderSide(color: scheme.outlineVariant.withValues(alpha: .4)),
        ),
        child: InkWell(
          customBorder: const StadiumBorder(),
          onTap: () => context.push(AppRoutes.search),
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 16, vertical: 13),
            child: Row(
              children: [
                Icon(Icons.search, color: scheme.secondary),
                const SizedBox(width: AppSpacing.sm),
                Expanded(
                  child: Text(
                    l10n.searchHint,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: theme.textTheme.bodyMedium?.copyWith(
                      color: scheme.onSurfaceVariant,
                    ),
                  ),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

/// The live Quran radio as a night banner at the top of the library.
class _RadioBanner extends ConsumerWidget {
  const _RadioBanner();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final playback = ref.watch(audioPlaybackProvider);
    final on = cairoRadioOn(playback);
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final text = theme.textTheme;
    final scheme = theme.colorScheme;
    final colors = madarHeroColors(context);
    return MadarHero(
      key: const ValueKey('library-radio'),
      radius: 24,
      padding: const EdgeInsets.all(14),
      onTap: () => toggleCairoRadio(context, ref),
      child: Row(
        children: [
          Container(
            key: const Key('library-radio-play'),
            width: 56,
            height: 56,
            decoration: BoxDecoration(
              borderRadius: BorderRadius.circular(16),
              gradient: LinearGradient(
                colors: [scheme.secondary, scheme.primary],
                begin: AlignmentDirectional.topStart,
                end: AlignmentDirectional.bottomEnd,
              ),
            ),
            alignment: Alignment.center,
            child: cairoRadioConnecting(playback)
                ? SizedBox.square(
                    dimension: 22,
                    child: MadarLoader(color: scheme.onPrimary),
                  )
                : Icon(
                    on ? Icons.stop_rounded : Icons.play_arrow_outlined,
                    size: 28,
                    color: scheme.onPrimary,
                    semanticLabel: on ? l10n.radioStop : l10n.radioPlay,
                  ),
          ),
          const SizedBox(width: AppSpacing.md),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Row(
                  children: [
                    Container(
                      width: 8,
                      height: 8,
                      decoration: BoxDecoration(
                        shape: BoxShape.circle,
                        color: colors.glow,
                      ),
                    ),
                    const SizedBox(width: 6),
                    Text(
                      l10n.libraryLive,
                      style: text.labelMedium?.copyWith(
                        color: colors.glow,
                        fontWeight: FontWeight.w600,
                      ),
                    ),
                  ],
                ),
                const SizedBox(height: 4),
                Text(
                  l10n.radioTitle,
                  style: text.titleMedium?.copyWith(
                    color: colors.ink,
                    fontWeight: FontWeight.w800,
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

class _LibraryTile extends StatelessWidget {
  const _LibraryTile({
    required this.route,
    required this.icon,
    required this.title,
    required this.subtitle,
    this.tone = 0,
    this.push = false,
    this.image,
    super.key,
  });

  final String route;
  final IconData icon;
  final String title;
  final String subtitle;
  final int tone;
  final bool push;

  /// A photograph shown in place of the icon badge.
  final String? image;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    return MadarCard(
      onTap: () => push ? context.push(route) : context.go(route),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          if (image case final image?)
            MadarPhoto(image, width: double.infinity, height: 44, radius: 12)
          else
            MadarBadge(
              icon: icon,
              size: 42,
              tone: tone.isEven ? MadarTone.warm : MadarTone.calm,
            ),
          const Spacer(),
          Text(
            title,
            maxLines: 2,
            overflow: TextOverflow.ellipsis,
            style: theme.textTheme.titleSmall?.merge(
              AppTheme.headingStyle(FontWeight.w700),
            ),
          ),
          const SizedBox(height: AppSpacing.xxs),
          Text(
            subtitle,
            maxLines: 2,
            overflow: TextOverflow.ellipsis,
            style: theme.textTheme.bodySmall?.copyWith(
              color: scheme.onSurfaceVariant,
            ),
          ),
        ],
      ),
    );
  }
}
