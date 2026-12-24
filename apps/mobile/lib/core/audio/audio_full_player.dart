import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:intl/intl.dart' show DateFormat;
import 'package:just_audio/just_audio.dart';
import 'package:material_ui/material_ui.dart';

import '../localization/l10n_extension.dart';
import '../localization/numbers.dart';
import '../theme/app_tokens.dart';
import '../widgets/madar_surfaces.dart';
import 'audio_playback.dart';
import 'playback_speeds.dart';

/// Minutes left on the sleep timer's choices; null turns it off.
const sleepTimerChoices = <int?>[null, 15, 30, 60];

typedef SleepTimerState = ({DateTime at, int minutes});

/// Pauses playback when it runs out.
final sleepTimerProvider = NotifierProvider<SleepTimer, SleepTimerState?>(
  SleepTimer.new,
);

class SleepTimer extends Notifier<SleepTimerState?> {
  Timer? _timer;

  @override
  SleepTimerState? build() {
    ref.onDispose(() => _timer?.cancel());
    return null;
  }

  void set(int? minutes) {
    _timer?.cancel();
    _timer = null;
    if (minutes == null) {
      state = null;
      return;
    }
    final duration = Duration(minutes: minutes);
    state = (at: DateTime.now().add(duration), minutes: minutes);
    _timer = Timer(duration, () {
      state = null;
      unawaited(ref.read(audioPlaybackProvider.notifier).pause());
    });
  }
}

String _clock(Duration value, String Function(num) number) {
  final minutes = value.inMinutes;
  final seconds = value.inSeconds % 60;
  return '${number(minutes)}:${number(seconds).padLeft(2, number(0))}';
}

Future<void> showFullPlayer(BuildContext context) => showModalBottomSheet<void>(
  context: context,
  showDragHandle: true,
  isScrollControlled: true,
  builder: (_) => const AudioFullPlayer(),
);

/// Seek bar, speed and sleep timer for the current recording.
class AudioFullPlayer extends ConsumerWidget {
  const AudioFullPlayer({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final playback = ref.watch(audioPlaybackProvider);
    final track = playback.track;
    final player = ref.watch(audioPlayerProvider);
    final controller = ref.read(audioPlaybackProvider.notifier);
    final sleep = ref.watch(sleepTimerProvider);
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = Localizations.localeOf(context).languageCode;
    final number = decimalFormat(language).format;
    if (track == null) return const SizedBox.shrink();
    final live = track.isLive == true;

    return SafeArea(
      child: Padding(
        padding: const EdgeInsets.fromLTRB(
          AppSpacing.lg,
          0,
          AppSpacing.lg,
          AppSpacing.lg,
        ),
        child: Column(
          mainAxisSize: MainAxisSize.min,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            // The board's indigo hero: what is playing, a few sound bars
            // that move while it plays, and the position.
            MadarHero(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Row(
                    children: [
                      Expanded(
                        child: Text(
                          track.title,
                          style: const TextStyle(
                            color: Colors.white,
                            fontSize: 20,
                            fontWeight: FontWeight.w700,
                          ),
                        ),
                      ),
                      StreamBuilder<PlayerState>(
                        stream: player.playerStateStream,
                        initialData: player.playerState,
                        builder: (context, snapshot) =>
                            SoundBars(playing: snapshot.data?.playing == true),
                      ),
                    ],
                  ),
                  if (track.artist case final artist?)
                    Text(
                      artist,
                      style: const TextStyle(
                        color: Color(0xDBFFFFFF),
                        fontSize: 13,
                      ),
                    ),
                  if (!live)
                    StreamBuilder<Duration>(
                      stream: player.positionStream,
                      initialData: player.position,
                      builder: (context, snapshot) {
                        final total = player.duration ?? Duration.zero;
                        final position = snapshot.data ?? Duration.zero;
                        final max = total.inMilliseconds.toDouble();
                        final at = position.inMilliseconds.toDouble();
                        return Column(
                          children: [
                            SliderTheme(
                              data: SliderTheme.of(context).copyWith(
                                activeTrackColor: Colors.white,
                                inactiveTrackColor: const Color(0x33FFFFFF),
                                thumbColor: Colors.white,
                                overlayColor: const Color(0x1FFFFFFF),
                              ),
                              child: Slider(
                                key: const ValueKey('player-seek'),
                                max: max <= 0 ? 1 : max,
                                value: max <= 0 ? 0 : at.clamp(0, max),
                                onChanged: max <= 0
                                    ? null
                                    : (value) => player.seek(
                                        Duration(milliseconds: value.round()),
                                      ),
                              ),
                            ),
                            DefaultTextStyle.merge(
                              style: const TextStyle(
                                color: Color(0xDBFFFFFF),
                                fontSize: 12,
                                fontFeatures: [FontFeature.tabularFigures()],
                              ),
                              child: Row(
                                mainAxisAlignment:
                                    MainAxisAlignment.spaceBetween,
                                children: [
                                  Text(_clock(position, number)),
                                  Text(_clock(total, number)),
                                ],
                              ),
                            ),
                          ],
                        );
                      },
                    ),
                ],
              ),
            ),
            const SizedBox(height: AppSpacing.md),
            StreamBuilder<PlayerState>(
              stream: player.playerStateStream,
              initialData: player.playerState,
              builder: (context, snapshot) {
                final playing = snapshot.data?.playing == true;
                return Row(
                  mainAxisAlignment: MainAxisAlignment.center,
                  children: [
                    if (!live)
                      IconButton(
                        tooltip: l10n.playerBack,
                        iconSize: 32,
                        onPressed: () => player.seek(
                          player.position - const Duration(seconds: 10),
                        ),
                        icon: const Icon(Icons.replay_10),
                      ),
                    const SizedBox(width: AppSpacing.md),
                    IconButton.filled(
                      tooltip: playing ? l10n.readerPause : l10n.readerResume,
                      iconSize: 40,
                      color: theme.colorScheme.onPrimary,
                      onPressed: playing ? controller.pause : controller.resume,
                      icon: Icon(playing ? Icons.pause : Icons.play_arrow),
                    ),
                    const SizedBox(width: AppSpacing.md),
                    if (!live)
                      IconButton(
                        tooltip: l10n.playerForward,
                        iconSize: 32,
                        onPressed: () => player.seek(
                          player.position + const Duration(seconds: 10),
                        ),
                        icon: const Icon(Icons.forward_10),
                      ),
                  ],
                );
              },
            ),
            if (!live) ...[
              const SizedBox(height: AppSpacing.lg),
              Text(l10n.playerSpeed, style: theme.textTheme.titleSmall),
              const SizedBox(height: AppSpacing.sm),
              StreamBuilder<double>(
                stream: player.speedStream,
                initialData: player.speed,
                builder: (context, snapshot) => SegmentedButton<double>(
                  key: const ValueKey('player-speed'),
                  showSelectedIcon: false,
                  segments: [
                    for (final speed in playbackSpeeds)
                      ButtonSegment(
                        value: speed,
                        label: Text('${number(speed)}×'),
                      ),
                  ],
                  selected: {
                    playbackSpeeds.contains(snapshot.data)
                        ? snapshot.data!
                        : 1.0,
                  },
                  onSelectionChanged: (choice) => player.setSpeed(choice.first),
                ),
              ),
            ],
            const SizedBox(height: AppSpacing.lg),
            Text(l10n.playerSleep, style: theme.textTheme.titleSmall),
            const SizedBox(height: AppSpacing.sm),
            SegmentedButton<int?>(
              key: const ValueKey('player-sleep'),
              showSelectedIcon: false,
              segments: [
                for (final minutes in sleepTimerChoices)
                  ButtonSegment(
                    value: minutes,
                    label: Text(
                      minutes == null
                          ? l10n.playerSleepOff
                          : l10n.playerSleepMinutes(number(minutes)),
                    ),
                  ),
              ],
              selected: {sleep?.minutes},
              onSelectionChanged: (choice) =>
                  ref.read(sleepTimerProvider.notifier).set(choice.first),
            ),
            if (sleep != null) ...[
              const SizedBox(height: AppSpacing.xs),
              Text(
                l10n.playerSleepUntil(
                  DateFormat.jm(Localizations.localeOf(context).toLanguageTag())
                      .format(sleep.at),
                ),
                key: const ValueKey('player-sleep-until'),
                style: theme.textTheme.bodySmall,
              ),
            ],
          ],
        ),
      ),
    );
  }
}

