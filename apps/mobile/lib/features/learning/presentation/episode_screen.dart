import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:just_audio/just_audio.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/audio/audio_full_player.dart';
import '../../../core/audio/audio_playback.dart';
import '../../../core/audio/audio_progress.dart';
import '../../../core/content/managed_library.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/text/reading_markdown.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/orbit_motif.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../related/data/related_refs.dart';
import '../../related/presentation/related_content_section.dart';
import '../data/episode_texts.dart';
import '../data/learning_catalog.dart';
import '../data/learning_files.dart';
import 'episode_video_screen.dart';
import 'learning_playback.dart';

/// How an episode is followed: listened to, watched, or read.
enum EpisodeView { listen, watch, read }

/// One episode on its board: «استمع», «شاهد» and «اقرأ» as tabs of the
/// same page, with only the ones the episode has.
class EpisodeScreen extends ConsumerStatefulWidget {
  const EpisodeScreen({
    required this.series,
    required this.number,
    this.view,
    super.key,
  });

  final LearningSeries series;
  final int number;

  /// The tab shown first; listening when the episode has it.
  final EpisodeView? view;

  @override
  ConsumerState<EpisodeScreen> createState() => _EpisodeScreenState();
}

class _EpisodeScreenState extends ConsumerState<EpisodeScreen> {
  late int _number = widget.number;

  /// The episode number of a track of this series, if [id] is one.
  int? _numberOf(String? id) {
    final prefix = 'learning:${widget.series.id}:';
    if (id == null || !id.startsWith(prefix)) return null;
    return int.tryParse(id.substring(prefix.length));
  }

  LessonEpisode? _episode() {
    for (final episode in widget.series.episodes) {
      if (episode.number == _number) return episode;
    }
    return widget.series.episodes.firstOrNull;
  }

  @override
  Widget build(BuildContext context) {
    // The page follows the queue when this episode ends and the next plays.
    ref.listen(audioPlaybackProvider, (previous, next) {
      final from = _numberOf(previous?.track?.id);
      final to = _numberOf(next.track?.id);
      if (from == _number && to != null && to != _number) {
        setState(() => _number = to);
      }
    });
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = Localizations.localeOf(context).languageCode;
    final arabic = language == 'ar';
    final series = widget.series;
    final episode = _episode();
    if (episode == null) {
      return Scaffold(
        appBar: AppBar(title: Text(series.title(language))),
        body: Center(child: Text(l10n.learningNoEpisodes)),
      );
    }
    final textIndex =
        ref.watch(episodeTextIndexProvider).asData?.value ?? const {};
    final views = [
      if (episode.media.containsKey(LessonFormat.audio)) EpisodeView.listen,
      if (episode.media.containsKey(LessonFormat.video)) EpisodeView.watch,
      if (hasEpisodeText(textIndex, series, episode)) EpisodeView.read,
    ];
    if (views.isEmpty) views.add(EpisodeView.listen);
    final wanted = views.indexOf(widget.view ?? views.first);
    final number = decimalFormat(language).format(episode.number);
    final name = series.title(language);
    final label = l10n.learningEpisodeNumber(number);
    final subtitle = '$name · $label';
    final tabs = TabBar(
      tabs: [
        for (final view in views)
          Tab(
            key: ValueKey('episode-tab-${view.name}'),
            text: switch (view) {
              EpisodeView.listen => arabic ? 'استمع' : 'Listen',
              EpisodeView.watch => arabic ? 'شاهد' : 'Watch',
              EpisodeView.read => l10n.learningFormatRead,
            },
          ),
      ],
    );
    return DefaultTabController(
      key: ValueKey('$_number-${views.length}'),
      length: views.length,
      initialIndex: wanted < 0 ? 0 : wanted,
      child: Scaffold(
        appBar: AppBar(
          title: Column(
            crossAxisAlignment: CrossAxisAlignment.start,
            children: [
              Text(episodeTitle(context, episode)),
              Text(
                subtitle,
                style: theme.textTheme.bodySmall?.copyWith(
                  color: theme.colorScheme.onSurfaceVariant,
                ),
              ),
            ],
          ),
          actions: [
            if (episodeRelatedKey(
                  ref.watch(managedLibraryProvider).asData?.value,
                  series.id,
                  episode.number,
                )
                case final related?)
              RelatedButton(type: related.type, id: related.id),
            IconButton(
              key: const Key('episode-share'),
              tooltip: arabic ? 'مشاركة' : 'Share',
              onPressed: () => shareEpisode(context, series, episode),
              icon: const Icon(Icons.share_outlined),
            ),
          ],
          bottom: views.length > 1 ? tabs : null,
        ),
        body: TabBarView(
          children: [
            for (final view in views)
              switch (view) {
                EpisodeView.listen => _ListenTab(series, episode),
                EpisodeView.watch => _WatchTab(series, episode),
                EpisodeView.read => _ReadTab(series, episode),
              },
          ],
        ),
      ),
    );
  }
}

