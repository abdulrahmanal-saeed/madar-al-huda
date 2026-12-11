import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../core/audio/audio_playback.dart';
import '../../../core/content/app_settings.dart';
import '../../../core/content/feature_preview.dart';
import '../../../core/content/library_promo.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/routing/app_sections.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/widgets/madar_media.dart';
import '../../articles/data/article_catalog.dart';
import '../../articles/presentation/articles_screen.dart';
import '../../fiqh/data/fiqh_catalog.dart';
import '../../fiqh/presentation/fiqh_screen.dart';
import '../../learning/data/learning_catalog.dart';
import '../../learning/data/prophet_stories.dart';
import '../../learning/presentation/episode_series_screen.dart';
import '../../names/names_screen.dart';
import '../../worship/application/cairo_radio_control.dart';
import '../domain/library_sections.dart';

/// One card of the carousel: how it looks and where a tap goes.
typedef PromoCard = ({
  String key,
  Widget Function(BuildContext context) build,
  void Function(BuildContext context, WidgetRef ref) open,
});

/// A number that changes once a day, so the automatic picks stay put while
/// the page rebuilds and change from one day to the next.
int promoDay(DateTime now) => DateTime.utc(
  now.year,
  now.month,
  now.day,
).difference(DateTime.utc(2024)).inDays;

T _pick<T>(List<T> items, String? pin, String Function(T) id, int day) =>
    items.where((item) => id(item) == pin).firstOrNull ??
    items[day % items.length];

