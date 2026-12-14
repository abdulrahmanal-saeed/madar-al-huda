/// The tafsir reader: choose a book, switch quickly, compare two, search the
/// text, and read from the device when the book is downloaded.
library;

import 'dart:async';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_tokens.dart';
import '../application/tafsir_providers.dart';
import '../domain/tafsir_models.dart';
import '../domain/tafsir_text.dart';
import 'tafsir_manager.dart';
import 'tafsir_search.dart';
import 'tafsir_view.dart';

class TafsirReader extends ConsumerStatefulWidget {
  const TafsirReader({
    super.key,
    required this.surah,
    required this.ayah,
    required this.language,
    this.onAyahChanged,
    this.showManage = true,
    this.onEntryChanged,
    this.initialBook,
  });

  /// The book to open on, such as the one a link names.
  final String? initialBook;

  final int surah;
  final int ayah;
  final String language;

  /// Lets the host screen follow a previous/next verse move.
  final ValueChanged<int>? onAyahChanged;
  final bool showManage;

  /// The passage currently shown, so the host can share it with its source.
  final ValueChanged<TafsirEntry?>? onEntryChanged;

  @override
  ConsumerState<TafsirReader> createState() => _TafsirReaderState();
}

class _TafsirReaderState extends ConsumerState<TafsirReader> {
  int? _ayah;
  late String? _book = widget.initialBook;
  String? _compare;

  int get _current => _ayah ?? widget.ayah;

  @override
  void didUpdateWidget(covariant TafsirReader oldWidget) {
    super.didUpdateWidget(oldWidget);
    if (oldWidget.ayah != widget.ayah || oldWidget.surah != widget.surah) {
      _ayah = null;
    }
  }

  void _go(int ayah) {
    if (ayah < 1) return;
    setState(() => _ayah = ayah);
    widget.onAyahChanged?.call(ayah);
  }

