import 'package:audio_service/audio_service.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/audio/audio_playback.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_tokens.dart';
import '../../downloads/data/download_usage.dart';
import '../../learning/data/learning_catalog.dart';
import '../../learning/data/learning_files.dart';
import '../../learning/presentation/episode_video_screen.dart';
import '../domain/academy_models.dart';
import 'academy_labels.dart';

/// Audio and video of one lesson: play (from the saved copy when there is
/// one), save for offline and remove the saved copy. The learner's language
/// comes first. A video plays with the subtitles of its language when the
/// lesson has them, and saving a video saves its subtitles too. Files are
/// size-checked by [LearningFiles]; nothing is saved unless the learner asks.
class AcademyMediaPanel extends ConsumerStatefulWidget {
  const AcademyMediaPanel({
    required this.lessonId,
    required this.title,
    required this.media,
    super.key,
  });

  static Key playKey(String id) => Key('academy-media-play-$id');
  static Key saveKey(String id) => Key('academy-media-save-$id');
  static Key removeKey(String id) => Key('academy-media-remove-$id');

  final String lessonId;
  final String title;
  final List<AcademyMedia> media;

  @override
  ConsumerState<AcademyMediaPanel> createState() => _AcademyMediaPanelState();
}

class _AcademyMediaPanelState extends ConsumerState<AcademyMediaPanel> {
  final _busy = <String>{};
  // One instance per file: the saved-state provider is keyed by identity.
  final _lessonMedia = <String, LessonMedia>{};

  LessonMedia _media(AcademyMedia item) => _lessonMedia.putIfAbsent(
    item.id,
    () => LessonMedia(
      item.id,
      item.bytes,
      item.isVideo || item.isSubtitle ? LessonFormat.video : LessonFormat.audio,
    ),
  );

  /// The subtitles that go with a video: same lesson and language.
  AcademyMedia? _subtitlesFor(AcademyMedia video) {
    if (!video.isVideo) return null;
    for (final m in widget.media) {
      if (m.isSubtitle && m.language == video.language) return m;
    }
    return null;
  }

  void _say(String message) {
    if (!mounted) return;
    ScaffoldMessenger.of(context)
        .showSnackBar(SnackBar(content: Text(message)));
  }

  Future<void> _play(AcademyMedia item) async {
    final l10n = context.l10n;
    final files = ref.read(learningFilesProvider);
    final player = ref.read(audioPlaybackProvider.notifier);
    final media = _media(item);
    try {
      await player.stop();
      if (item.isVideo) {
        if (!mounted) return;
        await Navigator.of(context, rootNavigator: true).push<void>(
          MaterialPageRoute(
            builder: (_) => EpisodeVideoScreen(
              title: widget.title,
              queue: [
                LessonEpisode(1, {LessonFormat.video: media}),
              ],
              files: files,
              captions: switch (_subtitlesFor(item)) {
                final subtitles? => _media(subtitles),
                null => null,
              },
            ),
          ),
        );
      } else {
        final track = MediaItem(
          id: 'academy:${item.id}',
          title: widget.title,
          artist: widget.lessonId,
        );
        await player.startQueue(track, () async {
          final uri = await files.playable(media);
          return [(track: track, source: (url: uri, start: Duration.zero))];
        });
      }
    } on Object {
      _say(l10n.academyMediaFailed);
    }
  }

  Future<void> _save(AcademyMedia item, {required bool saved}) async {
    final l10n = context.l10n;
    final files = ref.read(learningFilesProvider);
    final media = _media(item);
    setState(() => _busy.add(item.id));
    try {
      final subtitles = _subtitlesFor(item);
      if (saved) {
        await files.remove(media);
        if (subtitles != null) await files.remove(_media(subtitles));
      } else {
        await files.download(media);
        if (subtitles != null) {
          try {
            await files.download(_media(subtitles));
          } on Object {
            // The video is saved; its subtitles are read online next time.
          }
        }
      }
      ref.invalidate(lessonSavedProvider(media));
      ref.invalidate(downloadUsageProvider);
    } on Object {
      _say(l10n.academyMediaSaveFailed);
    } finally {
      if (mounted) setState(() => _busy.remove(item.id));
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final language = l10n.localeName;
    final items =
        [
          for (final m in widget.media)
            if (!m.isSubtitle) m,
        ]..sort((a, b) {
          int rank(AcademyMedia m) =>
              (m.language == language ? 0 : 2) + (m.isVideo ? 1 : 0);
          return rank(a).compareTo(rank(b));
        });
    if (items.isEmpty) return const SizedBox.shrink();
    final format = decimalFormat(language);
    return Card(
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.md),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              l10n.academyMediaTitle,
              style: Theme.of(context).textTheme.titleMedium,
            ),
            for (final item in items) ...[
              const SizedBox(height: AppSpacing.sm),
              _row(context, item, format.format, language),
            ],
          ],
        ),
      ),
    );
  }

  Widget _row(
    BuildContext context,
    AcademyMedia item,
    String Function(num) number,
    String language,
  ) {
    final l10n = context.l10n;
    final media = _media(item);
    final saved = ref.watch(lessonSavedProvider(media)).asData?.value == true;
    final busy = _busy.contains(item.id);
    final megabytes = item.bytes / (1024 * 1024);
    final size = '${number(double.parse(megabytes.toStringAsFixed(1)))} MB';
    return Row(
      children: [
        Icon(
          item.isVideo ? Icons.videocam_outlined : Icons.headphones_outlined,
        ),
        const SizedBox(width: AppSpacing.sm),
        Expanded(
          child: Text(
            '${item.isVideo ? l10n.academyMediaVideo : l10n.academyMediaAudio}'
            ' • ${academyLanguageName(l10n, item.language)} • $size'
            '${_subtitlesFor(item) != null ? ' • ${l10n.academyMediaSubtitles}' : ''}',
          ),
        ),
        IconButton(
          key: AcademyMediaPanel.playKey(item.id),
          tooltip: l10n.academyMediaPlay,
          onPressed: busy ? null : () => _play(item),
          icon: const Icon(Icons.play_arrow),
        ),
        busy
            ? const SizedBox(
                width: 24,
                height: 24,
                child: CircularProgressIndicator(strokeWidth: 2),
              )
            : IconButton(
                key: saved
                    ? AcademyMediaPanel.removeKey(item.id)
                    : AcademyMediaPanel.saveKey(item.id),
                tooltip: saved
                    ? l10n.academyMediaRemove
                    : l10n.academyMediaSave,
                onPressed: () => _save(item, saved: saved),
                icon: Icon(
                  saved
                      ? Icons.delete_outline
                      : Icons.download_for_offline_outlined,
                ),
              ),
      ],
    );
  }
}
