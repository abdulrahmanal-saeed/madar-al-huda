import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/content/collection_downloads.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/platform/web_app.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../downloads/data/download_usage.dart';
import '../data/book_files.dart';
import '../data/books_store.dart';
import '../domain/book.dart';
import 'book_reader_screen.dart';
import 'books_screen.dart';

/// One book: what it is, who holds its right, and its file on this phone.
class BookScreen extends ConsumerWidget {
  const BookScreen({required this.id, super.key});

  final String id;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final list = phoneOnlyFeatures ? ref.watch(booksProvider) : null;
    final loaded = list?.asData?.value;
    final book = loaded?.find(id);
    return Scaffold(
      appBar: AppBar(title: Text(l10n.booksTitle)),
      body: switch (list) {
        null => BooksMessage(l10n.booksPhoneOnly),
        AsyncValue(isLoading: true, hasValue: false) => const Center(
          child: MadarLoader(),
        ),
        _ when loaded == null => BooksMessage(
          l10n.booksUnavailable,
          action: l10n.booksRetry,
          onAction: () => ref.invalidate(booksProvider),
        ),
        _ when book == null => BooksMessage(l10n.booksGone),
        _ => _BookBody(
          book,
          loaded.categories[book.category] ?? (ar: '', en: ''),
        ),
      },
    );
  }
}

/// Opens the reader over the whole app, without the dock.
Future<void> openBook(BuildContext context, Book book) => Navigator.of(
  context,
  rootNavigator: true,
).push(MaterialPageRoute<void>(builder: (_) => BookReaderScreen(id: book.id)));

String bookProblemText(BuildContext context, BookProblem problem) =>
    switch (problem) {
      BookProblem.space => context.l10n.booksNoSpace,
      BookProblem.damaged => context.l10n.booksBadDownload,
      BookProblem.gone => context.l10n.booksGone,
      BookProblem.network => context.l10n.booksNoConnection,
    };

Future<void> removeBook(BuildContext context, WidgetRef ref, Book book) async {
  final l10n = context.l10n;
  final agreed = await showDialog<bool>(
    context: context,
    builder: (context) => AlertDialog(
      title: Text(l10n.booksRemove),
      content: Text(l10n.booksRemoveBody),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(context, false),
          child: Text(l10n.booksCancel),
        ),
        FilledButton(
          onPressed: () => Navigator.pop(context, true),
          child: Text(l10n.booksRemove),
        ),
      ],
    ),
  );
  if (agreed ?? false) {
    await ref.read(bookDownloadsProvider.notifier).remove(book);
  }
}

class _BookBody extends ConsumerWidget {
  const _BookBody(this.book, this.category);

  final Book book;
  final BookText category;

  Future<void> _downloadAndRead(BuildContext context, WidgetRef ref) async {
    final language = Localizations.localeOf(context).languageCode;
    final here = await ref
        .read(bookDownloadsProvider.notifier)
        .start(book, book.title.inLanguage(language));
    // The reader opens only for someone who is still looking at this book.
    if (here &&
        context.mounted &&
        (ModalRoute.of(context)?.isCurrent ?? false)) {
      await openBook(context, book);
    }
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = Localizations.localeOf(context).languageCode;
    String number(num value) => localizedDigits('$value', language);
    final saved = ref.watch(savedBooksProvider).asData?.value.contains(book.id);
    final place = ref.watch(bookPlacesProvider)[book.id] ?? 0;
    final download = ref.watch(bookDownloadsProvider);
    final mine = download?.id == book.id ? download : null;
    final busy = ref.watch(collectionDownloadsProvider)?.running ?? false;
    final running = mine != null && mine.problem == null;
    final facts = category.inLanguage(language);
    return SingleChildScrollView(
      padding: const EdgeInsets.symmetric(vertical: AppSpacing.lg),
      child: ResponsiveContent(
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                BookCover(book, width: 96),
                const SizedBox(width: AppSpacing.lg),
                Expanded(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.start,
                    children: [
                      Semantics(
                        header: true,
                        child: Text(
                          book.title.inLanguage(language),
                          style: theme.textTheme.titleLarge,
                        ),
                      ),
                      const SizedBox(height: AppSpacing.xs),
                      Text(book.author.inLanguage(language)),
                      const SizedBox(height: AppSpacing.sm),
                      Text(
                        [
                          if (facts.isNotEmpty) facts,
                          bookFacts(context, book),
                        ].join(' · '),
                        style: theme.textTheme.bodySmall,
                      ),
                    ],
                  ),
                ),
              ],
            ),
            const SizedBox(height: AppSpacing.lg),
            if (running) ...[
              LinearProgressIndicator(value: mine.received / book.bytes),
              const SizedBox(height: AppSpacing.sm),
              Row(
                children: [
                  Expanded(
                    child: Text(
                      l10n.booksDownloading(
                        number(mine.received * 100 ~/ book.bytes),
                      ),
                    ),
                  ),
                  TextButton(
                    key: const Key('book-stop'),
                    onPressed: ref
                        .read(collectionDownloadsProvider.notifier)
                        .stop,
                    child: Text(l10n.booksStop),
                  ),
                ],
              ),
            ] else if (saved ?? false) ...[
              FilledButton.icon(
                key: const Key('book-read'),
                onPressed: () => unawaited(openBook(context, book)),
                icon: const Icon(Icons.menu_book_outlined),
                label: Text(
                  place > 0
                      ? l10n.booksContinue(
                          number(place.clamp(0, book.pages - 1) + 1),
                        )
                      : l10n.booksRead,
                ),
              ),
              TextButton.icon(
                key: const Key('book-remove'),
                onPressed: () => unawaited(removeBook(context, ref, book)),
                icon: const Icon(Icons.delete_outline),
                label: Text(l10n.booksRemove),
              ),
            ] else
              FilledButton.icon(
                key: const Key('book-download'),
                onPressed: busy || saved == null
                    ? null
                    : () => unawaited(_downloadAndRead(context, ref)),
                icon: const Icon(Icons.download),
                label: Text(
                  l10n.booksDownload(formatBytes(book.bytes, language, number)),
                ),
              ),
            if (busy && !running && saved == false) Text(l10n.booksBusy),
            if (mine?.problem case final problem?)
              Padding(
                padding: const EdgeInsets.only(top: AppSpacing.sm),
                child: Semantics(
                  liveRegion: true,
                  child: Text(
                    bookProblemText(context, problem),
                    style: TextStyle(color: theme.colorScheme.error),
                  ),
                ),
              ),
            const SizedBox(height: AppSpacing.lg),
            Text(book.about.inLanguage(language)),
            const SizedBox(height: AppSpacing.lg),
            Text(
              l10n.booksRights(book.holder),
              style: theme.textTheme.bodySmall?.copyWith(
                color: theme.colorScheme.onSurfaceVariant,
              ),
            ),
          ],
        ),
      ),
    );
  }
}
