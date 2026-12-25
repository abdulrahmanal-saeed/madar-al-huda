/// Sharing a dua or a hadith the way verses are shared: as a picture in the
/// app's identity, or as text.
library;

import 'dart:math' as math;

import 'package:flutter/rendering.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/platform/share_picture.dart';
import '../../../core/theme/app_theme.dart';
import 'verse_image.dart';

Future<void> showTextShare(
  BuildContext context, {
  required String heading,
  required String body,
  required String reference,
  required Uri link,
  required String text,
  required String fileName,
  String? translation,
  String? source,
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
          heading: heading,
          body: body,
          translation: translation,
          source: source,
          reference: reference,
          link: link,
          text: text,
          fileName: fileName,
        ),
      ),
    ),
  ),
);

class _ShareSheet extends ConsumerStatefulWidget {
  const _ShareSheet({
    required this.heading,
    required this.body,
    required this.translation,
    required this.source,
    required this.reference,
    required this.link,
    required this.text,
    required this.fileName,
  });

  final String heading;
  final String body;
  final String? translation;
  final String? source;
  final String reference;
  final Uri link;
  final String text;
  final String fileName;

  @override
  ConsumerState<_ShareSheet> createState() => _ShareSheetState();
}

class _ShareSheetState extends ConsumerState<_ShareSheet> {
  final _picture = GlobalKey();
  bool _asText = false;
  VerseLook _look = VerseLook.paper;
  bool _story = false;
  bool _busy = false;

  String get _text => '${widget.text}\n\n${widget.link}';

  Future<void> _share() async {
    setState(() => _busy = true);
    final failed = context.l10n.readerShareFailed;
    final messenger = ScaffoldMessenger.of(context);
    final navigator = Navigator.of(context);
    var shared = false;
    try {
      if (_asText) {
        await const MethodChannel('madar/share')
            .invokeMethod<void>('shareText', _text);
        shared = true;
      } else {
        final boundary =
            _picture.currentContext!.findRenderObject()!
                as RenderRepaintBoundary;
        shared = await ref.read(pictureSharerProvider)(
          await pictureOf(
            _picture,
            // A long text makes a tall picture: within what a phone can draw.
            pixelRatio: math.min(3, 7000 / boundary.size.height),
          ),
          widget.fileName,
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

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Padding(
          padding: const EdgeInsets.symmetric(horizontal: 16),
          child: Row(
            children: [
              Expanded(
                child: Text(
                  l10n.hadithShare,
                  style: Theme.of(context).textTheme.titleLarge,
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
                SegmentedButton<bool>(
                  showSelectedIcon: false,
                  segments: [
                    ButtonSegment(
                      value: false,
                      icon: const Icon(Icons.image_outlined),
                      label: Text(l10n.verseSharePicture),
                    ),
                    ButtonSegment(
                      value: true,
                      icon: const Icon(Icons.notes),
                      label: Text(l10n.verseShareText),
                    ),
                  ],
                  selected: {_asText},
                  onSelectionChanged: (value) =>
                      setState(() => _asText = value.single),
                ),
                if (!_asText) ...[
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
                const SizedBox(height: 16),
                if (_asText)
                  Card(
                    margin: EdgeInsets.zero,
                    child: Padding(
                      padding: const EdgeInsets.all(12),
                      child: Text(
                        _text,
                        key: const ValueKey('text-share-text'),
                      ),
                    ),
                  )
                else
                  Center(
                    child: ConstrainedBox(
                      constraints: const BoxConstraints(maxWidth: 320),
                      child: IgnorePointer(
                        child: ClipRRect(
                          borderRadius: BorderRadius.circular(12),
                          child: FittedBox(
                            child: RepaintBoundary(
                              key: _picture,
                              child: VerseCard(
                                key: const ValueKey('text-card'),
                                heading: widget.heading,
                                verses: [(text: widget.body, family: null)],
                                fontFamily: AppTheme.readingFontFamily,
                                translation: widget.translation,
                                source: widget.source,
                                reference: widget.reference,
                                link: widget.link,
                                scanLabel: l10n.shareScanApp,
                                look: _look,
                                story: _story,
                              ),
                            ),
                          ),
                        ),
                      ),
                    ),
                  ),
              ],
            ),
          ),
        ),
        Padding(
          padding: const EdgeInsets.fromLTRB(16, 8, 16, 12),
          child: FilledButton.icon(
            key: const ValueKey('text-share-send'),
            onPressed: _busy ? null : _share,
            icon: const Icon(Icons.share_outlined),
            label: Text(l10n.hadithShare),
          ),
        ),
      ],
    );
  }
}