/// The cards the dashboard asks for that have something to show, in its
/// order: only sections visible in the library, and custom cards last.
final libraryPromoCardsProvider = Provider.autoDispose<List<PromoCard>>((ref) {
  final settings = ref.watch(appSettingsProvider);
  final promo = settings.promo;
  if (!promo.enabled) return const [];
  final entries = ref.watch(librarySectionsProvider);
  bool listed(String id) =>
      entries.any((entry) => entry is BuiltinEntry && entry.id == id);
  bool open(AppSection section) =>
      !section.status.isGated || managedReleaseEnabled;
  final day = promoDay(DateTime.now());
  final cards = <PromoCard>[];
  final shownSections = <String>{};
  for (final (:kind, :pin, :section) in promo.slots) {
    switch (kind) {
      case PromoKind.name:
        final names = ref.watch(divineNamesProvider).asData?.value ?? const [];
        if (!listed('names') || names.isEmpty) continue;
        final name = _pick(names, pin, (n) => '${n.number}', day);
        cards.add((
          key: 'name',
          build: (context) => _NameCard(name: name),
          open: (context, _) => Navigator.of(context).push<void>(
            MaterialPageRoute(builder: (_) => NameDetailScreen(name: name)),
          ),
        ));
      case PromoKind.story:
        if (!listed('stories') ||
            !settings.shows(AppFeature.stories) ||
            !open(AppSection.stories)) {
          continue;
        }
        final stories = [
          for (final series
              in ref.watch(prophetStoriesProvider).asData?.value ??
                  const <LearningSeries>[])
            if (series.episodes.isNotEmpty) series,
        ];
        if (stories.isEmpty) continue;
        final story = _pick(stories, pin, (s) => s.id, day);
        cards.add((
          key: 'story',
          build: (context) => _StoryCard(story: story),
          open: (context, _) => Navigator.of(context).push<void>(
            MaterialPageRoute(
              builder: (_) => EpisodeSeriesScreen(series: story),
            ),
          ),
        ));
      case PromoKind.fiqh:
        if (!listed('fiqh') || !open(AppSection.fiqh)) continue;
        final issues =
            ref.watch(fiqhCatalogProvider).asData?.value?.issues ?? const [];
        if (issues.isEmpty) continue;
        final issue = _pick(issues, pin, (i) => '${i['id']}', day);
        cards.add((
          key: 'fiqh',
          build: (context) => _FiqhCard(issue: issue),
          open: (context, _) => Navigator.of(context).push<void>(
            MaterialPageRoute(builder: (_) => FiqhIssueScreen(issue: issue)),
          ),
        ));
      case PromoKind.article:
        if (!listed('articles') || !managedReleaseEnabled) continue;
        final catalog = ref.watch(articleCatalogProvider).asData?.value;
        if (catalog == null || catalog.articles.isEmpty) continue;
        final article = _pick(catalog.articles, pin, (a) => '${a['id']}', day);
        cards.add((
          key: 'article',
          build: (context) => _ArticleCard(catalog: catalog, article: article),
          open: (context, _) => Navigator.of(context).push<void>(
            MaterialPageRoute(
              builder: (_) =>
                  ArticleDetailScreen(catalog: catalog, article: article),
            ),
          ),
        ));
      case PromoKind.series:
        // One card per section: Seerah, Companions… each showing one of
        // its seasons. A slot without a section stands for all of them.
        for (final entry in entries.whereType<LinksEntry>()) {
          if ((section != null && entry.id != section) ||
              (entry.seasons.isEmpty && entry.links.isEmpty) ||
              !shownSections.add(entry.id)) {
            continue;
          }
          final season = entry.seasons.isEmpty
              ? null
              : _pick(
                  entry.seasons,
                  pin == null ? null : '${entry.id}-$pin',
                  (s) => s.id,
                  day,
                );
          cards.add((
            key: 'series-${entry.id}',
            build: (context) => _SeriesCard(section: entry, season: season),
            open: (context, _) => context.go(
              season == null
                  ? AppRoutes.librarySection(entry.id)
                  : Uri(
                      path: AppRoutes.librarySection(entry.id),
                      queryParameters: {'season': season.id},
                    ).toString(),
            ),
          ));
        }
      case PromoKind.radio:
        if (!listed('radio') || !settings.shows(AppFeature.radio)) continue;
        cards.add((
          key: 'radio',
          build: (context) => const _RadioCard(),
          open: (context, ref) => unawaited(toggleCairoRadio(context, ref)),
        ));
    }
  }
  for (final (index, custom) in promo.custom.indexed) {
    cards.add((
      key: 'custom-$index',
      build: (context) => _CustomCard(card: custom),
      open: (context, _) {
        if (custom.link case final link?) {
          unawaited(launchUrl(link, mode: LaunchMode.externalApplication));
        } else if (custom.section case final section?) {
          context.go(AppRoutes.librarySection(section));
        } else {
          context.go(switch (custom.route) {
            'quran' => AppRoutes.quran,
            'adhkar' => AppRoutes.adhkar,
            'fiqh' => AppRoutes.fiqh,
            'articles' => AppRoutes.articles,
            'stories' => AppRoutes.stories,
            'names' => AppRoutes.names,
            'hadith' => AppRoutes.hadith,
            'prayer' => AppRoutes.prayerTimes,
            _ => AppRoutes.library,
          });
        }
      },
    ));
  }
  return cards;
});

/// Shown in place of the remembrance cards between remembrance times: the
/// library's cards, turning by themselves every few seconds (set on the
/// dashboard). A touch pauses it; reduced motion keeps it still.
class LibraryPromoCarousel extends ConsumerStatefulWidget {
  const LibraryPromoCarousel({this.height = 168, super.key});

  final double height;

  @override
  ConsumerState<LibraryPromoCarousel> createState() =>
      _LibraryPromoCarouselState();
}

class _LibraryPromoCarouselState extends ConsumerState<LibraryPromoCarousel> {
  final _pages = PageController();
  Timer? _timer;
  DateTime _pausedUntil = DateTime.fromMillisecondsSinceEpoch(0);
  int _index = 0;

  @override
  void dispose() {
    _timer?.cancel();
    _pages.dispose();
    super.dispose();
  }

