/// What opens about one verse of the Mushaf: a small menu on a tap, and its
/// tafsir.
library;

import 'dart:async';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../tafsir/presentation/tafsir_reader.dart';
import '../data/chapter_reciters.dart';
import '../data/local_quran_bookmarks.dart';
import '../data/mushaf_edition.dart';
import '../data/quran_enc.dart';
import '../domain/quran_storage_contracts.dart';
import 'quran_meaning_view.dart';
import 'recitation_player.dart';
import 'verse_share.dart';

/// A verse and what can be done with it.
@immutable
class VerseContext {
  const VerseContext({
    required this.edition,
    required this.surah,
    required this.ayah,
    required this.reciters,
    required this.listen,
  });

  final MushafEdition edition;
  final MushafSurah surah;
  final int ayah;
  final List<ChapterReciter> reciters;

  /// Recites from the verse, or the whole surah when it is null.
  final void Function(ChapterReciter reciter, AyahRef? from) listen;

  MushafVerse get verse =>
      edition.verses[edition.surahStarts[surah.id - 1] + ayah - 1];

  VerseContext at(int ayah) => VerseContext(
    edition: edition,
    surah: surah,
    ayah: ayah,
    reciters: reciters,
    listen: listen,
  );
}

/// The verse, listening from it, its tafsir and the smaller actions.
Future<void> showVerseMenu(BuildContext context, VerseContext verse) async {
  final tafsir = await showModalBottomSheet<bool>(
    context: context,
    // Over the player and the navigation bar.
    useRootNavigator: true,
    isScrollControlled: true,
    useSafeArea: true,
    showDragHandle: true,
    builder: (_) => _VerseMenu(verse: verse),
  );
  if (tafsir == true && context.mounted) await showVerseTafsir(context, verse);
}

Future<void> showVerseTafsir(BuildContext context, VerseContext verse) =>
    showModalBottomSheet<void>(
      context: context,
      useRootNavigator: true,
      isScrollControlled: true,
      useSafeArea: true,
      showDragHandle: true,
      builder: (_) => FractionallySizedBox(
        heightFactor: .92,
        // Its own messages, which would be hidden behind it otherwise.
        child: ScaffoldMessenger(
          child: Scaffold(
            backgroundColor: Colors.transparent,
            body: _TafsirSheet(verse: verse),
          ),
        ),
      ),
    );

/// A recording without verse times can only start at its beginning.
bool _timed(ChapterReciter reciter) =>
    reciter.foundationId != null || reciter.highlights;

String _verseTitle(BuildContext context, VerseContext verse) {
  final language = Localizations.localeOf(context).languageCode;
  return '${verse.surah.name(language)}${context.labelSeparator}${context.l10n.readerVerseLabel(decimalFormat(language).format(verse.ayah))}';
}

class _VerseText extends StatelessWidget {
  const _VerseText(this.text, {this.maxLines});

  final String text;
  final int? maxLines;

  @override
  Widget build(BuildContext context) => Text(
    text,
    maxLines: maxLines,
    overflow: maxLines == null ? null : TextOverflow.ellipsis,
    textDirection: TextDirection.rtl,
    style: const TextStyle(
      fontFamily: AppTheme.quranFontFamily,
      fontSize: 22,
      height: 1.75,
    ),
  );
}

/// The verse above its tafsir: its first lines, so the tafsir shows at once
/// under the longest verses too, and all of it on a tap.
class _VerseHeader extends StatefulWidget {
  const _VerseHeader({required this.text, super.key});

  final String text;

  @override
  State<_VerseHeader> createState() => _VerseHeaderState();
}

class _VerseHeaderState extends State<_VerseHeader> {
  bool _whole = false;

  @override
  Widget build(BuildContext context) {
    final long = widget.text.length > 150;
    return Card(
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: long ? () => setState(() => _whole = !_whole) : null,
        child: Padding(
          padding: const EdgeInsets.fromLTRB(12, 8, 12, 8),
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              _VerseText(widget.text, maxLines: long && !_whole ? 2 : null),
              if (long)
                Icon(
                  _whole ? Icons.expand_less : Icons.expand_more,
                  color: Theme.of(context).colorScheme.onSurfaceVariant,
                ),
            ],
          ),
        ),
      ),
    );
  }
}