/// The board's listening page: artwork, sound bars, progress and the round
/// play button between the ten-second jumps.
class _ListenTab extends ConsumerWidget {
  const _ListenTab(this.series, this.episode);

  final LearningSeries series;
  final LessonEpisode episode;

  Future<void> _play(
    BuildContext context,
    WidgetRef ref,
    Duration start,
  ) async {
    final l10n = context.l10n;
    final messenger = ScaffoldMessenger.of(context);
    var started = false;
    try {
      started = await playLearningAudio(
        ref,
        context,
        series,
        episode.number,
        start: start,
      );
    } on Object {
      messenger.showSnackBar(
        SnackBar(content: Text(l10n.learningPlaybackFailed)),
      );
      return;
    }
    if (!started) {
      messenger.showSnackBar(
        SnackBar(content: Text(l10n.learningMediaUnavailable)),
      );
    }
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final tint = MadarCategory.library.colors(theme.brightness);
    final media = episode.media[LessonFormat.audio];
    if (media == null) {
      return Center(child: Text(l10n.learningMediaUnavailable));
    }
    final id = series.trackId(episode);
    final playback = ref.watch(audioPlaybackProvider);
    final current = playback.track?.id == id;
    final waiting = playback.pending?.id == id;
    final saved = ref.watch(audioProgressProvider)[id];
    final files = ref.watch(learningFilesProvider);
    final ready =
        files.source(media) != null ||
        ref.watch(lessonSavedProvider(media)).asData?.value == true;
    final resume = saved == null || saved.finished
        ? Duration.zero
        : saved.position;
    final player = current ? ref.watch(audioPlayerProvider) : null;
    final notifier = ref.read(audioPlaybackProvider.notifier);
    return ListView(
      padding: const EdgeInsets.symmetric(vertical: AppSpacing.xl),
      children: [
        ResponsiveContent(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Center(child: _Artwork(number: episode.number)),
              const SizedBox(height: AppSpacing.lg),
              Center(
                child: player == null
                    ? SoundBars(playing: false, color: tint.foreground)
                    : StreamBuilder<PlayerState>(
                        stream: player.playerStateStream,
                        initialData: player.playerState,
                        builder: (context, snapshot) => SoundBars(
                          playing: snapshot.data?.playing == true,
                          color: tint.foreground,
                        ),
                      ),
              ),
              const SizedBox(height: AppSpacing.xl),
              if (player == null)
                _SavedProgress(saved, color: tint.foreground)
              else
                _LiveProgress(player, color: tint.foreground),
              const SizedBox(height: AppSpacing.lg),
              if (!ready)
                Padding(
                  padding: const EdgeInsets.only(bottom: AppSpacing.md),
                  child: Text(
                    l10n.learningMediaUnavailable,
                    textAlign: TextAlign.center,
                  ),
                ),
              _Controls(
                color: tint.foreground,
                waiting: waiting,
                player: player,
                onPlay: ready ? () => _play(context, ref, resume) : null,
                onPause: notifier.pause,
                onResume: notifier.resume,
              ),
            ],
          ),
        ),
      ],
    );
  }
}

/// The episode's square: the library's colors around its number, in place
/// of a photo.
class _Artwork extends StatelessWidget {
  const _Artwork({required this.number});

  final int number;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final tint = MadarCategory.library.colors(theme.brightness);
    final language = Localizations.localeOf(context).languageCode;
    return Container(
      width: 220,
      height: 220,
      decoration: BoxDecoration(
        borderRadius: BorderRadius.circular(36),
        gradient: LinearGradient(
          begin: AlignmentDirectional.topStart,
          end: AlignmentDirectional.bottomEnd,
          colors: [tint.background, tint.foreground.withValues(alpha: .35)],
        ),
        boxShadow: const [
          BoxShadow(
            color: Color(0x2E141032),
            blurRadius: 30,
            offset: Offset(0, 12),
          ),
        ],
      ),
      child: Stack(
        alignment: Alignment.center,
        children: [
          Positioned.fill(
            child: OrbitMotif(color: tint.foreground.withValues(alpha: .12)),
          ),
          Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Icon(Icons.headphones_rounded, size: 48, color: tint.foreground),
              const SizedBox(height: AppSpacing.sm),
              Text(
                decimalFormat(language).format(number),
                style: TextStyle(
                  fontFamily: AppTheme.displayFontFamily,
                  fontSize: 34,
                  color: tint.foreground,
                ),
              ),
            ],
          ),
        ],
      ),
    );
  }
}

