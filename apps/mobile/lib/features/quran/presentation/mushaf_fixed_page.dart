import 'dart:async';
import 'dart:math' as math;

import 'package:flutter/gestures.dart';
import 'package:material_ui/material_ui.dart';
import 'package:url_launcher/url_launcher.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_theme.dart';
import '../data/mushaf_edition.dart';
import '../data/mushaf_source.dart';
import '../domain/quran_storage_contracts.dart';
import 'verse_recognizer.dart';

/// The printed lines of a page with the surah headings and basmalas in their
/// places. Editions that list them are used as they are; for the installed
/// editions they are the lines the page data leaves empty.
List<MushafLine> completeMushafLines(
  List<MushafLine> lines,
  MushafEdition edition, {
  required int index,
  int linesPerPage = 15,
}) {
  if (lines.isEmpty || lines.any((l) => l.type != MushafLineType.text)) {
    return lines;
  }
  final out = <MushafLine>[];
  var previous = 0;
  for (final line in lines) {
    final empty = line.number - previous - 1;
    final [surah, ayah] = line.words.first.verse
        .split(':')
        .map(int.parse)
        .toList();
    if (empty > 0 && ayah == 1) {
      final hasBasmala = surah != 1 && surah != 9;
      // One empty line at the top of a page belongs to the basmala: its
      // heading closed the page before.
      final onlyBasmala = hasBasmala && empty == 1 && previous == 0;
      if (!onlyBasmala) {
        out.add(
          MushafLine.surah(
            line.number - (hasBasmala && empty > 1 ? 2 : 1),
            surah,
          ),
        );
      }
      if (hasBasmala && (onlyBasmala || empty > 1)) {
        out.add(MushafLine.basmala(line.number - 1));
      }
    }
    out.add(line);
    previous = line.number;
  }
  // Empty lines at the foot of a page after the last verse of a surah are
  // the next one's heading. The two opening pages are short by design.
  final [surah, ayah] = lines.last.words.last.verse
      .split(':')
      .map(int.parse)
      .toList();
  final left = linesPerPage - previous;
  if (index > 1 &&
      left > 0 &&
      surah < edition.surahs.length &&
      ayah == edition.surahs[surah - 1].verses.length) {
    out.add(MushafLine.surah(previous + 1, surah + 1));
    if (left > 1 && surah + 1 != 9) {
      out.add(MushafLine.basmala(previous + 2));
    }
  }
  return out;
}

/// The text size and word spacing that make a page's lines fill a box: one
/// size for the whole page, every full line exactly as wide as the widest.
@immutable
class MushafLineFit {
  const MushafLineFit(this.fontSize, this.width, this.spacing);

  final double fontSize;

  /// The width of a full line.
  final double width;

  /// Extra space between the words of each line, by its place in the list.
  final List<double> spacing;

  static const _reference = 100.0;

  /// The closest two lines may come, in text sizes. Over the 604 pages of the
  /// 1405 print, the marks of fewer than one pair of lines in a hundred would
  /// meet at this distance; closer, they soon do on every page.
  static const _closest = 1.4;

  static MushafLineFit measure(
    List<MushafLine> lines,
    String family, {
    required double width,
    required double lineHeight,
  }) {
    final style = TextStyle(fontFamily: family, fontSize: _reference);
    ({double width, double height}) size(String text) {
      final painter = TextPainter(
        text: TextSpan(text: '\u202E$text\u202C', style: style),
        textDirection: TextDirection.rtl,
        maxLines: 1,
      )..layout();
      final result = (width: painter.width, height: painter.height);
      painter.dispose();
      return result;
    }

    final tight = <double>[];
    final spaced = <double>[];
    var widest = 1.0;
    var ratio = 1.2;
    for (final line in lines) {
      if (line.words.isEmpty) {
        tight.add(0);
        spaced.add(0);
        continue;
      }
      final words = line.words.map((word) => word.glyph);
      final joined = size(words.join());
      tight.add(joined.width);
      spaced.add(size(words.join(' ')).width);
      widest = math.max(widest, joined.width);
      ratio = math.max(ratio, joined.height / _reference);
    }
    // A font's own line height includes generous room. A box wide enough for
    // more is left with margins only when the lines are already this close.
    final fontSize = math.min(
      width / widest * _reference,
      lineHeight / math.min(ratio, _closest),
    );
    final scale = fontSize / _reference;
    return MushafLineFit(fontSize, widest * scale, [
      for (var i = 0; i < lines.length; i++)
        if (lines[i].words.length < 2)
          0
        else
          // The page fonts carry the printed spacing inside the glyphs, so
          // the space characters add nothing; a line that is a little short
          // is spread to the full width, a centred one is not.
          ((_fills(lines[i], tight[i], widest) ? widest : tight[i]) -
                  spaced[i]) *
              scale /
              (lines[i].words.length - 1),
    ]);
  }

