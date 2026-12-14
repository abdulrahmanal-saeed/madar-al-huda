import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../quran/data/mushaf_edition.dart';
import '../../related/presentation/related_content_section.dart';
import '../data/hadith_app_data.dart';
import '../data/hadith_entry_list.dart';
import '../data/hadith_repository.dart';
import '../data/local/hadith_user_store.dart';
import '../domain/hadith_records.dart';
import 'hadith_learning.dart';
import 'hadith_record_reader.dart';
import 'hadith_search_screen.dart';

String _language(BuildContext context) =>
    Localizations.localeOf(context).languageCode;

void _push(BuildContext context, Widget screen) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => screen));

/// Opens the text search, optionally inside one book.
void openHadithSearch(
  BuildContext context, {
  String query = '',
  String? bookId,
}) => _push(context, HadithSearchScreen(initialQuery: query, bookId: bookId));

/// The Books tab: where the reader stopped, and every published book. A
/// book that is not installed can still be read online; installed books
/// open without a connection. Counts are the published hadiths only.
class HadithBooksTab extends ConsumerWidget {
  const HadithBooksTab({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final grid = ref.watch(hadithGridProvider);
    final library = ref.watch(hadithLibraryProvider);
    final books = library.asData?.value.books ?? const <HadithLibraryBook>[];
    final offline = library.asData?.value.onlineAvailable == false;
    final installedBooks = [
      for (final b in books)
        if (b.installed != null) b.installed!,
    ];
    final latest = ref.watch(hadithLatestPositionProvider).asData?.value;
    final latestBook = latest == null
        ? null
        : installedBooks.where((b) => b.id == latest.bookId).firstOrNull ??
              books
                  .where((b) => b.id == latest.bookId)
                  .map((b) => b.info)
                  .firstOrNull;
    final language = _language(context);
    return CustomScrollView(
      key: const Key('hadith-books-tab'),
      slivers: [
        SliverResponsiveContent(
          sliver: SliverList.list(
            children: [
              Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  const SizedBox(height: AppSpacing.md),
                  if (latest != null && latestBook != null)
                    Card(
                      margin: const EdgeInsets.only(bottom: AppSpacing.sm),
                      color: theme.colorScheme.primaryContainer,
                      child: Padding(
                        padding: const EdgeInsets.all(AppSpacing.md),
                        child: Column(
                          crossAxisAlignment: CrossAxisAlignment.stretch,
                          children: [
                            Text(
                              latestBook.title.pick(language),
                              style: theme.textTheme.titleMedium?.copyWith(
                                color: theme.colorScheme.onPrimaryContainer,
                              ),
                            ),
                            const SizedBox(height: AppSpacing.sm),
                            FilledButton.icon(
                              key: const Key('hadith-continue'),
                              onPressed: () => _continueReading(
                                context,
                                ref,
                                latestBook,
                                latest,
                              ),
                              icon: const Icon(Icons.play_arrow),
                              label: Text(l10n.hadithContinueReading),
                            ),
                          ],
                        ),
                      ),
                    ),
                  const HadithDayCard(showDay: false),
                  const SizedBox(height: AppSpacing.lg),
                  Text(
                    l10n.hadithBooksTitle,
                    style: theme.textTheme.titleMedium,
                  ),
                  if (books.isNotEmpty)
                    Align(
                      alignment: AlignmentDirectional.centerEnd,
                      child: SegmentedButton<bool>(
                        segments: [
                          ButtonSegment(
                            value: false,
                            icon: const Icon(Icons.view_list_outlined),
                            label: Text(language == 'ar' ? 'قائمة' : 'List'),
                          ),
                          ButtonSegment(
                            value: true,
                            icon: const Icon(Icons.grid_view),
                            label: Text(language == 'ar' ? 'شبكة' : 'Grid'),
                          ),
                        ],
                        selected: {grid},
                        showSelectedIcon: false,
                        onSelectionChanged: (values) async {
                          try {
                            await ref
                                .read(hadithGridProvider.notifier)
                                .set(values.single);
                          } on Object {
                            if (context.mounted) {
                              ScaffoldMessenger.of(context).showSnackBar(
                                SnackBar(content: Text(l10n.localSaveFailed)),
                              );
                            }
                          }
                        },
                      ),
                    ),
                  const SizedBox(height: AppSpacing.sm),
                  if (ref.watch(hadithWithdrawalNoticeProvider)
                      case final notice when notice.isNotEmpty)
                    Card(
                      key: const Key('hadith-withdrawn-notice'),
                      child: ListTile(
                        leading: const Icon(Icons.info_outline),
                        title: Text(
                          [
                            l10n.hadithWithdrawnNotice(
                              notice
                                  .map((b) => b.title.pick(language))
                                  .join('، '),
                            ),
                            if (notice.any((b) => b.replacement))
                              l10n.hadithWithdrawnReplaced,
                          ].join(' '),
                        ),
                        trailing: TextButton(
                          onPressed: () => ref
                              .read(hadithWithdrawalNoticeProvider.notifier)
                              .dismiss(),
                          child: Text(l10n.hadithWithdrawnDismiss),
                        ),
                      ),
                    ),
                  if (offline)
                    Padding(
                      padding: const EdgeInsets.only(bottom: AppSpacing.sm),
                      child: Row(
                        key: const Key('hadith-books-offline'),
                        children: [
                          const Icon(Icons.cloud_off_outlined, size: 18),
                          const SizedBox(width: AppSpacing.sm),
                          Expanded(
                            child: Text(
                              l10n.hadithBooksOfflineNote,
                              style: theme.textTheme.bodySmall,
                            ),
                          ),
                        ],
                      ),
                    ),
                  if (library.isLoading && books.isEmpty)
                    const Padding(
                      padding: EdgeInsets.all(AppSpacing.xl),
                      child: Center(child: MadarLoader()),
                    ),
                  if (library.hasError)
                    Padding(
                      padding: const EdgeInsets.all(AppSpacing.xl),
                      child: Column(
                        children: [
                          Text(
                            l10n.hadithUnavailable,
                            textAlign: TextAlign.center,
                          ),
                          TextButton(
                            onPressed: () =>
                                ref.invalidate(hadithLibraryProvider),
                            child: Text(l10n.readerRetry),
                          ),
                        ],
                      ),
                    ),
                  if (!library.isLoading && !library.hasError && books.isEmpty)
                    Padding(
                      padding: const EdgeInsets.only(bottom: AppSpacing.md),
                      child: Text(
                        l10n.hadithBooksEmpty,
                        key: const Key('hadith-books-empty'),
                        style: theme.textTheme.bodyMedium,
                      ),
                    ),
                ],
              ),
              if (grid)
                LayoutBuilder(
                  builder: (context, constraints) {
                    final largeText =
                        MediaQuery.textScalerOf(context).scale(14) > 20;
                    final columns = largeText || constraints.maxWidth < 320
                        ? 1
                        : constraints.maxWidth >= 620
                        ? 3
                        : 2;
                    final width =
                        (constraints.maxWidth - (columns - 1) * AppSpacing.sm) /
                        columns;
                    return Wrap(
                      spacing: AppSpacing.sm,
                      children: [
                        for (final book in books)
                          SizedBox(
                            width: width,
                            child: _BookCard(book: book, grid: true),
                          ),
                      ],
                    );
                  },
                )
              else
                for (final book in books) _BookCard(book: book),
              const SizedBox(height: AppSpacing.lg),
            ],
          ),
        ),
      ],
    );
  }
}

