import 'dart:async';
import 'dart:io';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';
import 'package:video_player/video_player.dart';

import '../../../core/audio/playback_speeds.dart';
import '../../../core/content/library_defaults.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/app_style.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/responsive_content.dart';
import '../data/learning_catalog.dart';
import '../data/learning_files.dart';
import 'learning_playback.dart';

class EpisodeVideoScreen extends ConsumerStatefulWidget {
  const EpisodeVideoScreen({
    required this.title,
    required this.queue,
    required this.files,
    this.captions,
    this.resolvePlayback,
    super.key,
  });

  final String title;
  final List<LessonEpisode> queue;
  final LearningFiles files;
  final Future<Uri> Function(LessonMedia media)? resolvePlayback;

  /// WebVTT subtitles shown over the first video of [queue], if any.
  final LessonMedia? captions;

  @override
  ConsumerState<EpisodeVideoScreen> createState() => _EpisodeVideoScreenState();
}

class _EpisodeVideoScreenState extends ConsumerState<EpisodeVideoScreen> {
  VideoPlayerController? _controller;
  int _index = 0;
  late double _speed = ref.read(startingDefaultsProvider).speed ?? 1;
  bool _loading = false;
  bool _failed = false;

  @override
  void initState() {
    super.initState();
    unawaited(_open(0));
  }

  @override
  void dispose() {
    final player = _controller;
    player?.removeListener(_onVideoChanged);
    unawaited(player?.dispose());
    super.dispose();
  }

  Future<void> _open(int index) async {
    if (_loading || index < 0 || index >= widget.queue.length) return;
    final previous = _controller;
    if (previous != null) _speed = previous.value.playbackSpeed;
    setState(() {
      _loading = true;
      _failed = false;
      _index = index;
      _controller = null;
    });
    try {
      previous?.removeListener(_onVideoChanged);
      await previous?.dispose();
      final media = widget.queue[index].media[LessonFormat.video]!;
      final uri = await (widget.resolvePlayback ?? widget.files.playable)(
        media,
      );
      if (!mounted) return;
      // The sound keeps going when the app is in the background.
      final options = VideoPlayerOptions(allowBackgroundPlayback: true);
      final player = uri.scheme == 'file'
          ? VideoPlayerController.file(
              File.fromUri(uri),
              videoPlayerOptions: options,
            )
          : VideoPlayerController.networkUrl(uri, videoPlayerOptions: options);
      _controller = player;
      await player.initialize().timeout(const Duration(seconds: 25));
      final captions = widget.captions;
      if (captions != null && index == 0) {
        try {
          final text = await widget.files.readText(captions);
          await player.setClosedCaptionFile(
            Future.value(WebVTTCaptionFile(text)),
          );
        } on Object {
          // The video plays without subtitles when they cannot be read.
        }
      }
      if (_speed != 1) await player.setPlaybackSpeed(_speed);
      if (!mounted) return;
      player.addListener(_onVideoChanged);
      await player.play();
    } catch (_) {
      if (mounted) setState(() => _failed = true);
    } finally {
      if (mounted) {
        setState(() => _loading = false);
        _onVideoChanged();
      }
    }
  }

  void _onVideoChanged() {
    final value = _controller?.value;
    if (!mounted || _loading || _failed || value == null) return;
    if (value.hasError) {
      setState(() => _failed = true);
    } else if (value.isCompleted) {
      unawaited(_open(_index + 1));
    }
  }