/// Where the episode stopped last time, before it plays.
class _SavedProgress extends StatelessWidget {
  const _SavedProgress(this.saved, {required this.color});

  final EpisodeProgress? saved;
  final Color color;

  @override
  Widget build(BuildContext context) {
    final saved = this.saved;
    final language = Localizations.localeOf(context).languageCode;
    final number = decimalFormat(language).format;
    return _Times(
      bar: MadarBar(value: saved?.fraction ?? 0, color: color),
      position: saved == null ? null : clockText(saved.position, number),
      duration: saved == null ? null : clockText(saved.duration, number),
    );
  }
}

/// The playing episode's position, which can be dragged.
class _LiveProgress extends StatelessWidget {
  const _LiveProgress(this.player, {required this.color});

  final AudioPlayer player;
  final Color color;

  @override
  Widget build(BuildContext context) {
    final scheme = Theme.of(context).colorScheme;
    final language = Localizations.localeOf(context).languageCode;
    final number = decimalFormat(language).format;
    return StreamBuilder<Duration>(
      stream: player.positionStream,
      initialData: player.position,
      builder: (context, snapshot) {
        final total = player.duration ?? Duration.zero;
        final position = snapshot.data ?? Duration.zero;
        final max = total.inMilliseconds.toDouble();
        final at = position.inMilliseconds.toDouble();
        final slider = SliderTheme(
          data: SliderTheme.of(context).copyWith(
            trackHeight: 6,
            activeTrackColor: color,
            inactiveTrackColor: scheme.surfaceContainer,
            thumbColor: color,
            overlayShape: SliderComponentShape.noOverlay,
          ),
          child: Slider(
            key: const ValueKey('episode-seek'),
            max: max <= 0 ? 1 : max,
            value: max <= 0 ? 0 : at.clamp(0, max),
            onChanged: max <= 0
                ? null
                : (value) => player.seek(Duration(milliseconds: value.round())),
          ),
        );
        return _Times(
          bar: slider,
          position: clockText(position, number),
          duration: total > Duration.zero ? clockText(total, number) : null,
        );
      },
    );
  }
}

class _Times extends StatelessWidget {
  const _Times({required this.bar, this.position, this.duration});

  final Widget bar;
  final String? position;
  final String? duration;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final style = theme.textTheme.bodySmall?.copyWith(
      color: theme.colorScheme.onSurfaceVariant,
      fontFeatures: const [FontFeature.tabularFigures()],
    );
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        bar,
        const SizedBox(height: AppSpacing.xs),
        Row(
          mainAxisAlignment: MainAxisAlignment.spaceBetween,
          children: [
            Text(position ?? '--:--', style: style),
            Text(duration ?? '--:--', style: style),
          ],
        ),
      ],
    );
  }
}

/// The ten-second jumps around the big round play button. Media buttons keep
/// their left-to-right order in every language.
class _Controls extends StatelessWidget {
  const _Controls({
    required this.color,
    required this.waiting,
    required this.player,
    required this.onPlay,
    required this.onPause,
    required this.onResume,
  });

  final Color color;
  final bool waiting;
  final AudioPlayer? player;
  final VoidCallback? onPlay;
  final VoidCallback onPause;
  final VoidCallback onResume;

  Future<void> _jump(AudioPlayer player, int seconds) async {
    final total = player.duration ?? Duration.zero;
    var target = player.position + Duration(seconds: seconds);
    if (target < Duration.zero) target = Duration.zero;
    if (total > Duration.zero && target > total) target = total;
    await player.seek(target);
  }

