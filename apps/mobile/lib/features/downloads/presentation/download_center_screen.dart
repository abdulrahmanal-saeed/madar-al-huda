import 'dart:async';

import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/content/app_settings.dart';
import '../../../core/content/collection_downloads.dart';
import '../../../core/content/feature_preview.dart';
import '../../../core/content/managed_library.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/localization/search_text.dart';
import '../../../core/theme/app_look.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_panel.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../academy/presentation/academy_offline_card.dart';
import '../../adhkar/data/adhkar_catalog.dart';
import '../../books/presentation/saved_books.dart';
import '../../hadith/presentation/hadith_book_downloads.dart';
import '../../learning/data/learning_catalog.dart';
import '../../learning/data/learning_files.dart';
import '../../learning/data/prophet_stories.dart';
import '../../library/domain/library_sections.dart';
import '../../quran/data/chapter_reciters.dart';
import '../../quran/data/hosted_mushaf.dart';
import '../../quran/data/mushaf_source.dart';
import '../../quran/data/offline_recitations.dart';
import '../../tafsir/presentation/tafsir_manager.dart';

enum _DownloadsTab { recitations, stories, library }

/// Shows what is installed and what can be downloaded for offline use.
class DownloadCenterScreen extends ConsumerStatefulWidget {
  const DownloadCenterScreen({super.key});

  @override
  ConsumerState<DownloadCenterScreen> createState() =>
      _DownloadCenterScreenState();
}

class _DownloadCenterScreenState extends ConsumerState<DownloadCenterScreen> {
  _DownloadsTab _tab = _DownloadsTab.recitations;
  String _query = '';

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final language = Localizations.localeOf(context).languageCode;
    final number = decimalFormat(language).format;
    final busy = ref.watch(collectionDownloadsProvider)?.running == true;
    final selection = ref.watch(reciterSelectionProvider);
    final saved =
        ref.watch(offlineAudioLibraryProvider).asData?.value ??
        const <OfflineAudioKey>{};
    int savedFor(ChapterReciter reader) => saved
        .where(
          (key) => [
            for (var chapter = 1; chapter <= 114; chapter++)
              offlineAudioKey(reader, chapter),
          ].contains(key),
        )
        .length;
    final needle = normalizeSearch(_query);
    // Reciters with downloads first; the search narrows a long list.
    final readers =
        selection.active
            .where((reader) => reader.hasOfflineAudio)
            .where(
              (reader) =>
                  needle.isEmpty ||
                  normalizeSearch(reader.name('ar')).contains(needle) ||
                  normalizeSearch(reader.name('en')).contains(needle),
            )
            .toList()
          ..sort((a, b) => savedFor(b).compareTo(savedFor(a)));
    final allReaders = selection.active
        .where((reader) => reader.hasOfflineAudio)
        .length;
    final stories = ref.watch(prophetStoriesProvider).asData?.value;
    final libraryFeed = ref.watch(managedLibraryProvider).asData?.value;
    final librarySections = ref
        .watch(librarySectionsProvider)
        .whereType<LinksEntry>();

    Widget heading(String text) => Padding(
      padding: const EdgeInsets.fromLTRB(
        AppSpacing.xs,
        AppSpacing.xl,
        AppSpacing.xs,
        AppSpacing.sm,
      ),
      child: Text(
        text,
        style: const TextStyle(fontSize: 18, fontWeight: FontWeight.w700),
      ),
    );

