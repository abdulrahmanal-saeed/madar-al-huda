import 'package:flutter/rendering.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_theme.dart';
import '../application/reading_preferences.dart';
import '../data/mushaf_edition.dart';
import '../data/mushaf_source.dart';
import '../domain/quran_storage_contracts.dart';
import 'mushaf_fixed_page.dart';
import 'verse_recognizer.dart';

class MushafPageView extends ConsumerStatefulWidget {
  const MushafPageView({
    required super.key,
    required this.edition,
    required this.index,
    required this.onVerse,
    required this.onChooseVerse,
    this.onVerseTap,
    this.selected,
    this.source,
    this.fixed = false,
    this.bare = false,
    this.cornerRoom = 0,
    this.onZoom,
    this.preferences = (
      fontSize: defaultReadingFontSize,
      paper: ReadingPaper.auto,
      mode: ReadingMode.scroll,
    ),
  });

  final MushafEdition edition;
  final int index;
  final AyahRef? selected;
  final ValueChanged<AyahRef> onVerse;

  /// A single tap on a verse, and where on the screen it was.
  final void Function(AyahRef verse, Offset position)? onVerseTap;
  final VoidCallback onChooseVerse;

  /// The edition whose pages [edition] is divided into; the chosen one when
  /// not given.
  final MushafSource? source;

  /// The whole page fitted into the space given, instead of flowing text.
  final bool fixed;

  /// A [fixed] page without its own bars; see [MushafFixedPage.bare].
  final bool bare;

  /// Space left free at the start of the page's first row, for a button.
  final double cornerRoom;
  final ValueChanged<bool>? onZoom;

  /// The reader's text size and page background.
  final ReadingPreferences preferences;

  @override
  ConsumerState<MushafPageView> createState() => MushafPageViewState();
}

class MushafPageViewState extends ConsumerState<MushafPageView> {
  final _paragraphs = <int, GlobalKey>{};
  final _recognizers = <AyahRef, VerseRecognizer>{};
  final _ranges = <AyahRef, ({int surah, int start, int end})>{};

  @override
  void dispose() {
    for (final recognizer in _recognizers.values) {
      recognizer.dispose();
    }
    super.dispose();
  }

  Iterable<Rect> _boxes(AyahRef verse) sync* {
    final range = _ranges[verse];
    if (range == null) return;
    final paragraph = _paragraphs[range.surah]?.currentContext
        ?.findRenderObject();
    if (paragraph is! RenderParagraph || !paragraph.hasSize) return;
    for (final box in paragraph.getBoxesForSelection(
      TextSelection(baseOffset: range.start, extentOffset: range.end),
    )) {
      yield box.toRect().shift(paragraph.localToGlobal(Offset.zero));
    }
  }

  Rect? get _viewport {
    final render = context.findRenderObject();
    if (render == null) return null;
    if (RenderAbstractViewport.maybeOf(render) case final RenderBox viewport
        when viewport.hasSize) {
      return viewport.localToGlobal(Offset.zero) & viewport.size;
    }
    return null;
  }

  AyahRef? firstVisibleVerse() {
    final viewport = _viewport;
    if (viewport == null) return null;
    for (final verse in _ranges.keys) {
      if (_boxes(verse).any(viewport.overlaps)) return verse;
    }
    return null;
  }

  void reveal(AyahRef verse) {
    final viewport = _viewport;
    final box = _boxes(verse).firstOrNull;
    if (viewport == null || box == null || viewport.contains(box.center)) {
      return;
    }
    final position = Scrollable.of(context).position;
    final offset = position.pixels + box.top - viewport.top - 12;
    position.jumpTo(
      offset.clamp(position.minScrollExtent, position.maxScrollExtent),
    );
  }

