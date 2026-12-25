/// Sharing verses as a picture, as their printed page, or as text.
library;

import 'dart:math' as math;

import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../app/deep_links.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/platform/share_picture.dart';
import '../../../core/routing/app_routes.dart';
import '../../tafsir/application/tafsir_providers.dart';
import '../../tafsir/domain/tafsir_models.dart';
import '../../tafsir/domain/tafsir_text.dart';
import '../application/reading_preferences.dart';
import '../data/mushaf_edition.dart';
import '../data/mushaf_source.dart';
import 'mushaf_page_view.dart';
import 'verse_image.dart';

/// The most verses in one picture or message.
const maxSharedVerses = 10;

enum VerseShareKind { picture, page, text }

Future<void> showVerseShare(
  BuildContext context, {
  required MushafEdition edition,
  required MushafSurah surah,
  required int ayah,
  VerseShareKind kind = VerseShareKind.picture,
  bool tafsir = false,
}) => showModalBottomSheet<void>(
  context: context,
  useRootNavigator: true,
  isScrollControlled: true,
  useSafeArea: true,
  showDragHandle: true,
  builder: (_) => FractionallySizedBox(
    heightFactor: .94,
    // Its own messages, which would be hidden behind it otherwise.
    child: ScaffoldMessenger(
      child: Scaffold(
        backgroundColor: Colors.transparent,
        body: _ShareSheet(
          edition: edition,
          surah: surah,
          ayah: ayah,
          kind: kind,
          tafsir: tafsir,
        ),
      ),
    ),
  ),
);

class _ShareSheet extends ConsumerStatefulWidget {
  const _ShareSheet({
    required this.edition,
    required this.surah,
    required this.ayah,
    required this.kind,
    required this.tafsir,
  });

  final MushafEdition edition;
  final MushafSurah surah;
  final int ayah;
  final VerseShareKind kind;
  final bool tafsir;

  @override
  ConsumerState<_ShareSheet> createState() => _ShareSheetState();
}

class _ShareSheetState extends ConsumerState<_ShareSheet> {
  final _picture = GlobalKey();
  final _page = GlobalKey<MushafPageViewState>();
  late VerseShareKind _kind = widget.kind;
  late int _from = widget.ayah;
  late int _to = widget.ayah;
  late bool _tafsir = widget.tafsir;
  VerseLook _look = VerseLook.paper;
  bool _story = false;
  bool _busy = false;

  int get _count => widget.surah.verses.length;

  MushafVerse _verse(int ayah) =>
      widget.edition.verses[widget.edition.surahStarts[widget.surah.id - 1] +
          ayah -
          1];

  Uri get _link => appLinkFor(AppRoutes.verse(widget.surah.id, _from));

  String _reference(String language) {
    final number = decimalFormat(language).format;
    final verses = _from == _to
        ? number(_from)
        : '${number(_from)}–${number(_to)}';
    return language == 'ar'
        ? '${widget.surah.name(language)} $verses'
        : '${widget.surah.name(language)} ${widget.surah.id}:$verses';
  }

  /// The tafsir book the reader opens, when there is one.
  ({String book, String ayah})? _tafsirQuery(String language) {
    final manifest = ref.watch(tafsirManifestProvider).asData?.value;
    if (manifest == null || _from != _to) return null;
    ref.watch(tafsirPreferredProvider);
    final book = ref
        .read(tafsirPreferredProvider.notifier)
        .resolve(manifest, language);
    return book == null
        ? null
        : (book: book, ayah: '${widget.surah.id}:$_from');
  }

  String _text(String language, TafsirEntry? entry) {
    final number = decimalFormat('ar').format;
    final passage = entry == null
        ? ''
        : tafsirPlainText(entry.text).replaceAll(RegExp(r'\s+'), ' ').trim();
    return [
      [
        for (var ayah = _from; ayah <= _to; ayah++)
          '${_verse(ayah).text} ﴿${number(ayah)}﴾',
      ].join(' '),
      _reference(language),
      if (passage.isNotEmpty)
        passage.length > 4000 ? '${passage.substring(0, 4000)}…' : passage,
      if (entry != null)
        [
          entry.name(language),
          entry.author(language),
          entry.source.isEmpty ? '' : '(${entry.source})',
        ].where((part) => part.isNotEmpty).join(context.labelSeparator),
      '$_link',
    ].join('\n\n');
  }