  void _schedule(int count, int seconds, bool still) {
    _timer?.cancel();
    if (count < 2 || still) return;
    _timer = Timer.periodic(Duration(seconds: seconds), (_) {
      if (!mounted ||
          !_pages.hasClients ||
          !TickerMode.valuesOf(context).enabled ||
          DateTime.now().isBefore(_pausedUntil)) {
        return;
      }
      final next = (_index + 1) % count;
      if (next == 0) {
        _pages.jumpToPage(0);
      } else {
        unawaited(
          _pages.animateToPage(
            next,
            duration: const Duration(milliseconds: 450),
            curve: Curves.easeOutCubic,
          ),
        );
      }
    });
  }

  @override
  Widget build(BuildContext context) {
    final cards = ref.watch(libraryPromoCardsProvider);
    final promo = ref.watch(appSettingsProvider.select((s) => s.promo));
    if (cards.isEmpty) return const SizedBox.shrink();
    final still = MediaQuery.of(context).disableAnimations;
    if (_index >= cards.length) _index = 0;
    _schedule(cards.length, promo.seconds, still);
    final scheme = Theme.of(context).colorScheme;
    return Column(
      key: const Key('library-promo'),
      mainAxisSize: MainAxisSize.min,
      children: [
        SizedBox(
          height: widget.height,
          child: Listener(
            onPointerDown: (_) =>
                _pausedUntil = DateTime.now().add(const Duration(seconds: 6)),
            child: PageView.builder(
              controller: _pages,
              itemCount: cards.length,
              onPageChanged: (index) => setState(() => _index = index),
              itemBuilder: (context, index) {
                final card = cards[index];
                return Padding(
                  padding: const EdgeInsets.symmetric(horizontal: 2),
                  child: Semantics(
                    button: true,
                    child: GestureDetector(
                      key: ValueKey('library-promo-${card.key}'),
                      behavior: HitTestBehavior.opaque,
                      onTap: () => card.open(context, ref),
                      child: card.build(context),
                    ),
                  ),
                );
              },
            ),
          ),
        ),
        if (cards.length > 1) ...[
          const SizedBox(height: 8),
          Row(
            mainAxisAlignment: MainAxisAlignment.center,
            children: [
              for (var i = 0; i < cards.length; i++)
                AnimatedContainer(
                  duration: const Duration(milliseconds: 250),
                  margin: const EdgeInsets.symmetric(horizontal: 3),
                  width: i == _index ? 18 : 6,
                  height: 6,
                  decoration: BoxDecoration(
                    color: i == _index ? scheme.primary : scheme.outlineVariant,
                    borderRadius: BorderRadius.circular(3),
                  ),
                ),
            ],
          ),
        ],
      ],
    );
  }
}

/// The shared frame of a card: colours, a kicker line and a call to action.
class _Frame extends StatelessWidget {
  const _Frame({
    required this.kicker,
    required this.child,
    required this.background,
    required this.foreground,
    required this.icon,
    this.action,
    this.radius = 24,
    this.photo,
    this.art,
  });

  final String kicker;
  final Widget child;
  final Gradient background;
  final Color foreground;
  final IconData icon;
  final String? action;
  final double radius;

  /// A photograph behind the text, darkened so white text reads on it.
  final String? photo;

  /// A picture panel beside the text, at the card's far side.
  final Widget? art;

