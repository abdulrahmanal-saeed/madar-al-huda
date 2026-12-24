import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../data/books_store.dart';
import '../domain/book.dart';
import 'book_screen.dart';
import 'books_screen.dart';

/// The books kept on this phone, in the download center. Nothing when there
/// are none.
class SavedBooks extends ConsumerWidget {
  const SavedBooks({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final language = Localizations.localeOf(context).languageCode;
    final saved = ref.watch(savedBooksProvider).asData?.value ?? const {};
    final books = [
      for (final book
          in ref.watch(booksProvider).asData?.value?.books ?? const <Book>[])
        if (saved.contains(book.id)) book,
    ];
    if (books.isEmpty) return const SizedBox.shrink();
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Padding(
          padding: const EdgeInsets.fromLTRB(
            AppSpacing.xs,
            AppSpacing.xl,
            AppSpacing.xs,
            AppSpacing.sm,
          ),
          child: Text(
            context.l10n.booksTitle,
            style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w700),
          ),
        ),
        MadarCard(
          padding: EdgeInsets.zero,
          child: Column(
            children: [
              for (final book in books)
                ListTile(
                  key: ValueKey('saved-book-${book.id}'),
                  leading: const Icon(Icons.menu_book_outlined),
                  title: Text(book.title.inLanguage(language)),
                  subtitle: Text(bookFacts(context, book)),
                  onTap: () => unawaited(openBook(context, book)),
                  trailing: IconButton(
                    tooltip: context.l10n.booksRemove,
                    icon: const Icon(Icons.delete_outline),
                    onPressed: () => unawaited(removeBook(context, ref, book)),
                  ),
                ),
            ],
          ),
        ),
      ],
    );
  }
}
