import 'package:audio_service/audio_service.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/audio/audio_playback.dart';
import '../../../core/localization/numbers.dart';
import '../../quran/data/chapter_reciters.dart';
import '../../quran/data/mushaf_edition.dart';
import '../../quran/data/offline_recitations.dart';
import '../../quran/data/quran_services.dart';
import '../../quran/data/verse_timings.dart';
import '../../quran/presentation/recitation_player.dart';
import '../data/journey_recitation.dart';
import 'journey_design.dart';
import 'journey_unit_label.dart';

class JourneyRecitationControls extends ConsumerStatefulWidget {
  const JourneyRecitationControls({
    required this.edition,
    required this.start,
    required this.end,
    required this.unitId,
    this.onStarted,
    super.key,
  });

  final MushafEdition edition;
  final int start;
  final int end;
  final String unitId;

  /// Called once the unit's recitation has started playing.
  final VoidCallback? onStarted;

  @override
  ConsumerState<JourneyRecitationControls> createState() =>
      _JourneyRecitationControlsState();
}

class _JourneyRecitationControlsState
    extends ConsumerState<JourneyRecitationControls> {
  late final _ranges = journeyChapterRanges(
    widget.edition,
    widget.start,
    widget.end,
  );
  bool _preparing = false;

  Future<void> _start(ChapterReciter reader, String language) async {
    final service = JourneyRecitation(
      ref.read(quranApiProvider),
      ref.read(verseTimingApiProvider),
    );
    final player = ref.read(audioPlaybackProvider.notifier);
    final offline = ref.read(offlineAudioStoreProvider);
    final tracks = [
      for (final range in _ranges)
        MediaItem(
          id: '${widget.unitId}:${reader.key}:${range.surah}',
          title: joinLabels(language, [
            widget.edition.surahs[range.surah - 1].name(language),
            '${decimalFormat(language).format(range.first)}–'
                '${decimalFormat(language).format(range.last)}',
          ]),
          artist: reader.name(language),
        ),
    ];
    setState(() => _preparing = true);
    try {
      await player.startBoundedQueue(tracks.first, () async {
        Map<int, Uri> copies = const {};
        if (reader.hasOfflineAudio) {
          try {
            copies = await offline.filesFor(
              reader,
              _ranges.map((range) => range.surah),
            );
          } on Exception {
            // The verified streaming copy is still eligible.
          }
        }
        return Future.wait([
          for (var i = 0; i < _ranges.length; i++)
            service.clip(
              reader,
              _ranges[i],
              tracks[i],
              saved: copies[_ranges[i].surah],
            ),
        ]);
      });
      widget.onStarted?.call();
    } on Exception {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(
              journeyText(
                context,
                'التلاوة الدقيقة لهذا النطاق غير متاحة لهذا القارئ.',
                'Exact timings for this range are unavailable for this reciter.',
              ),
            ),
          ),
        );
      }
    } finally {
      if (mounted) setState(() => _preparing = false);
    }
  }

  @override
  Widget build(BuildContext context) {
    final language = Localizations.localeOf(context).languageCode;
    final selection = ref.watch(reciterSelectionProvider);
    final catalog = ref.watch(quranCatalogProvider(language)).asData?.value;
    final readers =
        chapterRecitersFor(
              _ranges.first.surah,
              catalog?.reciters ?? const [],
              published: selection.active,
              configured: selection.configured,
              sources: ref.watch(audioSourcesProvider),
            )
            .where(
              (reader) => _ranges.every((range) => reader.covers(range.surah)),
            )
            .toList();
    if (readers.isEmpty) return const SizedBox.shrink();
    final busy = _preparing || ref.watch(audioPlaybackProvider).pending != null;
    // A single play icon: the reciter chosen in the Mushaf, read when the
    // button is pressed so a change made there is followed; the first
    // eligible reciter when the Mushaf has none or its reciter does not cover
    // this range.
    return IconButton.filled(
      tooltip: journeyText(
        context,
        'تلاوة آيات الوحدة',
        'Play unit recitation',
      ),
      style: IconButton.styleFrom(
        backgroundColor: journeyAccent(context),
        foregroundColor: Theme.of(context).colorScheme.surface,
      ),
      onPressed: busy
          ? null
          : () => _start(selectedReciter(ref, readers)!, language),
      icon: const Icon(Icons.play_arrow_rounded),
    );
  }
}
