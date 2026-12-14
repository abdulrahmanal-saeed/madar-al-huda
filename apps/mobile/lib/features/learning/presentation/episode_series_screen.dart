import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/audio/audio_playback.dart';
import '../../../core/audio/audio_progress.dart';
import '../../../core/content/collection_downloads.dart';
import '../../../core/content/managed_library.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/platform/web_app.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../related/data/related_refs.dart';
import '../../related/presentation/related_content_section.dart';
import '../data/episode_texts.dart';
import '../data/learning_catalog.dart';
import '../data/learning_files.dart';
import 'episode_reader_screen.dart';
import 'episode_screen.dart';
import 'learning_playback.dart';

/// A series on its board: «تابع الاستماع» on top, the seasons as pills, and
/// one row per episode with its play button and menu. Stories, the Seerah
/// and every dashboard series with seasons open here.
class EpisodeSeriesScreen extends ConsumerStatefulWidget {
  const EpisodeSeriesScreen({
    required this.series,
    this.seasons = const [],
    this.title,
    this.highlightedEpisode,
    super.key,
  });

  /// The season shown first.
  final LearningSeries series;

  /// Every season of the series, [series] among them; empty for one.
  final List<LearningSeries> seasons;

  /// The series' own name, shown above its seasons.
  final String? title;
  final int? highlightedEpisode;

  @override
  ConsumerState<EpisodeSeriesScreen> createState() =>
      _EpisodeSeriesScreenState();
}

class _EpisodeSeriesScreenState extends ConsumerState<EpisodeSeriesScreen> {
  late int _season = _startingSeason();
  final _saving = <String>{};

  List<LearningSeries> get _all =>
      widget.seasons.isEmpty ? [widget.series] : widget.seasons;

  LearningSeries get _current => _all[_season];

  int _startingSeason() {
    final index = _all.indexWhere((item) => item.id == widget.series.id);
    return index < 0 ? 0 : index;
  }

  Future<void> _downloadSeason() => downloadSeason(context, ref, _current);

  Future<void> _open(LearningSeries series, LessonEpisode episode) =>
      openEpisode(context, series, episode);

  Future<void> _play(
    LearningSeries series,
    LessonEpisode episode, [
    Duration start = Duration.zero,
  ]) => playEpisode(context, ref, series, episode, start);

