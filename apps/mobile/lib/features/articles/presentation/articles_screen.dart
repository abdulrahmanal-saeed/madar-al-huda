import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../core/content/feature_preview.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_sections.dart';
import '../../../core/text/reading_markdown.dart';
import '../../../core/theme/app_look.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/reading_design.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../../core/widgets/section_detail_scaffold.dart';
import '../data/article_catalog.dart';
import '../data/article_reading.dart';

bool _ar(BuildContext context) =>
    Localizations.localeOf(context).languageCode == 'ar';

class ArticlesScreen extends ConsumerStatefulWidget {
  const ArticlesScreen({this.articleId, this.opened, super.key});

  /// The article a link or a notification asked for. When it is gone, the
  /// list says so and stays.
  final String? articleId;

  /// Changes each time a link is opened, so the same one opens again.
  final Object? opened;

  @override
  ConsumerState<ArticlesScreen> createState() => _ArticlesScreenState();
}

class _ArticlesScreenState extends ConsumerState<ArticlesScreen> {
  (String?, Object?)? _done;

  void _openAsked(ArticleCatalog catalog) {
    final asked = (widget.articleId, widget.opened);
    if (widget.articleId == null || _done == asked) return;
    _done = asked;
    WidgetsBinding.instance.addPostFrameCallback((_) async {
      if (!mounted) return;
      // An article read before this one was asked for would cover the answer.
      final here = ModalRoute.of(context);
      Navigator.of(context).popUntil((route) => route == here || route.isFirst);
      ArticleRecord? find(ArticleCatalog from) => from.articles
          .where((row) => row['id'] == widget.articleId)
          .firstOrNull;
      var from = catalog;
      var article = find(from);
      if (article == null) {
        // It may be newer than the copy on this phone.
        ref.invalidate(articleCatalogProvider);
        try {
          final fresh = await ref.read(articleCatalogProvider.future);
          if (!mounted) return;
          from = fresh?.inLanguage(_ar(context)) ?? from;
          article = find(from);
        } on Object {
          // Offline: what is here is what there is.
        }
      }
      if (!mounted || _done != asked) return;
      if (article != null) return _openArticle(context, from, article);
      ScaffoldMessenger.of(context).showSnackBar(
        SnackBar(
          content: Text(
            _ar(context)
                ? 'هذا المقال غير متاح الآن. هذه بقية المقالات.'
                : 'This article is not available now. Here are the others.',
          ),
        ),
      );
    });
  }

  @override
  Widget build(BuildContext context) {
    if (!managedReleaseEnabled) {
      return const SectionDetailScaffold(section: AppSection.articles);
    }
    final result = ref.watch(articleCatalogProvider);
    final catalog = result.asData?.value?.inLanguage(_ar(context));
    if (catalog == null && result.isLoading) {
      return Scaffold(
        appBar: AppBar(title: Text(AppSection.articles.title(context.l10n))),
        body: const Center(child: MadarLoader()),
      );
    }
    if (catalog == null) {
      return const SectionDetailScaffold(section: AppSection.articles);
    }
    _openAsked(catalog);
    return _ArticleList(
      catalog: catalog,
      onRefresh: () async {
        ref.invalidate(articleCatalogProvider);
        await ref.read(articleCatalogProvider.future);
      },
    );
  }
}

/// About 200 words a minute, at least one.
int articleMinutes(ArticleRecord article, bool ar) {
  final words = articleText(
    article['body'],
    ar,
  ).split(RegExp(r'\s+')).where((word) => word.isNotEmpty).length;
  return (words / 200).ceil().clamp(1, 999);
}

/// The description, or the opening of the text when there is none.
String articleExcerpt(ArticleRecord article, bool ar) {
  final description = articleText(article['description'], ar);
  if (description.isNotEmpty) return description;
  return articleText(article['body'], ar)
      .split('\n')
      .map(
        (line) =>
            line.replaceFirst(RegExp(r'^(#+\s+|>\s*|[-*]\s+)'), '').trim(),
      )
      .where((line) => line.isNotEmpty)
      .take(2)
      .join(' ')
      .replaceAll('**', '');
}