/// Opens the reader at [position], with the whole book as its list. The list
/// is paged, so a collection of any size opens at the right hadith without
/// loading the ones before it.
Future<void> _continueReading(
  BuildContext context,
  WidgetRef ref,
  HadithBookInfo book,
  HadithReadingPosition position,
) async {
  final repository = await ref.read(hadithRepositoryProvider.future);
  final index = await repository.entryIndex(book.id, position.stableId);
  final list = await ref.read(
    hadithEntryListProvider((bookId: book.id, chapterId: null)).future,
  );
  if (!context.mounted || list.total == 0) return;
  _push(
    context,
    HadithRecordReaderScreen(
      source: HadithEntryListSource(list),
      initialIndex: index ?? 0,
      bookId: book.id,
    ),
  );
}

class _BookCard extends ConsumerWidget {
  const _BookCard({required this.book, this.grid = false});
  final HadithLibraryBook book;
  final bool grid;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = _language(context);
    final digits = decimalFormat(language);
    final info = book.info;
    final author = info.author.pick(language);
    // Both languages are shown; the one the app speaks comes first.
    final other = language == 'ar' ? info.title.en : info.title.ar;
    final position = ref
        .watch(hadithBookPositionProvider(book.id))
        .asData
        ?.value;
    final progress = book.isInstalled
        ? ref.watch(hadithBookProgressProvider(book.id)).asData?.value
        : null;
    final cover = _Cover(
      url: info.coverUrl,
      title: info.title.ar.isNotEmpty ? info.title.ar : info.title.en,
      bookId: info.id,
    );
    final details = Column(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        Text(info.title.pick(language), style: theme.textTheme.titleMedium),
        if (other.isNotEmpty && other != info.title.pick(language))
          Text(
            other,
            key: Key('hadith-book-other-title-${book.id}'),
            style: theme.textTheme.bodySmall,
          ),
        const SizedBox(height: AppSpacing.xs),
        Text(
          [
            if (author.isNotEmpty) author,
            l10n.hadithCount(digits.format(info.hadithCount), info.hadithCount),
          ].join(context.labelSeparator),
          key: Key('hadith-book-count-${book.id}'),
          style: theme.textTheme.bodyMedium,
        ),
        const SizedBox(height: AppSpacing.xs),
        _StatusLine(book: book),
      ],
    );
    final tint = MadarCategory.library.colors(theme.brightness);
    return Padding(
      padding: const EdgeInsets.only(bottom: AppSpacing.sm),
      child: MadarCard(
        key: Key('hadith-book-${book.id}'),
        onTap: () => _push(context, HadithBookScreen(bookId: book.id)),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            if (grid)
              Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Center(child: cover),
                  const SizedBox(height: AppSpacing.sm),
                  details,
                ],
              )
            else
              Row(
                crossAxisAlignment: CrossAxisAlignment.start,
                children: [
                  cover,
                  const SizedBox(width: AppSpacing.md),
                  Expanded(child: details),
                  const Icon(Icons.chevron_right),
                ],
              ),
            if (progress != null && progress.total > 0) ...[
              const SizedBox(height: AppSpacing.sm),
              MadarBar(
                value: progress.read / progress.total,
                color: tint.foreground,
                background: tint.background,
              ),
              const SizedBox(height: AppSpacing.xs),
              Text(
                l10n.hadithReadProgress(
                  digits.format(progress.read),
                  digits.format(progress.total),
                ),
                style: theme.textTheme.bodySmall,
              ),
            ],
            if (position?.entryId case final number? when number.isNotEmpty)
              Padding(
                padding: const EdgeInsets.only(top: AppSpacing.xs),
                child: Text(
                  l10n.hadithLastRead(localizedDigits(number, language)),
                  key: Key('hadith-book-last-read-${book.id}'),
                  style: theme.textTheme.bodySmall,
                ),
              ),
          ],
        ),
      ),
    );
  }
}