  static bool _fills(MushafLine line, double width, double widest) =>
      !line.centered && width >= widest * .8;
}

/// One whole Mushaf page that always fits its box: nothing scrolls. Lines
/// break exactly where they do in print. Two fingers enlarge it for a
/// moment; a double tap, or turning the page, brings the whole page back.
class MushafFixedPage extends StatefulWidget {
  const MushafFixedPage({
    required this.edition,
    required this.index,
    required this.source,
    required this.page,
    required this.loading,
    required this.family,
    required this.colors,
    required this.highlight,
    required this.selected,
    required this.onVerse,
    required this.onChooseVerse,
    this.onVerseTap,
    this.onZoom,
    this.bare = false,
    this.cornerRoom = 0,
    super.key,
  });

  final MushafEdition edition;
  final int index;
  final MushafSource source;

  /// Without the page's own bars, whose surah, juz, number and actions are in
  /// the bar of the reader: their room goes to the page.
  final bool bare;

  /// Space left free in the top right corner, where a button stands.
  final double cornerRoom;

  /// The printed page, or null while it loads or when it is not available.
  final QcfPage? page;
  final bool loading;
  final String? family;
  final ({Color paper, Color ink, Color border, Color banner}) colors;
  final Color highlight;
  final AyahRef? selected;
  final ValueChanged<AyahRef> onVerse;

  /// A single tap on a verse, and where on the screen it was.
  final void Function(AyahRef verse, Offset position)? onVerseTap;
  final VoidCallback onChooseVerse;

  /// Told when the reader's fingers are on the zoom, so the pages behind it
  /// hold still.
  final ValueChanged<bool>? onZoom;

  @override
  State<MushafFixedPage> createState() => _MushafFixedPageState();
}

class _MushafFixedPageState extends State<MushafFixedPage> {
  final _recognizers = <AyahRef, VerseRecognizer>{};
  final _zoom = TransformationController();
  Timer? _patience;
  bool _waitedEnough = false;
  int _fingers = 0;
  bool _holding = false;

  ({
    QcfPage page,
    String family,
    Size size,
    List<MushafLine> lines,
    MushafLineFit fit,
  })?
  _fitted;

  bool get _zoomed => _zoom.value.getMaxScaleOnAxis() > 1.01;

  @override
  void initState() {
    super.initState();
    // A saved page appears at once; the fallback text is only shown when the
    // page is really slow or missing, not as a flash on every turn.
    _patience = Timer(const Duration(milliseconds: 600), () {
      if (mounted) setState(() => _waitedEnough = true);
    });
  }

  @override
  void dispose() {
    _patience?.cancel();
    _zoom.dispose();
    for (final recognizer in _recognizers.values) {
      recognizer.dispose();
    }
    super.dispose();
  }

  void _hold(bool value) {
    if (_holding == value) return;
    setState(() => _holding = value);
    widget.onZoom?.call(value);
  }

  void _reset() {
    _zoom.value = Matrix4.identity();
    _hold(false);
  }

  Drag? _mouseDrag;

