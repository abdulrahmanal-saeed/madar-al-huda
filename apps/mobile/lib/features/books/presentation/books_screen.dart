import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/localization/search_text.dart';
import '../../../core/platform/web_app.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/cover_image.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../downloads/data/download_usage.dart';
import '../data/books_store.dart';
import '../domain/book.dart';

/// The published PDF books, with a search and their categories.
class BooksScreen extends ConsumerStatefulWidget {
  const BooksScreen({super.key});

  @override
  ConsumerState<BooksScreen> createState() => _BooksScreenState();
}

class _BooksScreenState extends ConsumerState<BooksScreen> {
  String _query = '';
  String? _category;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final language = Localizations.localeOf(context).languageCode;
    final list = phoneOnlyFeatures ? ref.watch(booksProvider) : null;
    final loaded = list?.asData?.value;
    final all = loaded?.books ?? const <Book>[];
    final used = {for (final book in all) book.category};
    final categories = {
      for (final MapEntry(:key, :value)
          in (loaded?.categories ?? const <String, BookText>{}).entries)
        if (used.contains(key)) key: value,
    };
    // The category may have left with its last book.
    final category = categories.containsKey(_category) ? _category : null;
    final needle = normalizeSearch(_query);
    final shown = [
      for (final book in all)
        if ((category == null || book.category == category) &&
            (needle.isEmpty ||
                [
                  book.title.ar,
                  book.title.en,
                  book.author.ar,
                  book.author.en,
                ].any((text) => normalizeSearch(text).contains(needle))))
          book,
    ];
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
        _ when all.isEmpty => BooksMessage(l10n.booksNone),
        _ => RefreshIndicator(
          onRefresh: () => ref.refresh(booksProvider.future),
          child: CustomScrollView(
            slivers: [
              SliverToBoxAdapter(
                child: ResponsiveContent(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      const SizedBox(height: AppSpacing.md),
                      TextField(
                        key: const Key('books-search'),
                        onChanged: (value) => setState(() => _query = value),
                        decoration: InputDecoration(
                          prefixIcon: const Icon(Icons.search),
                          hintText: l10n.booksSearch,
                          isDense: true,
                          border: const OutlineInputBorder(
                            borderRadius: BorderRadius.all(Radius.circular(28)),
                          ),
                        ),
                      ),
                      if (categories.length > 1) ...[
                        const SizedBox(height: AppSpacing.sm),
                        Wrap(
                          spacing: AppSpacing.sm,
                          runSpacing: AppSpacing.xs,
                          children: [
                            ChoiceChip(
                              label: Text(l10n.booksAll),
                              selected: category == null,
                              onSelected: (_) =>
                                  setState(() => _category = null),
                            ),
                            for (final MapEntry(:key, :value)
                                in categories.entries)
                              ChoiceChip(
                                key: ValueKey('books-category-$key'),
                                label: Text(value.inLanguage(language)),
                                selected: category == key,
                                onSelected: (_) =>
                                    setState(() => _category = key),
                              ),
                          ],
                        ),
                      ],
                      const SizedBox(height: AppSpacing.md),
                      if (shown.isEmpty)
                        Padding(
                          padding: const EdgeInsets.all(AppSpacing.xl),
                          child: Text(
                            l10n.booksNoMatch,
                            textAlign: TextAlign.center,
                          ),
                        ),
                    ],
                  ),
                ),
              ),
              SliverResponsiveContent(
                sliver: SliverList.separated(
                  itemCount: shown.length,
                  separatorBuilder: (_, _) =>
                      const SizedBox(height: AppSpacing.sm),
                  itemBuilder: (_, index) => _BookRow(shown[index]),
                ),
              ),
              const SliverToBoxAdapter(child: SizedBox(height: AppSpacing.xxl)),
            ],
          ),
        ),
      },
    );
  }
}

/// «٢٤٠ صفحة · ٣ ميجابايت · بالعربية».
String bookFacts(BuildContext context, Book book) {
  final l10n = context.l10n;
  final language = Localizations.localeOf(context).languageCode;
  String number(num value) => localizedDigits('$value', language);
  return [
    l10n.booksPages(number(book.pages)),
    formatBytes(book.bytes, language, number),
    if (book.language == 'ar') l10n.booksLanguageAr else l10n.booksLanguageEn,
  ].join(' · ');
}

class BookCover extends StatelessWidget {
  const BookCover(this.book, {this.width = 56, super.key});

  final Book book;
  final double width;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final height = width * 1.5;
    final blank = Container(
      width: width,
      height: height,
      decoration: BoxDecoration(
        color: scheme.secondaryContainer,
        borderRadius: AppRadii.mdAll,
      ),
      alignment: Alignment.center,
      child: Icon(
        Icons.menu_book_outlined,
        size: width / 2,
        color: scheme.onSecondaryContainer,
      ),
    );
    return switch (book.coverUrl) {
      final url? => CoverImage(
        url,
        width: width,
        height: height,
        orElse: blank,
      ),
      null => blank,
    };
  }
}

class _BookRow extends ConsumerWidget {
  const _BookRow(this.book);

  final Book book;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final theme = Theme.of(context);
    final language = Localizations.localeOf(context).languageCode;
    final saved =
        ref.watch(savedBooksProvider).asData?.value.contains(book.id) ?? false;
    return MadarCard(
      key: ValueKey('book-${book.id}'),
      onTap: () => context.go(AppRoutes.book(book.id)),
      padding: const EdgeInsets.all(12),
      child: Row(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          BookCover(book),
          const SizedBox(width: AppSpacing.md),
          Expanded(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                Text(
                  book.title.inLanguage(language),
                  style: theme.textTheme.titleMedium,
                ),
                Text(book.author.inLanguage(language)),
                const SizedBox(height: AppSpacing.xs),
                Text(
                  bookFacts(context, book),
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: theme.colorScheme.onSurfaceVariant,
                  ),
                ),
              ],
            ),
          ),
          if (saved)
            Icon(
              Icons.offline_pin_outlined,
              color: theme.colorScheme.secondary,
              semanticLabel: context.l10n.booksSaved,
            ),
        ],
      ),
    );
  }
}

/// One sentence in the middle of an otherwise empty screen.
class BooksMessage extends StatelessWidget {
  const BooksMessage(this.text, {this.action, this.onAction, super.key});

  final String text;
  final String? action;
  final VoidCallback? onAction;

  @override
  Widget build(BuildContext context) => Center(
    child: SingleChildScrollView(
      padding: const EdgeInsets.all(AppSpacing.xl),
      child: Column(
        mainAxisSize: MainAxisSize.min,
        children: [
          Text(text, textAlign: TextAlign.center),
          if (action case final action?) ...[
            const SizedBox(height: AppSpacing.lg),
            FilledButton.tonal(onPressed: onAction, child: Text(action)),
          ],
        ],
      ),
    ),
  );
}