class _VerseMenu extends ConsumerWidget {
  const _VerseMenu({required this.verse});

  final VerseContext verse;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    return SingleChildScrollView(
      padding: const EdgeInsets.fromLTRB(16, 0, 16, 16),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            _verseTitle(context, verse),
            style: Theme.of(context).textTheme.titleMedium,
          ),
          const SizedBox(height: 4),
          _VerseText(verse.verse.text, maxLines: 2),
          const SizedBox(height: 12),
          _ListenButton(verse: verse),
          const SizedBox(height: 8),
          FilledButton.tonalIcon(
            key: const ValueKey('verse-tafsir'),
            onPressed: () => Navigator.pop(context, true),
            icon: const Icon(Icons.menu_book_outlined),
            label: Text(l10n.readerTafsir),
          ),
          const SizedBox(height: 12),
          _VerseActions(verse: verse, closes: true),
        ],
      ),
    );
  }
}

/// Recites from the verse with the chosen reciter. The sheet closes, so the
/// page can be followed.
class _ListenButton extends ConsumerWidget {
  const _ListenButton({required this.verse});

  final VerseContext verse;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final reciter = selectedReciter(ref, verse.reciters);
    if (reciter == null) return const SizedBox.shrink();
    final timed = _timed(reciter);
    final l10n = context.l10n;
    return FilledButton.icon(
      key: const ValueKey('verse-listen'),
      onPressed: () {
        Navigator.pop(context);
        verse.listen(reciter, timed ? verse.verse.ref : null);
      },
      icon: const Icon(Icons.play_arrow_rounded),
      label: Text(
        timed ? l10n.readerListenFromVerse : l10n.readerListenChapter,
      ),
    );
  }
}

class _TafsirSheet extends ConsumerStatefulWidget {
  const _TafsirSheet({required this.verse});

  final VerseContext verse;

  @override
  ConsumerState<_TafsirSheet> createState() => _TafsirSheetState();
}

class _TafsirSheetState extends ConsumerState<_TafsirSheet> {
  late VerseContext _verse = widget.verse;
  bool _showMeaning = false;

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final language = Localizations.localeOf(context).languageCode;
    final offered =
        language == 'en' && ref.watch(quranTranslationOfferProvider).on;
    final showMeaning = _showMeaning && offered;
    final surah = _verse.surah;
    final title = l10n.readerTafsirFor(
      decimalFormat(language).format(_verse.ayah),
    );
    return Padding(
      padding: const EdgeInsets.fromLTRB(16, 0, 16, 12),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              Expanded(
                child: Text(
                  '${surah.name(language)}${context.labelSeparator}$title',
                  style: Theme.of(context).textTheme.titleLarge,
                ),
              ),
              if (offered)
                IconButton(
                  tooltip: showMeaning ? title : l10n.readerEnglishMeaning,
                  onPressed: () => setState(() => _showMeaning = !_showMeaning),
                  icon: const Icon(Icons.translate),
                ),
              const CloseButton(),
            ],
          ),
          Expanded(
            child: showMeaning
                ? ListView(
                    children: [
                      QuranMeaningView(
                        surah: surah.id,
                        first: _verse.ayah,
                        last: _verse.ayah,
                        count: surah.verses.length,
                      ),
                    ],
                  )
                : TafsirReader(
                    surah: surah.id,
                    ayah: _verse.ayah,
                    lastAyah: surah.verses.length,
                    language: language,
                    header: _VerseHeader(
                      key: ValueKey(_verse.ayah),
                      text: _verse.verse.text,
                    ),
                    onAyahChanged: (ayah) =>
                        setState(() => _verse = _verse.at(ayah)),
                  ),
          ),
          const SizedBox(height: 8),
          _VerseActions(verse: _verse, listens: true, tafsir: true),
        ],
      ),
    );
  }
}

/// The board's verse actions: tinted tiles with their names.
class _VerseActions extends ConsumerWidget {
  const _VerseActions({
    required this.verse,
    this.tafsir = false,
    this.listens = false,
    this.closes = false,
  });