  /// The zoom would claim a mouse drag before the pages see it, though it has
  /// no use for one until the page is enlarged. Here the drag goes to them.
  Widget _mouseTurns(Widget child) => RawGestureDetector(
    // Also between the lines and beside them, where no word is under it.
    behavior: HitTestBehavior.opaque,
    excludeFromSemantics: true,
    gestures: {
      if (!_holding)
        HorizontalDragGestureRecognizer:
            GestureRecognizerFactoryWithHandlers<
              HorizontalDragGestureRecognizer
            >(
              () => HorizontalDragGestureRecognizer(
                debugOwner: this,
                supportedDevices: const {PointerDeviceKind.mouse},
              ),
              (recognizer) => recognizer
                ..onStart = (details) {
                  _mouseDrag = Scrollable.maybeOf(
                    context,
                    axis: Axis.horizontal,
                  )?.position.drag(details, () => _mouseDrag = null);
                }
                ..onUpdate = ((details) => _mouseDrag?.update(details))
                ..onEnd = ((details) => _mouseDrag?.end(details))
                ..onCancel = () => _mouseDrag?.cancel(),
            ),
    },
    child: child,
  );

  VerseRecognizer _recognizer(AyahRef ref) =>
      _recognizers.putIfAbsent(ref, VerseRecognizer.new)
        ..onLongPress = (() => widget.onVerse(ref))
        // On an enlarged page a double tap brings the whole page back.
        ..takesTap = (() => !_zoomed)
        ..onTap = widget.onVerseTap == null
            ? null
            : (position) => widget.onVerseTap?.call(ref, position);

