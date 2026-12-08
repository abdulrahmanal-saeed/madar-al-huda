import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/responsive_content.dart';
import '../data/hadith_app_data.dart';
import '../domain/hadith_highlight.dart';
import '../domain/hadith_records.dart';
import 'hadith_record_reader.dart';

/// Searches the installed hadith texts: text, title, narrator, book, number,
/// explanation, benefits, topics and sources, in Arabic or English, with or
/// without tashkeel. Results are ranked, marked and paged.
class HadithSearchScreen extends ConsumerStatefulWidget {
  const HadithSearchScreen({this.initialQuery = '', this.bookId, super.key});

  final String initialQuery;

  /// Starts the search inside one book.
  final String? bookId;

  @override
  ConsumerState<HadithSearchScreen> createState() => _HadithSearchState();
}

class _HadithSearchState extends ConsumerState<HadithSearchScreen> {
  static const _page = 20;
  late final TextEditingController _controller = TextEditingController(
    text: widget.initialQuery,
  );
  late String _query = widget.initialQuery;
  late String? _bookId = widget.bookId;
  String? _tone;
  bool _favoritesOnly = false;
  bool _narratorOnly = false;
  int _limit = _page;
  Timer? _debounce;

  @override
  void dispose() {
    _debounce?.cancel();
    _controller.dispose();
    super.dispose();
  }

  void _changed(String text) {
    _debounce?.cancel();
    _debounce = Timer(const Duration(milliseconds: 300), () {
      if (mounted) {
        setState(() {
          _query = text;
          _limit = _page;
        });
      }
    });
  }

  void _filter(VoidCallback change) => setState(() {
    change();
    _limit = _page;
  });

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = Localizations.localeOf(context).languageCode;
    final digits = decimalFormat(language);
    final books = ref.watch(hadithBooksProvider).asData?.value ?? const [];
    final searching = _query.trim().isNotEmpty;
    final result = searching
        ? ref.watch(
            hadithSearchProvider((
              text: _query,
              bookId: _bookId,
              tone: _tone,
              favoritesOnly: _favoritesOnly,
              narratorOnly: _narratorOnly,
              limit: _limit,
            )),
          )
        : null;
    return Scaffold(
      appBar: AppBar(title: Text(l10n.hadithSearchTitle)),
      body: ResponsiveContent(
        child: ListView(
          padding: const EdgeInsets.all(AppSpacing.lg),
          children: [
            TextField(
              key: const Key('hadith-text-search'),
              controller: _controller,
              autofocus: widget.initialQuery.isEmpty,
              textInputAction: TextInputAction.search,
              decoration: InputDecoration(
                prefixIcon: const Icon(Icons.search),
                hintText: l10n.hadithSearchTextsHint,
                border: const OutlineInputBorder(
                  borderRadius: BorderRadius.all(Radius.circular(28)),
                ),
                isDense: true,
              ),
              onChanged: _changed,
              onSubmitted: (text) => _filter(() => _query = text),
            ),
            const SizedBox(height: AppSpacing.sm),
            Wrap(
              spacing: AppSpacing.sm,
              runSpacing: AppSpacing.xs,
              crossAxisAlignment: WrapCrossAlignment.center,
              children: [
                if (books.length > 1 || _bookId != null)
                  DropdownButton<String?>(
                    key: const Key('hadith-filter-book'),
                    value: books.any((b) => b.id == _bookId) ? _bookId : null,
                    hint: Text(l10n.hadithFilterBook),
                    items: [
                      DropdownMenuItem(
                        value: null,
                        child: Text(l10n.hadithFilterAllBooks),
                      ),
                      for (final book in books)
                        DropdownMenuItem(
                          value: book.id,
                          child: Text(book.title.pick(language)),
                        ),
                    ],
                    onChanged: (value) => _filter(() => _bookId = value),
                  ),
                for (final (tone, label) in [
                  ('authentic', l10n.hadithFilterAuthentic),
                  ('good', l10n.hadithFilterGood),
                  ('weak', l10n.hadithFilterWeak),
                ])
                  FilterChip(
                    key: Key('hadith-filter-$tone'),
                    label: Text(label),
                    selected: _tone == tone,
                    onSelected: (on) => _filter(() => _tone = on ? tone : null),
                  ),
                FilterChip(
                  key: const Key('hadith-filter-narrator'),
                  selected: _narratorOnly,
                  label: Text(l10n.hadithNarratorOnly),
                  onSelected: (on) => _filter(() => _narratorOnly = on),
                ),
                FilterChip(
                  key: const Key('hadith-filter-favorites'),
                  label: Text(l10n.hadithFilterFavorites),
                  selected: _favoritesOnly,
                  onSelected: (on) => _filter(() => _favoritesOnly = on),
                ),
              ],
            ),
            const SizedBox(height: AppSpacing.md),
            if (books.isEmpty && ref.watch(hadithBooksProvider).hasValue)
              Text(l10n.hadithSearchNoBooks)
            else if (result == null)
              const SizedBox.shrink()
            else
              result.when(
                loading: () => const Padding(
                  padding: EdgeInsets.all(AppSpacing.xl),
                  child: Center(child: MadarLoader()),
                ),
                error: (_, _) => Text(l10n.hadithUnavailable),
                data: (page) {
                  if (page.hits.isEmpty) {
                    return Padding(
                      padding: const EdgeInsets.all(AppSpacing.xl),
                      child: Text(
                        l10n.hadithSearchNoResults,
                        key: const Key('hadith-no-results'),
                        textAlign: TextAlign.center,
                      ),
                    );
                  }
                  return Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      Text(
                        l10n.hadithResultCount(
                          digits.format(page.total),
                          page.total,
                        ),
                        key: const Key('hadith-result-count'),
                        style: theme.textTheme.labelLarge,
                      ),
                      const SizedBox(height: AppSpacing.xs),
                      for (final (index, hit) in page.hits.indexed)
                        _ResultTile(
                          hit: hit,
                          query: _query,
                          language: language,
                          onTap: () => Navigator.of(context).push(
                            MaterialPageRoute<void>(
                              builder: (_) => HadithRecordReaderScreen(
                                items: [
                                  for (final h in page.hits)
                                    (stableId: h.stableId, number: null),
                                ],
                                initialIndex: index,
                              ),
                            ),
                          ),
                        ),
                      if (page.total > page.hits.length)
                        TextButton(
                          key: const Key('hadith-search-more'),
                          onPressed: () => setState(() => _limit += _page),
                          child: Text(l10n.hadithSearchMore),
                        ),
                    ],
                  );
                },
              ),
          ],
        ),
      ),
    );
  }
}