  Future<void> _copyPassage(TafsirBook book, int ayah) async {
    final entry = await ref.read(
      tafsirEntryProvider((book: book.id, ayah: '${widget.surah}:$ayah'))
          .future,
    );
    if (entry == null) return;
    final text = tafsirPlainText(entry.text);
    if (text.isEmpty) return;
    await Clipboard.setData(ClipboardData(text: text));
    if (!mounted) return;
    ScaffoldMessenger.of(context)
        .showSnackBar(SnackBar(content: Text(context.l10n.readerCopied)));
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final manifest = ref.watch(tafsirManifestProvider);
    final installed =
        ref.watch(tafsirInstalledProvider).asData?.value ??
        const <InstalledTafsir>[];
    final installedIds = {for (final entry in installed) entry.id};
    final books = manifest.asData?.value.ordered ?? const <TafsirBook>[];
    final preferred = ref.watch(tafsirPreferredProvider);
    final chosen =
        _book ??
        (preferred != null && books.any((book) => book.id == preferred)
            ? preferred
            : ref
                  .read(tafsirPreferredProvider.notifier)
                  .resolve(
                    manifest.asData?.value ?? TafsirManifest.empty,
                    widget.language,
                  ));
    if (books.isEmpty) {
      return Center(
        child: Padding(
          padding: const EdgeInsets.all(AppSpacing.lg),
          child: Text(
            manifest.isLoading ? l10n.readerTafsirLoading : l10n.tafsirNoBooks,
            textAlign: TextAlign.center,
          ),
        ),
      );
    }
    final book = books.firstWhere(
      (item) => item.id == chosen,
      orElse: () => books.first,
    );
    final compareBook = _compare == null
        ? null
        : books.where((item) => item.id == _compare).firstOrNull;
    final scale = ref.watch(tafsirTextScaleProvider);

    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        _BookChips(
          books: books,
          selected: book.id,
          installed: installedIds,
          onSelected: (id) {
            setState(() => _book = id);
            unawaited(ref.read(tafsirPreferredProvider.notifier).select(id));
          },
        ),
        SingleChildScrollView(
          scrollDirection: Axis.horizontal,
          child: Row(
            children: [
              IconButton(
                tooltip: l10n.tafsirPreviousVerse,
                onPressed: _current > 1 ? () => _go(_current - 1) : null,
                icon: const Icon(Icons.keyboard_arrow_up),
              ),
              IconButton(
                tooltip: l10n.tafsirNextVerse,
                onPressed: () => _go(_current + 1),
                icon: const Icon(Icons.keyboard_arrow_down),
              ),
              const SizedBox(width: 8),
              const TafsirTextSizeButtons(),
              IconButton(
                tooltip: l10n.readerCopy,
                onPressed: () => _copyPassage(book, _current),
                icon: const Icon(Icons.copy_outlined),
              ),
              IconButton(
                tooltip: l10n.tafsirSearch,
                onPressed: () => showTafsirSearch(
                  context,
                  book: book,
                  onSelected: (ayah) {
                    final parsed = TafsirAyah.tryParse(ayah);
                    if (parsed != null && parsed.surah == widget.surah) {
                      _go(parsed.ayah);
                    }
                  },
                ),
                icon: const Icon(Icons.search),
              ),
              if (compareBook == null)
                TextButton.icon(
                  onPressed: () {
                    final other = books
                        .where((item) => item.id != book.id)
                        .firstOrNull;
                    if (other != null) setState(() => _compare = other.id);
                  },
                  icon: const Icon(Icons.compare_arrows),
                  label: Text(l10n.tafsirCompare),
                )
              else
                TextButton.icon(
                  onPressed: () => setState(() => _compare = null),
                  icon: const Icon(Icons.close),
                  label: Text(l10n.tafsirCloseCompare),
                ),
              if (widget.showManage)
                IconButton(
                  tooltip: l10n.tafsirOpenManager,
                  onPressed: () => openTafsirManager(context),
                  icon: const Icon(Icons.download_for_offline_outlined),
                ),
            ],
          ),
        ),
        if (compareBook != null)
          _BookChips(
            books: books.where((item) => item.id != book.id).toList(),
            selected: compareBook.id,
            installed: installedIds,
            label: l10n.tafsirCompareWith,
            onSelected: (id) => setState(() => _compare = id),
          ),
        Expanded(
          child: ListView(
            padding: const EdgeInsets.only(bottom: AppSpacing.lg),
            children: [
              _Passage(
                book: book,
                surah: widget.surah,
                ayah: _current,
                language: book.language,
                scale: scale,
                onEntry: widget.onEntryChanged,
              ),
              if (compareBook != null) ...[
                const Divider(height: AppSpacing.xl),
                _Passage(
                  book: compareBook,
                  surah: widget.surah,
                  ayah: _current,
                  language: compareBook.language,
                  scale: scale,
                ),
              ],
            ],
          ),
        ),
      ],
    );
  }
}

class _BookChips extends StatelessWidget {
  const _BookChips({
    required this.books,
    required this.selected,
    required this.installed,
    required this.onSelected,
    this.label,
  });

  final List<TafsirBook> books;
  final String selected;
  final Set<String> installed;
  final ValueChanged<String> onSelected;
  final String? label;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    return SingleChildScrollView(
      scrollDirection: Axis.horizontal,
      padding: const EdgeInsets.symmetric(vertical: 4),
      child: Row(
        children: [
          if (label != null)
            Padding(
              padding: const EdgeInsetsDirectional.only(end: 8),
              child: Text(
                label!,
                style: Theme.of(context).textTheme.labelLarge,
              ),
            ),
          for (final book in books)
            Padding(
              padding: const EdgeInsetsDirectional.only(end: 8),
              child: ChoiceChip(
                key: Key('tafsir-book-${book.id}'),
                label: Row(
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    if (!installed.contains(book.id))
                      const Padding(
                        padding: EdgeInsetsDirectional.only(end: 4),
                        child: Icon(Icons.cloud_outlined, size: 14),
                      ),
                    Text(
                      book.name(Localizations.localeOf(context).languageCode),
                    ),
                  ],
                ),
                tooltip: installed.contains(book.id)
                    ? l10n.hadithBookOffline
                    : l10n.tafsirNotDownloaded,
                selected: book.id == selected,
                onSelected: (_) => onSelected(book.id),
              ),
            ),
        ],
      ),
    );
  }
}

