import 'package:audio_service/audio_service.dart';
import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/audio/audio_playback.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../data/learning_catalog.dart';
import '../data/learning_files.dart';

/// Whether [media] can be played now: from the server or from the device.
bool learningMediaReady(WidgetRef ref, LessonMedia media) =>
    ref.read(learningFilesProvider).source(media) != null ||
    ref.read(lessonSavedProvider(media)).asData?.value == true;

/// The episode's title, or «الحلقة ٣» when the dashboard set none.
String episodeTitle(BuildContext context, LessonEpisode episode) {
  final language = Localizations.localeOf(context).languageCode;
  final number = decimalFormat(language).format(episode.number);
  return episode.title == null
      ? context.l10n.learningEpisodeNumber(number)
      : localizedIn(episode.title!, language);
}

/// «مسموع ومرئي», «مسموع» or «مرئي», as the series board lists them.
String episodeFormats(BuildContext context, LessonEpisode episode) {
  final arabic = Localizations.localeOf(context).languageCode == 'ar';
  final audio = episode.media.containsKey(LessonFormat.audio);
  final video = episode.media.containsKey(LessonFormat.video);
  return switch ((audio, video)) {
    (true, true) => arabic ? 'مسموع ومرئي' : 'Audio and video',
    (true, false) => arabic ? 'مسموع' : 'Audio',
    _ => arabic ? 'مرئي' : 'Video',
  };
}

/// «بقي ٩ دقائق» style minutes, rounded up.
String minutesText(BuildContext context, Duration value, {bool left = false}) {
  final language = Localizations.localeOf(context).languageCode;
  final minutes = (value.inSeconds / 60).ceil().clamp(1, 9999);
  final count = decimalFormat(language).format(minutes);
  if (language != 'ar') return left ? '$count min left' : '$count min';
  final unit = minutes >= 3 && minutes <= 10 ? 'دقائق' : 'دقيقة';
  return left ? 'بقي $count $unit' : '$count $unit';
}

/// Plays [series] from episode [number] in the shared audio player, the
/// first episode from [start]. Returns false when nothing could start.
Future<bool> playLearningAudio(
  WidgetRef ref,
  BuildContext context,
  LearningSeries series,
  int number, {
  Duration start = Duration.zero,
}) async {
  final files = ref.read(learningFilesProvider);
  final queue = [
    for (final episode in series.queue(LessonFormat.audio, number))
      if (learningMediaReady(ref, episode.media[LessonFormat.audio]!)) episode,
  ];
  if (queue.isEmpty) return false;
  final language = Localizations.localeOf(context).languageCode;
  final title = series.title(language);
  final tracks = [
    for (final episode in queue)
      MediaItem(
        id: series.trackId(episode),
        title: episodeTitle(context, episode),
        artist: title,
      ),
  ];
  final first = queue.first.number == number ? start : Duration.zero;
  final player = ref.read(audioPlaybackProvider.notifier);
  await player.startQueue(
    tracks.first,
    () async => Future.wait([
      for (final (index, episode) in queue.indexed)
        files
            .playable(episode.media[LessonFormat.audio]!)
            .then(
              (uri) => (
                track: tracks[index],
                source: (url: uri, start: index == 0 ? first : null),
              ),
            ),
    ]),
  );
  return true;
}

/// Shares the episode's name and series through the system sheet.
Future<void> shareEpisode(
  BuildContext context,
  LearningSeries series,
  LessonEpisode episode,
) async {
  final language = Localizations.localeOf(context).languageCode;
  final arabic = language == 'ar';
  final failed = context.l10n.readerShareFailed;
  final messenger = ScaffoldMessenger.of(context);
  final text = [
    '${episodeTitle(context, episode)} · ${series.title(language)}',
    if (arabic) 'من تطبيق مدار الهدى' else 'From the Madar Al-Huda app',
  ].join('\n');
  try {
    const channel = MethodChannel('madar/share');
    await channel.invokeMethod<void>('shareText', text);
  } on Exception {
    messenger.showSnackBar(SnackBar(content: Text(failed)));
  }
}

/// «١١:٠٢» style time, in the language's digits.
String clockText(Duration value, String Function(num) number) {
  final minutes = value.inMinutes;
  final seconds = value.inSeconds % 60;
  return '${number(minutes)}:${number(seconds).padLeft(2, number(0))}';
}