  Future<void> _save(LessonMedia media, {required bool saved}) async {
    final l10n = context.l10n;
    final files = ref.read(learningFilesProvider);
    setState(() => _saving.add(media.fileName));
    try {
      if (saved) {
        final track = ref.read(audioPlaybackProvider).track;
        final prefix = 'learning:${_current.id}:';
        if (track?.id.startsWith(prefix) == true) {
          await ref.read(audioPlaybackProvider.notifier).stop();
        }
        await files.remove(media);
      } else {
        await files.download(media);
      }
      if (mounted) ref.invalidate(lessonSavedProvider(media));
    } on Object {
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

  Future<void> _read(LearningSeries series, LessonEpisode episode) {
    final textIndex =
        ref.read(episodeTextIndexProvider).asData?.value ?? const {};
    final readable = [
      for (final item in series.episodes)
        if (hasEpisodeText(textIndex, series, item)) item,
    ];
    return Navigator.of(context).push<void>(
      MaterialPageRoute(
        builder: (_) => EpisodeReaderScreen(
          series: series,
          episodes: readable,
          initial: episode.number,
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final language = Localizations.localeOf(context).languageCode;
    final arabic = language == 'ar';
    final numbers = decimalFormat(language);
    final current = _current;
    final files = ref.watch(learningFilesProvider);
    final busy = ref.watch(collectionDownloadsProvider)?.running == true;
    var downloadable = false;
    for (final episode in current.episodes) {
      for (final media in episode.media.values) {
        if (files.source(media) != null) downloadable = phoneOnlyFeatures;
      }
    }
    final count = l10n.learningEpisodeCount(
      numbers.format(current.episodes.length),
      current.episodes.length,
    );
    return Scaffold(
      appBar: AppBar(
        title: Text(widget.title ?? current.title(language)),
        actions: [
          if (seriesRelatedKey(
                ref.watch(managedLibraryProvider).asData?.value,
                current.id,
              )
              case final related?)
            RelatedButton(type: related.type, id: related.id),
          if (downloadable)
            IconButton(
              key: const Key('season-download-all'),
              tooltip: arabic ? 'تنزيل الموسم' : 'Download the season',
              onPressed: busy ? null : _downloadSeason,
              icon: const Icon(Icons.download_outlined),
            ),
        ],
      ),
      body: ListView(
        children: [
          ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                const SizedBox(height: AppSpacing.sm),
                SeriesResumeHero(seasons: _all, onPlay: _play, onOpen: _open),
                const CollectionDownloadStatus(),
                if (_all.length > 1) ...[
                  const SizedBox(height: AppSpacing.lg),
                  _seasonPills(language),
                ],
                if (current.description case final description?) ...[
                  const SizedBox(height: AppSpacing.md),
                  Text(
                    localizedIn(description, language),
                    style: theme.textTheme.bodyMedium?.copyWith(
                      color: theme.colorScheme.onSurfaceVariant,
                      height: 1.6,
                    ),
                  ),
                ],
                const SizedBox(height: AppSpacing.md),
                if (current.episodes.isEmpty)
                  _empty()
                else ...[
                  Text(
                    count,
                    style: theme.textTheme.labelLarge?.copyWith(
                      color: theme.colorScheme.onSurfaceVariant,
                    ),
                  ),
                  const SizedBox(height: AppSpacing.sm),
                  _episodeList(current),
                ],
                const SizedBox(height: AppSpacing.xl),
              ],
            ),
          ),
        ],
      ),
    );
  }

  Widget _empty() {
    final theme = Theme.of(context);
    return MadarCard(
      padding: const EdgeInsets.all(AppSpacing.xl),
      child: Column(
        children: [
          Icon(Icons.schedule, size: 40, color: theme.colorScheme.primary),
          const SizedBox(height: AppSpacing.sm),
          Text(context.l10n.learningNoEpisodes, textAlign: TextAlign.center),
        ],
      ),
    );
  }

  Widget _seasonPills(String language) {
    final pills = [
      for (final (index, season) in _all.indexed)
        Padding(
          padding: const EdgeInsetsDirectional.only(end: AppSpacing.sm),
          child: ChoiceChip(
            key: ValueKey('season-$index'),
            label: Text(season.title(language)),
            selected: index == _season,
            showCheckmark: false,
            onSelected: (_) => setState(() => _season = index),
          ),
        ),
    ];
    return SingleChildScrollView(
      scrollDirection: Axis.horizontal,
      child: Row(children: pills),
    );
  }

  Widget _episodeList(LearningSeries series) {
    final rows = <Widget>[];
    for (final episode in series.episodes) {
      if (rows.isNotEmpty) rows.add(const Divider(height: 1, indent: 68));
      rows.add(_episodeRow(series, episode));
    }
    return MadarCard(
      padding: EdgeInsets.zero,
      child: Column(children: rows),
    );
  }

  Widget _episodeRow(LearningSeries series, LessonEpisode episode) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final arabic = Localizations.localeOf(context).languageCode == 'ar';
    final files = ref.watch(learningFilesProvider);
    final playback = ref.watch(audioPlaybackProvider);
    final id = series.trackId(episode);
    final progress = ref.watch(audioProgressProvider)[id];
    final textIndex =
        ref.watch(episodeTextIndexProvider).asData?.value ?? const {};
    final readable = hasEpisodeText(textIndex, series, episode);
    final playing = playback.track?.id == id;
    final highlighted = playing || episode.number == widget.highlightedEpisode;
    final tint = MadarCategory.library.colors(theme.brightness);
    final media = [
      for (final format in LessonFormat.values) ?episode.media[format],
    ];
    final saved = {
      for (final item in media)
        item: ref.watch(lessonSavedProvider(item)).asData?.value == true,
    };
    final ready = media.any(
      (item) => files.source(item) != null || saved[item] == true,
    );
    final saving = media.any((item) => _saving.contains(item.fileName));
    final details = [
      if (progress != null) minutesText(context, progress.duration),
      episodeFormats(context, episode),
    ].join(' · ');
    final heard = progress?.finished == true;
    final offline = saved.values.any((value) => value);
    final menu = [
      for (final item in media)
        if (saved[item] == true)
          _menuItem(
            () => _save(item, saved: true),
            Icons.delete_outline,
            '${l10n.learningRemoveDownload} · ${_formatName(item.format)}',
          )
        else if (phoneOnlyFeatures && files.source(item) != null)
          _menuItem(
            () => _save(item, saved: false),
            Icons.download_outlined,
            '${l10n.learningDownload} · ${_formatName(item.format)}',
          ),
      if (episode.media.containsKey(LessonFormat.video))
        _menuItem(
          () => openEpisode(context, series, episode, view: EpisodeView.watch),
          Icons.videocam_outlined,
          arabic ? 'شاهد الحلقة' : 'Watch',
        ),
      if (readable)
        _menuItem(
          () => _read(series, episode),
          Icons.menu_book_outlined,
          arabic ? 'اقرأ الحلقة' : 'Read',
        ),
      _menuItem(
        () => shareEpisode(context, series, episode),
        Icons.share_outlined,
        arabic ? 'مشاركة' : 'Share',
      ),
    ];
    return Material(
      color: highlighted ? tint.background : Colors.transparent,
      child: InkWell(
        key: ValueKey(episode.number),
        onTap: () => _open(series, episode),
        child: Padding(
          padding: const EdgeInsetsDirectional.fromSTEB(
            AppSpacing.md,
            AppSpacing.sm,
            0,
            AppSpacing.sm,
          ),
          child: Row(
            children: [
              IconButton(
                key: ValueKey('play-${episode.number}'),
                tooltip: arabic ? 'تشغيل' : 'Play',
                onPressed: ready ? () => _play(series, episode) : null,
                style: IconButton.styleFrom(
                  backgroundColor: tint.background,
                  foregroundColor: tint.foreground,
                  shape: RoundedRectangleBorder(
                    borderRadius: BorderRadius.circular(12),
                  ),
                ),
                icon: Icon(
                  playing ? Icons.graphic_eq : Icons.play_arrow_rounded,
                ),
              ),
              const SizedBox(width: AppSpacing.md),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      episodeTitle(context, episode),
                      style: theme.textTheme.titleSmall?.copyWith(
                        fontWeight: FontWeight.w600,
                      ),
                    ),
                    const SizedBox(height: 2),
                    Row(
                      children: [
                        Flexible(
                          child: Text(
                            playing ? l10n.learningNowPlaying : details,
                            style: theme.textTheme.bodySmall?.copyWith(
                              color: scheme.onSurfaceVariant,
                            ),
                          ),
                        ),
                        if (heard) ...[
                          const SizedBox(width: AppSpacing.xs),
                          Icon(
                            Icons.check_circle,
                            size: 14,
                            color: scheme.primary,
                            semanticLabel: arabic ? 'مسموع' : 'Heard',
                          ),
                        ],
                        if (offline) ...[
                          const SizedBox(width: AppSpacing.xs),
                          Icon(
                            Icons.offline_pin,
                            size: 14,
                            color: scheme.primary,
                            semanticLabel: l10n.learningDownloaded,
                          ),
                        ],
                      ],
                    ),
                  ],
                ),
              ),
              if (saving)
                const Padding(
                  padding: EdgeInsets.all(AppSpacing.md),
                  child: SizedBox.square(dimension: 20, child: MadarLoader()),
                )
              else
                PopupMenuButton<VoidCallback>(
                  key: ValueKey('episode-menu-${episode.number}'),
                  tooltip: l10n.learningEpisodeOptions,
                  icon: const Icon(Icons.more_vert),
                  onSelected: (action) => action(),
                  itemBuilder: (_) => menu,
                ),
            ],
          ),
        ),
      ),
    );
  }

  String _formatName(LessonFormat format) => format == LessonFormat.audio
      ? context.l10n.learningFormatAudio
      : context.l10n.learningFormatVideo;

  PopupMenuItem<VoidCallback> _menuItem(
    VoidCallback action,
    IconData icon,
    String label,
  ) => PopupMenuItem(
    value: action,
    child: ListTile(
      contentPadding: EdgeInsets.zero,
      leading: Icon(icon),
      title: Text(label),
    ),
  );
}