    return Scaffold(
      appBar: AppBar(title: Text(l10n.downloadsTitle)),
      body: MadarBackdrop(
        child: ListView(
          padding: const EdgeInsets.only(bottom: AppSpacing.xxl),
          children: [
            ResponsiveContent(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  const SizedBox(height: AppSpacing.md),
                  const _DeviceSummary(),
                  const CollectionDownloadStatus(),
                  const SizedBox(height: AppSpacing.lg),
                  const MushafDownloads(),
                  const SizedBox(height: AppSpacing.lg),
                  SegmentedButton<_DownloadsTab>(
                    key: const Key('downloads-tabs'),
                    showSelectedIcon: false,
                    segments: [
                      ButtonSegment(
                        value: _DownloadsTab.recitations,
                        icon: const Icon(Icons.headphones_outlined),
                        label: Text(l10n.downloadsRecitations),
                      ),
                      if (stories != null && stories.isNotEmpty)
                        ButtonSegment(
                          value: _DownloadsTab.stories,
                          icon: const Icon(Icons.auto_stories_outlined),
                          label: Text(l10n.downloadsStoriesTab),
                        ),
                      ButtonSegment(
                        value: _DownloadsTab.library,
                        icon: const Icon(Icons.library_books_outlined),
                        label: Text(l10n.downloadsLibraryTab),
                      ),
                    ],
                    selected: {_tab},
                    onSelectionChanged: (value) =>
                        setState(() => _tab = value.single),
                  ),
                  if (_tab == _DownloadsTab.recitations) ...[
                    if (allReaders > 6) ...[
                      const SizedBox(height: AppSpacing.md),
                      TextField(
                        key: const Key('downloads-search'),
                        onChanged: (value) => setState(() => _query = value),
                        decoration: InputDecoration(
                          prefixIcon: const Icon(Icons.search),
                          hintText: l10n.recitationSearchReciter,
                          isDense: true,
                          border: const OutlineInputBorder(
                            borderRadius: BorderRadius.all(Radius.circular(28)),
                          ),
                        ),
                      ),
                    ],
                    heading(l10n.downloadsRecitations),
                    MadarCard(
                      padding: EdgeInsets.zero,
                      child: Column(
                        children: [
                          if (readers.isEmpty)
                            ListTile(title: Text(l10n.downloadsNoReciters)),
                          for (final reader in readers)
                            _ReciterRow(
                              reader: reader,
                              saved: saved,
                              busy: busy,
                              number: number,
                            ),
                        ],
                      ),
                    ),
                  ],
                  if (_tab == _DownloadsTab.stories &&
                      stories != null &&
                      stories.isNotEmpty) ...[
                    heading(l10n.downloadsStories),
                    MadarCard(
                      padding: EdgeInsets.zero,
                      child: Column(
                        children: [
                          for (final series in stories)
                            _SeriesRow(
                              series: series,
                              busy: busy,
                              number: number,
                            ),
                        ],
                      ),
                    ),
                  ],
                  if (_tab == _DownloadsTab.library) ...[
                    heading(l10n.downloadsLibrary),
                    const TafsirDownloadCard(),
                    MadarCard(
                      padding: EdgeInsets.zero,
                      child: ListTile(
                        leading: MadarRowIcon(
                          libraryFeed != null
                              ? Icons.offline_pin
                              : Icons.cloud_download_outlined,
                          category: MadarCategory.library,
                        ),
                        title: Text(l10n.downloadsLibraryBody),
                        subtitle: Text(
                          libraryFeed != null
                              ? l10n.downloadsLibrarySaved
                              : l10n.downloadsLibraryMissing,
                        ),
                        trailing: TextButton(
                          onPressed: busy
                              ? null
                              : () => unawaited(
                                  ref
                                      .read(
                                        collectionDownloadsProvider.notifier,
                                      )
                                      .start(l10n.downloadsLibrary, [
                                        () async {
                                          if (await ref.refresh(
                                                managedLibraryProvider.future,
                                              ) ==
                                              null) {
                                            throw StateError(
                                              'Library unavailable',
                                            );
                                          }
                                        },
                                        () async => ref.refresh(
                                          adhkarCatalogProvider.future,
                                        ),
                                      ]),
                                ),
                          child: Text(l10n.downloadsUpdate),
                        ),
                      ),
                    ),
                    if (managedReleaseEnabled) ...[
                      heading(l10n.sectionHadithTitle),
                      const HadithBookDownloads(),
                    ],
                    if (ref.watch(appSettingsProvider).academyEnabled) ...[
                      heading(l10n.sectionAcademyTitle),
                      const AcademyOfflineCard(),
                    ],
                    const SavedBooks(),
                    for (final section in librarySections)
                      if (section.seasons.isNotEmpty) ...[
                        heading(
                          language == 'ar'
                              ? section.title.ar
                              : section.title.en,
                        ),
                        MadarCard(
                          padding: EdgeInsets.zero,
                          child: Column(
                            children: [
                              for (final series in section.seasons)
                                _SeriesRow(
                                  series: series,
                                  includeVideo: true,
                                  busy: busy,
                                  number: number,
                                ),
                            ],
                          ),
                        ),
                      ],
                  ],
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}

class _DeviceSummary extends StatelessWidget {
  const _DeviceSummary();

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final always = [
      l10n.navQuran,
      l10n.sectionAdhkarTitle,
      l10n.sectionPrayerTimesTitle,
      l10n.sectionQiblaTitle,
    ];
    return MadarPanel(
      radius: context.corners(23),
      color: scheme.surfaceContainerHighest,
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              CircleAvatar(
                backgroundColor: scheme.primary,
                foregroundColor: scheme.onPrimary,
                child: const Icon(Icons.offline_pin_outlined),
              ),
              const SizedBox(width: AppSpacing.md),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      l10n.downloadsOnDevice,
                      style: theme.textTheme.titleLarge,
                    ),
                    Text(
                      l10n.downloadsAlwaysOffline,
                      style: theme.textTheme.bodySmall,
                    ),
                  ],
                ),
              ),
            ],
          ),
          const SizedBox(height: AppSpacing.md),
          Wrap(
            spacing: AppSpacing.sm,
            runSpacing: AppSpacing.xs,
            children: [
              for (final item in always)
                Chip(
                  avatar: Icon(Icons.check, size: 16, color: scheme.secondary),
                  label: Text(item),
                  backgroundColor: scheme.surfaceContainerLow,
                ),
            ],
          ),
        ],
      ),
    );
  }
}

