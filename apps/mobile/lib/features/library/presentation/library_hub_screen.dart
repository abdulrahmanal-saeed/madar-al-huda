import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/screen_blocks.dart';
import '../../../core/audio/audio_playback.dart';
import '../../../core/content/app_settings.dart';
import '../../../core/content/feature_preview.dart';
import '../../../core/content/managed_library.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/platform/web_app.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/routing/app_sections.dart';
import '../../../core/theme/app_look.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/app_style.dart';
import '../../../core/widgets/cover_image.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../../core/widgets/settings_button.dart';
import '../../../core/widgets/text_room.dart';
import '../../books/data/books_store.dart';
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
      _LibraryTile(
        key: const ValueKey('library-minbar'),
        route: AppRoutes.libraryMinbar,
        icon: Icons.mosque_outlined,
        title: Localizations.localeOf(context).languageCode == 'ar'
            ? 'منبر الجمعة'
            : 'Friday sermons',
        subtitle: Localizations.localeOf(context).languageCode == 'ar'
            ? 'خطب الأسبوع والأرشيف'
            : 'This week and archive',
        tone: 0,
      ),
      for (final entry in entries)
        if (!(entry is BuiltinEntry &&
            ((entry.id == 'hadith' && !settings.shows(AppFeature.hadith)) ||
                (entry.id == 'stories' &&
                    !settings.shows(AppFeature.stories)))))
          ?_tile(context, entry, feed),
      // Shown once the dashboard publishes a book.
      if (phoneOnlyFeatures &&
          (ref.watch(booksProvider).asData?.value?.books.isNotEmpty ?? false))
        _LibraryTile(
          key: const ValueKey('library-books'),
          route: AppRoutes.books,
          icon: Icons.menu_book_outlined,
          title: l10n.booksTitle,
          subtitle: l10n.booksSubtitle,
          tone: 1,
        ),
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
      body: ScreenBackground(
        screen: M3Screen.library,
        child: CustomScrollView(
          slivers: [
            const SliverToBoxAdapter(
              child: ResponsiveContent(
                child: ScreenBlocks(M3Screen.library, BlockSide.before),
              ),
            ),
            SliverResponsiveContent(
              sliver: SliverList.list(
                children: [
                  if (settings.shows(AppFeature.search)) ...[
                    const _SearchField(),
                    const SizedBox(height: AppSpacing.md),
                  ],
                  if (radio) ...[
                    const _RadioBanner(),
                    const SizedBox(height: AppSpacing.sm),
                  ],
                  MadarSectionTitle(l10n.libraryBrowse),
                ],
              ),
            ),
            SliverResponsiveContent(
              sliver: SliverGrid.builder(
                gridDelegate: SliverGridDelegateWithMaxCrossAxisExtent(
                  maxCrossAxisExtent: 220,
                  mainAxisSpacing: 10,
                  crossAxisSpacing: 10,
                  mainAxisExtent: textRoom(context, 164),
                ),
                itemCount: tiles.length,
                itemBuilder: (context, index) => tiles[index],
              ),
            ),
            const SliverToBoxAdapter(
              child: ResponsiveContent(
                child: ScreenBlocks(M3Screen.library, BlockSide.after),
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
  Widget section(AppSection section, int tone) => _LibraryTile(
    key: ValueKey('section-card-$section'),
    route: section.path,
    icon: section.icon,
    title: section.title(l10n),
    subtitle: section.subtitle(l10n),
    tone: tone,
  );
  return switch (entry) {
    LinksEntry(:final id, :final title, :final subtitle, :final cover) =>
      _LibraryTile(
        key: ValueKey('library-section-$id'),
        route: AppRoutes.librarySection(id),
        icon: Icons.video_library_outlined,
        title: title.inLanguage(language),
        subtitle: subtitle?.inLanguage(language) ?? '',
        cover: cover,
        tone: 1,
      ),
    BuiltinEntry(id: 'duas') => _LibraryTile(
      route: AppRoutes.quranDuas,
      icon: Icons.volunteer_activism_outlined,
      title: l10n.duaTitle,
      subtitle: l10n.duaSubtitle,
      tone: 0,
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
      ),
    BuiltinEntry(id: 'hadith') => section(AppSection.hadith, 1),
    BuiltinEntry(id: 'fiqh')
        when LibraryHubScreen._published(AppSection.fiqh, feed) =>
      section(AppSection.fiqh, 2),
    BuiltinEntry(id: 'articles')
        when LibraryHubScreen._published(AppSection.articles, feed) =>
      section(AppSection.articles, 0),
    BuiltinEntry(id: 'stories') => section(AppSection.stories, 1),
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
        color: scheme.surfaceContainerLow,
        shape: RoundedRectangleBorder(
          borderRadius: context.corners(14),
          side: BorderSide(color: scheme.outlineVariant),
        ),
        clipBehavior: Clip.antiAlias,
        child: InkWell(
          onTap: () => context.push(AppRoutes.search),
          child: Padding(
            padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 13),
            child: Row(
              children: [
                Icon(Icons.search, color: scheme.onSurfaceVariant),
                const SizedBox(width: 10),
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

/// The live Quran radio as one card row at the top of the library: a tinted
/// tile, the name with a coral «live» label and a round play button.
class _RadioBanner extends ConsumerWidget {
  const _RadioBanner();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final playback = ref.watch(audioPlaybackProvider);
    final on = cairoRadioOn(playback);
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final tint = MadarCategory.adhkar.colors(theme.brightness);
    final live = MadarCategory.now.colors(theme.brightness);
    return MadarCard(
      key: const ValueKey('library-radio'),
      onTap: () => toggleCairoRadio(context, ref),
      child: Row(
        children: [
          MadarBadge(
            icon: Icons.radio_outlined,
            size: 40,
            background: tint.background,
            foreground: tint.foreground,
          ),
          const SizedBox(width: 12),
          Expanded(
            child: Wrap(
              spacing: 6,
              runSpacing: 4,
              crossAxisAlignment: WrapCrossAlignment.center,
              children: [
                Text(l10n.radioTitle, style: theme.textTheme.titleSmall),
                MadarPill(
                  l10n.libraryLive,
                  background: live.background,
                  foreground: live.foreground,
                ),
              ],
            ),
          ),
          const SizedBox(width: AppSpacing.sm),
          Container(
            key: const Key('library-radio-play'),
            width: 44,
            height: 44,
            decoration: BoxDecoration(
              shape: BoxShape.circle,
              color: on ? scheme.primary : scheme.surfaceContainerLow,
              border: Border.all(color: scheme.outlineVariant),
            ),
            alignment: Alignment.center,
            child: cairoRadioConnecting(playback)
                ? SizedBox.square(
                    dimension: 20,
                    child: MadarLoader(color: scheme.primary),
                  )
                : Icon(
                    on ? Icons.stop_rounded : Icons.play_arrow_outlined,
                    color: on ? scheme.onPrimary : scheme.onSurface,
                    semanticLabel: on ? l10n.radioStop : l10n.radioPlay,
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
    this.cover,
    super.key,
  });

  final Uri? cover;
  final String route;
  final IconData icon;
  final String title;
  final String subtitle;
  final int tone;
  final bool push;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    // The board's tints: remembrance amber, then violet for reading and study.
    final tint = switch (tone) {
      0 => MadarCategory.adhkar,
      1 => MadarCategory.library,
      _ => MadarCategory.academy,
    }.colors(theme.brightness);
    final badge = MadarBadge(
      icon: icon,
      size: 40,
      background: tint.background,
      foreground: tint.foreground,
    );
    return MadarCard(
      onTap: () => push ? context.push(route) : context.go(route),
      padding: const EdgeInsets.all(12),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          if (cover case final cover?)
            CoverImage(cover, width: 40, height: 40, orElse: badge)
          else
            badge,
          const Spacer(),
          Text(
            title,
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            style: const TextStyle(fontSize: 14, fontWeight: FontWeight.w600),
          ),
          const SizedBox(height: 2),
          Text(
            subtitle,
            maxLines: 3,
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
