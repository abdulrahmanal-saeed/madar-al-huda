import 'package:audio_service/audio_service.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/audio/audio_playback.dart';
import '../../../core/content/collection_downloads.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/platform/web_app.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../data/episode_texts.dart';
import '../data/learning_catalog.dart';
import '../data/learning_files.dart';
import 'episode_reader_screen.dart';
import 'episode_video_screen.dart';
import 'prophet_stories_screen.dart';

/// How an episode is followed: read its text, listen, or watch.
enum EpisodeView { read, listen, watch }

/// Ordered media player shared by stories and future lesson collections.
class EpisodeSeriesScreen extends ConsumerStatefulWidget {
  const EpisodeSeriesScreen({
    required this.series,
    this.highlightedEpisode,
    super.key,
  });

  final LearningSeries series;
  final int? highlightedEpisode;

  @override
  ConsumerState<EpisodeSeriesScreen> createState() =>
      _EpisodeSeriesScreenState();
}

class _EpisodeSeriesScreenState extends ConsumerState<EpisodeSeriesScreen> {
  late LessonFormat _format = LessonFormat.values.firstWhere(
    (format) => widget.series.episodes.any(
      (episode) =>
          episode.number == widget.highlightedEpisode &&
          episode.media.containsKey(format),
    ),
    orElse: () => LessonFormat.values.firstWhere(
      (format) => widget.series.queue(format, 1).isNotEmpty,
      orElse: () => LessonFormat.audio,
    ),
  );
  final _saving = <String>{};
  bool _openingVideo = false;

  /// Reading is chosen explicitly; listening and watching follow [_format].
  bool _reading = false;

  EpisodeView get _view => _reading
      ? EpisodeView.read
      : _format == LessonFormat.video
      ? EpisodeView.watch
      : EpisodeView.listen;

  void _choose(EpisodeView view) => setState(() {
    _reading = view == EpisodeView.read;
    if (view == EpisodeView.listen) _format = LessonFormat.audio;
    if (view == EpisodeView.watch) _format = LessonFormat.video;
  });

  Future<void> _read(List<LessonEpisode> readable, int number) =>
      Navigator.of(context).push<void>(
        MaterialPageRoute(
          builder: (_) => EpisodeReaderScreen(
            series: widget.series,
            episodes: readable,
            initial: number,
            onListen: (episode) {
              Navigator.of(context).pop();
              setState(() {
                _reading = false;
                _format = LessonFormat.audio;
              });
              _play(episode.number);
            },
          ),
        ),
      );

  Future<void> _play(int number) async {
    final format = _format;
    final series = widget.series;
    final files = ref.read(learningFilesProvider);
    final queue = series.queue(format, number).where((episode) {
      final media = episode.media[format]!;
      return files.source(media) != null ||
          ref.read(lessonSavedProvider(media)).asData?.value == true;
    }).toList();
    if (queue.isEmpty || _openingVideo) return;
    final player = ref.read(audioPlaybackProvider.notifier);
    final l10n = context.l10n;
    final title = series.title(Localizations.localeOf(context).languageCode);

    try {
      if (format == LessonFormat.video) {
        setState(() => _openingVideo = true);
        await player.stop();
        if (!mounted) return;
        await Navigator.of(context, rootNavigator: true).push<void>(
          MaterialPageRoute(
            builder: (_) =>
                EpisodeVideoScreen(title: title, queue: queue, files: files),
          ),
        );
      } else {
        final tracks = [
          for (final episode in queue)
            MediaItem(
              id: series.trackId(episode),
              title: l10n.learningEpisodeNumber(
                decimalFormat(Localizations.localeOf(context).languageCode)
                    .format(episode.number),
              ),
              artist: title,
            ),
        ];
        await player.startQueue(
          tracks.first,
          () async => Future.wait([
            for (final (index, episode) in queue.indexed)
              files
                  .playable(episode.media[format]!)
                  .then(
                    (uri) => (
                      track: tracks[index],
                      source: (url: uri, start: Duration.zero),
                    ),
                  ),
          ]),
        );
      }
    } catch (_) {
      _showError(l10n.learningPlaybackFailed);
    } finally {
      if (mounted && format == LessonFormat.video) {
        setState(() => _openingVideo = false);
      }
    }
  }