class _ReciterRow extends ConsumerWidget {
  const _ReciterRow({
    required this.reader,
    required this.saved,
    required this.busy,
    required this.number,
  });

  final ChapterReciter reader;
  final Set<OfflineAudioKey> saved;
  final bool busy;
  final String Function(num) number;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final l10n = context.l10n;
    final language = Localizations.localeOf(context).languageCode;
    final chapters = [
      for (var chapter = 1; chapter <= 114; chapter++)
        // A surah no longer offered stays listed while a copy is here.
        if (reader.covers(chapter) ||
            saved.contains(offlineAudioKey(reader, chapter)))
          chapter,
    ];
    final done = chapters
        .where((chapter) => saved.contains(offlineAudioKey(reader, chapter)))
        .toList();
    final remaining = chapters
        .where((chapter) => !done.contains(chapter))
        .toList();
    final store = ref.read(offlineAudioStoreProvider);

    void refresh() {
      ref.invalidate(offlineAudioLibraryProvider);
    }

    return ListTile(
      key: ValueKey('downloads-reciter-${reader.key}'),
      leading: const Icon(Icons.headphones_outlined),
      title: Text(reader.name(language)),
      subtitle: Text(
        l10n.downloadsReciterProgress(
          number(done.length),
          number(chapters.length),
        ),
      ),
      trailing: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          if (done.isNotEmpty)
            IconButton(
              tooltip: l10n.downloadsRemoveAll,
              icon: const Icon(Icons.delete_outline),
              onPressed: busy
                  ? null
                  : () async {
                      if (!await _confirmRemoval(
                        context,
                        reader.name(language),
                      )) {
                        return;
                      }
                      for (final chapter in done) {
                        await store.remove(reader, chapter);
                      }
                      refresh();
                    },
            ),
          if (remaining.isNotEmpty)
            IconButton.filledTonal(
              tooltip: l10n.downloadsAll,
              icon: const Icon(Icons.download),
              onPressed: busy
                  ? null
                  : () => unawaited(
                      ref
                          .read(collectionDownloadsProvider.notifier)
                          .start(reader.name(language), [
                            for (final chapter in remaining)
                              () => store.download(
                                reader,
                                chapter,
                                (_) {},
                                stopped: () => ref
                                    .read(collectionDownloadsProvider.notifier)
                                    .stopping,
                              ),
                          ])
                          .whenComplete(refresh),
                    ),
            ),
        ],
      ),
    );
  }
}

class _SeriesRow extends ConsumerStatefulWidget {
  const _SeriesRow({
    required this.series,
    required this.busy,
    required this.number,
    this.includeVideo = false,
  });

  final LearningSeries series;
  final bool busy;
  final String Function(num) number;
  final bool includeVideo;

