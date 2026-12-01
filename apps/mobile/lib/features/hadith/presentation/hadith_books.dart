import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../quran/data/mushaf_edition.dart';
import '../data/hadith_app_data.dart';
import '../data/local/hadith_user_store.dart';
import '../domain/hadith_records.dart';
import 'hadith_downloads_screen.dart';
import 'hadith_learning.dart';
import 'hadith_record_reader.dart';
import 'hadith_search_screen.dart';

String _language(BuildContext context) =>
    Localizations.localeOf(context).languageCode;

void _push(BuildContext context, Widget screen) =>
    Navigator.of(context).push(MaterialPageRoute<void>(builder: (_) => screen));

/// Opens the downloads screen.
void openHadithDownloads(BuildContext context) =>
    _push(context, const HadithDownloadsScreen());

/// Opens the text search, optionally inside one book.
void openHadithSearch(
  BuildContext context, {
  String query = '',
  String? bookId,
}) => _push(context, HadithSearchScreen(initialQuery: query, bookId: bookId));

/// What the hadith home shows above the topics: where the reader stopped,
/// the installed books, and a way to get more. Nothing appears for a book
/// that is not installed, and counts come from the installed entries.
class HadithBooksHeader extends ConsumerWidget {
  const HadithBooksHeader({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = _language(context);
    final books = ref.watch(hadithBooksProvider).asData?.value ?? const [];
    final latest = ref.watch(hadithLatestPositionProvider).asData?.value;
    final latestBook = latest == null
        ? null
        : books.where((b) => b.id == latest.bookId).firstOrNull;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        const HadithDayCard(),
        if (latest != null && latestBook != null)
          Card(
            key: const Key('hadith-continue'),
            child: ListTile(
              leading: const Icon(Icons.play_circle_outline),
              title: Text(l10n.hadithContinueReading),
              subtitle: Text(latestBook.title.pick(language)),
              trailing: const Icon(Icons.chevron_right),
              onTap: () => _continueReading(context, ref, latestBook, latest),
            ),
          ),
        Row(
          children: [
            Expanded(
              child: Text(
                l10n.hadithBooksTitle,
                style: theme.textTheme.titleMedium,
              ),
            ),
            IconButton(
              key: const Key('hadith-open-downloads'),
              tooltip: l10n.hadithDownloadsTitle,
              onPressed: () => openHadithDownloads(context),
              icon: const Icon(Icons.download_outlined),
            ),
          ],
        ),
        if (books.isEmpty)
          Padding(
            padding: const EdgeInsets.only(bottom: AppSpacing.md),
            child: Text(
              l10n.hadithSearchNoBooks,
              style: theme.textTheme.bodyMedium,
            ),
          ),
        for (final book in books) _BookCard(book: book),
        const SizedBox(height: AppSpacing.lg),
      ],
    );
  }
}

/// Opens the reader at [position], with the whole book as its list.
Future<void> _continueReading(
  BuildContext context,
  WidgetRef ref,
  HadithBookInfo book,
  HadithReadingPosition position,
) async {
  final entries = await ref.read(
    hadithEntriesProvider((bookId: book.id, chapterId: null)).future,
  );
  if (!context.mounted || entries.isEmpty) return;
  final index = entries.indexWhere((e) => e.hadithId == position.stableId);
  _push(
    context,
    HadithRecordReaderScreen(
      items: [
        for (final e in entries) (stableId: e.hadithId, number: e.number),
      ],
      initialIndex: index < 0 ? 0 : index,
      bookId: book.id,
    ),
  );
}