/// Four bars that rise and fall while something plays, and rest otherwise.
class SoundBars extends StatefulWidget {
  const SoundBars({
    required this.playing,
    this.color = const Color(0xFFF2994A),
    super.key,
  });

  final bool playing;
  final Color color;

  @override
  State<SoundBars> createState() => _SoundBarsState();
}

class _SoundBarsState extends State<SoundBars>
    with SingleTickerProviderStateMixin {
  late final _controller = AnimationController(
    vsync: this,
    duration: const Duration(milliseconds: 900),
  );

  @override
  void didChangeDependencies() {
    super.didChangeDependencies();
    _sync();
  }

  @override
  void didUpdateWidget(SoundBars oldWidget) {
    super.didUpdateWidget(oldWidget);
    _sync();
  }

  void _sync() {
    final still = MediaQuery.disableAnimationsOf(context);
    if (widget.playing && !still) {
      if (!_controller.isAnimating) _controller.repeat(reverse: true);
    } else {
      _controller.stop();
    }
  }

  @override
  void dispose() {
    _controller.dispose();
    super.dispose();
  }

  double _level(int index, double rest) {
    if (!widget.playing) return rest * .5;
    final swing = index.isEven ? .5 : -.3;
    return (rest + _controller.value * swing).clamp(.2, 1.0);
  }

  @override
  Widget build(BuildContext context) => ExcludeSemantics(
    child: AnimatedBuilder(
      animation: _controller,
      builder: (context, _) => Row(
        mainAxisSize: MainAxisSize.min,
        crossAxisAlignment: CrossAxisAlignment.end,
        children: [
          for (final (index, rest) in const [.5, .8, .35, .65].indexed)
            Container(
              width: 4,
              height: 6 + 16 * _level(index, rest),
              margin: const EdgeInsetsDirectional.only(start: 3),
              decoration: BoxDecoration(
                color: widget.color,
                borderRadius: BorderRadius.circular(2),
              ),
            ),
        ],
      ),
    ),
  );
}