  @override
  ConsumerState<_SeriesRow> createState() => _SeriesRowState();
}

class _SeriesRowState extends ConsumerState<_SeriesRow> {
  int? _saved;

  /// Stories default to audio; managed seasons expose both formats here.
  List<LessonMedia> get _media => [
    for (final episode in widget.series.episodes)
      for (final media in episode.media.values)
        if (widget.includeVideo || media.format == LessonFormat.audio) media,
  ];

  @override
  void initState() {
    super.initState();
    unawaited(_count());
  }

  Future<void> _count() async {
    final files = ref.read(learningFilesProvider);
    var saved = 0;
    for (final media in _media) {
      try {
        if (await files.saved(media) != null) saved++;
      } on Object {
        // Unreadable storage counts as not saved.
      }
    }
    if (mounted) setState(() => _saved = saved);
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final language = Localizations.localeOf(context).languageCode;
    final media = _media;
    final saved = _saved;
    final files = ref.read(learningFilesProvider);
    Future<void> after() async {
      await _count();
    }

    return ListTile(
      leading: const Icon(Icons.auto_stories_outlined),
      title: Text(widget.series.title(language)),
      subtitle: Text(
        saved == null
            ? ''
            : l10n.downloadsEpisodeProgress(
                widget.number(saved),
                widget.number(media.length),
              ),
      ),
      trailing: Row(
        mainAxisSize: MainAxisSize.min,
        children: [
          if ((saved ?? 0) > 0)
            IconButton(
              tooltip: l10n.downloadsRemoveAll,
              icon: const Icon(Icons.delete_outline),
              onPressed: widget.busy
                  ? null
                  : () async {
                      if (!await _confirmRemoval(
                        context,
                        widget.series.title(language),
                      )) {
                        return;
                      }
                      for (final item in media) {
                        await files.remove(item);
                      }
                      await after();
                    },
            ),
          if (saved != null &&
              saved < media.length &&
              media.every((item) => files.source(item) != null))
            IconButton.filledTonal(
              tooltip: l10n.downloadsAll,
              icon: const Icon(Icons.download),
              onPressed: widget.busy
                  ? null
                  : () => unawaited(
                      ref
                          .read(collectionDownloadsProvider.notifier)
                          .start(widget.series.title(language), [
                            for (final item in media)
                              () => files.download(
                                item,
                                stopped: () => ref
                                    .read(collectionDownloadsProvider.notifier)
                                    .stopping,
                              ),
                          ])
                          .whenComplete(after),
                    ),
            ),
        ],
      ),
    );
  }
}

Future<bool> _confirmRemoval(BuildContext context, String name) async {
  final l10n = context.l10n;
  final confirmed = await showDialog<bool>(
    context: context,
    builder: (context) => AlertDialog(
      content: Text(l10n.downloadsRemoveConfirm(name)),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(context, false),
          child: Text(l10n.downloadsCancel),
        ),
        FilledButton(
          onPressed: () => Navigator.pop(context, true),
          child: Text(l10n.downloadsConfirmRemove),
        ),
      ],
    ),
  );
  return confirmed ?? false;
}

/// The editions listed for download: those offered now, then stopped ones,
/// which keep whatever is already on the device.
final _mushafDownloadListProvider =
    Provider.autoDispose<List<({MushafSource source, bool offered})>>((ref) {
      final offered = ref.watch(mushafCatalogProvider);
      final published = ref.watch(publishedMushafsProvider);
      return [
        for (final source in offered) (source: source, offered: true),
        for (final source in [
          ...MushafSource.selectable,
          for (final edition in published.stoppedHosted)
            MushafSource.hosted(edition),
        ])
          if (!offered.contains(source)) (source: source, offered: false),
      ];
    });

/// The printed Mushaf editions, saved page by page for reading offline.
class MushafDownloads extends ConsumerStatefulWidget {
  const MushafDownloads({super.key});

  @override
  ConsumerState<MushafDownloads> createState() => _MushafDownloadsState();
}

class _MushafDownloadsState extends ConsumerState<MushafDownloads> {
  @override
  void initState() {
    super.initState();
    // Also when the list changes: a published edition appears here at once.
    ref.listenManual(_mushafDownloadListProvider, (_, sources) {
      final downloads = ref.read(mushafDownloadProvider.notifier);
      for (final row in sources) {
        unawaited(downloads.refresh(row.source));
      }
    }, fireImmediately: true);
  }