class _Cover extends StatelessWidget {
  const _Cover({required this.url, required this.title, required this.bookId});

  final String url;
  final String title;
  final String bookId;

  @override
  Widget build(BuildContext context) {
    // Original, bundled-style book artwork; no publisher cover is copied.
    // An editorially supplied HTTPS cover takes precedence when available.
    const colors = [
      Color(0xFF16483D),
      Color(0xFF56312B),
      Color(0xFF243D61),
      Color(0xFF513C5B),
      Color(0xFF5A451E),
    ];
    final color =
        colors[bookId.codeUnits.fold<int>(0, (sum, unit) => sum + unit) %
            colors.length];
    const gold = Color(0xFFE8CB83);
    final artwork = ExcludeSemantics(
      child: DecoratedBox(
        decoration: BoxDecoration(
          color: color,
          borderRadius: BorderRadius.circular(5),
          border: Border.all(color: gold, width: 1),
        ),
        child: Padding(
          padding: const EdgeInsetsDirectional.fromSTEB(7, 5, 4, 5),
          child: DecoratedBox(
            decoration: BoxDecoration(
              border: Border.all(color: gold, width: 0.7),
              borderRadius: BorderRadius.circular(3),
            ),
            child: Padding(
              padding: const EdgeInsets.all(3),
              child: Center(
                child: RichText(
                  textAlign: TextAlign.center,
                  maxLines: 4,
                  overflow: TextOverflow.ellipsis,
                  text: TextSpan(
                    text: title,
                    style: const TextStyle(
                      color: gold,
                      fontSize: 11,
                      height: 1.1,
                      fontWeight: FontWeight.bold,
                    ),
                  ),
                ),
              ),
            ),
          ),
        ),
      ),
    );
    return Container(
      key: const Key('hadith-book-cover'),
      width: 72,
      height: 96,
      clipBehavior: Clip.antiAlias,
      decoration: BoxDecoration(
        color: color,
        borderRadius: BorderRadius.circular(6),
      ),
      child: url.startsWith('https://')
          ? Image.network(
              url,
              fit: BoxFit.cover,
              errorBuilder: (_, _, _) => artwork,
            )
          : artwork,
    );
  }
}