  Future<void> _fullscreen(VideoPlayerController player) async {
    await Navigator.of(context).push<void>(
      PageRouteBuilder(
        opaque: true,
        pageBuilder: (_, _, _) => FullscreenVideo(
          controller: player,
          onPrevious: _index == 0 ? null : () => _open(_index - 1),
          onNext: _index + 1 >= widget.queue.length
              ? null
              : () => _open(_index + 1),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final numbers = decimalFormat(Localizations.localeOf(context).languageCode);
    final controller = _controller;
    final episode = widget.queue[_index];

    Widget frame(Widget child) => AspectRatio(
      aspectRatio: 16 / 9,
      child: ColoredBox(color: Colors.black, child: child),
    );

    final Widget player;
    if (_loading) {
      player = frame(const Center(child: MadarLoader(color: Colors.white)));
    } else if (_failed || controller == null) {
      player = frame(
        Center(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const Icon(Icons.error_outline, color: Colors.white70, size: 36),
              const SizedBox(height: AppSpacing.sm),
              Text(
                l10n.learningPlaybackFailed,
                style: const TextStyle(color: Colors.white),
              ),
              TextButton(
                onPressed: () => _open(_index),
                child: Text(context.word(AppWord.retry, l10n.learningRetry)),
              ),
            ],
          ),
        ),
      );
    } else {
      player = VideoSurface(
        controller: controller,
        onFullscreen: () => _fullscreen(controller),
        onPrevious: _index == 0 ? null : () => _open(_index - 1),
        onNext: _index + 1 >= widget.queue.length
            ? null
            : () => _open(_index + 1),
      );
    }

    return Scaffold(
      appBar: AppBar(title: Text(widget.title)),
      body: SafeArea(
        child: ListView(
          children: [
            // The video takes the full width at its own shape: no bars.
            Center(
              child: ConstrainedBox(
                constraints: BoxConstraints(
                  maxWidth: AppBreakpoints.maxContentWidth,
                  maxHeight: MediaQuery.sizeOf(context).height * 0.6,
                ),
                child: player,
              ),
            ),
            ResponsiveContent(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  const SizedBox(height: AppSpacing.md),
                  Text(
                    l10n.learningEpisodeNumber(numbers.format(episode.number)),
                    style: theme.textTheme.titleLarge,
                  ),
                  Text(
                    widget.title,
                    style: theme.textTheme.bodyMedium?.copyWith(
                      color: scheme.onSurfaceVariant,
                    ),
                  ),
                  const SizedBox(height: AppSpacing.md),
                  for (final (position, item) in widget.queue.indexed)
                    Card(
                      margin: const EdgeInsets.only(bottom: AppSpacing.sm),
                      color: position == _index
                          ? scheme.primaryContainer
                          : null,
                      child: ListTile(
                        leading: CircleAvatar(
                          backgroundColor: position == _index
                              ? scheme.primary
                              : scheme.secondaryContainer,
                          foregroundColor: position == _index
                              ? scheme.onPrimary
                              : scheme.onSecondaryContainer,
                          child: position == _index
                              ? const Icon(Icons.graphic_eq)
                              : Text(numbers.format(item.number)),
                        ),
                        title: Text(
                          l10n.learningEpisodeNumber(
                            numbers.format(item.number),
                          ),
                        ),
                        subtitle: position == _index
                            ? Text(l10n.learningNowPlaying)
                            : null,
                        trailing: position == _index
                            ? null
                            : const Icon(Icons.play_circle_outline),
                        onTap: _loading || position == _index
                            ? null
                            : () => _open(position),
                      ),
                    ),
                  const SizedBox(height: AppSpacing.lg),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}

String _clock(Duration value) {
  final seconds = value.inSeconds;
  String two(int n) => n.toString().padLeft(2, '0');
  return seconds >= 3600
      ? '${seconds ~/ 3600}:${two(seconds ~/ 60 % 60)}:${two(seconds % 60)}'
      : '${seconds ~/ 60}:${two(seconds % 60)}';
}

/// The video with controls that appear on tap and fade while it plays.
class VideoSurface extends StatefulWidget {
  const VideoSurface({
    required this.controller,
    this.onFullscreen,
    this.onPrevious,
    this.onNext,
    this.fullscreen = false,
    super.key,
  });

  final VideoPlayerController controller;
  final VoidCallback? onFullscreen;
  final VoidCallback? onPrevious;
  final VoidCallback? onNext;
  final bool fullscreen;

  @override
  State<VideoSurface> createState() => _VideoSurfaceState();
}

class _VideoSurfaceState extends State<VideoSurface> {
  bool _visible = true;
  Timer? _hide;
  double? _dragging;

  @override
  void initState() {
    super.initState();
    _scheduleHide();
  }

  @override
  void dispose() {
    _hide?.cancel();
    super.dispose();
  }

  void _scheduleHide() {
    _hide?.cancel();
    _hide = Timer(const Duration(seconds: 3), () {
      if (mounted && widget.controller.value.isPlaying && _dragging == null) {
        setState(() => _visible = false);
      }
    });
  }

  void _show() {
    setState(() => _visible = true);
    _scheduleHide();
  }

  Future<void> _toggle() async {
    final player = widget.controller;
    if (player.value.isPlaying) {
      await player.pause();
    } else {
      if (player.value.isCompleted) await player.seekTo(Duration.zero);
      await player.play();
    }
    _show();
  }

  Future<void> _seekBy(Duration offset) async {
    final value = widget.controller.value;
    var target = value.position + offset;
    if (target < Duration.zero) target = Duration.zero;
    if (target > value.duration) target = value.duration;
    await widget.controller.seekTo(target);
    _show();
  }

  Future<void> _setSpeed(double speed) async {
    try {
      await widget.controller.setPlaybackSpeed(speed);
    } finally {
      if (mounted) _show();
    }
  }

  Widget _seekBar(double current, double total, Color color) => SliderTheme(
    data: SliderTheme.of(context).copyWith(
      trackHeight: 3,
      activeTrackColor: color,
      inactiveTrackColor: Colors.white30,
      thumbColor: color,
      overlayColor: color.withValues(alpha: 0.2),
      thumbShape: const RoundSliderThumbShape(enabledThumbRadius: 7),
    ),
    child: Slider(
      key: const ValueKey('video-seek'),
      value: current.clamp(0.0, 1.0),
      onChangeStart: (v) => setState(() => _dragging = v),
      onChanged: (v) => setState(() => _dragging = v),
      onChangeEnd: (v) async {
        final target = Duration(milliseconds: (v * total).round());
        await widget.controller.seekTo(target);
        if (mounted) setState(() => _dragging = null);
        _scheduleHide();
      },
    ),
  );

  /// The full-screen board: close and more on top, the jumps around play in
  /// the middle, and the progress at the bottom.
  Widget _boardControls(VideoPlayerValue value, double current, double total) {
    final l10n = context.l10n;
    final language = Localizations.localeOf(context).languageCode;
    final number = decimalFormat(language).format;
    final duration = value.duration;
    final position = value.position > duration ? duration : value.position;
    const times = TextStyle(color: Colors.white, fontSize: 12);
    final more = [
      for (final speed in playbackSpeeds)
        CheckedPopupMenuItem<VoidCallback>(
          value: () => _setSpeed(speed),
          checked: speed == value.playbackSpeed,
          child: Text('${l10n.playerSpeed} ${number(speed)}×'),
        ),
      if (widget.onPrevious case final previous?)
        PopupMenuItem(
          value: previous,
          child: Text(l10n.learningPreviousEpisode),
        ),
      if (widget.onNext case final next?)
        PopupMenuItem(value: next, child: Text(l10n.learningNextEpisode)),
    ];
    return SafeArea(
      child: Padding(
        padding: const EdgeInsets.all(AppSpacing.sm),
        child: Column(
          children: [
            Row(
              children: [
                PopupMenuButton<VoidCallback>(
                  key: const ValueKey('video-more'),
                  tooltip: l10n.playerSpeed,
                  iconColor: Colors.white,
                  icon: const Icon(Icons.more_vert),
                  onOpened: () => _hide?.cancel(),
                  onCanceled: _scheduleHide,
                  onSelected: (action) => action(),
                  itemBuilder: (_) => more,
                ),
                const Spacer(),
                IconButton(
                  key: const Key('video-close'),
                  tooltip: l10n.learningExitFullscreen,
                  color: Colors.white,
                  onPressed: () => Navigator.of(context).pop(),
                  icon: const Icon(Icons.close),
                ),
              ],
            ),
            const Spacer(),
            Row(
              mainAxisAlignment: MainAxisAlignment.center,
              children: [
                _RoundButton(
                  icon: Icons.replay_10_rounded,
                  tooltip: l10n.playerBack,
                  onPressed: () => _seekBy(const Duration(seconds: -10)),
                ),
                const SizedBox(width: AppSpacing.xl),
                _RoundButton(
                  key: const Key('video-play-pause'),
                  icon: value.isPlaying
                      ? Icons.pause_rounded
                      : Icons.play_arrow_rounded,
                  tooltip: value.isPlaying
                      ? l10n.readerPause
                      : l10n.readerResume,
                  large: true,
                  onPressed: _toggle,
                ),
                const SizedBox(width: AppSpacing.xl),
                _RoundButton(
                  icon: Icons.forward_10_rounded,
                  tooltip: l10n.playerForward,
                  onPressed: () => _seekBy(const Duration(seconds: 10)),
                ),
              ],
            ),
            const Spacer(),
            _seekBar(current, total, Colors.white),
            Padding(
              padding: const EdgeInsets.symmetric(horizontal: AppSpacing.lg),
              child: Row(
                mainAxisAlignment: MainAxisAlignment.spaceBetween,
                children: [
                  Text(clockText(position, number), style: times),
                  Text(clockText(duration, number), style: times),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final scheme = Theme.of(context).colorScheme;
    final controller = widget.controller;
    final ratio = controller.value.aspectRatio;
    final shape = ratio > 0 ? ratio : 16 / 9;
    final video = widget.fullscreen
        ? Center(
            child: AspectRatio(
              aspectRatio: shape,
              child: VideoPlayer(controller),
            ),
          )
        : VideoPlayer(controller);
    return _VideoFrame(
      fullscreen: widget.fullscreen,
      ratio: shape,
      child: ColoredBox(
        color: Colors.black,
        child: Stack(
          fit: StackFit.expand,
          children: [
            GestureDetector(
              behavior: HitTestBehavior.opaque,
              onTap: () =>
                  _visible ? setState(() => _visible = false) : _show(),
              onDoubleTap: _toggle,
              child: video,
            ),
            IgnorePointer(
              child: ValueListenableBuilder<VideoPlayerValue>(
                valueListenable: controller,
                builder: (context, value, _) =>
                    ClosedCaption(text: value.caption.text),
              ),
            ),
            IgnorePointer(
              ignoring: !_visible,
              child: AnimatedOpacity(
                opacity: _visible ? 1 : 0,
                duration: const Duration(milliseconds: 200),
                child: DecoratedBox(
                  decoration: const BoxDecoration(
                    gradient: LinearGradient(
                      begin: Alignment.topCenter,
                      end: Alignment.bottomCenter,
                      colors: [
                        Color(0x66000000),
                        Color(0x00000000),
                        Color(0x99000000),
                      ],
                      stops: [0, 0.45, 1],
                    ),
                  ),
                  // Media controls keep their left-to-right order in every
                  // language, like any player's buttons.
                  child: Directionality(
                    textDirection: TextDirection.ltr,
                    child: ValueListenableBuilder(
                      valueListenable: controller,
                      builder: (context, value, _) {
                        final duration = value.duration;
                        final position = value.position > duration
                            ? duration
                            : value.position;
                        final total = duration.inMilliseconds.toDouble();
                        final current =
                            _dragging ??
                            (total <= 0
                                ? 0.0
                                : position.inMilliseconds / total);
                        if (widget.fullscreen) {
                          return _boardControls(value, current, total);
                        }
                        return Column(
                          children: [
                            const Spacer(),
                            Row(
                              mainAxisAlignment: MainAxisAlignment.center,
                              children: [
                                _RoundButton(
                                  icon: Icons.skip_previous_rounded,
                                  tooltip: l10n.learningPreviousEpisode,
                                  onPressed: widget.onPrevious,
                                ),
                                _RoundButton(
                                  icon: Icons.replay_10_rounded,
                                  tooltip: l10n.playerBack,
                                  onPressed: () =>
                                      _seekBy(const Duration(seconds: -10)),
                                ),
                                _RoundButton(
                                  key: const Key('video-play-pause'),
                                  icon: value.isPlaying
                                      ? Icons.pause_rounded
                                      : Icons.play_arrow_rounded,
                                  tooltip: value.isPlaying
                                      ? l10n.readerPause
                                      : l10n.readerResume,
                                  large: true,
                                  onPressed: _toggle,
                                ),
                                _RoundButton(
                                  icon: Icons.forward_10_rounded,
                                  tooltip: l10n.playerForward,
                                  onPressed: () =>
                                      _seekBy(const Duration(seconds: 10)),
                                ),
                                _RoundButton(
                                  icon: Icons.skip_next_rounded,
                                  tooltip: l10n.learningNextEpisode,
                                  onPressed: widget.onNext,
                                ),
                              ],
                            ),
                            const Spacer(),
                            Padding(
                              padding: const EdgeInsets.symmetric(
                                horizontal: AppSpacing.md,
                              ),
                              child: Row(
                                children: [
                                  Text(
                                    _clock(position),
                                    style: const TextStyle(
                                      color: Colors.white,
                                      fontSize: 12,
                                    ),
                                  ),
                                  Expanded(
                                    child: _seekBar(
                                      current,
                                      total,
                                      scheme.primary,
                                    ),
                                  ),
                                  Text(
                                    _clock(duration),
                                    style: const TextStyle(
                                      color: Colors.white,
                                      fontSize: 12,
                                    ),
                                  ),
                                  PopupMenuButton<double>(
                                    key: const ValueKey('video-speed'),
                                    tooltip: l10n.playerSpeed,
                                    initialValue: value.playbackSpeed,
                                    onOpened: () => _hide?.cancel(),
                                    onCanceled: _scheduleHide,
                                    onSelected: (speed) async {
                                      try {
                                        await controller.setPlaybackSpeed(
                                          speed,
                                        );
                                      } finally {
                                        if (mounted) _show();
                                      }
                                    },
                                    itemBuilder: (context) => [
                                      for (final speed in playbackSpeeds)
                                        PopupMenuItem(
                                          value: speed,
                                          child: Text(
                                            '${decimalFormat(Localizations.localeOf(context).languageCode).format(speed)}×',
                                          ),
                                        ),
                                    ],
                                    child: Padding(
                                      padding: const EdgeInsets.all(8),
                                      child: Text(
                                        '${decimalFormat(Localizations.localeOf(context).languageCode).format(value.playbackSpeed)}×',
                                        style: const TextStyle(
                                          color: Colors.white,
                                        ),
                                      ),
                                    ),
                                  ),
                                  IconButton(
                                    tooltip: widget.fullscreen
                                        ? l10n.learningExitFullscreen
                                        : l10n.learningFullscreen,
                                    color: Colors.white,
                                    onPressed: widget.fullscreen
                                        ? () => Navigator.of(context).pop()
                                        : widget.onFullscreen,
                                    icon: Icon(
                                      widget.fullscreen
                                          ? Icons.fullscreen_exit
                                          : Icons.fullscreen,
                                    ),
                                  ),
                                ],
                              ),
                            ),
                          ],
                        );
                      },
                    ),
                  ),
                ),
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _RoundButton extends StatelessWidget {
  const _RoundButton({
    required this.icon,
    required this.tooltip,
    required this.onPressed,
    this.large = false,
    super.key,
  });

  final IconData icon;
  final String tooltip;
  final VoidCallback? onPressed;
  final bool large;

  @override
  Widget build(BuildContext context) => Padding(
    padding: const EdgeInsets.symmetric(horizontal: AppSpacing.xs),
    child: IconButton(
      tooltip: tooltip,
      onPressed: onPressed,
      iconSize: large ? 44 : 28,
      color: Colors.white,
      disabledColor: Colors.white30,
      style: large
          ? IconButton.styleFrom(backgroundColor: const Color(0x29FFFFFF))
          : null,
      icon: Icon(icon),
    ),
  );
}

/// Landscape, edge to edge, sharing the same player.
class FullscreenVideo extends StatefulWidget {
  const FullscreenVideo({
    required this.controller,
    this.onPrevious,
    this.onNext,
    super.key,
  });

  final VideoPlayerController controller;
  final VoidCallback? onPrevious;
  final VoidCallback? onNext;

  @override
  State<FullscreenVideo> createState() => _FullscreenState();
}

class _FullscreenState extends State<FullscreenVideo> {
  @override
  void initState() {
    super.initState();
    final ratio = widget.controller.value.aspectRatio;
    if (ratio >= 1) {
      unawaited(
        SystemChrome.setPreferredOrientations([
          DeviceOrientation.landscapeLeft,
          DeviceOrientation.landscapeRight,
        ]),
      );
    }
    unawaited(
      SystemChrome.setEnabledSystemUIMode(SystemUiMode.immersiveSticky),
    );
  }

  @override
  void dispose() {
    unawaited(SystemChrome.setPreferredOrientations(const []));
    unawaited(SystemChrome.setEnabledSystemUIMode(SystemUiMode.edgeToEdge));
    super.dispose();
  }

  @override
  Widget build(BuildContext context) => Scaffold(
    backgroundColor: Colors.black,
    body: Center(
      child: VideoSurface(
        controller: widget.controller,
        fullscreen: true,
        // Changing episode replaces the player; return to the list for it.
        onPrevious: widget.onPrevious == null
            ? null
            : () {
                Navigator.of(context).pop();
                widget.onPrevious!();
              },
        onNext: widget.onNext == null
            ? null
            : () {
                Navigator.of(context).pop();
                widget.onNext!();
              },
      ),
    ),
  );
}

/// The video at its own shape, or the whole screen behind the full-screen
/// controls with the video centred in it.
class _VideoFrame extends StatelessWidget {
  const _VideoFrame({
    required this.fullscreen,
    required this.ratio,
    required this.child,
  });

  final bool fullscreen;
  final double ratio;
  final Widget child;

  @override
  Widget build(BuildContext context) => fullscreen
      ? SizedBox.expand(child: child)
      : AspectRatio(aspectRatio: ratio, child: child);
}

/// An episode's video inside its page: a dark frame with a play button,
/// then the player, from [start]. [onProgress] hears where it got.
class EpisodeInlineVideo extends StatefulWidget {
  const EpisodeInlineVideo({
    required this.media,
    required this.files,
    this.start = Duration.zero,
    this.onStart,
    this.onProgress,
    super.key,
  });

  final LessonMedia media;
  final LearningFiles files;
  final Duration start;
  final Future<void> Function()? onStart;
  final void Function(Duration position, Duration duration)? onProgress;

  @override
  State<EpisodeInlineVideo> createState() => _EpisodeInlineVideoState();
}

class _EpisodeInlineVideoState extends State<EpisodeInlineVideo> {
  VideoPlayerController? _controller;
  bool _loading = false;
  bool _failed = false;
  Duration _reported = Duration.zero;

  @override
  void dispose() {
    final player = _controller;
    player?.removeListener(_onVideoChanged);
    unawaited(player?.dispose());
    super.dispose();
  }

  Future<void> _start() async {
    if (_loading) return;
    final previous = _controller;
    setState(() {
      _loading = true;
      _failed = false;
      _controller = null;
    });
    try {
      previous?.removeListener(_onVideoChanged);
      await previous?.dispose();
      await widget.onStart?.call();
      final uri = await widget.files.playable(widget.media);
      if (!mounted) return;
      final options = VideoPlayerOptions(allowBackgroundPlayback: true);
      final player = uri.scheme == 'file'
          ? VideoPlayerController.file(
              File.fromUri(uri),
              videoPlayerOptions: options,
            )
          : VideoPlayerController.networkUrl(uri, videoPlayerOptions: options);
      _controller = player;
      await player.initialize().timeout(const Duration(seconds: 25));
      final start = widget.start;
      if (start > Duration.zero && start < player.value.duration) {
        await player.seekTo(start);
      }
      if (!mounted) return;
      player.addListener(_onVideoChanged);
      await player.play();
    } on Object {
      if (mounted) setState(() => _failed = true);
    } finally {
      if (mounted) setState(() => _loading = false);
    }
  }

  void _onVideoChanged() {
    final value = _controller?.value;
    if (!mounted || value == null) return;
    if (value.hasError && !_failed) {
      setState(() => _failed = true);
      return;
    }
    final position = value.isCompleted ? value.duration : value.position;
    final moved = (position - _reported).abs() >= const Duration(seconds: 5);
    if (moved || value.isCompleted) {
      _reported = position;
      widget.onProgress?.call(position, value.duration);
    }
  }

  Future<void> _fullscreen(VideoPlayerController player) =>
      Navigator.of(context, rootNavigator: true).push<void>(
        PageRouteBuilder(
          opaque: true,
          pageBuilder: (_, _, _) => FullscreenVideo(controller: player),
        ),
      );

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final arabic = Localizations.localeOf(context).languageCode == 'ar';
    final controller = _controller;
    Widget frame(Widget child) => AspectRatio(
      aspectRatio: 16 / 9,
      child: ColoredBox(color: Colors.black, child: child),
    );
    if (_failed) {
      return frame(
        Center(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              const Icon(Icons.error_outline, color: Colors.white70, size: 36),
              const SizedBox(height: AppSpacing.sm),
              Text(
                l10n.learningPlaybackFailed,
                style: const TextStyle(color: Colors.white),
              ),
              TextButton(
                onPressed: _start,
                child: Text(context.word(AppWord.retry, l10n.learningRetry)),
              ),
            ],
          ),
        ),
      );
    }
    if (_loading || controller != null && !controller.value.isInitialized) {
      return frame(const Center(child: MadarLoader(color: Colors.white)));
    }
    if (controller != null) {
      return VideoSurface(
        controller: controller,
        onFullscreen: () => _fullscreen(controller),
      );
    }
    return frame(
      Center(
        child: _RoundButton(
          key: const Key('episode-video-play'),
          icon: Icons.play_arrow_rounded,
          tooltip: arabic ? 'تشغيل الفيديو' : 'Play the video',
          large: true,
          onPressed: _start,
        ),
      ),
    );
  }
}