class _BookCard extends ConsumerWidget {
  const _BookCard({required this.book});
  final HadithBookInfo book;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final language = _language(context);
    final digits = decimalFormat(language);
    final author = book.author.pick(language);
    return Card(
      margin: const EdgeInsets.only(bottom: AppSpacing.sm),
      child: ListTile(
        key: Key('hadith-book-${book.id}'),
        leading: const Icon(Icons.menu_book_outlined),
        title: Text(book.title.pick(language)),
        subtitle: Text(
          [
            if (author.isNotEmpty) author,
            l10n.hadithCount(digits.format(book.hadithCount), book.hadithCount),
          ].join(' · '),
        ),
        trailing: const Icon(Icons.chevron_right),
        onTap: () => _push(context, HadithBookScreen(bookId: book.id)),
      ),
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
          IconButton(
            tooltip: l10n.hadithSearchTitle,
            onPressed: () => openHadithSearch(context, bookId: bookId),
            icon: const Icon(Icons.search),
          ),
        ],
      ),
      body: book.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (_, _) => Center(child: Text(l10n.hadithUnavailable)),
        data: (info) {
          if (info == null) {
            return Center(
              child: Padding(
                padding: const EdgeInsets.all(AppSpacing.xl),
                child: Column(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Text(
                      l10n.hadithBookNotInstalled,
                      textAlign: TextAlign.center,
                    ),
                    const SizedBox(height: AppSpacing.md),
                    FilledButton.icon(
                      onPressed: () => openHadithDownloads(context),
                      icon: const Icon(Icons.download_outlined),
                      label: Text(l10n.hadithDownload),
                    ),
                  ],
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
          return ListView(
            padding: const EdgeInsets.all(AppSpacing.lg),
            children: [
              ResponsiveContent(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    if (author.isNotEmpty)
                      Text(author, style: theme.textTheme.titleMedium),
                    if (description.isNotEmpty) ...[
                      const SizedBox(height: AppSpacing.xs),
                      Text(description, style: theme.textTheme.bodyMedium),
                    ],
                    const SizedBox(height: AppSpacing.sm),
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
                      ].join(' · '),
                      key: const Key('hadith-book-counts'),
                      style: theme.textTheme.bodyMedium,
                    ),
                    if (progress.asData?.value case final p?
                        when p.total > 0) ...[
                      const SizedBox(height: AppSpacing.sm),
                      LinearProgressIndicator(value: p.read / p.total),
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
                    const SizedBox(height: AppSpacing.md),
                    TextField(
                      key: const Key('hadith-book-search'),
                      textInputAction: TextInputAction.search,
                      decoration: InputDecoration(
                        prefixIcon: const Icon(Icons.search),
                        hintText: l10n.hadithBookSearchHint,
                        border: const OutlineInputBorder(
                          borderRadius: BorderRadius.all(Radius.circular(28)),
                        ),
                        isDense: true,
                      ),
                      onSubmitted: (text) => openHadithSearch(
                        context,
                        query: text,
                        bookId: bookId,
                      ),
                    ),
                    const SizedBox(height: AppSpacing.md),
                    if (position.asData?.value case final saved?)
                      FilledButton.icon(
                        key: const Key('hadith-book-continue'),
                        onPressed: () =>
                            _continueReading(context, ref, info, saved),
                        icon: const Icon(Icons.play_arrow),
                        label: Text(l10n.hadithContinueReading),
                      ),
                    const SizedBox(height: AppSpacing.sm),
                    Card(
                      child: ListTile(
                        leading: const Icon(Icons.list_alt_outlined),
                        title: Text(l10n.hadithAllHadiths),
                        trailing: const Icon(Icons.chevron_right),
                        onTap: () =>
                            _push(context, HadithEntriesScreen(book: info)),
                      ),
                    ),
                    if (chapters.isNotEmpty) ...[
                      const SizedBox(height: AppSpacing.md),
                      Text(
                        l10n.hadithChaptersTitle,
                        style: theme.textTheme.titleMedium,
                      ),
                      const SizedBox(height: AppSpacing.xs),
                      for (final chapter in _inOrder(chapters))
                        Card(
                          margin: EdgeInsetsDirectional.only(
                            start: AppSpacing.lg * chapter.depth,
                            bottom: AppSpacing.xs,
                          ),
                          child: ListTile(
                            key: Key('hadith-chapter-${chapter.chapter.id}'),
                            title: Text(chapter.chapter.title.pick(language)),
                            trailing: const Icon(Icons.chevron_right),
                            onTap: () => _push(
                              context,
                              HadithEntriesScreen(
                                book: info,
                                chapter: chapter.chapter,
                              ),
                            ),
                          ),
                        ),
                    ],
                  ],
                ),
              ),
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

/// A book's hadiths in the edition's order, whole book or one chapter.
class HadithEntriesScreen extends ConsumerWidget {
  const HadithEntriesScreen({required this.book, this.chapter, super.key});

  final HadithBookInfo book;
  final HadithChapterInfo? chapter;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final language = _language(context);
    final entries = ref.watch(
      hadithEntriesProvider((bookId: book.id, chapterId: chapter?.id)),
    );
    return Scaffold(
      appBar: AppBar(
        title: Text(chapter?.title.pick(language) ?? book.title.pick(language)),
      ),
      body: entries.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (_, _) => Center(child: Text(l10n.hadithUnavailable)),
        data: (rows) => ListView.builder(
          padding: const EdgeInsets.all(AppSpacing.lg),
          itemCount: rows.length + (chapter == null ? 0 : 1),
          itemBuilder: (context, position) {
            final header = chapter;
            if (header != null && position == 0) {
              return _ChapterHeader(chapter: header);
            }
            final index = header == null ? position : position - 1;
            final entry = rows[index];
            final label = entry.title.pick(language).isNotEmpty
                ? entry.title.pick(language)
                : entry.preview.pick(language);
            return Card(
              margin: const EdgeInsets.only(bottom: AppSpacing.sm),
              child: ListTile(
                key: Key('hadith-entry-${entry.number}'),
                leading: CircleAvatar(
                  child: Text(localizedDigits(entry.number, language)),
                ),
                title: Text(
                  label,
                  maxLines: 3,
                  overflow: TextOverflow.ellipsis,
                ),
                onTap: () => _push(
                  context,
                  HadithRecordReaderScreen(
                    items: [
                      for (final e in rows)
                        (stableId: e.hadithId, number: e.number),
                    ],
                    initialIndex: index,
                    bookId: book.id,
                  ),
                ),
              ),
            );
          },
        ),
      ),
    );
  }
}

/// A chapter's introduction (often Quran verses), the verses it refers to with a way
/// into the Quran reader, and the source's guidance from those verses. Only what the
/// source has is drawn.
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
    return Card(
      key: const Key('hadith-chapter-header'),
      margin: const EdgeInsets.only(bottom: AppSpacing.md),
      child: Padding(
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