/// Indicates whether the book can be read offline.
class _StatusLine extends StatelessWidget {
  const _StatusLine({required this.book});
  final HadithLibraryBook book;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final (IconData icon, String label) = book.isInstalled
        ? (Icons.offline_pin_outlined, l10n.hadithBookOffline)
        : (Icons.cloud_outlined, l10n.hadithBookOnlineOnly);
    return Row(
      mainAxisSize: MainAxisSize.min,
      children: [
        Icon(icon, size: 16, color: theme.colorScheme.primary),
        const SizedBox(width: AppSpacing.xs),
        Flexible(
          child: Text(
            label,
            key: Key('hadith-book-status-${book.id}'),
            style: theme.textTheme.labelMedium,
          ),
        ),
      ],
    );
  }
}

/// A book: its details, real counts, reading progress, chapters and a search
/// inside it.
class HadithBookScreen extends ConsumerWidget {
  const HadithBookScreen({required this.bookId, super.key});
  final String bookId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = _language(context);
    final digits = decimalFormat(language);
    final book = ref.watch(hadithBookProvider(bookId));
    return Scaffold(
      appBar: AppBar(
        title: Text(book.asData?.value?.title.pick(language) ?? ''),
        actions: [
          RelatedButton(type: 'hadith_book', id: bookId),
          IconButton(
            tooltip: l10n.hadithSearchTitle,
            onPressed: () => openHadithSearch(context, bookId: bookId),
            icon: const Icon(Icons.search),
          ),
        ],
      ),
      body: book.when(
        loading: () => const Center(child: MadarLoader()),
        error: (_, _) => Center(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Text(l10n.hadithUnavailable),
              TextButton(
                onPressed: () => ref.invalidate(hadithBookProvider(bookId)),
                child: Text(l10n.readerRetry),
              ),
            ],
          ),
        ),
        data: (info) {
          if (info == null) {
            return Center(
              child: Padding(
                padding: const EdgeInsets.all(AppSpacing.xl),
                child: Text(
                  l10n.hadithBookNotInstalled,
                  textAlign: TextAlign.center,
                ),
              ),
            );
          }
          final progress = ref.watch(hadithBookProgressProvider(bookId));
          final position = ref.watch(hadithBookPositionProvider(bookId));
          final chapters =
              ref.watch(hadithChaptersProvider(bookId)).asData?.value ??
              const <HadithChapterInfo>[];
          final author = info.author.pick(language);
          final description = info.description.pick(language);
          final tint = MadarCategory.library.colors(theme.brightness);
          return CustomScrollView(
            key: const Key('hadith-entries-list'),
            slivers: [
              SliverResponsiveContent(
                sliver: SliverToBoxAdapter(
                  child: Padding(
                    padding: const EdgeInsets.symmetric(
                      vertical: AppSpacing.md,
                    ),
                    child: Column(
                      crossAxisAlignment: CrossAxisAlignment.stretch,
                      children: [
                        MadarCard(
                          child: Column(
                            crossAxisAlignment: CrossAxisAlignment.stretch,
                            children: [
                              if (author.isNotEmpty)
                                Text(
                                  author,
                                  style: const TextStyle(
                                    fontSize: 15,
                                    fontWeight: FontWeight.w600,
                                  ),
                                ),
                              if (description.isNotEmpty) ...[
                                const SizedBox(height: AppSpacing.xs),
                                Text(
                                  description,
                                  style: theme.textTheme.bodyMedium,
                                ),
                              ],
                              Text(
                                [
                                  l10n.hadithCount(
                                    digits.format(info.hadithCount),
                                    info.hadithCount,
                                  ),
                                  if (info.chapterCount > 0)
                                    l10n.hadithChapterCount(
                                      digits.format(info.chapterCount),
                                      info.chapterCount,
                                    ),
                                ].join(context.labelSeparator),
                                key: const Key('hadith-book-counts'),
                                style: theme.textTheme.bodyMedium,
                              ),
                              if (progress.asData?.value case final p?
                                  when p.total > 0) ...[
                                const SizedBox(height: AppSpacing.sm),
                                MadarBar(
                                  value: p.read / p.total,
                                  color: tint.foreground,
                                  background: tint.background,
                                ),
                                const SizedBox(height: AppSpacing.xs),
                                Text(
                                  l10n.hadithReadProgress(
                                    digits.format(p.read),
                                    digits.format(p.total),
                                  ),
                                  key: const Key('hadith-book-progress'),
                                  style: theme.textTheme.bodySmall,
                                ),
                              ],
                            ],
                          ),
                        ),
                        const SizedBox(height: AppSpacing.md),
                        TextField(
                          key: const Key('hadith-book-search'),
                          textInputAction: TextInputAction.search,
                          decoration: InputDecoration(
                            prefixIcon: const Icon(Icons.search),
                            hintText: l10n.hadithBookSearchHint,
                            border: const OutlineInputBorder(
                              borderRadius: BorderRadius.all(
                                Radius.circular(14),
                              ),
                            ),
                            isDense: true,
                          ),
                          onSubmitted: (text) => openHadithSearch(
                            context,
                            query: text,
                            bookId: bookId,
                          ),
                        ),
                        if (chapters.isNotEmpty) ...[
                          const SizedBox(height: AppSpacing.md),
                          MadarCard(
                            padding: EdgeInsets.zero,
                            child: ExpansionTile(
                              key: const Key('hadith-book-chapters'),
                              leading: const MadarRowIcon(
                                Icons.format_list_bulleted_rounded,
                                category: MadarCategory.library,
                              ),
                              title: Text(
                                l10n.hadithChaptersTitle,
                                style: const TextStyle(
                                  fontSize: 15,
                                  fontWeight: FontWeight.w600,
                                ),
                              ),
                              tilePadding: const EdgeInsets.symmetric(
                                horizontal: 14,
                              ),
                              shape: const Border(),
                              collapsedShape: const Border(),
                              children: [
                                for (final entry in _inOrder(chapters))
                                  ListTile(
                                    key: Key(
                                      'hadith-chapter-${entry.chapter.id}',
                                    ),
                                    contentPadding: EdgeInsetsDirectional.only(
                                      start: AppSpacing.md * (1 + entry.depth),
                                    ),
                                    title: Text(
                                      entry.chapter.title.pick(language),
                                    ),
                                    trailing: const Icon(Icons.chevron_right),
                                    onTap: () => _push(
                                      context,
                                      _HadithChapterScreen(
                                        chapter: entry.chapter,
                                      ),
                                    ),
                                  ),
                              ],
                            ),
                          ),
                        ],
                        if (position.asData?.value case final saved?) ...[
                          const SizedBox(height: AppSpacing.sm),
                          FilledButton.icon(
                            key: const Key('hadith-book-continue'),
                            onPressed: () =>
                                _continueReading(context, ref, info, saved),
                            icon: const Icon(Icons.play_arrow),
                            label: Text(l10n.hadithContinueReading),
                          ),
                        ],
                      ],
                    ),
                  ),
                ),
              ),
              _HadithEntrySliver(bookId: bookId),
              const SliverToBoxAdapter(child: SizedBox(height: AppSpacing.md)),
            ],
          );
        },
      ),
    );
  }
}