  Widget _button(BuildContext context, {required bool playing}) {
    final arabic = Localizations.localeOf(context).languageCode == 'ar';
    final VoidCallback? action;
    if (waiting) {
      action = null;
    } else if (player == null) {
      action = onPlay;
    } else {
      action = playing ? onPause : onResume;
    }
    final label = playing
        ? (arabic ? 'إيقاف مؤقت' : 'Pause')
        : (arabic ? 'تشغيل' : 'Play');
    return Tooltip(
      message: label,
      child: SizedBox.square(
        dimension: 72,
        child: FilledButton(
          key: const Key('episode-play'),
          style: FilledButton.styleFrom(
            shape: const CircleBorder(),
            padding: EdgeInsets.zero,
            backgroundColor: color,
            foregroundColor: Colors.white,
          ),
          onPressed: action,
          child: waiting
              ? const SizedBox.square(
                  dimension: 26,
                  child: MadarLoader(color: Colors.white),
                )
              : Icon(
                  playing ? Icons.pause_rounded : Icons.play_arrow_rounded,
                  size: 36,
                  semanticLabel: label,
                ),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final player = this.player;
    final play = player == null
        ? _button(context, playing: false)
        : StreamBuilder<PlayerState>(
            stream: player.playerStateStream,
            initialData: player.playerState,
            builder: (context, snapshot) =>
                _button(context, playing: snapshot.data?.playing == true),
          );
    return Directionality(
      textDirection: TextDirection.ltr,
      child: Row(
        mainAxisAlignment: MainAxisAlignment.center,
        children: [
          IconButton.filledTonal(
            key: const Key('episode-back-10'),
            tooltip: l10n.playerBack,
            onPressed: player == null ? null : () => _jump(player, -10),
            icon: const Icon(Icons.replay_10_rounded),
          ),
          const SizedBox(width: AppSpacing.xl),
          play,
          const SizedBox(width: AppSpacing.xl),
          IconButton.filledTonal(
            key: const Key('episode-forward-10'),
            tooltip: l10n.playerForward,
            onPressed: player == null ? null : () => _jump(player, 10),
            icon: const Icon(Icons.forward_10_rounded),
          ),
        ],
      ),
    );
  }
}

/// The episode's video in the page, played from where it stopped.
class _WatchTab extends ConsumerWidget {
  const _WatchTab(this.series, this.episode);

  final LearningSeries series;
  final LessonEpisode episode;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final theme = Theme.of(context);
    final media = episode.media[LessonFormat.video]!;
    final id = series.trackId(episode);
    final saved = ref.read(audioProgressProvider)[id];
    final progress = ref.read(audioProgressProvider.notifier);
    final playback = ref.read(audioPlaybackProvider.notifier);
    final language = Localizations.localeOf(context).languageCode;
    final name = series.title(language);
    final details = '$name · ${episodeFormats(context, episode)}';
    return ListView(
      children: [
        EpisodeInlineVideo(
          key: ValueKey(id),
          media: media,
          files: ref.watch(learningFilesProvider),
          start: saved == null || saved.finished
              ? Duration.zero
              : saved.position,
          // The video takes over from anything playing.
          onStart: playback.stop,
          onProgress: (position, duration) =>
              progress.record(id, position, duration),
        ),
        ResponsiveContent(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              const SizedBox(height: AppSpacing.lg),
              Text(
                episodeTitle(context, episode),
                style: theme.textTheme.titleLarge?.copyWith(
                  fontWeight: FontWeight.w700,
                ),
              ),
              const SizedBox(height: AppSpacing.xs),
              Text(
                details,
                style: theme.textTheme.bodyMedium?.copyWith(
                  color: theme.colorScheme.onSurfaceVariant,
                ),
              ),
              const SizedBox(height: AppSpacing.xl),
            ],
          ),
        ),
      ],
    );
  }
}

/// The episode's text, in the reading font.
class _ReadTab extends ConsumerWidget {
  const _ReadTab(this.series, this.episode);

  final LearningSeries series;
  final LessonEpisode episode;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final theme = Theme.of(context);
    final language = Localizations.localeOf(context).languageCode;
    final arabic = language == 'ar';
    final key = (series: series.id, episode: episode.number);
    final text = ref.watch(episodeTextProvider(key));
    final base = TextStyle(
      fontFamily: AppTheme.readingFontFamily,
      fontSize: 19,
      height: 1.9,
      color: theme.colorScheme.onSurface,
    );
    final failed = arabic
        ? 'تعذر تحميل النص. تحقق من الاتصال ثم حاول مرة أخرى.'
        : 'The text could not be loaded. Check your connection and try again.';
    return ListView(
      padding: const EdgeInsets.symmetric(vertical: AppSpacing.lg),
      children: [
        ResponsiveContent(
          child: switch (text) {
            AsyncData(value: final EpisodeText value) => SelectableText.rich(
              TextSpan(
                children: readingSpans(value.inLanguage(language), base),
              ),
              key: const Key('episode-text'),
            ),
            AsyncLoading() => const Padding(
              padding: EdgeInsets.all(AppSpacing.xl),
              child: Center(child: MadarLoader()),
            ),
            _ => Text(failed, style: theme.textTheme.bodyLarge),
          },
        ),
      ],
    );
  }
}