  List<InlineSpan> _verseSpans(
    List<MushafVerse> verses,
    Color highlight,
    Color numberColor,
    QcfPage? qcf,
    String? pageFont,
  ) {
    final numbers = decimalFormat('ar');
    final spans = <InlineSpan>[];
    var index = 0;
    for (final verse in verses) {
      final ref = verse.ref;
      final text = MushafEdition.withoutOpeningBasmala(
        verse.text,
        widget.edition.openingBasmala(ref.surah, ref.ayah),
      );
      final marker = '\u06dd${numbers.format(ref.ayah)}';
      final glyph = qcf?.glyphs['${ref.surah}:${ref.ayah}'];
      final display = glyph == null ? '$text $marker' : '\u202E$glyph\u202C';

      final recognizer = _recognizers.putIfAbsent(ref, VerseRecognizer.new);
      recognizer
        ..onLongPress = (() => widget.onVerse(ref))
        ..onTap = widget.onVerseTap == null
            ? null
            : (position) => widget.onVerseTap?.call(ref, position);
      _ranges[ref] = (
        surah: ref.surah,
        start: index,
        end: index + display.length,
      );
      spans
        ..add(
          TextSpan(
            style: ref == widget.selected
                ? TextStyle(backgroundColor: highlight)
                : null,
            children: glyph != null
                ? [
                    TextSpan(
                      text: display,
                      recognizer: recognizer,
                      semanticsLabel: '$text $marker',
                      style: TextStyle(fontFamily: pageFont),
                    ),
                  ]
                : [
                    TextSpan(text: '$text ', recognizer: recognizer),
                    TextSpan(
                      text: marker,
                      style: TextStyle(color: numberColor),
                      recognizer: recognizer,
                    ),
                  ],
          ),
        )
        ..add(const TextSpan(text: ' '));
      index += display.length + 1;
    }
    return spans;
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final colors = theme.colorScheme;
    final verses = widget.edition.page(widget.index);
    final MushafSource source =
        widget.source ?? ref.watch<MushafSource>(mushafSourceProvider);
    final requested = source == MushafSource.tanzil
        ? null
        : ref.watch(
            qcfPageProvider((
              source: source,
              page: widget.index + 1,
              colors: ref.watch(tajweedColorsProvider),
            )),
          );
    final provided = requested?.asData?.value;
    final qcf =
        provided != null &&
            provided.glyphs.length == verses.length &&
            verses.every(
              (verse) => provided.glyphs.containsKey(
                '${verse.ref.surah}:${verse.ref.ayah}',
              ),
            )
        ? provided
        : null;
    final (:paper, :ink, :border, :banner) = paperColors(
      widget.preferences.paper,
      theme,
    );
    final pageFont =
        (paper.computeLuminance() < .3 ? qcf?.fonts.dark : null) ??
        qcf?.fonts.light;
    final highlight = Color.alphaBlend(
      colors.primary.withValues(alpha: .24),
      paper,
    );
    if (widget.fixed) {
      _ranges.clear();
      return MushafFixedPage(
        edition: widget.edition,
        index: widget.index,
        source: source,
        page: qcf,
        // After a first failure the text is shown while it keeps trying.
        loading:
            requested != null && requested.isLoading && !requested.hasError,
        family: pageFont,
        colors: (paper: paper, ink: ink, border: border, banner: banner),
        highlight: highlight,
        selected: widget.selected,
        onVerse: widget.onVerse,
        onVerseTap: widget.onVerseTap,
        onChooseVerse: widget.onChooseVerse,
        onZoom: widget.onZoom,
        bare: widget.bare,
        cornerRoom: widget.cornerRoom,
      );
    }
    final quranStyle = TextStyle(
      fontFamily: AppTheme.quranFontFamily,
      fontSize: widget.preferences.fontSize,
      height: 1.9,
      color: ink,
    );
    final groups = <int, List<MushafVerse>>{};
    for (final verse in verses) {
      groups.putIfAbsent(verse.ref.surah, () => <MushafVerse>[]).add(verse);
    }
    _ranges.clear();
    final locale = Localizations.localeOf(context).languageCode;
    final numbers = decimalFormat(locale);
    final first = verses.first.ref;
    final juz = numbers.format(widget.edition.juzOf(first) + 1);
    final lastJuz = numbers.format(widget.edition.juzOf(verses.last.ref) + 1);
    final page = numbers.format(widget.index + 1);
    final pageSurah = widget.edition.surahs[first.surah - 1].name(locale);
    final basmala = widget.edition.surahs.first.verses.first;
    return Center(
      child: ConstrainedBox(
        constraints: const BoxConstraints(maxWidth: 720),
        child: Container(
          margin: const EdgeInsets.fromLTRB(20, 8, 20, 12),
          padding: const EdgeInsets.all(4),
          decoration: BoxDecoration(
            color: paper,
            borderRadius: BorderRadius.circular(20),
            border: Border.all(color: border),
            boxShadow: [
              BoxShadow(
                color: colors.shadow.withValues(alpha: .17),
                blurRadius: 11,
                offset: const Offset(0, 6),
              ),
            ],
          ),
          child: Container(
            padding: const EdgeInsets.symmetric(horizontal: 9, vertical: 5),
            decoration: BoxDecoration(
              border: Border.all(color: border),
              borderRadius: BorderRadius.circular(17),
            ),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Row(
                  children: [
                    SizedBox(width: widget.cornerRoom),
                    Expanded(
                      child: Text(
                        '$pageSurah${context.labelSeparator}${context.l10n.readerJuzLabel(juz == lastJuz ? juz : '$juz–$lastJuz')}',
                        style: theme.textTheme.labelMedium?.copyWith(
                          color: ink.withValues(alpha: .85),
                        ),
                      ),
                    ),
                    IconButton(
                      tooltip: context.l10n.readerPageActions,
                      onPressed: widget.onChooseVerse,
                      icon: const Icon(Icons.more_horiz),
                      color: ink,
                    ),
                  ],
                ),
                if (requested != null && qcf == null && !requested.isLoading)
                  Text(
                    locale == 'ar'
                        ? 'هذه الصفحة لم تُحمَّل بعد، تظهر بخط بديل حتى يتوفر الاتصال'
                        : 'Page not downloaded yet · shown in a fallback script until online',
                    style: theme.textTheme.bodySmall,
                  ),
                for (final entry in groups.entries) ...[
                  if (entry.value.first.ref.ayah == 1) ...[
                    Container(
                      decoration: BoxDecoration(
                        color: banner,
                        borderRadius: BorderRadius.circular(4),
                        border: Border.all(color: border),
                      ),
                      padding: const EdgeInsets.symmetric(vertical: 4),
                      child: Text(
                        'سُورَةُ ${widget.edition.surahs[entry.key - 1].arabicName}',
                        textAlign: TextAlign.center,
                        textDirection: TextDirection.rtl,
                        style: quranStyle.copyWith(
                          fontSize: widget.preferences.fontSize * 0.82,
                        ),
                      ),
                    ),
                    if (entry.key > 1 &&
                        entry.value.first.text.startsWith('$basmala '))
                      Text(
                        basmala,
                        textAlign: TextAlign.center,
                        textDirection: TextDirection.rtl,
                        style: quranStyle.copyWith(
                          fontSize: widget.preferences.fontSize * 0.82,
                        ),
                      ),
                  ],
                  Padding(
                    padding: const EdgeInsets.symmetric(vertical: 6),
                    child: RichText(
                      key: _paragraphs.putIfAbsent(entry.key, GlobalKey.new),
                      textDirection: TextDirection.rtl,
                      textAlign: widget.index < 2
                          ? TextAlign.center
                          : TextAlign.justify,
                      textScaler: MediaQuery.textScalerOf(context),
                      text: TextSpan(
                        style: quranStyle,
                        children: _verseSpans(
                          entry.value,
                          highlight,
                          ink,
                          qcf,
                          pageFont,
                        ),
                      ),
                    ),
                  ),
                ],
                if (qcf == null &&
                    (first.ayah == 1 || source != MushafSource.tanzil))
                  Center(
                    child: TextButton(
                      onPressed: () => launchUrl(
                        Uri.https('tanzil.net', '/docs/Text_License'),
                        mode: LaunchMode.externalApplication,
                      ),
                      child: Text(
                        locale == 'ar' ? 'النص، Tanzil' : 'Text · Tanzil',
                      ),
                    ),
                  ),
                Row(
                  children: [
                    Expanded(child: Divider(color: border)),
                    Padding(
                      padding: const EdgeInsets.symmetric(horizontal: 12),
                      child: Text(
                        page,
                        semanticsLabel: context.l10n.readerPageLabel(page),
                        style: theme.textTheme.labelMedium?.copyWith(
                          color: ink,
                        ),
                      ),
                    ),
                    Expanded(child: Divider(color: border)),
                  ],
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }
}