  Future<void> _save(LessonMedia media, {required bool saved}) async {
    final l10n = context.l10n;
    final files = ref.read(learningFilesProvider);
    setState(() => _saving.add(media.fileName));
    try {
      if (saved) {
        final track = ref.read(audioPlaybackProvider).track;
        if (_format == LessonFormat.audio &&
            track?.id.startsWith('learning:${widget.series.id}:') == true) {
          await ref.read(audioPlaybackProvider.notifier).stop();
        }
        await files.remove(media);
      } else {
        await files.download(media);
      }
      if (mounted) ref.invalidate(lessonSavedProvider(media));
    } catch (_) {
      _showError(l10n.learningDownloadFailed);
    } finally {
      if (mounted) setState(() => _saving.remove(media.fileName));
    }
  }

  void _showError(String message) {
    if (mounted) {
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(message)));
    }
  }

  @override
  Widget build(BuildContext context) {
    final series = widget.series;
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = Localizations.localeOf(context).languageCode;
    final numbers = decimalFormat(language);
    final title = series.title(language);
    final files = ref.watch(learningFilesProvider);
    final playback = ref.watch(audioPlaybackProvider);
    final episodes = series.queue(_format, 1);
    final formats = [
      for (final format in LessonFormat.values)
        if (series.queue(format, 1).isNotEmpty) format,
    ];
    final textIndex =
        ref.watch(episodeTextIndexProvider).asData?.value ?? const {};
    final readable = [
      for (final episode in series.episodes)
        if (hasEpisodeText(textIndex, series, episode)) episode,
    ];
    final views = [
      if (readable.isNotEmpty) EpisodeView.read,
      for (final format in formats)
        format == LessonFormat.audio ? EpisodeView.listen : EpisodeView.watch,
    ];
    final reading = _reading && readable.isNotEmpty;
    final firstAvailable = episodes.where((episode) {
      final media = episode.media[_format]!;
      return files.source(media) != null ||
          ref.watch(lessonSavedProvider(media)).asData?.value == true;
    }).firstOrNull;
    return Scaffold(
      appBar: AppBar(title: Text(title)),
      body: ListView(
        children: [
          ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                const SizedBox(height: AppSpacing.sm),
                Row(
                  children: [
                    ProphetBadge(title: title, size: 72),
                    const SizedBox(width: AppSpacing.lg),
                    Expanded(
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.start,
                        children: [
                          Text(
                            title,
                            style: theme.textTheme.titleLarge?.copyWith(
                              fontWeight: FontWeight.w600,
                            ),
                          ),
                          const SizedBox(height: AppSpacing.xs),
                          Text(
                            series.episodes.isEmpty
                                ? l10n.learningSoon
                                : l10n.learningEpisodeCount(
                                    numbers.format(series.episodes.length),
                                    series.episodes.length,
                                  ),
                            style: theme.textTheme.bodyMedium?.copyWith(
                              color: theme.colorScheme.onSurfaceVariant,
                            ),
                          ),
                        ],
                      ),
                    ),
                  ],
                ),
                if (series.description case final description?) ...[
                  const SizedBox(height: AppSpacing.md),
                  Text(
                    localizedIn(description, language),
                    style: theme.textTheme.bodyMedium?.copyWith(height: 1.6),
                  ),
                ],
                const SizedBox(height: AppSpacing.lg),
                if (series.episodes.isEmpty)
                  Card(
                    child: Padding(
                      padding: const EdgeInsets.all(AppSpacing.xl),
                      child: Column(
                        children: [
                          Icon(
                            Icons.schedule,
                            size: 40,
                            color: theme.colorScheme.primary,
                          ),
                          const SizedBox(height: AppSpacing.sm),
                          Text(
                            l10n.learningNoEpisodes,
                            textAlign: TextAlign.center,
                          ),
                        ],
                      ),
                    ),
                  )
                else ...[
                  if (series.id.contains('-season-') && phoneOnlyFeatures) ...[
                    SeasonDownloadButton(series: series),
                    const CollectionDownloadStatus(),
                    const SizedBox(height: AppSpacing.md),
                  ],
                  if (views.length > 1)
                    SegmentedButton<EpisodeView>(
                      key: const Key('episode-format'),
                      showSelectedIcon: false,
                      segments: [
                        for (final view in views)
                          ButtonSegment(
                            value: view,
                            icon: Icon(switch (view) {
                              EpisodeView.read => Icons.menu_book_outlined,
                              EpisodeView.listen => Icons.headphones_outlined,
                              EpisodeView.watch => Icons.videocam_outlined,
                            }),
                            label: Text(switch (view) {
                              EpisodeView.read => l10n.learningFormatRead,
                              EpisodeView.listen => l10n.learningFormatAudio,
                              EpisodeView.watch => l10n.learningFormatVideo,
                            }),
                          ),
                      ],
                      selected: {reading ? EpisodeView.read : _view},
                      onSelectionChanged: (value) => _choose(value.single),
                    ),
                  const SizedBox(height: AppSpacing.md),
                  if (reading) ...[
                    FilledButton.icon(
                      key: const Key('episode-read-series'),
                      style: FilledButton.styleFrom(
                        minimumSize: const Size.fromHeight(52),
                      ),
                      onPressed: () => _read(readable, readable.first.number),
                      icon: const Icon(Icons.menu_book_outlined),
                      label: Text(l10n.learningReadSeries),
                    ),
                    const SizedBox(height: AppSpacing.md),
                    for (final episode in readable)
                      _readTile(episode, readable),
                  ] else if (firstAvailable == null)
                    Text(l10n.learningMediaUnavailable)
                  else
                    FilledButton.icon(
                      style: FilledButton.styleFrom(
                        minimumSize: const Size.fromHeight(52),
                      ),
                      onPressed: _openingVideo || playback.pending != null
                          ? null
                          : () => _play(firstAvailable.number),
                      icon: const Icon(Icons.play_arrow_rounded),
                      label: Text(l10n.learningPlaySeries),
                    ),
                  const SizedBox(height: AppSpacing.md),
                  if (!reading)
                    for (final episode in [
                      ...episodes.where(
                        (item) => item.number == widget.highlightedEpisode,
                      ),
                      ...episodes.where(
                        (item) => item.number != widget.highlightedEpisode,
                      ),
                    ])
                      _episodeTile(episode, playback, files),
                ],
                const SizedBox(height: AppSpacing.lg),
              ],
            ),
          ),
        ],
      ),
    );
  }

  /// One episode row on the board: a soft card, tinted when it is the one
  /// being played or the one the person came to.
  Widget _row({required bool highlighted, required Widget child}) {
    final tint = MadarCategory.library.colors(Theme.of(context).brightness);
    return Padding(
      padding: const EdgeInsets.only(bottom: AppSpacing.sm),
      child: MadarCard(
        padding: EdgeInsets.zero,
        color: highlighted ? tint.background : null,
        child: child,
      ),
    );
  }

  /// The episode's number in the library's tinted tile.
  Widget _number(Widget child) {
    final tint = MadarCategory.library.colors(Theme.of(context).brightness);
    return Container(
      width: 40,
      height: 40,
      alignment: Alignment.center,
      decoration: BoxDecoration(
        color: tint.background,
        borderRadius: BorderRadius.circular(12),
      ),
      child: IconTheme.merge(
        data: IconThemeData(color: tint.foreground),
        child: DefaultTextStyle.merge(
          style: TextStyle(
            color: tint.foreground,
            fontSize: 13,
            fontWeight: FontWeight.w700,
          ),
          child: child,
        ),
      ),
    );
  }

  Widget _readTile(LessonEpisode episode, List<LessonEpisode> readable) {
    final l10n = context.l10n;
    final scheme = Theme.of(context).colorScheme;
    final language = Localizations.localeOf(context).languageCode;
    final numbers = decimalFormat(language);
    final highlighted = episode.number == widget.highlightedEpisode;
    return _row(
      highlighted: highlighted,
      child: ListTile(
        key: ValueKey('read-${episode.number}'),
        leading: _number(Text(numbers.format(episode.number))),
        title: Text(
          episode.title == null
              ? l10n.learningEpisodeNumber(numbers.format(episode.number))
              : localizedIn(episode.title!, language),
        ),
        subtitle: Row(
          children: [
            Icon(
              Icons.menu_book_outlined,
              size: 14,
              color: scheme.onSurfaceVariant,
            ),
            const SizedBox(width: AppSpacing.xs),
            Text(l10n.learningFormatRead),
          ],
        ),
        trailing: const Icon(Icons.chevron_left),
        onTap: () => _read(readable, episode.number),
      ),
    );
  }

  Widget _episodeTile(
    LessonEpisode episode,
    Playback playback,
    LearningFiles files,
  ) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final language = Localizations.localeOf(context).languageCode;
    final numbers = decimalFormat(language);
    final media = episode.media[_format]!;
    final saved = ref.watch(lessonSavedProvider(media)).asData?.value == true;
    final saving = _saving.contains(media.fileName);
    final available = files.source(media) != null;
    final highlighted = episode.number == widget.highlightedEpisode;
    final playing =
        _format == LessonFormat.audio &&
        playback.track?.id == widget.series.trackId(episode);
    return _row(
      highlighted: playing || highlighted,
      child: ListTile(
        key: ValueKey(episode.number),
        contentPadding: const EdgeInsetsDirectional.only(
          start: AppSpacing.md,
          end: AppSpacing.xs,
        ),
        leading: _number(
          playing
              ? const Icon(Icons.graphic_eq, size: 20)
              : Text(numbers.format(episode.number)),
        ),
        title: Text(
          episode.title == null
              ? l10n.learningEpisodeNumber(numbers.format(episode.number))
              : localizedIn(episode.title!, language),
        ),
        subtitle: Row(
          children: [
            Icon(
              _format == LessonFormat.video
                  ? Icons.videocam_outlined
                  : Icons.headphones_outlined,
              size: 14,
              color: scheme.onSurfaceVariant,
            ),
            const SizedBox(width: AppSpacing.xs),
            Flexible(
              child: Text(
                playing
                    ? l10n.learningNowPlaying
                    : (_format == LessonFormat.audio
                          ? l10n.learningFormatAudio
                          : l10n.learningFormatVideo),
              ),
            ),
            if (saved) ...[
              const SizedBox(width: AppSpacing.sm),
              Icon(
                Icons.offline_pin,
                size: 16,
                color: scheme.primary,
                semanticLabel: l10n.learningDownloaded,
              ),
            ],
          ],
        ),
        onTap:
            (!available && !saved) || _openingVideo || playback.pending != null
            ? null
            : () => _play(episode.number),
        trailing: saving
            ? const Padding(
                padding: EdgeInsets.all(AppSpacing.md),
                child: SizedBox.square(dimension: 20, child: MadarLoader()),
              )
            : saved
            ? PopupMenuButton<void>(
                tooltip: l10n.learningEpisodeOptions,
                icon: const Icon(Icons.more_vert),
                itemBuilder: (_) => [
                  PopupMenuItem(
                    onTap: () => _save(media, saved: true),
                    child: ListTile(
                      contentPadding: EdgeInsets.zero,
                      leading: const Icon(Icons.delete_outline),
                      title: Text(l10n.learningRemoveDownload),
                    ),
                  ),
                ],
              )
            : available && phoneOnlyFeatures
            ? IconButton(
                tooltip: l10n.learningDownload,
                onPressed: () => _save(media, saved: false),
                icon: const Icon(Icons.download_outlined),
              )
            : null,
      ),
    );
  }
}