  @override
  Widget build(BuildContext context) {
    final text = Theme.of(context).textTheme;
    final photo = this.photo;
    final body = Padding(
      padding: const EdgeInsets.all(18),
      child: DefaultTextStyle.merge(
        style: TextStyle(color: foreground),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Row(
              children: [
                Icon(icon, size: 16, color: foreground),
                const SizedBox(width: 6),
                Expanded(
                  child: Text(
                    kicker,
                    maxLines: 1,
                    overflow: TextOverflow.ellipsis,
                    style: text.labelMedium?.copyWith(
                      color: foreground.withValues(alpha: .85),
                    ),
                  ),
                ),
              ],
            ),
            const SizedBox(height: 8),
            Expanded(child: child),
            // Under the text, clear of the faint icon at the far corner.
            if (action case final action?)
              Align(
                alignment: AlignmentDirectional.centerStart,
                child: Container(
                  padding: const EdgeInsets.symmetric(
                    horizontal: 12,
                    vertical: 5,
                  ),
                  decoration: BoxDecoration(
                    color: foreground.withValues(alpha: .18),
                    borderRadius: BorderRadius.circular(20),
                  ),
                  child: Text(
                    action,
                    style: text.labelLarge?.copyWith(color: foreground),
                  ),
                ),
              ),
          ],
        ),
      ),
    );
    return DecoratedBox(
      decoration: BoxDecoration(
        gradient: photo == null ? background : null,
        color: photo == null ? null : const Color(0xFF1E1747),
        borderRadius: BorderRadius.circular(radius),
      ),
      child: Stack(
        children: [
          if (photo != null) ...[
            Positioned.fill(child: MadarPhoto(photo, radius: radius)),
            Positioned.fill(
              child: DecoratedBox(
                decoration: BoxDecoration(
                  borderRadius: BorderRadius.circular(radius),
                  gradient: const LinearGradient(
                    begin: AlignmentDirectional.centerEnd,
                    end: AlignmentDirectional.centerStart,
                    colors: [Color(0x40140F2E), Color(0xD9140F2E)],
                  ),
                ),
              ),
            ),
          ] else
            // A large faint icon gives each kind its own silhouette.
            PositionedDirectional(
              end: -14,
              bottom: -18,
              child: Icon(
                icon,
                size: 120,
                color: foreground.withValues(alpha: .1),
              ),
            ),
          if (art case final art?)
            Row(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Expanded(child: body),
                SizedBox(
                  width: 110,
                  child: ClipRRect(
                    borderRadius: BorderRadiusDirectional.horizontal(
                      end: Radius.circular(radius),
                    ),
                    child: art,
                  ),
                ),
              ],
            )
          else
            body,
        ],
      ),
    );
  }
}

bool _ar(BuildContext context) =>
    Localizations.localeOf(context).languageCode == 'ar';

class _NameCard extends StatelessWidget {
  const _NameCard({required this.name});

  final DivineName name;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final ar = _ar(context);
    return _Frame(
      kicker: ar ? 'من أسماء الله الحسنى' : 'A Beautiful Name of Allah',
      icon: Icons.auto_awesome_outlined,
      foreground: Colors.white,
      // The Today design: a dark card with the evening banner beside the
      // name and the crescent floating over it.
      art: const Stack(
        fit: StackFit.expand,
        children: [
          MadarPhoto(MadarImages.todayBanner, radius: 0),
          PositionedDirectional(top: 12, end: 14, child: CrescentBob()),
        ],
      ),
      background: LinearGradient(
        begin: AlignmentDirectional.topStart,
        end: AlignmentDirectional.bottomEnd,
        colors: [
          scheme.primary,
          Color.lerp(scheme.primary, Colors.black, .35)!,
        ],
      ),
      action: ar ? 'تعرّف على معناه' : 'Read its meaning',
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            name.vocalized.isNotEmpty ? name.vocalized : name.name,
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            style: const TextStyle(
              fontFamily: AppTheme.quranFontFamily,
              fontSize: 30,
              height: 1.3,
              color: Colors.white,
            ),
          ),
          Text(
            ar ? name.meaningAr : name.meaningEn,
            maxLines: 1,
            overflow: TextOverflow.ellipsis,
            style: const TextStyle(color: Color(0xE6FFFFFF)),
          ),
        ],
      ),
    );
  }
}

class _StoryCard extends StatelessWidget {
  const _StoryCard({required this.story});