/// Opens [episode] on its own page, on [view] when it has one.
Future<void> openEpisode(
  BuildContext context,
  LearningSeries series,
  LessonEpisode episode, {
  EpisodeView? view,
}) => Navigator.of(context).push<void>(
  MaterialPageRoute(
    builder: (_) =>
        EpisodeScreen(series: series, number: episode.number, view: view),
  ),
);

/// Plays [episode] from [start], or opens it to watch when it has no audio.
Future<void> playEpisode(
  BuildContext context,
  WidgetRef ref,
  LearningSeries series,
  LessonEpisode episode, [
  Duration start = Duration.zero,
]) async {
  final l10n = context.l10n;
  final messenger = ScaffoldMessenger.of(context);
  void show(String message) =>
      messenger.showSnackBar(SnackBar(content: Text(message)));
  if (!episode.media.containsKey(LessonFormat.audio)) {
    await openEpisode(context, series, episode, view: EpisodeView.watch);
    return;
  }
  try {
    final started = await playLearningAudio(
      ref,
      context,
      series,
      episode.number,
      start: start,
    );
    if (!started) show(l10n.learningMediaUnavailable);
  } on Object {
    show(l10n.learningPlaybackFailed);
  }
}

/// The episode «تابع الاستماع» points at, with its saved progress.
class _Resume {
  const _Resume(this.series, this.episode, this.progress);

  final LearningSeries series;
  final LessonEpisode episode;
  final EpisodeProgress? progress;
}