  Future<void> _share(String text) async {
    setState(() => _busy = true);
    final failed = context.l10n.readerShareFailed;
    final messenger = ScaffoldMessenger.of(context);
    final navigator = Navigator.of(context);
    var shared = false;
    try {
      if (_kind == VerseShareKind.text) {
        await const MethodChannel('madar/share')
            .invokeMethod<void>('shareText', text);
        shared = true;
      } else {
        final boundary =
            _picture.currentContext!.findRenderObject()!
                as RenderRepaintBoundary;
        shared = await ref.read(pictureSharerProvider)(
          await pictureOf(
            _picture,
            // Many verses make a tall picture: within what a phone can draw.
            pixelRatio: math.min(3, 7000 / boundary.size.height),
          ),
          _kind == VerseShareKind.page
              ? 'mushaf-page-${widget.edition.pageOf(_verse(_from).ref) + 1}.png'
              : 'verse-${widget.surah.id}-$_from.png',
        );
      }
    } on Object {
      // Reported below, as when there is nothing to share with.
    }
    if (!mounted) return;
    if (shared) {
      navigator.pop();
    } else {
      messenger.showSnackBar(SnackBar(content: Text(failed)));
      setState(() => _busy = false);
    }
  }

  /// The verses in the letters of the Mushaf being read, or in the app's own
  /// until its pages are on the device.
  List<({String text, String? family})> _written() {
    final edition = widget.edition;
    final source = ref.watch<MushafSource>(mushafSourceProvider);
    final colors = ref.watch(tajweedColorsProvider);
    final number = decimalFormat('ar').format;
    final printed = <({String text, String? family})>[];
    for (var ayah = _from; ayah <= _to; ayah++) {
      if (source == MushafSource.tanzil) break;
      final page = ref.watch(
        qcfPageProvider((
          source: source,
          page: edition.pageOf(_verse(ayah).ref) + 1,
          colors: colors,
        )),
      );
      final value = page.asData?.value;
      final glyph = value?.glyphs['${widget.surah.id}:$ayah'];
      if (value == null || glyph == null) continue;
      printed.add((
        text: '\u202E$glyph\u202C',
        family: (_look.dark ? value.fonts.dark : null) ?? value.fonts.light,
      ));
    }
    if (printed.length == _to - _from + 1) return printed;
    return [
      for (var ayah = _from; ayah <= _to; ayah++)
        (
          text:
              '${MushafEdition.withoutOpeningBasmala(_verse(ayah).text, edition.openingBasmala(widget.surah.id, ayah))}\u00a0\u06dd${number(ayah)}',
          family: null,
        ),
    ];
  }