class SeasonDownloadButton extends ConsumerWidget {
  const SeasonDownloadButton({required this.series, super.key});

  final LearningSeries series;

  Future<void> _download(BuildContext context, WidgetRef ref) async {
    final l10n = context.l10n;
    final language = Localizations.localeOf(context).languageCode;
    final label = language == 'ar'
        ? 'تنزيل الموسم بالكامل'
        : 'Download entire season';
    final files = ref.read(learningFilesProvider);
    final manager = ref.read(collectionDownloadsProvider.notifier);
    final available = [
      for (final episode in series.episodes)
        for (final media in episode.media.values)
          if (files.source(media) != null) media,
    ];
    final hasAudio = available.any((m) => m.format == LessonFormat.audio);
    final hasVideo = available.any((m) => m.format == LessonFormat.video);
    final scope = await showModalBottomSheet<String>(
      context: context,
      showDragHandle: true,
      builder: (sheet) => SafeArea(
        child: Column(
          mainAxisSize: MainAxisSize.min,
          children: [
            ListTile(title: Text(label)),
            if (hasAudio)
              ListTile(
                leading: const Icon(Icons.headphones_outlined),
                title: Text(l10n.learningFormatAudio),
                onTap: () => Navigator.pop(sheet, 'audio'),
              ),
            if (hasVideo)
              ListTile(
                leading: const Icon(Icons.videocam_outlined),
                title: Text(l10n.learningFormatVideo),
                onTap: () => Navigator.pop(sheet, 'video'),
              ),
            if (hasAudio && hasVideo)
              ListTile(
                leading: const Icon(Icons.perm_media_outlined),
                title: Text(l10n.learningAudioAndVideo),
                onTap: () => Navigator.pop(sheet, 'both'),
              ),
          ],
        ),
      ),
    );
    if (scope == null || !context.mounted) return;
    await manager.start(series.title(language), [
      for (final media in available)
        if (scope == 'both' || scope == media.format.name)
          () => files.download(media),
    ]);
    if (context.mounted) ref.invalidate(lessonSavedProvider);
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final busy = ref.watch(collectionDownloadsProvider)?.running == true;
    final ar = Localizations.localeOf(context).languageCode == 'ar';
    return FilledButton.tonalIcon(
      key: const Key('season-download-all'),
      onPressed: busy ? null : () => _download(context, ref),
      icon: const Icon(Icons.download_for_offline_outlined),
      label: Text(ar ? 'تنزيل الموسم بالكامل' : 'Download entire season'),
    );
  }
}