/// Chapters parent first, children under them, each with its depth.
List<({HadithChapterInfo chapter, int depth})> _inOrder(
  List<HadithChapterInfo> chapters,
) {
  final children = <String?, List<HadithChapterInfo>>{};
  final ids = {for (final c in chapters) c.id};
  for (final chapter in chapters) {
    // A chapter whose parent is missing is shown at the top level.
    final parent = ids.contains(chapter.parentId) ? chapter.parentId : null;
    (children[parent] ??= []).add(chapter);
  }
  final ordered = <({HadithChapterInfo chapter, int depth})>[];
  void walk(String? parent, int depth) {
    for (final chapter in children[parent] ?? const <HadithChapterInfo>[]) {
      ordered.add((chapter: chapter, depth: depth));
      if (depth < 6) walk(chapter.id, depth + 1);
    }
  }

  walk(null, 0);
  return ordered;
}

class _HadithChapterScreen extends StatelessWidget {
  const _HadithChapterScreen({required this.chapter});

  final HadithChapterInfo chapter;

  @override
  Widget build(BuildContext context) {
    return Scaffold(
      appBar: AppBar(
        title: Text(chapter.title.pick(_language(context))),
        actions: [RelatedButton(type: 'hadith_chapter', id: chapter.id)],
      ),
      body: CustomScrollView(
        key: const Key('hadith-entries-list'),
        slivers: [
          SliverResponsiveContent(
            sliver: SliverToBoxAdapter(
              child: Padding(
                padding: const EdgeInsets.only(top: AppSpacing.md),
                child: _ChapterHeader(chapter: chapter),
              ),
            ),
          ),
          _HadithEntrySliver(bookId: chapter.bookId, chapterId: chapter.id),
          const SliverToBoxAdapter(child: SizedBox(height: AppSpacing.md)),
        ],
      ),
    );
  }
}

