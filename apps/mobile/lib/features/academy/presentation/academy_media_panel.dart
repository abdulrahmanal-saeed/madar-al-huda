import 'package:audio_service/audio_service.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/audio/audio_playback.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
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

  /// The files to offer: for audio and for video, only those in the
  /// interface language. A kind with nothing in that language falls back to
  /// what the lesson has, so no lesson loses its only recording.
  List<AcademyMedia> _offered(String language) {
    final offered = <AcademyMedia>[];
    for (final video in [false, true]) {
      final kind = [
        for (final m in widget.media)
          if (!m.isSubtitle && m.isVideo == video) m,
      ];
      final mine = [
        for (final m in kind)
          if (m.language == language) m,
      ];
      offered.addAll(mine.isNotEmpty ? mine : kind);
    }
    return offered;
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final items = _offered(l10n.localeName);
    if (items.isEmpty) return const SizedBox.shrink();
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        Padding(
          padding: const EdgeInsetsDirectional.only(
            start: AppSpacing.xs,
            bottom: AppSpacing.sm,
          ),
          child: Text(
            l10n.academyMediaTitle,
            style: theme.textTheme.titleMedium?.copyWith(
              fontWeight: FontWeight.w700,
            ),
          ),
        ),
        for (final item in items) ...[
          _row(context, item, l10n.localeName),
          if (item != items.last) const SizedBox(height: AppSpacing.sm),
        ],
      ],
    );
  }

  Widget _row(BuildContext context, AcademyMedia item, String language) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final media = _media(item);
    final saved = ref.watch(lessonSavedProvider(media)).asData?.value == true;
    final busy = _busy.contains(item.id);
    final details = [
      if (item.language != language) academyLanguageName(l10n, item.language),
      if (_subtitlesFor(item) != null) l10n.academyMediaSubtitles,
      if (saved) l10n.academyMediaSaved,
    ];
    return Material(
      color: scheme.surfaceContainerHigh,
      borderRadius: BorderRadius.circular(22),
      clipBehavior: Clip.antiAlias,
      child: InkWell(
        onTap: busy ? null : () => _play(item),
        child: Padding(
          padding: const EdgeInsetsDirectional.fromSTEB(
            AppSpacing.sm,
            AppSpacing.sm,
            AppSpacing.xs,
            AppSpacing.sm,
          ),
          child: Row(
            children: [
              IconButton.filled(
                key: AcademyMediaPanel.playKey(item.id),
                tooltip: l10n.academyMediaPlay,
                onPressed: busy ? null : () => _play(item),
                iconSize: 28,
                style: IconButton.styleFrom(fixedSize: const Size.square(52)),
                icon: Icon(
                  item.isVideo
                      ? Icons.smart_display_rounded
                      : Icons.play_arrow_rounded,
                ),
              ),
              const SizedBox(width: AppSpacing.md),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  mainAxisSize: MainAxisSize.min,
                  children: [
                    Row(
                      children: [
                        Icon(
                          item.isVideo
                              ? Icons.videocam_rounded
                              : Icons.headphones_rounded,
                          size: 18,
                          color: scheme.primary,
                        ),
                        const SizedBox(width: AppSpacing.xs),
                        Flexible(
                          child: Text(
                            item.isVideo
                                ? l10n.academyMediaVideo
                                : l10n.academyMediaAudio,
                            style: theme.textTheme.titleSmall?.copyWith(
                              fontWeight: FontWeight.w700,
                            ),
                          ),
                        ),
                      ],
                    ),
                    if (details.isNotEmpty) ...[
                      const SizedBox(height: 2),
                      Text(
                        details.join(context.labelSeparator),
                        style: theme.textTheme.bodySmall?.copyWith(
                          color: scheme.onSurfaceVariant,
                        ),
                      ),
                    ],
                  ],
                ),
              ),
              if (busy)
                const Padding(
                  padding: EdgeInsets.all(AppSpacing.sm),
                  child: MadarLoader(size: 28),
                )
              else
                IconButton(
                  key: saved
                      ? AcademyMediaPanel.removeKey(item.id)
                      : AcademyMediaPanel.saveKey(item.id),
                  tooltip: saved
                      ? l10n.academyMediaRemove
                      : l10n.academyMediaSave,
                  onPressed: () => _save(item, saved: saved),
                  icon: Icon(
                    saved
                        ? Icons.download_done_rounded
                        : Icons.download_rounded,
                    color: saved ? scheme.primary : null,
                  ),
                ),
            ],
          ),
        ),
      ),
    );
  }
}