  AyahRef _ref(String key) {
    final [surah, ayah] = key.split(':').map(int.parse).toList();
    return AyahRef(editionId: MushafEdition.id, surah: surah, ayah: ayah);
  }

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final locale = Localizations.localeOf(context).languageCode;
    final numbers = decimalFormat(locale);
    final (:paper, :ink, :border, banner: _) = widget.colors;
    final verses = widget.edition.page(widget.index);
    final first = numbers.format(widget.edition.juzOf(verses.first.ref) + 1);
    final last = numbers.format(widget.edition.juzOf(verses.last.ref) + 1);
    final surah = widget.edition.surahs[verses.first.ref.surah - 1].name(
      locale,
    );
    final number = numbers.format(widget.index + 1);
    final printed = widget.page;
    final family = widget.family;
    final small = theme.textTheme.labelMedium?.copyWith(
      color: ink.withValues(alpha: .85),
    );
    final fallback = printed == null && (!widget.loading || _waitedEnough);
    return Container(
      key: ValueKey('mushaf-fixed-${widget.index}'),
      margin: const EdgeInsets.fromLTRB(6, 2, 6, 4),
      padding: const EdgeInsets.symmetric(horizontal: 8),
      decoration: BoxDecoration(
        color: paper,
        borderRadius: BorderRadius.circular(14),
        border: Border.all(color: border),
      ),
      child: Column(
        children: [
          if (!widget.bare)
            SizedBox(
              height: 36,
              child: Row(
                children: [
                  SizedBox(width: widget.cornerRoom),
                  Expanded(
                    child: Text(
                      '$surah${context.labelSeparator}${context.l10n.readerJuzLabel(first == last ? first : '$first–$last')}',
                      maxLines: 1,
                      overflow: TextOverflow.ellipsis,
                      textScaler: _barScale(context),
                      style: small,
                    ),
                  ),
                  IconButton(
                    tooltip: context.l10n.readerPageActions,
                    onPressed: widget.onChooseVerse,
                    constraints: const BoxConstraints(
                      minWidth: 48,
                      minHeight: 36,
                    ),
                    padding: EdgeInsets.zero,
                    icon: const Icon(Icons.more_horiz),
                    color: ink,
                  ),
                ],
              ),
            ),
          Expanded(
            child: Listener(
              onPointerDown: (_) {
                if (++_fingers >= 2) _hold(true);
              },
              onPointerUp: (_) => _lifted(),
              onPointerCancel: (_) => _lifted(),
              // A trackpad pinch enlarges without a finger on the screen.
              onPointerSignal: (event) {
                if (event is PointerScaleEvent) _hold(_zoomed);
              },
              child: GestureDetector(
                onDoubleTap: _holding ? _reset : null,
                child: InteractiveViewer(
                  transformationController: _zoom,
                  minScale: 1,
                  maxScale: 4,
                  panEnabled: _holding,
                  // The mouse wheel turns pages, it does not enlarge them.
                  scaleFactor: double.infinity,
                  child: _mouseTurns(
                    LayoutBuilder(
                      builder: (context, box) => switch (printed) {
                        final page? when page.lines.isNotEmpty => _printedPage(
                          context,
                          box.biggest,
                          page,
                          family!,
                        ),
                        _ when printed != null || fallback => _TextPage(
                          verses: verses,
                          edition: widget.edition,
                          size: box.biggest,
                          colors: widget.colors,
                          highlight: widget.highlight,
                          selected: widget.selected,
                          recognizer: _recognizer,
                        ),
                        _ => const SizedBox.expand(),
                      },
                    ),
                  ),
                ),
              ),
            ),
          ),
          if (!widget.bare || fallback)
            SizedBox(
              height: 26,
              child: fallback
                  ? _FallbackNote(arabic: locale == 'ar', style: small)
                  : Center(
                      child: Text(
                        number,
                        semanticsLabel: context.l10n.readerPageLabel(number),
                        textScaler: _barScale(context),
                        style: small,
                      ),
                    ),
            ),
        ],
      ),
    );
  }

  /// The thin bars grow with the reader's text size only as far as they fit.
  static TextScaler _barScale(BuildContext context) =>
      MediaQuery.textScalerOf(context).clamp(maxScaleFactor: 1.3);

  void _lifted() {
    _fingers = math.max(0, _fingers - 1);
    if (_fingers == 0 && !_zoomed) _reset();
  }

  Widget _printedPage(
    BuildContext context,
    Size box,
    QcfPage page,
    String family,
  ) {
    final perPage = widget.source.linesPerPage;
    // The opening pages are printed short, in larger lines.
    final short = page.lines.last.number <= perPage * .7 && widget.index < 2;
    final slot = box.height / (short ? perPage * .75 : perPage);
    var fitted = _fitted;
    if (fitted == null ||
        fitted.page != page ||
        fitted.family != family ||
        fitted.size != box) {
      final lines = completeMushafLines(
        page.lines,
        widget.edition,
        index: widget.index,
        linesPerPage: perPage,
      );
      fitted = _fitted = (
        page: page,
        family: family,
        size: box,
        lines: lines,
        fit: MushafLineFit.measure(
          lines,
          family,
          width: box.width,
          lineHeight: slot,
        ),
      );
    }
    final (:lines, :fit, page: _, family: _, size: _) = fitted;
    final announced = <String>{};
    // Lines keep their printed places; a page printed short (the opening
    // ones) sits in the middle.
    final top = lines.first.number;
    final rows = lines.last.number - top + 1;
    final byNumber = {
      for (var i = 0; i < lines.length; i++) lines[i].number: i,
    };
    return Center(
      child: SizedBox(
        width: math.min(box.width, fit.width),
        child: Column(
          mainAxisAlignment: short
              ? MainAxisAlignment.center
              : MainAxisAlignment.start,
          children: [
            for (var n = top; n < top + rows; n++)
              SizedBox(
                height: slot,
                width: double.infinity,
                child: switch (byNumber[n]) {
                  final i? => _line(
                    context,
                    lines[i],
                    fit.spacing[i],
                    fit,
                    slot,
                    family,
                    announced,
                  ),
                  null => null,
                },
              ),
          ],
        ),
      ),
    );
  }

  Widget _line(
    BuildContext context,
    MushafLine line,
    double spacing,
    MushafLineFit fit,
    double slot,
    String family,
    Set<String> announced,
  ) {
    final (paper: _, :ink, :border, :banner) = widget.colors;
    if (line.type != MushafLineType.text) {
      return _Heading(
        text: line.type == MushafLineType.surah
            ? 'سُورَةُ ${widget.edition.surahs[line.surah! - 1].arabicName}'
            : widget.edition.surahs.first.verses.first,
        height: slot,
        ink: ink,
        border: line.type == MushafLineType.surah ? border : null,
        banner: line.type == MushafLineType.surah ? banner : null,
      );
    }
    final spans = <InlineSpan>[const TextSpan(text: '\u202E')];
    final begins = <AyahRef>[];
    final words = line.words;
    for (var i = 0; i < words.length;) {
      final verse = words[i].verse;
      final run = StringBuffer(words[i].glyph);
      var next = i + 1;
      for (; next < words.length && words[next].verse == verse; next++) {
        run.write(' ${words[next].glyph}');
      }
      final ref = _ref(verse);
      if (announced.add(verse)) begins.add(ref);
      spans.add(
        TextSpan(
          text: run.toString(),
          recognizer: _recognizer(ref),
          style: ref == widget.selected
              ? TextStyle(backgroundColor: widget.highlight)
              : null,
        ),
      );
      if (next < words.length) spans.add(const TextSpan(text: ' '));
      i = next;
    }
    spans.add(const TextSpan(text: '\u202C'));
    return Stack(
      fit: StackFit.expand,
      children: [
        // The glyph codes say nothing to a screen reader: the real text of
        // every verse that begins on this line is announced in its place.
        Row(
          textDirection: TextDirection.rtl,
          children: [
            for (final ref in begins)
              Expanded(
                child: Semantics(
                  container: true,
                  label:
                      '${_spoken(ref)} \u06dd${decimalFormat('ar').format(ref.ayah)}',
                  textDirection: TextDirection.rtl,
                  selected: ref == widget.selected,
                  onTap: widget.onVerseTap == null
                      ? null
                      : () => widget.onVerseTap?.call(ref, Offset.infinite),
                  onLongPress: () => widget.onVerse(ref),
                  child: const SizedBox.expand(),
                ),
              ),
          ],
        ),
        ExcludeSemantics(
          child: FittedBox(
            fit: BoxFit.scaleDown,
            child: RichText(
              textDirection: TextDirection.rtl,
              softWrap: false,
              maxLines: 1,
              text: TextSpan(
                style: TextStyle(
                  fontFamily: family,
                  fontSize: fit.fontSize,
                  height: slot / fit.fontSize,
                  leadingDistribution: TextLeadingDistribution.even,
                  wordSpacing: spacing,
                  color: ink,
                ),
                children: spans,
              ),
            ),
          ),
        ),
      ],
    );
  }

  String _spoken(AyahRef ref) => MushafEdition.withoutOpeningBasmala(
    widget.edition.verses[widget.edition.indexOf(ref)].text,
    widget.edition.openingBasmala(ref.surah, ref.ayah),
  );
}