class _ResultTile extends StatelessWidget {
  const _ResultTile({
    required this.hit,
    required this.query,
    required this.language,
    required this.onTap,
  });

  final HadithSearchHit hit;
  final String query;
  final String language;
  final VoidCallback onTap;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final title = hit.title.pick(language);
    // Show the language the words matched in; the text itself is untouched.
    final english = hit.snippet.en;
    final useEnglish =
        language != 'ar' &&
        english.isNotEmpty &&
        highlightSegments(english, query).any((s) => s.match);
    final text = useEnglish
        ? english
        : hit.snippet.ar.isNotEmpty
        ? hit.snippet.ar
        : english;
    final snippet = hadithSnippet(text, query);
    return Card(
      margin: const EdgeInsets.only(bottom: AppSpacing.sm),
      child: InkWell(
        onTap: onTap,
        child: Padding(
          padding: const EdgeInsets.all(AppSpacing.md),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              if (title.isNotEmpty)
                Text(
                  title,
                  style: theme.textTheme.titleSmall,
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                ),
              Text.rich(
                TextSpan(
                  children: [
                    for (final segment in highlightSegments(snippet, query))
                      TextSpan(
                        text: segment.text,
                        style: segment.match
                            ? TextStyle(
                                fontWeight: FontWeight.w700,
                                backgroundColor:
                                    theme.colorScheme.primaryContainer,
                              )
                            : null,
                      ),
                  ],
                ),
                textDirection: useEnglish
                    ? TextDirection.ltr
                    : TextDirection.rtl,
                style: theme.textTheme.bodyMedium?.copyWith(height: 1.6),
              ),
            ],
          ),
        ),
      ),
    );
  }
}
