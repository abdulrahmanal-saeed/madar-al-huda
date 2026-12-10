import 'package:audio_service/audio_service.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/audio/audio_playback.dart';
import '../../learning/data/learning_catalog.dart';
import '../../learning/data/learning_files.dart';
import '../../learning/presentation/episode_video_screen.dart';
import '../data/journey_downloads.dart';
import '../data/journey_offline.dart';
import '../domain/journey_content.dart';

class JourneyMediaControls extends ConsumerStatefulWidget {
  const JourneyMediaControls({required this.media, super.key});
  final JourneyMedia media;

  @override
  ConsumerState<JourneyMediaControls> createState() =>
      _JourneyMediaControlsState();
}

class _JourneyMediaControlsState extends ConsumerState<JourneyMediaControls> {
  bool _busy = false;

  String _text(String ar, String en) =>
      Localizations.localeOf(context).languageCode == 'ar' ? ar : en;

  Future<void> _run(Future<void> Function() work) async {
    setState(() => _busy = true);
    try {
      await work();
    } on Exception {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(_text('تعذّر فتح الوسائط.', 'Could not open media.')),
          ),
        );
      }
    } finally {
      if (mounted) setState(() => _busy = false);
    }
  }

  Future<void> _play(JourneyOffline offline, AudioPlayback playback) async {
    final item = widget.media;
    final uri = await offline.mediaFile(item) ?? item.url;
    if (!mounted) return;
    if (item.video) {
      await playback.stop();
      if (!mounted) return;
      final media = LessonMedia(
        '${item.digest}.mp4',
        item.bytes,
        LessonFormat.video,
      );
      final files = ref.read(learningFilesProvider);
      await Navigator.of(context).push(
        MaterialPageRoute<void>(
          builder: (_) => EpisodeVideoScreen(
            title: item.title,
            files: files,
            queue: [
              LessonEpisode(1, {LessonFormat.video: media}),
            ],
            resolvePlayback: (_) async => uri,
          ),
        ),
      );
    } else {
      final track = MediaItem(
        id: 'qtj-media:${item.digest}',
        title: item.title,
      );
      await playback.start(track, () async => (url: uri, start: null));
    }
  }

  @override
  Widget build(BuildContext context) {
    final item = widget.media;
    final offline = ref.watch(journeyOfflineProvider);
    final playback = ref.read(audioPlaybackProvider.notifier);
    return ListTile(
      title: Text(item.title),
      subtitle: item.offlineLicensed && offline.available
          ? Text(journeyDownloadSize(item.bytes))
          : null,
      contentPadding: EdgeInsets.zero,
      leading: IconButton(
        tooltip: _text('تشغيل', 'Play'),
        onPressed: _busy ? null : () => _run(() => _play(offline, playback)),
        icon: Icon(
          item.video
              ? Icons.ondemand_video_outlined
              : Icons.play_circle_outline,
        ),
      ),
      trailing: item.offlineLicensed && offline.available
          ? FutureBuilder<Uri?>(
              future: offline.mediaFile(item),
              builder: (context, copy) => IconButton(
                tooltip: copy.data == null
                    ? _text('تنزيل الوسائط', 'Download media')
                    : _text('إزالة التنزيل', 'Remove download'),
                onPressed: _busy || copy.connectionState != ConnectionState.done
                    ? null
                    : () => _run(() async {
                        if (copy.data == null) {
                          await offline.saveMedia(item);
                        } else {
                          if (playback.containsTrack(
                            'qtj-media:${item.digest}',
                          )) {
                            await playback.stop();
                          }
                          await offline.removeMedia(item);
                        }
                      }),
                icon: Icon(
                  copy.data == null
                      ? Icons.download_outlined
                      : Icons.delete_outline,
                ),
              ),
            )
          : null,
    );
  }
}