class _Heading extends StatelessWidget {
  const _Heading({
    required this.text,
    required this.height,
    required this.ink,
    this.border,
    this.banner,
  });

  final String text;
  final double height;
  final Color ink;
  final Color? border;
  final Color? banner;

  @override
  Widget build(BuildContext context) => Container(
    // The margin is inside the height given: a heading is one line tall.
    height: height * (banner == null ? 1 : .88),
    margin: banner == null
        ? null
        : EdgeInsets.symmetric(vertical: height * .06),
    decoration: banner == null
        ? null
        : BoxDecoration(
            color: banner,
            borderRadius: BorderRadius.circular(4),
            border: Border.all(color: border!),
          ),
    child: FittedBox(
      fit: BoxFit.scaleDown,
      child: Text(
        text,
        textDirection: TextDirection.rtl,
        textScaler: TextScaler.noScaling,
        style: TextStyle(
          fontFamily: AppTheme.quranFontFamily,
          fontSize: height * .46,
          height: 1.7,
          leadingDistribution: TextLeadingDistribution.even,
          color: ink,
        ),
      ),
    ),
  );
}

class _FallbackNote extends StatelessWidget {
  const _FallbackNote({required this.arabic, required this.style});

  final bool arabic;
  final TextStyle? style;

  @override
  Widget build(BuildContext context) => InkWell(
    onTap: () => launchUrl(
      Uri.https('tanzil.net', '/docs/Text_License'),
      mode: LaunchMode.externalApplication,
    ),
    child: Center(
      child: FittedBox(
        fit: BoxFit.scaleDown,
        child: Text(
          arabic ? 'الصفحة لم تُحمَّل بعد وتظهر بخط بديل، والنص من Tanzil' : 'Page not downloaded yet, shown in a fallback script · Text: Tanzil',
          style: style,
        ),
      ),
    ),
  );
}

