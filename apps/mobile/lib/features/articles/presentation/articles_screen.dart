import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../core/content/feature_preview.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/routing/app_sections.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../../core/widgets/section_detail_scaffold.dart';
import '../data/article_catalog.dart';
import '../data/article_reading.dart';

bool _ar(BuildContext context) =>
    Localizations.localeOf(context).languageCode == 'ar';

class ArticlesScreen extends ConsumerWidget {
  const ArticlesScreen({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (!managedReleaseEnabled) {
      return const SectionDetailScaffold(section: AppSection.articles);
    }
    final result = ref.watch(articleCatalogProvider);
    final catalog = result.asData?.value;
    if (catalog == null && result.isLoading) {
      return Scaffold(
        appBar: AppBar(title: Text(AppSection.articles.title(context.l10n))),
        body: const Center(child: CircularProgressIndicator()),
      );
    }
    if (catalog == null) {
      return const SectionDetailScaffold(section: AppSection.articles);
    }
    return _ArticleList(
      catalog: catalog,
      onRefresh: () async {
        ref.invalidate(articleCatalogProvider);
        await ref.read(articleCatalogProvider.future);
      },
    );
  }
}

class _ArticleList extends ConsumerStatefulWidget {
  const _ArticleList({
    required this.catalog,
    required this.onRefresh,
    this.favoritesOnly = false,
    this.categoryId,
  });

  final ArticleCatalog catalog;
  final Future<void> Function() onRefresh;
  final bool favoritesOnly;
  final String? categoryId;

  @override
  ConsumerState<_ArticleList> createState() => _ArticleListState();
}

class _ArticleListState extends ConsumerState<_ArticleList> {
  String _query = '';