  final VerseContext verse;

  /// Shown under the tafsir, which is then shared with the verse.
  final bool tafsir;

  /// With a tile for listening too.
  final bool listens;

  /// Whether copying closes the sheet, as its message appears on the page
  /// behind it.
  final bool closes;

  Future<void> _copy(BuildContext context) async {
    final messenger = ScaffoldMessenger.of(context);
    final copied = context.l10n.readerCopied;
    if (closes) Navigator.pop(context);
    await Clipboard.setData(ClipboardData(text: verse.verse.text));
    messenger.showSnackBar(SnackBar(content: Text(copied)));
  }

  Future<void> _toggleBookmark(
    BuildContext context,
    WidgetRef ref,
    QuranBookmark? bookmark,
  ) async {
    try {
      final repository = ref.read(quranBookmarksProvider);
      if (bookmark == null) {
        await repository.add(verse.verse.ref);
      } else {
        await repository.remove(bookmark.id);
      }
    } catch (_) {
      if (context.mounted) {
        ScaffoldMessenger.of(
          context,
        ).showSnackBar(SnackBar(content: Text(context.l10n.localSaveFailed)));
      }
    }
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final bookmark = ref
        .watch(quranBookmarkListProvider)
        .asData
        ?.value
        .where((item) => item.ref == verse.verse.ref)
        .firstOrNull;
    final reciter = listens ? selectedReciter(ref, verse.reciters) : null;
    final timed = reciter != null && _timed(reciter);
    return Row(
      crossAxisAlignment: CrossAxisAlignment.start,
      children: [
        if (reciter != null)
          _VerseAction(
            label: timed
                ? l10n.readerListenFromVerse
                : l10n.readerListenChapter,
            icon: Icons.play_arrow_rounded,
            onPressed: () {
              Navigator.pop(context);
              verse.listen(reciter, timed ? verse.verse.ref : null);
            },
          ),
        _VerseAction(
          label: bookmark == null
              ? l10n.readerAddBookmark
              : l10n.readerRemoveBookmark,
          icon: bookmark == null ? Icons.bookmark_border : Icons.bookmark,
          onPressed: () => _toggleBookmark(context, ref, bookmark),
        ),
        _VerseAction(
          label: l10n.readerCopy,
          icon: Icons.copy_outlined,
          onPressed: () => _copy(context),
        ),
        _VerseAction(
          key: const ValueKey('verse-share'),
          label: tafsir ? l10n.tafsirShare : l10n.readerShare,
          icon: Icons.share_outlined,
          onPressed: () => showVerseShare(
            context,
            edition: verse.edition,
            surah: verse.surah,
            ayah: verse.ayah,
            kind: tafsir ? VerseShareKind.text : VerseShareKind.picture,
            tafsir: tafsir,
          ),
        ),
      ],
    );
  }
}

/// One verse action: a tinted tile with its name under it.
class _VerseAction extends StatelessWidget {
  const _VerseAction({
    required this.label,
    required this.icon,
    required this.onPressed,
    super.key,
  });

  final String label;
  final IconData icon;
  final VoidCallback onPressed;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final tint = MadarCategory.quran.colors(theme.brightness);
    return Expanded(
      child: Column(
        children: [
          IconButton(
            tooltip: label,
            onPressed: onPressed,
            style: IconButton.styleFrom(
              fixedSize: const Size.square(44),
              backgroundColor: tint.background,
              foregroundColor: tint.foreground,
              shape: RoundedRectangleBorder(
                borderRadius: BorderRadius.circular(12),
              ),
            ),
            icon: Icon(icon),
          ),
          const SizedBox(height: 4),
          ExcludeSemantics(
            child: Text(
              label,
              maxLines: 2,
              overflow: TextOverflow.ellipsis,
              textAlign: TextAlign.center,
              style: theme.textTheme.labelSmall?.copyWith(
                color: theme.colorScheme.onSurfaceVariant,
                fontSize: 11.5,
              ),
            ),
          ),
        ],
      ),
    );
  }
}