/// «تابع الاستماع»: the last episode heard in these seasons, with what is
/// left of it; or the first one, before anything was heard.
class SeriesResumeHero extends ConsumerWidget {
  const SeriesResumeHero({
    required this.seasons,
    required this.onPlay,
    required this.onOpen,
    this.onlyOnceStarted = false,
    this.margin = EdgeInsets.zero,
    super.key,
  });

  final List<LearningSeries> seasons;
  final void Function(LearningSeries, LessonEpisode, Duration) onPlay;
  final void Function(LearningSeries, LessonEpisode) onOpen;

  /// Hides the card until an episode was heard.
  final bool onlyOnceStarted;

  /// Space around the card, left out with it when it hides.
  final EdgeInsetsGeometry margin;

  _Resume? _pick(Map<String, EpisodeProgress> saved) {
    final episodes = [
      for (final series in seasons)
        for (final episode in series.episodes) (series, episode),
    ];
    if (episodes.isEmpty) return null;
    String? latest;
    var at = -1;
    for (final (series, episode) in episodes) {
      final id = series.trackId(episode);
      final entry = saved[id];
      if (entry != null && entry.at > at) {
        latest = id;
        at = entry.at;
      }
    }
    if (latest == null) {
      final (series, episode) = episodes.first;
      return _Resume(series, episode, null);
    }
    final index = episodes.indexWhere(
      (item) => item.$1.trackId(item.$2) == latest,
    );
    final progress = saved[latest]!;
    // A finished episode hands over to the one after it.
    if (progress.finished && index + 1 < episodes.length) {
      final (series, episode) = episodes[index + 1];
      return _Resume(series, episode, saved[series.trackId(episode)]);
    }
    final (series, episode) = episodes[index];
    return _Resume(series, episode, progress);
  }

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final theme = Theme.of(context);
    final language = Localizations.localeOf(context).languageCode;
    final arabic = language == 'ar';
    final numbers = decimalFormat(language);
    final pick = _pick(ref.watch(audioProgressProvider));
    if (pick == null) return const SizedBox.shrink();
    final progress = pick.progress;
    final position = progress?.position ?? Duration.zero;
    final started = position > Duration.zero;
    if (onlyOnceStarted && !started) return const SizedBox.shrink();
    final number = context.l10n.learningEpisodeNumber(
      numbers.format(pick.episode.number),
    );
    final line = [
      number,
      if (progress != null && started)
        minutesText(context, progress.remaining, left: true),
    ].join(' · ');
    final ink = madarHeroColors(context).ink;
    final label = started
        ? (arabic ? 'تابع الاستماع' : 'Continue listening')
        : (arabic ? 'ابدأ الاستماع' : 'Start listening');
    final action = started
        ? (arabic ? 'أكمل' : 'Resume')
        : (arabic ? 'ابدأ' : 'Start');
    final card = MadarHero(
      key: const Key('series-resume'),
      onTap: () => onOpen(pick.series, pick.episode),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            label,
            style: theme.textTheme.labelMedium?.copyWith(
              color: ink.withValues(alpha: .8),
            ),
          ),
          const SizedBox(height: AppSpacing.xs),
          Text(
            episodeTitle(context, pick.episode),
            style: theme.textTheme.titleLarge?.copyWith(
              color: ink,
              fontWeight: FontWeight.w700,
            ),
          ),
          if (seasons.length > 1)
            Text(
              pick.series.title(language),
              style: theme.textTheme.bodySmall?.copyWith(
                color: ink.withValues(alpha: .75),
              ),
            ),
          const SizedBox(height: AppSpacing.md),
          MadarBar(
            value: progress?.fraction ?? 0,
            color: ink,
            background: ink.withValues(alpha: .2),
          ),
          const SizedBox(height: AppSpacing.md),
          Row(
            children: [
              Expanded(
                child: Text(
                  line,
                  style: theme.textTheme.bodySmall?.copyWith(
                    color: ink.withValues(alpha: .85),
                  ),
                ),
              ),
              FilledButton.icon(
                key: const Key('series-resume-play'),
                style: FilledButton.styleFrom(
                  backgroundColor: ink,
                  foregroundColor: theme.colorScheme.primary,
                  visualDensity: VisualDensity.compact,
                ),
                onPressed: () => onPlay(pick.series, pick.episode, position),
                icon: const Icon(Icons.play_arrow_rounded, size: 20),
                label: Text(action),
              ),
            ],
          ),
        ],
      ),
    );
    return Padding(padding: margin, child: card);
  }
}

/// The season's download sheet: audio, video, or both.
Future<void> downloadSeason(
  BuildContext context,
  WidgetRef ref,
  LearningSeries series,
) async {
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