/// Opens one chapter of an installed book. False when it is not on the device.
Future<bool> openHadithChapter(
  BuildContext context,
  WidgetRef ref,
  String bookId,
  String chapterId,
) async {
  final chapters = await ref.read(hadithChaptersProvider(bookId).future);
  final chapter = chapters.where((c) => c.id == chapterId).firstOrNull;
  if (chapter == null || !context.mounted) return false;
  await Navigator.of(context).push<void>(
    MaterialPageRoute(builder: (_) => _HadithChapterScreen(chapter: chapter)),
  );
  return true;
}

/// Loads only the entries near the viewport, in pages shared with the reader.
class _HadithEntrySliver extends ConsumerWidget {
  const _HadithEntrySliver({required this.bookId, this.chapterId});

  final String bookId;
  final String? chapterId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final provider = hadithEntryListProvider((
      bookId: bookId,
      chapterId: chapterId,
    ));
    final entries = ref.watch(provider);
    return SliverResponsiveContent(
      sliver: entries.when(
        loading: () =>
            const SliverToBoxAdapter(child: Center(child: MadarLoader())),
        error: (_, _) => SliverToBoxAdapter(
          child: Column(
            children: [
              Text(l10n.hadithUnavailable),
              TextButton(
                onPressed: () => ref.invalidate(provider),
                child: Text(l10n.readerRetry),
              ),
            ],
          ),
        ),
        data: (list) => SliverList.builder(
          itemCount: list.total,
          itemBuilder: (context, index) => _EntryRow(
            key: ValueKey('hadith-entry-row-$index'),
            list: list,
            index: index,
            bookId: bookId,
          ),
        ),
      ),
    );
  }
}

class _EntryRow extends StatelessWidget {
  const _EntryRow({
    required this.list,
    required this.index,
    required this.bookId,
    super.key,
  });

  final HadithEntryList list;
  final int index;
  final String bookId;