/// The bundled text of a page at the largest size that fits the box whole.
class _TextPage extends StatelessWidget {
  const _TextPage({
    required this.verses,
    required this.edition,
    required this.size,
    required this.colors,
    required this.highlight,
    required this.selected,
    required this.recognizer,
  });

  final List<MushafVerse> verses;
  final MushafEdition edition;
  final Size size;
  final ({Color paper, Color ink, Color border, Color banner}) colors;
  final Color highlight;
  final AyahRef? selected;
  final GestureRecognizer Function(AyahRef ref) recognizer;

  static const _headingScale = 2.0;

  @override
  Widget build(BuildContext context) {
    final numbers = decimalFormat('ar');
    final groups = <int, List<MushafVerse>>{};
    for (final verse in verses) {
      (groups[verse.ref.surah] ??= []).add(verse);
    }
    InlineSpan text(List<MushafVerse> group, double fontSize) => TextSpan(
      style: TextStyle(
        fontFamily: AppTheme.quranFontFamily,
        fontSize: fontSize,
        height: 1.8,
        color: colors.ink,
      ),
      children: [
        for (final verse in group)
          TextSpan(
            text:
                '${MushafEdition.withoutOpeningBasmala(verse.text, edition.openingBasmala(verse.ref.surah, verse.ref.ayah))} \u06dd${numbers.format(verse.ref.ayah)} ',
            recognizer: recognizer(verse.ref),
            style: verse.ref == selected
                ? TextStyle(backgroundColor: highlight)
                : null,
          ),
      ],
    );
    int headings(List<MushafVerse> group) => group.first.ref.ayah != 1
        ? 0
        : edition.openingBasmala(group.first.ref.surah, 1) == null
        ? 1
        : 2;
    double height(double fontSize) {
      var total = 0.0;
      for (final group in groups.values) {
        final painter = TextPainter(
          text: text(group, fontSize),
          textDirection: TextDirection.rtl,
          textAlign: TextAlign.justify,
        )..layout(maxWidth: size.width);
        total += painter.height + headings(group) * fontSize * _headingScale;
        painter.dispose();
      }
      return total;
    }

    var low = 4.0;
    var high = 32.0;
    for (var i = 0; i < 7; i++) {
      final middle = (low + high) / 2;
      height(middle) <= size.height - 1 ? low = middle : high = middle;
    }
    // An edition whose page holds far more than a printed one still stays whole.
    return FittedBox(
      fit: BoxFit.scaleDown,
      alignment: Alignment.topCenter,
      child: SizedBox(
        width: size.width,
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            for (final group in groups.values) ...[
              if (headings(group) > 0)
                _Heading(
                  text:
                      'سُورَةُ ${edition.surahs[group.first.ref.surah - 1].arabicName}',
                  height: low * _headingScale,
                  ink: colors.ink,
                  border: colors.border,
                  banner: colors.banner,
                ),
              if (headings(group) > 1)
                _Heading(
                  text: edition.surahs.first.verses.first,
                  height: low * _headingScale,
                  ink: colors.ink,
                ),
              RichText(
                textDirection: TextDirection.rtl,
                textAlign: TextAlign.justify,
                text: text(group, low),
              ),
            ],
          ],
        ),
      ),
    );
  }
}