  final LearningSeries story;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final ar = _ar(context);
    final number = decimalFormat(ar ? 'ar' : 'en').format;
    return _Frame(
      kicker: ar ? 'قصص الأنبياء' : 'Stories of the prophets',
      icon: Icons.history_edu_outlined,
      foreground: Colors.white,
      radius: 32,
      photo: MadarImages.libraryProphetStories,
      background: LinearGradient(
        colors: [
          scheme.secondaryContainer,
          Color.lerp(scheme.secondaryContainer, scheme.secondary, .25)!,
        ],
      ),
      action: ar ? 'اسمع أو اقرأ' : 'Listen or read',
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            story.title(ar ? 'ar' : 'en'),
            maxLines: 2,
            overflow: TextOverflow.ellipsis,
            style: theme.textTheme.titleLarge?.copyWith(
              fontWeight: FontWeight.w800,
              color: Colors.white,
            ),
          ),
          Text(
            ar
                ? '${number(story.episodes.length)} حلقة'
                : '${number(story.episodes.length)} episodes',
          ),
        ],
      ),
    );
  }
}

class _FiqhCard extends StatelessWidget {
  const _FiqhCard({required this.issue});

  final FiqhRecord issue;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final ar = _ar(context);
    const schools = [
      Color(0xFF1E7A6E),
      Color(0xFF4C5BD4),
      Color(0xFFB26B12),
      Color(0xFFB4475E),
    ];
    return _Frame(
      kicker: ar ? 'مسألة من الفقه المقارن' : 'Comparative fiqh',
      icon: Icons.balance_outlined,
      foreground: scheme.onSurface,
      radius: 18,
      background: LinearGradient(
        colors: [scheme.surfaceContainerHigh, scheme.surfaceContainerHighest],
      ),
      action: ar ? 'أقوال المذاهب' : 'See the four schools',
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            fiqhText(issue['title'], ar),
            maxLines: 2,
            overflow: TextOverflow.ellipsis,
            style: theme.textTheme.titleMedium?.copyWith(
              fontWeight: FontWeight.w800,
            ),
          ),
          const SizedBox(height: 6),
          Row(
            children: [
              for (final color in schools)
                Container(
                  margin: const EdgeInsetsDirectional.only(end: 4),
                  width: 22,
                  height: 6,
                  decoration: BoxDecoration(
                    color: color,
                    borderRadius: BorderRadius.circular(3),
                  ),
                ),
            ],
          ),
        ],
      ),
    );
  }
}

class _ArticleCard extends StatelessWidget {
  const _ArticleCard({required this.catalog, required this.article});

  final ArticleCatalog catalog;
  final ArticleRecord article;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final ar = _ar(context);
    final number = decimalFormat(ar ? 'ar' : 'en').format;
    final category = articleText(
      catalog.category(article['categoryId'])['title'],
      ar,
    );
    final minutes = articleMinutes(article, ar);
    return _Frame(
      kicker: ar
          ? 'مقالة، ${category.isEmpty ? 'المكتبة' : category}'
          : 'Article · ${category.isEmpty ? 'Library' : category}',
      icon: Icons.article_outlined,
      foreground: Colors.white,
      radius: 12,
      photo: MadarImages.article('${article['id']}'),
      background: LinearGradient(
        begin: Alignment.topCenter,
        end: Alignment.bottomCenter,
        colors: [
          scheme.tertiaryContainer,
          Color.lerp(scheme.tertiaryContainer, scheme.surface, .4)!,
        ],
      ),
      action: ar
          ? 'اقرأ، ${number(minutes)} د'
          : 'Read · ${number(minutes)} min',
      child: Text(
        articleText(article['title'], ar),
        maxLines: 3,
        overflow: TextOverflow.ellipsis,
        style: theme.textTheme.titleMedium?.copyWith(
          fontWeight: FontWeight.w800,
          color: Colors.white,
          height: 1.4,
        ),
      ),
    );
  }
}

class _SeriesCard extends StatelessWidget {
  const _SeriesCard({required this.section, required this.season});

  final LinksEntry section;