  @override
  Widget build(BuildContext context) {
    final language = Localizations.localeOf(context).languageCode;
    final arabic = language == 'ar';
    final number = decimalFormat(language).format;
    final theme = Theme.of(context);
    final state = ref.watch(mushafDownloadProvider);
    final downloads = ref.read(mushafDownloadProvider.notifier);
    return MadarCard(
      key: const Key('mushaf-downloads'),
      padding: EdgeInsets.zero,
      child: Padding(
        padding: const EdgeInsets.symmetric(vertical: AppSpacing.sm),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            ListTile(
              leading: const MadarRowIcon(
                Icons.menu_book_outlined,
                category: MadarCategory.quran,
              ),
              title: Text(arabic ? 'المصحف بدون إنترنت' : 'Mushaf offline'),
              subtitle: Text(
                arabic
                    ? 'كل صفحة تفتحها تُحفظ على جهازك. حمّل المصحف كاملًا ليعمل كله دون اتصال.'
                    : 'Every page you open is kept on your phone. Download the whole Mushaf to read it all offline.',
              ),
            ),
            for (final (:source, :offered) in ref.watch(
              _mushafDownloadListProvider,
            ))
              Builder(
                builder: (context) {
                  final entry = state[source];
                  final saved = entry?.saved ?? 0;
                  // A stopped edition is listed only to free its space.
                  if (!offered && saved == 0) return const SizedBox.shrink();
                  final running = entry?.running ?? false;
                  final complete = saved >= source.pages;
                  final megabytes = switch (source.hosted) {
                    final edition? => (edition.bytes / (1024 * 1024)).ceil(),
                    null => null,
                  };
                  final pages = arabic
                      ? '${number(saved)} من ${number(source.pages)} صفحة'
                      : '${number(saved)} of ${number(source.pages)} pages';
                  final status = !offered
                      ? (arabic
                            ? 'متوقف الآن، ملفاته محفوظة على جهازك'
                            : 'Paused now · its files are kept on your phone')
                      : entry == null
                      // Counting reads every saved page; until it ends, zero
                      // would look like a lost download.
                      ? (arabic
                            ? 'جارٍ فحص الصفحات المحفوظة…'
                            : 'Checking saved pages…')
                      : complete
                      ? (arabic ? 'محمّل بالكامل' : 'Fully downloaded')
                      : megabytes == null
                      ? pages
                      : arabic
                      ? '$pages، ${number(megabytes)} ميجابايت'
                      : '$pages · ${number(megabytes)} MB';
                  return Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      ListTile(
                        key: ValueKey('mushaf-download-${source.name}'),
                        title: Text(arabic ? source.ar : source.en),
                        subtitle: Text(
                          entry?.failed == true
                              ? (arabic
                                    ? '$status، توقف التحميل، تحقق من الاتصال'
                                    : '$status · Stopped, check your connection')
                              : status,
                        ),
                        trailing: entry == null
                            ? null
                            : complete || !offered
                            ? IconButton(
                                tooltip: arabic ? 'حذف من الجهاز' : 'Remove',
                                onPressed: () =>
                                    unawaited(downloads.remove(source)),
                                icon: const Icon(Icons.delete_outline),
                              )
                            : running
                            ? IconButton(
                                tooltip: arabic ? 'إيقاف' : 'Pause',
                                onPressed: () => downloads.stop(source),
                                icon: const Icon(Icons.pause_circle_outline),
                              )
                            : IconButton(
                                tooltip: arabic ? 'تحميل' : 'Download',
                                onPressed: () =>
                                    unawaited(downloads.start(source)),
                                icon: const Icon(Icons.download_outlined),
                              ),
                      ),
                      if (running)
                        Padding(
                          padding: const EdgeInsets.symmetric(
                            horizontal: AppSpacing.lg,
                          ),
                          child: LinearProgressIndicator(
                            value: saved / source.pages,
                            backgroundColor:
                                theme.colorScheme.surfaceContainerHighest,
                          ),
                        ),
                    ],
                  );
                },
              ),
          ],
        ),
      ),
    );
  }
}