  @override
  Widget build(BuildContext context) {
    final language = _language(context);
    return FutureBuilder<HadithEntry?>(
      future: list.at(index),
      builder: (context, snapshot) {
        final entry = snapshot.data;
        if (entry == null) {
          return Padding(
            padding: const EdgeInsets.only(bottom: AppSpacing.sm),
            child: MadarCard(
              padding: EdgeInsets.zero,
              child: ListTile(
                title: snapshot.connectionState == ConnectionState.done
                    ? Text(context.l10n.hadithUnavailable)
                    : const LinearProgressIndicator(),
              ),
            ),
          );
        }
        final label = entry.title.pick(language).isNotEmpty
            ? entry.title.pick(language)
            : entry.preview.pick(language);
        final tint = MadarCategory.library.colors(Theme.of(context).brightness);
        return Padding(
          padding: const EdgeInsets.only(bottom: AppSpacing.sm),
          child: MadarCard(
            padding: EdgeInsets.zero,
            child: ListTile(
              key: Key('hadith-entry-${entry.number}'),
              contentPadding: const EdgeInsets.symmetric(
                horizontal: 14,
                vertical: 4,
              ),
              leading: Container(
                width: 40,
                height: 40,
                alignment: Alignment.center,
                decoration: BoxDecoration(
                  color: tint.background,
                  borderRadius: BorderRadius.circular(12),
                ),
                child: FittedBox(
                  child: Padding(
                    padding: const EdgeInsets.all(4),
                    child: Text(
                      localizedDigits(entry.number, language),
                      style: TextStyle(
                        color: tint.foreground,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                  ),
                ),
              ),
              title: Text(
                label,
                maxLines: 3,
                overflow: TextOverflow.ellipsis,
                style: const TextStyle(fontSize: 14.5, height: 1.6),
              ),
              onTap: () => _push(
                context,
                HadithRecordReaderScreen(
                  source: HadithEntryListSource(list),
                  initialIndex: index,
                  bookId: bookId,
                ),
              ),
            ),
          ),
        );
      },
    );
  }
}

class _ChapterHeader extends ConsumerWidget {
  const _ChapterHeader({required this.chapter});

  final HadithChapterInfo chapter;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final language = _language(context);
    final theme = Theme.of(context);
    final l10n = context.l10n;
    final intro = chapter.intro.pick(language);
    final guidance = chapter.description.pick(language);
    if (intro.isEmpty && guidance.isEmpty && chapter.quranRefs.isEmpty) {
      return const SizedBox.shrink();
    }
    final edition = ref.watch(mushafEditionProvider).asData?.value;
    final digits = decimalFormat(language);
    return Padding(
      padding: const EdgeInsets.only(bottom: AppSpacing.md),
      child: MadarCard(
        key: const Key('hadith-chapter-header'),
        padding: const EdgeInsets.all(AppSpacing.lg),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            if (intro.isNotEmpty)
              Text(
                intro,
                key: const Key('hadith-chapter-intro'),
                style: theme.textTheme.bodyLarge?.copyWith(height: 1.8),
              ),
            if (chapter.quranRefs.isNotEmpty) ...[
              const SizedBox(height: AppSpacing.md),
              Text(l10n.hadithChapterVerses, style: theme.textTheme.labelLarge),
              const SizedBox(height: AppSpacing.xs),
              Wrap(
                spacing: AppSpacing.sm,
                children: [
                  for (final ref in chapter.quranRefs)
                    ActionChip(
                      key: Key('hadith-verse-${ref.surah}-${ref.from}'),
                      label: Text(
                        l10n.hadithVerseRef(
                          ref.to - ref.from + 1,
                          edition != null && ref.surah <= edition.surahs.length
                              ? edition.surahs[ref.surah - 1].name(language)
                              : digits.format(ref.surah),
                          ref.from == ref.to
                              ? digits.format(ref.from)
                              : '${digits.format(ref.from)}–${digits.format(ref.to)}',
                        ),
                      ),
                      // Pushed, not replaced: the reader comes back to this chapter.
                      onPressed: () => context.push(
                        Uri(
                          path: AppRoutes.quran,
                          queryParameters: {
                            'surah': '${ref.surah}',
                            'ayah': '${ref.from}',
                          },
                        ).toString(),
                      ),
                    ),
                ],
              ),
            ],
            if (guidance.isNotEmpty) ...[
              const SizedBox(height: AppSpacing.md),
              Text(
                guidance,
                key: const Key('hadith-chapter-guidance'),
                style: theme.textTheme.bodyMedium?.copyWith(height: 1.7),
              ),
            ],
          ],
        ),
      ),
    );
  }
}