class _Passage extends ConsumerWidget {
  const _Passage({
    required this.book,
    required this.surah,
    required this.ayah,
    required this.language,
    required this.scale,
    this.onEntry,
  });

  final TafsirBook book;
  final int surah;
  final int ayah;
  final String language;
  final double scale;
  final ValueChanged<TafsirEntry?>? onEntry;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final query = (book: book.id, ayah: '$surah:$ayah');
    final entry = ref.watch(tafsirEntryProvider(query));
    ref.listen(tafsirEntryProvider(query), (previous, next) {
      final value = next.asData?.value;
      if (value != null) {
        unawaited(
          ref
              .read(tafsirLastReadProvider.notifier)
              .remember(book.id, query.ayah),
        );
      }
    });
    return entry.when(
      loading: () => const Padding(
        padding: EdgeInsets.all(AppSpacing.lg),
        child: Center(child: CircularProgressIndicator()),
      ),
      error: (error, _) => Padding(
        padding: const EdgeInsets.all(AppSpacing.md),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(tafsirErrorMessage(context, error)),
            TextButton(
              onPressed: () => ref.invalidate(tafsirEntryProvider(query)),
              child: Text(l10n.readerRetry),
            ),
          ],
        ),
      ),
      data: (value) {
        if (value == null) {
          return Padding(
            padding: const EdgeInsets.all(AppSpacing.md),
            child: Text(l10n.readerTafsirUnavailable),
          );
        }
        if (onEntry != null) {
          WidgetsBinding.instance.addPostFrameCallback((_) {
            if (context.mounted) onEntry!(value);
          });
        }
        final covers = value.ayahs.length > 1;
        return Padding(
          padding: const EdgeInsets.all(AppSpacing.sm),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (covers)
                Padding(
                  padding: const EdgeInsets.only(bottom: AppSpacing.sm),
                  child: Wrap(
                    spacing: 8,
                    runSpacing: 4,
                    children: [
                      if (covers)
                        Chip(
                          label: Text(
                            l10n.tafsirPassage(
                              tafsirDigits(
                                context,
                                int.tryParse(value.from.split(':').last) ??
                                    ayah,
                              ),
                              tafsirDigits(
                                context,
                                int.tryParse(value.to.split(':').last) ?? ayah,
                              ),
                            ),
                          ),
                          visualDensity: VisualDensity.compact,
                        ),
                      if (value.edited)
                        Chip(
                          label: Text(l10n.tafsirEdited),
                          visualDensity: VisualDensity.compact,
                        ),
                    ],
                  ),
                ),
              Directionality(
                textDirection: value.direction == 'ltr'
                    ? TextDirection.ltr
                    : TextDirection.rtl,
                child: TafsirHtml(
                  html: value.text,
                  language: value.language,
                  scale: scale,
                ),
              ),
              const SizedBox(height: AppSpacing.sm),
              Text(
                l10n.tafsirSource(
                  [
                        book.author(
                          Localizations.localeOf(context).languageCode,
                        ),
                        book.name(Localizations.localeOf(context).languageCode),
                      ]
                      .where((part) => part.isNotEmpty)
                      .join(context.labelSeparator),
                ),
                style: Theme.of(context).textTheme.bodySmall,
              ),
            ],
          ),
        );
      },
    );
  }
}

/// Opens the tafsir download manager.
void openTafsirManager(BuildContext context) {
  Navigator.of(
    context,
  ).push(MaterialPageRoute<void>(builder: (_) => const TafsirManagerScreen()));
}
