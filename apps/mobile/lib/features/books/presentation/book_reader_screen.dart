import 'dart:async';
import 'dart:typed_data';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../data/book_files.dart';
import '../data/book_pages.dart';
import '../data/books_store.dart';
import '../domain/book.dart';
import 'books_screen.dart';

/// Reads a saved book page by page. An Arabic book turns from the right,
/// whatever the app's own language is.
class BookReaderScreen extends ConsumerStatefulWidget {
  const BookReaderScreen({required this.id, super.key});

  final String id;

  @override
  ConsumerState<BookReaderScreen> createState() => _BookReaderScreenState();
}

class _BookReaderScreenState extends ConsumerState<BookReaderScreen> {
  OpenBook? _open;
  PageController? _pages;
  String? _file;
  bool _damaged = false;
  bool _zoomed = false;
  int _page = 0;

  @override
  void dispose() {
    _pages?.dispose();
    unawaited(_open?.close());
    super.dispose();
  }

  Future<void> _start(Book book) async {
    _file = book.fileName;
    OpenBook? open;
    try {
      final file = await ref.read(bookFilesProvider).saved(book);
      if (file != null) {
        open = await ref.read(bookPagesProvider).open(file.path);
      }
    } on Object {
      // Any failure to open means the same to a reader.
    }
    if (!mounted || _file != book.fileName) {
      await open?.close();
      return;
    }
    setState(() {
      _damaged = open == null;
      if (open == null) return;
      _open = open;
      _page = (ref.read(bookPlacesProvider)[book.id] ?? 0).clamp(
        0,
        open.pages - 1,
      );
      _pages = PageController(initialPage: _page);
    });
  }

  void _turned(int page) {
    setState(() {
      _page = page;
      // The enlarged page is gone; the new one starts at its own size.
      _zoomed = false;
    });
    unawaited(ref.read(bookPlacesProvider.notifier).set(widget.id, page));
  }

  Future<void> _choose() async {
    final pages = _open?.pages ?? 1;
    final language = Localizations.localeOf(context).languageCode;
    var chosen = _page;
    final page = await showDialog<int>(
      context: context,
      builder: (context) => StatefulBuilder(
        builder: (context, update) => AlertDialog(
          title: Text(context.l10n.booksGoTo),
          content: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Text(
                context.l10n.booksPage(
                  localizedDigits('${chosen + 1}', language),
                  localizedDigits('$pages', language),
                ),
              ),
              Slider(
                key: const Key('book-slider'),
                value: chosen.toDouble(),
                max: (pages - 1).toDouble(),
                divisions: pages - 1,
                label: localizedDigits('${chosen + 1}', language),
                onChanged: (value) => update(() => chosen = value.round()),
              ),
            ],
          ),
          actions: [
            TextButton(
              onPressed: () => Navigator.pop(context),
              child: Text(context.l10n.booksCancel),
            ),
            FilledButton(
              onPressed: () => Navigator.pop(context, chosen),
              child: Text(context.l10n.booksGoTo),
            ),
          ],
        ),
      ),
    );
    if (page != null && mounted) _pages?.jumpToPage(page);
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final language = Localizations.localeOf(context).languageCode;
    final list = ref.watch(booksProvider).asData?.value;
    final book = list?.find(widget.id);
    // The file that is open stays open while its book is still published.
    if (book != null && _file == null) {
      unawaited(Future.microtask(() => mounted ? _start(book) : null));
    }
    final open = _open;
    final pages = _pages;
    final reading = book != null && open != null && pages != null;
    return Scaffold(
      appBar: AppBar(
        title: Text(book?.title.inLanguage(language) ?? l10n.booksTitle),
      ),
      body: switch (null) {
        _ when list != null && book == null => BooksMessage(l10n.booksGone),
        _ when _damaged && book != null => BooksMessage(
          l10n.booksDamaged,
          action: l10n.booksRemove,
          onAction: () async {
            await ref.read(bookDownloadsProvider.notifier).remove(book);
            if (context.mounted) Navigator.pop(context);
          },
        ),
        _ when reading => Directionality(
          textDirection: book.language == 'ar'
              ? TextDirection.rtl
              : TextDirection.ltr,
          child: PageView.builder(
            key: const Key('book-pages'),
            controller: pages,
            itemCount: open.pages,
            // While a page is enlarged, a drag moves it and turns nothing.
            physics: _zoomed ? const NeverScrollableScrollPhysics() : null,
            onPageChanged: _turned,
            itemBuilder: (context, index) => _BookPage(
              key: ValueKey('book-page-$index'),
              open: open,
              index: index,
              onZoom: (zoomed) {
                if (zoomed != _zoomed) setState(() => _zoomed = zoomed);
              },
            ),
          ),
        ),
        _ => const Center(child: MadarLoader()),
      },
      bottomNavigationBar: !reading
          ? null
          : SafeArea(
              child: Padding(
                padding: const EdgeInsets.symmetric(vertical: AppSpacing.xs),
                child: Center(
                  heightFactor: 1,
                  child: TextButton(
                    key: const Key('book-page-number'),
                    onPressed: open.pages > 1
                        ? () => unawaited(_choose())
                        : null,
                    child: Text(
                      l10n.booksPage(
                        localizedDigits('${_page + 1}', language),
                        localizedDigits('${open.pages}', language),
                      ),
                    ),
                  ),
                ),
              ),
            ),
    );
  }
}

class _BookPage extends StatefulWidget {
  const _BookPage({
    required this.open,
    required this.index,
    required this.onZoom,
    super.key,
  });

  final OpenBook open;
  final int index;
  final ValueChanged<bool> onZoom;

  @override
  State<_BookPage> createState() => _BookPageState();
}

class _BookPageState extends State<_BookPage> {
  final _view = TransformationController();
  Future<Uint8List>? _picture;
  int _width = 0;

  @override
  void initState() {
    super.initState();
    _view.addListener(_zoomed);
  }

  void _zoomed() => widget.onZoom(_view.value.getMaxScaleOnAxis() > 1.01);

  @override
  void dispose() {
    _view.dispose();
    super.dispose();
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final language = Localizations.localeOf(context).languageCode;
    return LayoutBuilder(
      builder: (context, box) {
        // Twice the points of the screen, so letters stay sharp enlarged.
        final width =
            (box.maxWidth * MediaQuery.devicePixelRatioOf(context) * 2)
                .round()
                .clamp(200, 2400);
        if (_picture == null || width != _width) {
          _width = width;
          _picture = widget.open.draw(widget.index, width);
        }
        return FutureBuilder(
          future: _picture,
          builder: (context, drawn) {
            if (drawn.hasError) {
              return BooksMessage(
                l10n.booksPageFailed,
                action: l10n.booksRetry,
                onAction: () => setState(() => _picture = null),
              );
            }
            final picture = drawn.data;
            if (picture == null) return const Center(child: MadarLoader());
            return InteractiveViewer(
              transformationController: _view,
              maxScale: 5,
              child: Center(
                child: Image.memory(
                  picture,
                  gaplessPlayback: true,
                  fit: BoxFit.contain,
                  width: box.maxWidth,
                  height: box.maxHeight,
                  // The page is a picture: a screen reader can only name it.
                  semanticLabel: l10n.booksPage(
                    localizedDigits('${widget.index + 1}', language),
                    localizedDigits('${widget.open.pages}', language),
                  ),
                  errorBuilder: (_, _, _) => BooksMessage(l10n.booksPageFailed),
                ),
              ),
            );
          },
        );
      },
    );
  }
}