  Widget _range(
    String label,
    int value,
    Iterable<int> options,
    ValueChanged<int> onChanged,
  ) {
    final number = decimalFormat(Localizations.localeOf(context).languageCode);
    return Expanded(
      child: DropdownButtonFormField<int>(
        // The other end of the range can move this one.
        key: ValueKey('$label$value'),
        initialValue: value,
        isExpanded: true,
        menuMaxHeight: 320,
        decoration: InputDecoration(labelText: label),
        items: [
          for (final ayah in options)
            DropdownMenuItem(value: ayah, child: Text(number.format(ayah))),
        ],
        onChanged: (ayah) {
          if (ayah != null) setState(() => onChanged(ayah));
        },
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = Localizations.localeOf(context).languageCode;
    final written = _kind == VerseShareKind.picture ? _written() : null;
    final query = _kind == VerseShareKind.text ? _tafsirQuery(language) : null;
    final entry = _tafsir && query != null
        ? ref.watch(tafsirEntryProvider(query))
        : null;
    final text = _kind == VerseShareKind.text
        ? _text(language, entry?.asData?.value)
        : '';
    final ready = !_busy && !(entry?.isLoading ?? false);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 16),
          child: Row(
            children: [
              Expanded(
                child: Text(
                  l10n.verseShareTitle,
                  style: theme.textTheme.titleLarge,
                ),
              ),
              const CloseButton(),
            ],
          ),
        ),
        Expanded(
          child: SingleChildScrollView(
            padding: const EdgeInsets.fromLTRB(16, 4, 16, 16),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                SegmentedButton<VerseShareKind>(
                  showSelectedIcon: false,
                  segments: [
                    ButtonSegment(
                      value: VerseShareKind.picture,
                      icon: const Icon(Icons.image_outlined),
                      label: Text(l10n.verseSharePicture),
                    ),
                    ButtonSegment(
                      value: VerseShareKind.page,
                      icon: const Icon(Icons.menu_book_outlined),
                      label: Text(l10n.verseSharePage),
                    ),
                    ButtonSegment(
                      value: VerseShareKind.text,
                      icon: const Icon(Icons.notes),
                      label: Text(l10n.verseShareText),
                    ),
                  ],
                  selected: {_kind},
                  onSelectionChanged: (value) =>
                      setState(() => _kind = value.single),
                ),
                if (_kind != VerseShareKind.page) ...[
                  const SizedBox(height: 16),
                  Row(
                    children: [
                      _range(
                        l10n.verseShareFrom,
                        _from,
                        [for (var ayah = 1; ayah <= _count; ayah++) ayah],
                        (ayah) {
                          final length = _to - _from;
                          _from = ayah;
                          _to = math.min(ayah + length, _count);
                        },
                      ),
                      const SizedBox(width: 12),
                      _range(l10n.verseShareTo, _to, [
                        for (
                          var ayah = _from;
                          ayah <= math.min(_from + maxSharedVerses - 1, _count);
                          ayah++
                        )
                          ayah,
                      ], (ayah) => _to = ayah),
                    ],
                  ),
                ],
                if (_kind == VerseShareKind.picture) ...[
                  const SizedBox(height: 12),
                  Wrap(
                    spacing: 8,
                    children: [
                      for (final look in VerseLook.values)
                        ChoiceChip(
                          key: ValueKey('verse-look-${look.name}'),
                          avatar: CircleAvatar(
                            backgroundColor: look.ground.last,
                            child: CircleAvatar(
                              radius: 5,
                              backgroundColor: look.accent,
                            ),
                          ),
                          showCheckmark: false,
                          label: Text(switch (look) {
                            VerseLook.paper => l10n.verseShareLight,
                            VerseLook.brand => l10n.verseShareBrand,
                            VerseLook.night => l10n.verseShareNight,
                          }),
                          selected: look == _look,
                          onSelected: (_) => setState(() => _look = look),
                        ),
                      FilterChip(
                        key: const ValueKey('verse-story'),
                        label: Text(l10n.verseShareStory),
                        selected: _story,
                        onSelected: (value) => setState(() => _story = value),
                      ),
                    ],
                  ),
                ],
                if (query != null)
                  SwitchListTile(
                    key: const ValueKey('verse-share-tafsir'),
                    contentPadding: EdgeInsets.zero,
                    title: Text(l10n.verseShareTafsir),
                    value: _tafsir,
                    onChanged: (value) => setState(() => _tafsir = value),
                  ),
                const SizedBox(height: 16),
                switch (_kind) {
                  VerseShareKind.text => Card(
                    margin: EdgeInsets.zero,
                    child: Padding(
                      padding: const EdgeInsets.all(12),
                      child: Text(
                        text,
                        key: const ValueKey('verse-share-text'),
                      ),
                    ),
                  ),
                  VerseShareKind.picture => _preview(
                    VerseCard(
                      key: const ValueKey('verse-card'),
                      heading: 'سُورَةُ ${widget.surah.arabicName}',
                      verses: written!,
                      basmala: widget.edition.openingBasmala(
                        widget.surah.id,
                        _from,
                      ),
                      reference: _reference(language),
                      link: _link,
                      look: _look,
                      story: _story,
                    ),
                  ),
                  VerseShareKind.page => _preview(_pagePicture(language)),
                },
              ],
            ),
          ),
        ),
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 8, 16, 12),
          child: FilledButton.icon(
            key: const ValueKey('verse-share-send'),
            onPressed: ready ? () => _share(text) : null,
            icon: const Icon(Icons.share_outlined),
            label: Text(l10n.readerShare),
          ),
        ),
      ],
    );
  }

  Widget _preview(Widget picture) => Center(
    child: ConstrainedBox(
      constraints: const BoxConstraints(maxWidth: 320),
      child: IgnorePointer(
        child: ClipRRect(
          borderRadius: BorderRadius.circular(12),
          child: FittedBox(
            child: RepaintBoundary(key: _picture, child: picture),
          ),
        ),
      ),
    ),
  );

  /// The printed page as it is read, in the reader's own paper colour.
  Widget _pagePicture(String language) {
    final index = widget.edition.pageOf(_verse(_from).ref);
    final preferences = ref.watch(readingPreferencesProvider);
    final colors = paperColors(preferences.paper, Theme.of(context));
    final dark = colors.paper.computeLuminance() < .3;
    return MediaQuery.withNoTextScaling(
      child: Container(
        width: 360,
        color: colors.paper,
        padding: const EdgeInsets.only(bottom: 12),
        child: Column(
          children: [
            SizedBox(
              height: 580,
              child: MushafPageView(
                key: _page,
                edition: widget.edition,
                index: index,
                fixed: true,
                bare: true,
                preferences: preferences,
                onVerse: (_) {},
                onChooseVerse: () {},
              ),
            ),
            const SizedBox(height: 8),
            Padding(
              padding: const EdgeInsets.symmetric(horizontal: 16),
              child: VerseCardFooter(
                look: dark ? VerseLook.night : VerseLook.paper,
                reference:
                    '${widget.surah.name(language)}${context.labelSeparator}${context.l10n.readerPageLabel(decimalFormat(language).format(index + 1))}',
                link: _link,
              ),
            ),
          ],
        ),
      ),
    );
  }
}
