import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:just_audio/just_audio.dart';
import 'package:material_ui/material_ui.dart';

import '../localization/l10n_extension.dart';
import '../theme/app_look.dart';
import '../theme/app_tokens.dart';
import '../widgets/madar_loader.dart';
import '../widgets/madar_surfaces.dart';
import 'audio_full_player.dart';
import 'audio_playback.dart';

class AudioMiniPlayer extends ConsumerWidget {
  const AudioMiniPlayer({super.key});

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final playback = ref.watch(audioPlaybackProvider);
    final track = playback.track;
    if (track == null) return const SizedBox.shrink();

    final controller = ref.read(audioPlaybackProvider.notifier);
    final player = ref.watch(audioPlayerProvider);
    final l10n = context.l10n;
    final colors = Theme.of(context).colorScheme;
    final live = track.isLive == true;
    final busy = playback.pending != null;

    Future<void> transport(Future<void> Function() action) async {
      try {
        await action();
      } catch (_) {
        if (context.mounted) {
          ScaffoldMessenger.of(context).showSnackBar(
            SnackBar(
              content: Text(
                live ? l10n.radioStreamFailed : l10n.readerAudioUnavailable,
              ),
            ),
          );
        }
      }
    }

    return StreamBuilder<PlayerState>(
      stream: player.playerStateStream,
      initialData: player.playerState,
      builder: (context, snapshot) {
        final state = snapshot.data;
        final playing =
            state?.playing == true &&
            state?.processingState != ProcessingState.completed;
        final theme = Theme.of(context);
        // The same floating card as the Quran reader's player, so every
        // playback in the app (a recitation, a lesson, the radio) looks
        // alike.
        return Padding(
          padding: const EdgeInsets.fromLTRB(
            AppSpacing.md,
            AppSpacing.xs,
            AppSpacing.md,
            AppSpacing.xs,
          ),
          child: Material(
            color: colors.surfaceContainerLowest,
            elevation: 3,
            shadowColor: colors.shadow.withValues(alpha: .25),
            shape: RoundedRectangleBorder(
              borderRadius: context.corners(28),
              side: BorderSide(
                color: colors.outlineVariant.withValues(alpha: .3),
              ),
            ),
            clipBehavior: Clip.antiAlias,
            child: Padding(
              padding: const EdgeInsets.all(AppSpacing.sm),
              child: Column(
                mainAxisSize: MainAxisSize.min,
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  Row(
                    children: [
                      Expanded(
                        child: InkWell(
                          key: const ValueKey('mini-player'),
                          borderRadius: context.corners(AppRadii.lg),
                          onTap: () => showFullPlayer(context),
                          child: Padding(
                            padding: const EdgeInsets.all(AppSpacing.xs),
                            child: Row(
                              children: [
                                CircleAvatar(
                                  radius: 20,
                                  backgroundColor: colors.primaryContainer,
                                  foregroundColor: colors.onPrimaryContainer,
                                  child: Icon(
                                    live
                                        ? Icons.radio
                                        : Icons.headphones_outlined,
                                  ),
                                ),
                                const SizedBox(width: AppSpacing.sm),
                                Expanded(
                                  child: Column(
                                    crossAxisAlignment:
                                        CrossAxisAlignment.start,
                                    mainAxisSize: MainAxisSize.min,
                                    children: [
                                      Text(
                                        track.title,
                                        maxLines: 1,
                                        overflow: TextOverflow.ellipsis,
                                        style: theme.textTheme.titleSmall,
                                      ),
                                      if ((track.artist ?? '').isNotEmpty)
                                        Text(
                                          track.artist!,
                                          maxLines: 1,
                                          overflow: TextOverflow.ellipsis,
                                          style: theme.textTheme.bodySmall
                                              ?.copyWith(
                                                color: colors.onSurfaceVariant,
                                              ),
                                        ),
                                    ],
                                  ),
                                ),
                              ],
                            ),
                          ),
                        ),
                      ),
                      // A live stream has nothing to pause: its big round
                      // button stops it. Anything else pauses and resumes
                      // there, with a small stop beside it.
                      if (live && playing)
                        IconButton.filled(
                          tooltip: l10n.radioStop,
                          iconSize: 30,
                          color: colors.onPrimary,
                          onPressed: busy
                              ? null
                              : () => transport(controller.stop),
                          icon: const Icon(Icons.stop),
                        )
                      else ...[
                        IconButton(
                          tooltip: live ? l10n.radioStop : l10n.readerStop,
                          onPressed: busy
                              ? null
                              : () => transport(controller.stop),
                          icon: const Icon(Icons.stop),
                        ),
                        const SizedBox(width: AppSpacing.xs),
                        IconButton.filled(
                          tooltip: playing
                              ? l10n.readerPause
                              : l10n.readerResume,
                          iconSize: 30,
                          color: colors.onPrimary,
                          onPressed: busy
                              ? null
                              : () => transport(
                                  playing
                                      ? controller.pause
                                      : controller.resume,
                                ),
                          icon: busy
                              ? SizedBox.square(
                                  dimension: 22,
                                  child: MadarLoader(color: colors.onPrimary),
                                )
                              : Icon(
                                  playing
                                      ? Icons.pause_rounded
                                      : Icons.play_arrow_rounded,
                                ),
                        ),
                      ],
                    ],
                  ),
                  if (!live)
                    Padding(
                      padding: const EdgeInsets.fromLTRB(
                        AppSpacing.sm,
                        AppSpacing.xs,
                        AppSpacing.sm,
                        AppSpacing.xs,
                      ),
                      child: StreamBuilder<Duration>(
                        stream: player.positionStream,
                        initialData: player.position,
                        builder: (context, position) {
                          final total = player.duration?.inMilliseconds ?? 0;
                          return MadarBar(
                            key: const ValueKey('mini-player-progress'),
                            height: 4,
                            value: total <= 0
                                ? 0
                                : (position.data?.inMilliseconds ?? 0) / total,
                          );
                        },
                      ),
                    ),
                ],
              ),
            ),
          ),
        );
      },
    );
  }
}