  /// The season shown, or null for a section of plain links.
  final LearningSeries? season;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final ar = _ar(context);
    final language = ar ? 'ar' : 'en';
    final number = decimalFormat(language).format;
    const ink = Color(0xFF1B1530);
    final season = this.season;
    final count = season?.episodes.length ?? section.links.length;
    return _Frame(
      kicker: section.title.inLanguage(language),
      icon: Icons.video_library_outlined,
      foreground: Colors.white,
      radius: 28,
      photo: MadarImages.libraryLessons,
      background: const LinearGradient(
        begin: AlignmentDirectional.topStart,
        end: AlignmentDirectional.bottomEnd,
        colors: [ink, Color(0xFF3A2A6B)],
      ),
      action: ar ? 'شاهد الآن' : 'Watch now',
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            season?.title(language) ?? section.title.inLanguage(language),
            maxLines: 2,
            overflow: TextOverflow.ellipsis,
            style: theme.textTheme.titleLarge?.copyWith(
              color: Colors.white,
              fontWeight: FontWeight.w800,
            ),
          ),
          if (count > 0)
            Text(
              ar
                  ? '${number(count)} ${season == null ? 'رابط' : 'حلقة'}'
                  : '${number(count)} ${season == null ? 'links' : 'episodes'}',
            ),
        ],
      ),
    );
  }
}

class _RadioCard extends ConsumerWidget {
  const _RadioCard();

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final playing = cairoRadioOn(ref.watch(audioPlaybackProvider));
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final ar = _ar(context);
    return _Frame(
      kicker: ar ? 'بث مباشر' : 'Live',
      icon: Icons.radio_outlined,
      foreground: scheme.onPrimaryContainer,
      background: LinearGradient(
        colors: [
          scheme.primaryContainer,
          Color.lerp(scheme.primaryContainer, scheme.primary, .2)!,
        ],
      ),
      action: playing ? (ar ? 'إيقاف' : 'Stop') : (ar ? 'استمع' : 'Listen'),
      child: Row(
        children: [
          Container(
            width: 10,
            height: 10,
            decoration: const BoxDecoration(
              color: Color(0xFFE5484D),
              shape: BoxShape.circle,
            ),
          ),
          const SizedBox(width: 8),
          Expanded(
            child: Text(
              ar ? 'إذاعة القرآن الكريم من القاهرة' : 'Cairo Holy Quran Radio',
              maxLines: 2,
              overflow: TextOverflow.ellipsis,
              style: theme.textTheme.titleLarge?.copyWith(
                fontWeight: FontWeight.w800,
                color: scheme.onPrimaryContainer,
              ),
            ),
          ),
        ],
      ),
    );
  }
}

const promoIcons = <String, IconData>{
  'star': Icons.star_outline,
  'book': Icons.menu_book_outlined,
  'mosque': Icons.mosque_outlined,
  'headphones': Icons.headphones_outlined,
  'video': Icons.play_circle_outline,
  'idea': Icons.lightbulb_outline,
  'campaign': Icons.campaign_outlined,
  'heart': Icons.favorite_border,
};

class _CustomCard extends StatelessWidget {
  const _CustomCard({required this.card});

  final CustomPromo card;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final language = Localizations.localeOf(context).languageCode;
    final ar = language == 'ar';
    final (background, foreground) = switch (card.tone) {
      1 => (scheme.secondary, scheme.onSecondary),
      2 => (scheme.tertiary, scheme.onTertiary),
      3 => (const Color(0xFF1B1530), Colors.white),
      _ => (scheme.primary, scheme.onPrimary),
    };
    final subtitle = card.subtitle(language);
    return _Frame(
      kicker: ar ? 'من مدار الهدى' : 'From Madar Al-Huda',
      icon: promoIcons[card.icon] ?? Icons.star_outline,
      foreground: foreground,
      radius: 22,
      background: LinearGradient(
        colors: [background, Color.lerp(background, Colors.black, .25)!],
      ),
      action: ar ? 'افتح' : 'Open',
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            card.title(language),
            maxLines: 2,
            overflow: TextOverflow.ellipsis,
            style: theme.textTheme.titleLarge?.copyWith(
              fontWeight: FontWeight.w800,
              color: foreground,
            ),
          ),
          if (subtitle.isNotEmpty)
            Text(subtitle, maxLines: 2, overflow: TextOverflow.ellipsis),
        ],
      ),
    );
  }
}