  @override
  Widget build(BuildContext context) {
    final ar = _ar(context);
    final catalog = widget.catalog;
    final favorites = ref.watch(articleReadingProvider).favorites;
    final main = !widget.favoritesOnly && widget.categoryId == null;
    final rows = catalog
        .search(_query, categoryId: widget.categoryId)
        .where(
          (row) => !widget.favoritesOnly || favorites.contains(row['id']),
        )
        .toList();
    final title = widget.favoritesOnly
        ? (ar ? 'المفضلة' : 'Favorites')
        : widget.categoryId != null
        ? articleText(catalog.category(widget.categoryId)['title'], ar)
        : AppSection.articles.title(context.l10n);
    void openList({bool favoritesOnly = false, String? categoryId}) {
      Navigator.of(context).push<void>(
        MaterialPageRoute(
          builder: (_) => _ArticleList(
            catalog: catalog,
            onRefresh: widget.onRefresh,
            favoritesOnly: favoritesOnly,
            categoryId: categoryId,
          ),
        ),
      );
    }

    Widget heading(String value) =>
        Text(value, style: Theme.of(context).textTheme.titleLarge);
    Widget tile(ArticleRecord row) =>
        _ArticleTile(catalog: catalog, article: row);
    final featured = catalog.articles
        .where((row) => row['featured'] == true)
        .toList();
    return Scaffold(
      appBar: AppBar(
        title: Text(title),
        actions: [
          if (main)
            IconButton(
              tooltip: ar ? 'المفضلة' : 'Favorites',
              icon: const Icon(Icons.bookmark_outline),
              onPressed: () => openList(favoritesOnly: true),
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
                  TextField(
                    key: const Key('articles-search'),
                    decoration: InputDecoration(
                      prefixIcon: const Icon(Icons.search),
                      hintText: ar ? 'ابحث في المقالات' : 'Search articles',
                    ),
                    onChanged: (value) => setState(() => _query = value),
                  ),
                  const SizedBox(height: AppSpacing.md),
                  if (main && _query.trim().isEmpty) ...[
                    if (featured.isNotEmpty) ...[
                      heading(ar ? 'مقالات مميزة' : 'Featured articles'),
                      for (final row in featured) tile(row),
                    ],
                    heading(ar ? 'التصنيفات' : 'Categories'),
                    Wrap(
                      spacing: AppSpacing.sm,
                      children: [
                        for (final category in catalog.categories)
                          ActionChip(
                            label: Text(articleText(category['title'], ar)),
                            onPressed: () => openList(
                              categoryId: category['id'] as String,
                            ),
                          ),
                      ],
                    ),
                    if (catalog.articles.isNotEmpty) ...[
                      heading(ar ? 'أحدث المقالات' : 'Latest articles'),
                      for (final row in catalog.latest().take(5)) tile(row),
                    ],
                    heading(ar ? 'جميع المقالات' : 'All articles'),
                  ],
                  if (rows.isEmpty)
                    Padding(
                      padding: const EdgeInsets.all(AppSpacing.md),
                      child: Text(
                        ar ? 'لا توجد مقالات مطابقة.' : 'No matching articles.',
                      ),
                    ),
                  for (final row in rows) tile(row),
                  const SizedBox(height: AppSpacing.lg),
                ],
              ),
            ),
          ],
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
    final id = article['id'] as String;
    final favorite = ref.watch(articleReadingProvider).favorites.contains(id);
    final description = articleText(article['description'], ar);
    return Card(
      child: ListTile(
        title: Text(articleText(article['title'], ar)),
        subtitle: description.isEmpty
            ? null
            : Text(description, maxLines: 2, overflow: TextOverflow.ellipsis),
        trailing: IconButton(
          tooltip: ar ? 'المفضلة' : 'Favorite',
          icon: Icon(favorite ? Icons.bookmark : Icons.bookmark_border),
          onPressed: () async {
            await ref.read(articleReadingProvider.notifier).toggleFavorite(id);
          },
        ),
        onTap: () => Navigator.of(context).push<void>(
          MaterialPageRoute(
            builder: (_) => ArticleDetailScreen(
              catalog: catalog,
              article: article,
            ),
          ),
        ),
      ),
    );
  }
}

Future<void> _share(BuildContext context, String text) async {
  try {
    await const MethodChannel('madar/share').invokeMethod<void>(
      'shareText',
      text,
    );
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

/// Safe textual Markdown subset. No HTML, remote embeds or executable links.
/// The entire body remains selectable, including quotes and list markers.
List<InlineSpan> articleSpans(String text, TextStyle base) {
  final spans = <InlineSpan>[];
  final emphasis = RegExp(r'(\*\*[^*\n]+\*\*|\*[^*\n]+\*)');
  final lines = text.split('\n');
  for (var index = 0; index < lines.length; index++) {
    var line = lines[index];
    var style = base;
    final heading = RegExp(r'^(#{1,6})\s+').firstMatch(line);
    if (heading != null) {
      line = line.substring(heading.end);
      style = base.copyWith(
        fontWeight: FontWeight.bold,
        fontSize: (base.fontSize ?? 16) + (heading.group(1)!.length < 3 ? 5 : 2),
      );
    } else if (line.startsWith('> ')) {
      line = '❝ ' + line.substring(2);
      style = base.copyWith(fontStyle: FontStyle.italic);
    } else if (line.startsWith('- ') || line.startsWith('* ')) {
      line = '• ' + line.substring(2);
    }
    var start = 0;
    for (final match in emphasis.allMatches(line)) {
      spans.add(TextSpan(text: line.substring(start, match.start), style: style));
      final value = match.group(0)!;
      final bold = value.startsWith('**');
      final count = bold ? 2 : 1;
      spans.add(
        TextSpan(
          text: value.substring(count, value.length - count),
          style: bold
              ? style.copyWith(fontWeight: FontWeight.bold)
              : style.copyWith(fontStyle: FontStyle.italic),
        ),
      );
      start = match.end;
    }
    spans.add(
      TextSpan(
        text: line.substring(start) + (index == lines.length - 1 ? '' : '\n'),
        style: style,
      ),
    );
  }
  return spans;
}

class ArticleDetailScreen extends ConsumerWidget {
  const ArticleDetailScreen({
    required this.catalog,
    required this.article,
    super.key,
  });

  final ArticleCatalog catalog;
  final ArticleRecord article;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final ar = _ar(context);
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
    final base = (Theme.of(context).textTheme.bodyLarge ?? const TextStyle())
        .copyWith(fontSize: 18 * reading.fontScale, height: 1.8);
    return Scaffold(
      appBar: AppBar(
        title: Text(title),
        actions: [
          IconButton(
            tooltip: ar ? 'المفضلة' : 'Favorite',
            icon: Icon(
              reading.favorites.contains(id)
                  ? Icons.bookmark
                  : Icons.bookmark_border,
            ),
            onPressed: () async {
              await ref.read(articleReadingProvider.notifier).toggleFavorite(id);
            },
          ),
          PopupMenuButton<bool>(
            tooltip: ar ? 'مشاركة' : 'Share',
            icon: const Icon(Icons.share),
            onSelected: (full) => _share(
              context,
              articleShareText(article, ar, full: full),
            ),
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
        children: [
          ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                const SizedBox(height: AppSpacing.md),
                if (cover != null)
                  Image.network(
                    cover.toString(),
                    fit: BoxFit.cover,
                    height: 180,
                    errorBuilder: (_, _, _) => const SizedBox.shrink(),
                  ),
                Text(title, style: Theme.of(context).textTheme.headlineSmall),
                if (category.isNotEmpty) Text(category),
                Row(
                  children: [
                    Expanded(child: Text(ar ? 'حجم الخط' : 'Text size')),
                    IconButton(
                      tooltip: ar ? 'تصغير' : 'Smaller',
                      icon: const Icon(Icons.remove),
                      onPressed: () async {
                        await ref
                            .read(articleReadingProvider.notifier)
                            .setFontScale(reading.fontScale - 0.1);
                      },
                    ),
                    IconButton(
                      tooltip: ar ? 'تكبير' : 'Larger',
                      icon: const Icon(Icons.add),
                      onPressed: () async {
                        await ref
                            .read(articleReadingProvider.notifier)
                            .setFontScale(reading.fontScale + 0.1);
                      },
                    ),
                  ],
                ),
                SelectableText.rich(
                  TextSpan(
                    children: articleSpans(
                      articleText(article['body'], ar),
                      base,
                    ),
                  ),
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
                  const SizedBox(height: AppSpacing.lg),
                  Text(
                    ar ? 'المراجع الشرعية' : 'References',
                    style: Theme.of(context).textTheme.titleLarge,
                  ),
                  SelectableText(references, style: base),
                ],
                if (source != null)
                  TextButton.icon(
                    onPressed: () => launchUrl(
                      source,
                      mode: LaunchMode.externalApplication,
                    ),
                    icon: const Icon(Icons.open_in_new),
                    label: Text(ar ? 'المصدر الخارجي' : 'External source'),
                  ),
                if (related.isNotEmpty) ...[
                  const SizedBox(height: AppSpacing.lg),
                  Text(
                    ar ? 'مقالات ذات صلة' : 'Related articles',
                    style: Theme.of(context).textTheme.titleLarge,
                  ),
                  for (final row in related)
                    _ArticleTile(catalog: catalog, article: row),
                ],
                const SizedBox(height: AppSpacing.lg),
              ],
            ),
          ),
        ],
      ),
    );
  }
}