class _ArticleList extends ConsumerStatefulWidget {
  const _ArticleList({
    required this.catalog,
    required this.onRefresh,
    this.favoritesOnly = false,
  });

  final ArticleCatalog catalog;
  final Future<void> Function() onRefresh;
  final bool favoritesOnly;

  @override
  ConsumerState<_ArticleList> createState() => _ArticleListState();
}

class _ArticleListState extends ConsumerState<_ArticleList> {
  String _query = '';
  String? _category;

  @override
  Widget build(BuildContext context) {
    final ar = _ar(context);
    final theme = Theme.of(context);
    final number = decimalFormat(ar ? 'ar' : 'en').format;
    final catalog = widget.catalog;
    final favorites = ref.watch(articleReadingProvider).favorites;
    final main = !widget.favoritesOnly;
    final searching = _query.trim().isNotEmpty;
    final rows = catalog
        .search(_query, categoryId: _category)
        .where((row) => !widget.favoritesOnly || favorites.contains(row['id']))
        .toList();
    final featured = catalog.articles
        .where((row) => row['featured'] == true)
        .toList();
    final counts = {
      for (final category in catalog.categories)
        category['id']: catalog
            .search('', categoryId: category['id'] as String)
            .length,
    };
    return Scaffold(
      appBar: AppBar(
        title: Text(
          widget.favoritesOnly
              ? (ar ? 'المقالات المحفوظة' : 'Saved articles')
              : AppSection.articles.title(context.l10n),
        ),
        actions: [
          if (main)
            IconButton(
              key: const Key('articles-saved'),
              tooltip: ar ? 'المحفوظة' : 'Saved',
              icon: Badge(
                isLabelVisible: favorites.isNotEmpty,
                label: Text(number(favorites.length)),
                child: const Icon(Icons.bookmark_outline),
              ),
              onPressed: () => Navigator.of(context).push<void>(
                MaterialPageRoute(
                  builder: (_) => _ArticleList(
                    catalog: catalog,
                    onRefresh: widget.onRefresh,
                    favoritesOnly: true,
                  ),
                ),
              ),
            ),
        ],
      ),
      body: RefreshIndicator(
        onRefresh: widget.onRefresh,
        child: ListView(
          physics: const AlwaysScrollableScrollPhysics(),
          children: [
            ResponsiveContent(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  const SizedBox(height: AppSpacing.md),
                  if (main) ...[
                    SectionHero(
                      icon: Icons.article_outlined,
                      title: ar
                          ? 'مقالات تنفعك في يومك'
                          : 'Articles for your day',
                      subtitle: ar
                          ? 'مقالات قصيرة موثقة بمراجعها في التوبة والصبر والرزق والأسرة وغيرها.'
                          : 'Short, referenced articles on repentance, patience, provision, family and more.',
                      stat: ar
                          ? '${number(catalog.articles.length)} مقالة'
                          : '${number(catalog.articles.length)} articles',
                    ),
                    const SizedBox(height: AppSpacing.md),
                  ],
                  SearchBar(
                    key: const Key('articles-search'),
                    leading: const Icon(Icons.search),
                    hintText: ar ? 'ابحث في المقالات' : 'Search articles',
                    elevation: const WidgetStatePropertyAll(0),
                    onChanged: (value) => setState(() => _query = value),
                  ),
                  if (catalog.categories.length > 1)
                    ChipStrip<String?>(
                      key: const Key('articles-categories'),
                      options: [
                        (null, ar ? 'الكل' : 'All'),
                        for (final category in catalog.categories)
                          if ((counts[category['id']] ?? 0) > 0)
                            (
                              category['id'] as String,
                              '${articleText(category['title'], ar)}${context.labelSeparator}${number(counts[category['id']]!)}',
                            ),
                      ],
                      selected: _category,
                      onSelected: (value) => setState(() => _category = value),
                    ),
                  const SizedBox(height: AppSpacing.sm),
                  if (main &&
                      !searching &&
                      _category == null &&
                      featured.isNotEmpty) ...[
                    Text(
                      ar ? 'مقالات مميزة' : 'Featured',
                      style: theme.textTheme.titleMedium?.copyWith(
                        fontWeight: FontWeight.w800,
                      ),
                    ),
                    const SizedBox(height: AppSpacing.sm),
                    SizedBox(
                      height: 168,
                      child: ListView.separated(
                        key: const Key('articles-featured'),
                        scrollDirection: Axis.horizontal,
                        itemCount: featured.length,
                        separatorBuilder: (_, _) =>
                            const SizedBox(width: AppSpacing.md),
                        itemBuilder: (context, index) => _FeaturedCard(
                          catalog: catalog,
                          article: featured[index],
                        ),
                      ),
                    ),
                    const SizedBox(height: AppSpacing.lg),
                  ],
                  if (rows.isEmpty)
                    Padding(
                      padding: const EdgeInsets.symmetric(
                        vertical: AppSpacing.xxl,
                      ),
                      child: Column(
                        children: [
                          Icon(
                            widget.favoritesOnly
                                ? Icons.bookmark_outline
                                : Icons.search_off,
                            size: 44,
                            color: theme.colorScheme.outline,
                          ),
                          const SizedBox(height: AppSpacing.md),
                          Text(
                            widget.favoritesOnly
                                ? (ar
                                      ? 'احفظ المقالات لتعود إليها هنا.'
                                      : 'Save articles to come back to them here.')
                                : (ar
                                      ? 'لا توجد مقالات مطابقة.'
                                      : 'No matching articles.'),
                            textAlign: TextAlign.center,
                          ),
                        ],
                      ),
                    ),
                  for (final row in rows)
                    _ArticleTile(catalog: catalog, article: row),
                  const SizedBox(height: AppSpacing.xl),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}

void _openArticle(
  BuildContext context,
  ArticleCatalog catalog,
  ArticleRecord article,
) => Navigator.of(context).push<void>(
  MaterialPageRoute(
    builder: (_) => ArticleDetailScreen(catalog: catalog, article: article),
  ),
);

class _FeaturedCard extends StatelessWidget {
  const _FeaturedCard({required this.catalog, required this.article});

  final ArticleCatalog catalog;
  final ArticleRecord article;

  @override
  Widget build(BuildContext context) {
    final ar = _ar(context);
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final cover = articleUrl(article['coverImage']);
    return SizedBox(
      width: 260,
      child: Card(
        clipBehavior: Clip.antiAlias,
        margin: EdgeInsets.zero,
        child: InkWell(
          onTap: () => _openArticle(context, catalog, article),
          child: Stack(
            fit: StackFit.expand,
            children: [
              if (cover != null)
                Image.network(
                  cover.toString(),
                  fit: BoxFit.cover,
                  errorBuilder: (_, _, _) =>
                      ColoredBox(color: scheme.primaryContainer),
                )
              else
                ColoredBox(color: scheme.primaryContainer),
              DecoratedBox(
                decoration: BoxDecoration(
                  gradient: LinearGradient(
                    begin: Alignment.topCenter,
                    end: Alignment.bottomCenter,
                    colors: [
                      Colors.transparent,
                      Colors.black.withValues(alpha: cover == null ? .05 : .7),
                    ],
                  ),
                ),
              ),
              Padding(
                padding: const EdgeInsets.all(AppSpacing.md),
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  mainAxisAlignment: MainAxisAlignment.end,
                  children: [
                    Text(
                      articleText(article['title'], ar),
                      maxLines: 3,
                      overflow: TextOverflow.ellipsis,
                      style: theme.textTheme.titleMedium?.copyWith(
                        fontWeight: FontWeight.w800,
                        color: cover == null
                            ? scheme.onPrimaryContainer
                            : Colors.white,
                      ),
                    ),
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

class _ArticleTile extends ConsumerWidget {
  const _ArticleTile({required this.catalog, required this.article});

  final ArticleCatalog catalog;
  final ArticleRecord article;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final ar = _ar(context);
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final number = decimalFormat(ar ? 'ar' : 'en').format;
    final id = article['id'] as String;
    final favorite = ref.watch(articleReadingProvider).favorites.contains(id);
    final excerpt = articleExcerpt(article, ar);
    final category = articleText(
      catalog.category(article['categoryId'])['title'],
      ar,
    );
    final cover = articleUrl(article['coverImage']);
    final minutes = articleMinutes(article, ar);
    return Card(
      key: ValueKey('article-$id'),
      margin: const EdgeInsets.only(bottom: AppSpacing.md),
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: () => _openArticle(context, catalog, article),
        child: Padding(
          padding: const EdgeInsets.all(AppSpacing.lg),
          child: Row(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Wrap(
                      spacing: AppSpacing.xs,
                      runSpacing: AppSpacing.xs,
                      children: [
                        if (category.isNotEmpty) MetaPill(label: category),
                        MetaPill(
                          icon: Icons.schedule,
                          color: scheme.onSurfaceVariant,
                          label: ar
                              ? '${number(minutes)} د قراءة'
                              : '${number(minutes)} min read',
                        ),
                      ],
                    ),
                    const SizedBox(height: AppSpacing.sm),
                    Text(
                      articleText(article['title'], ar),
                      style: theme.textTheme.titleMedium?.copyWith(
                        fontWeight: FontWeight.w700,
                        height: 1.4,
                      ),
                    ),
                    if (excerpt.isNotEmpty) ...[
                      const SizedBox(height: AppSpacing.xs),
                      Text(
                        excerpt,
                        maxLines: 2,
                        overflow: TextOverflow.ellipsis,
                        style: theme.textTheme.bodyMedium?.copyWith(
                          color: scheme.onSurfaceVariant,
                          height: 1.55,
                        ),
                      ),
                    ],
                  ],
                ),
              ),
              const SizedBox(width: AppSpacing.sm),
              Column(
                children: [
                  if (cover != null)
                    ClipRRect(
                      borderRadius: context.corners(AppRadii.md),
                      child: Image.network(
                        cover.toString(),
                        width: 72,
                        height: 72,
                        fit: BoxFit.cover,
                        errorBuilder: (_, _, _) => const SizedBox.shrink(),
                      ),
                    ),
                  IconButton(
                    tooltip: ar ? 'حفظ' : 'Save',
                    icon: Icon(
                      favorite ? Icons.bookmark : Icons.bookmark_border,
                      color: favorite ? scheme.primary : null,
                    ),
                    onPressed: () async {
                      await ref
                          .read(articleReadingProvider.notifier)
                          .toggleFavorite(id);
                    },
                  ),
                ],
              ),
            ],
          ),
        ),
      ),
    );
  }
}

Future<void> _share(BuildContext context, String text) async {
  try {
    await const MethodChannel('madar/share')
        .invokeMethod<void>('shareText', text);
    return;
  } on MissingPluginException {
    // Platforms without the native channel still support clipboard sharing.
  } on PlatformException {
    // Same offline fallback.
  }
  await Clipboard.setData(ClipboardData(text: text));
  if (context.mounted) {
    ScaffoldMessenger.of(context).showSnackBar(
      SnackBar(content: Text(_ar(context) ? 'تم النسخ' : 'Copied')),
    );
  }
}

/// Safe textual Markdown subset; see [readingSpans].
List<InlineSpan> articleSpans(String text, TextStyle base) =>
    readingSpans(text, base);

class ArticleDetailScreen extends ConsumerStatefulWidget {
  const ArticleDetailScreen({
    required this.catalog,
    required this.article,
    super.key,
  });

  final ArticleCatalog catalog;
  final ArticleRecord article;

  @override
  ConsumerState<ArticleDetailScreen> createState() =>
      _ArticleDetailScreenState();
}

class _ArticleDetailScreenState extends ConsumerState<ArticleDetailScreen> {
  final _scroll = ScrollController();
  final _progress = ValueNotifier<double>(0);

  @override
  void initState() {
    super.initState();
    _scroll.addListener(() {
      final position = _scroll.position;
      _progress.value = position.maxScrollExtent <= 0
          ? 1
          : (position.pixels / position.maxScrollExtent).clamp(0, 1);
    });
  }

  @override
  void dispose() {
    _scroll.dispose();
    _progress.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final ar = _ar(context);
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final number = decimalFormat(ar ? 'ar' : 'en').format;
    final catalog = widget.catalog;
    final article = widget.article;
    final reading = ref.watch(articleReadingProvider);
    final id = article['id'] as String;
    final title = articleText(article['title'], ar);
    final category = articleText(
      catalog.category(article['categoryId'])['title'],
      ar,
    );
    final references = articleText(article['references'], ar);
    final source = articleUrl(article['source']);
    final cover = articleUrl(article['coverImage']);
    final related = catalog.related(article);
    final base = readingBodyStyle(context, scale: reading.fontScale);
    // Another language may stand in for a missing one, and says so.
    final standIn = articleReadingLanguage(article, ar) != (ar ? 'ar' : 'en');
    final direction = ar != standIn ? TextDirection.rtl : TextDirection.ltr;
    final minutes = articleMinutes(article, ar);
    return Scaffold(
      appBar: AppBar(
        title: Text(category.isEmpty ? (ar ? 'مقالة' : 'Article') : category),
        bottom: PreferredSize(
          preferredSize: const Size.fromHeight(3),
          child: ValueListenableBuilder<double>(
            valueListenable: _progress,
            builder: (_, value, _) => LinearProgressIndicator(
              key: const Key('article-progress'),
              value: value,
              minHeight: 3,
              backgroundColor: Colors.transparent,
            ),
          ),
        ),
        actions: [
          IconButton(
            tooltip: ar ? 'حفظ' : 'Save',
            icon: Icon(
              reading.favorites.contains(id)
                  ? Icons.bookmark
                  : Icons.bookmark_border,
            ),
            onPressed: () async {
              await ref
                  .read(articleReadingProvider.notifier)
                  .toggleFavorite(id);
            },
          ),
          TextSizeMenu(
            onSmaller: () => ref
                .read(articleReadingProvider.notifier)
                .setFontScale(reading.fontScale - 0.1),
            onLarger: () => ref
                .read(articleReadingProvider.notifier)
                .setFontScale(reading.fontScale + 0.1),
          ),
          PopupMenuButton<bool>(
            tooltip: ar ? 'مشاركة' : 'Share',
            icon: const Icon(Icons.share_outlined),
            onSelected: (full) =>
                _share(context, articleShareText(article, ar, full: full)),
            itemBuilder: (_) => [
              PopupMenuItem(
                value: false,
                child: Text(ar ? 'العنوان والملخص' : 'Title and summary'),
              ),
              PopupMenuItem(
                value: true,
                child: Text(ar ? 'النص والمراجع' : 'Full text and references'),
              ),
            ],
          ),
        ],
      ),
      body: ListView(
        controller: _scroll,
        children: [
          if (cover != null)
            Image.network(
              cover.toString(),
              fit: BoxFit.cover,
              height: 220,
              width: double.infinity,
              errorBuilder: (_, _, _) => const SizedBox.shrink(),
            ),
          ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                const SizedBox(height: AppSpacing.lg),
                Text(
                  title,
                  textDirection: direction,
                  style: theme.textTheme.headlineSmall?.copyWith(
                    fontWeight: FontWeight.w800,
                    height: 1.35,
                  ),
                ),
                const SizedBox(height: AppSpacing.sm),
                Wrap(
                  spacing: AppSpacing.xs,
                  runSpacing: AppSpacing.xs,
                  children: [
                    if (category.isNotEmpty) MetaPill(label: category),
                    MetaPill(
                      icon: Icons.schedule,
                      color: scheme.onSurfaceVariant,
                      label: ar
                          ? '${number(minutes)} دقائق قراءة'
                          : '${number(minutes)} min read',
                    ),
                    if (standIn)
                      MetaPill(
                        key: const Key('article-stand-in'),
                        icon: Icons.translate,
                        color: scheme.onSurfaceVariant,
                        label: ar
                            ? 'متاح بالإنجليزية فقط'
                            : 'Available in Arabic only',
                      ),
                  ],
                ),
                const SizedBox(height: AppSpacing.lg),
                const Divider(height: 1),
                const SizedBox(height: AppSpacing.lg),
                SelectableText.rich(
                  TextSpan(
                    children: articleSpans(
                      articleText(article['body'], ar),
                      base,
                    ),
                  ),
                  textDirection: direction,
                  contextMenuBuilder: (context, editable) {
                    final value = editable.textEditingValue;
                    return AdaptiveTextSelectionToolbar.buttonItems(
                      anchors: editable.contextMenuAnchors,
                      buttonItems: [
                        ...editable.contextMenuButtonItems,
                        if (!value.selection.isCollapsed)
                          ContextMenuButtonItem(
                            label: ar ? 'مشاركة النص' : 'Share selection',
                            onPressed: () {
                              final selected = value.selection.textInside(
                                value.text,
                              );
                              editable.hideToolbar();
                              _share(context, selected);
                            },
                          ),
                      ],
                    );
                  },
                ),
                if (references.isNotEmpty) ...[
                  const SizedBox(height: AppSpacing.xl),
                  Card(
                    color: scheme.surfaceContainerLow,
                    margin: EdgeInsets.zero,
                    child: Padding(
                      padding: const EdgeInsets.all(AppSpacing.lg),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: [
                          Row(
                            children: [
                              Icon(
                                Icons.library_books_outlined,
                                size: 20,
                                color: scheme.primary,
                              ),
                              const SizedBox(width: AppSpacing.sm),
                              Text(
                                ar ? 'المراجع الشرعية' : 'References',
                                style: theme.textTheme.titleMedium?.copyWith(
                                  fontWeight: FontWeight.w700,
                                ),
                              ),
                            ],
                          ),
                          const SizedBox(height: AppSpacing.sm),
                          SelectableText(
                            references,
                            textDirection: direction,
                            style: base.copyWith(
                              fontSize: (base.fontSize ?? 18) * .85,
                            ),
                          ),
                        ],
                      ),
                    ),
                  ),
                ],
                if (source != null)
                  Align(
                    alignment: AlignmentDirectional.centerStart,
                    child: TextButton.icon(
                      onPressed: () => launchUrl(
                        source,
                        mode: LaunchMode.externalApplication,
                      ),
                      icon: const Icon(Icons.open_in_new),
                      label: Text(ar ? 'المصدر الخارجي' : 'External source'),
                    ),
                  ),
                if (related.isNotEmpty) ...[
                  const SizedBox(height: AppSpacing.xl),
                  Text(
                    ar ? 'اقرأ أيضًا' : 'Read next',
                    style: theme.textTheme.titleLarge?.copyWith(
                      fontWeight: FontWeight.w800,
                    ),
                  ),
                  const SizedBox(height: AppSpacing.md),
                  for (final row in related)
                    _ArticleTile(catalog: catalog, article: row),
                ],
                const SizedBox(height: AppSpacing.xl),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
