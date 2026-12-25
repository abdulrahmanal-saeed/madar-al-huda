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
import '../../journeys/application/journeys_catalog.dart';
import '../../journeys/data/journey_reading.dart';
import '../../journeys/presentation/journey_download_card.dart';
import '../../journeys/presentation/journeys_screens.dart';
import '../../learning/data/learning_catalog.dart';
import '../../learning/data/learning_files.dart';
import '../../learning/data/prophet_stories.dart';
import '../../library/domain/library_sections.dart';
import '../../quran/data/chapter_reciters.dart';
import '../../quran/data/hosted_mushaf.dart';
import '../../quran/data/mushaf_source.dart';
import '../../quran/data/offline_recitations.dart';
import '../../tafsir/presentation/tafsir_manager.dart';

/// Shows what is installed and what can be downloaded for offline use.
class DownloadCenterScreen extends ConsumerStatefulWidget {
  const DownloadCenterScreen({super.key});

  @override
  ConsumerState<DownloadCenterScreen> createState() =>
      _DownloadCenterScreenState();
}

class _DownloadCenterScreenState extends ConsumerState<DownloadCenterScreen> {
  String _query = '';
  final _search = TextEditingController();

  @override
  void dispose() {
    _search.dispose();
    super.dispose();
  }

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
        AppSpacing.lg,
        AppSpacing.md,
        AppSpacing.lg,
        AppSpacing.xs,
      ),
      child: Text(
        text,
        style: const TextStyle(fontSize: 16, fontWeight: FontWeight.w700),
      ),
    );

    final arabic = language == 'ar';
    final savedReaders = readers.where((r) => savedFor(r) > 0).length;
    final journeys =
        ref.watch(offlineJourneysProvider).asData?.value ?? const [];
    var keptJourneys = 0;
    for (final journey in journeys) {
      final kept = ref
          .watch(journeyReadingStateProvider(journey.id))
          .asData
          ?.value;
      if (kept?.complete == true) keptJourneys++;
    }
    final seasonSections = [
      for (final section in librarySections)
        if (section.seasons.isNotEmpty) section,
    ];
    final hasStories = stories != null && stories.isNotEmpty;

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
                  const SizedBox(height: AppSpacing.sm),
                  _Section(
                    name: 'mushaf',
                    icon: Icons.menu_book_outlined,
                    category: MadarCategory.quran,
                    title: arabic ? 'المصحف' : 'Mushaf',
                    summary: arabic
                        ? 'المصحف المطبوع صفحة صفحة'
                        : 'The printed pages',
                    children: const [MushafDownloads(framed: false)],
                  ),
                  _Section(
                    name: 'recitations',
                    icon: Icons.headphones_outlined,
                    category: MadarCategory.quran,
                    title: l10n.downloadsRecitations,
                    summary: savedReaders == 0
                        ? (arabic
                              ? 'لم تحمّل تلاوة بعد'
                              : 'No recitation saved yet')
                        : (arabic
                              ? 'المحمّل: ${number(savedReaders)} من القرّاء'
                              : 'Saved reciters: ${number(savedReaders)}'),
                    onChanged: (open) {
                      if (open) return;
                      _search.clear();
                      setState(() => _query = '');
                    },
                    children: [
                      if (allReaders > 6)
                        Padding(
                          padding: const EdgeInsets.symmetric(
                            horizontal: AppSpacing.lg,
                          ),
                          child: TextField(
                            key: const Key('downloads-search'),
                            controller: _search,
                            onChanged: (value) =>
                                setState(() => _query = value),
                            decoration: InputDecoration(
                              prefixIcon: const Icon(Icons.search),
                              hintText: l10n.recitationSearchReciter,
                              isDense: true,
                              border: const OutlineInputBorder(
                                borderRadius: BorderRadius.all(
                                  Radius.circular(28),
                                ),
                              ),
                            ),
                          ),
                        ),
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
                  if (journeys.isNotEmpty)
                    _Section(
                      name: 'journeys',
                      icon: Icons.tour_outlined,
                      category: MadarCategory.library,
                      title: journeysTitle(context),
                      summary: arabic
                          ? '${number(keptJourneys)} من '
                                '${number(journeys.length)} محمّلة'
                          : '${number(keptJourneys)} of '
                                '${number(journeys.length)} saved',
                      children: [
                        for (final journey in journeys)
                          JourneyDownloadCard(
                            journeyId: journey.id,
                            title: isQuranJourney(journey.id)
                                ? (arabic ? 'رحلة مع القرآن' : 'Quran Journey')
                                : journey.definition.title.of(language),
                            framed: false,
                          ),
                      ],
                    ),
                  if (hasStories || seasonSections.isNotEmpty)
                    _Section(
                      name: 'stories',
                      icon: Icons.auto_stories_outlined,
                      category: MadarCategory.library,
                      title: arabic ? 'القصص والسيرة' : 'Stories and Sirah',
                      summary: arabic
                          ? 'حلقات صوتية ومرئية'
                          : 'Audio and video episodes',
                      children: [
                        if (hasStories) ...[
                          heading(l10n.downloadsStories),
                          for (final series in stories)
                            _SeriesRow(
                              series: series,
                              busy: busy,
                              number: number,
                            ),
                        ],
                        for (final section in seasonSections) ...[
                          heading(arabic ? section.title.ar : section.title.en),
                          for (final series in section.seasons)
                            _SeriesRow(
                              series: series,
                              includeVideo: true,
                              busy: busy,
                              number: number,
                            ),
                        ],
                      ],
                    ),
                  _Section(
                    name: 'library',
                    icon: Icons.library_books_outlined,
                    category: MadarCategory.library,
                    title: arabic
                        ? 'الحديث والتفسير والكتب'
                        : 'Hadith, tafsir and books',
                    summary: libraryFeed != null
                        ? l10n.downloadsLibrarySaved
                        : l10n.downloadsLibraryMissing,
                    children: [
                      const Padding(
                        padding: EdgeInsets.symmetric(
                          horizontal: AppSpacing.sm,
                        ),
                        child: TafsirDownloadCard(),
                      ),
                      ListTile(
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
                              : () => _updateLibrary(
                                  ProviderScope.containerOf(
                                    context,
                                    listen: false,
                                  ),
                                  l10n.downloadsLibrary,
                                ),
                          child: Text(l10n.downloadsUpdate),
                        ),
                      ),
                      if (managedReleaseEnabled) ...[
                        heading(l10n.sectionHadithTitle),
                        const Padding(
                          padding: EdgeInsets.symmetric(
                            horizontal: AppSpacing.sm,
                          ),
                          child: HadithBookDownloads(),
                        ),
                      ],
                      const Padding(
                        padding: EdgeInsets.symmetric(
                          horizontal: AppSpacing.sm,
                        ),
                        child: SavedBooks(),
                      ),
                    ],
                  ),
                  if (ref.watch(appSettingsProvider).academyEnabled)
                    _Section(
                      name: 'academy',
                      icon: Icons.school_outlined,
                      category: MadarCategory.library,
                      title: l10n.sectionAcademyTitle,
                      summary: arabic
                          ? 'الدروس للقراءة دون إنترنت'
                          : 'Lessons to read offline',
                      children: const [
                        Padding(
                          padding: EdgeInsets.symmetric(
                            horizontal: AppSpacing.sm,
                          ),
                          child: AcademyOfflineCard(),
                        ),
                      ],
                    ),
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }
}

/// One kind of download, closed until its owner is tapped. What is inside is
/// built only while it is open.
class _Section extends StatelessWidget {
  const _Section({
    required this.name,
    required this.icon,
    required this.category,
    required this.title,
    required this.summary,
    required this.children,
    this.onChanged,
  });

  final String name;
  final IconData icon;
  final MadarCategory category;
  final String title;
  final String summary;
  final List<Widget> children;
  final ValueChanged<bool>? onChanged;

  @override
  Widget build(BuildContext context) => MadarCard(
    padding: EdgeInsets.zero,
    margin: const EdgeInsets.only(top: AppSpacing.sm),
    child: ExpansionTile(
      key: Key('downloads-section-$name'),
      leading: MadarRowIcon(icon, category: category),
      title: Text(title, style: const TextStyle(fontWeight: FontWeight.w700)),
      subtitle: Text(summary),
      shape: const Border(),
      collapsedShape: const Border(),
      childrenPadding: const EdgeInsets.only(bottom: AppSpacing.sm),
      expandedCrossAxisAlignment: CrossAxisAlignment.stretch,
      onExpansionChanged: onChanged,
      children: children,
    ),
  );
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
    // Held now: a download or a removal can end after this row has left the
    // screen, when its `ref` may no longer be used.
    final container = ProviderScope.containerOf(context, listen: false);
    final downloads = ref.read(collectionDownloadsProvider.notifier);

    void refresh() {
      container.invalidate(offlineAudioLibraryProvider);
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
                      downloads
                          .start(reader.name(language), [
                            for (final chapter in remaining)
                              () => store.download(
                                reader,
                                chapter,
                                (_) {},
                                stopped: () => downloads.stopping,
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
    final downloads = ref.read(collectionDownloadsProvider.notifier);
    Future<void> after() async {
      if (mounted) await _count();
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
                      downloads
                          .start(widget.series.title(language), [
                            for (final item in media)
                              () => files.download(
                                item,
                                stopped: () => downloads.stopping,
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

/// Fetches the saved library again. It runs on after the screen is left, so
/// it works through the app's providers, not the screen's `ref`.
void _updateLibrary(ProviderContainer container, String title) => unawaited(
  container.read(collectionDownloadsProvider.notifier).start(title, [
    () async {
      if (await container.refresh(managedLibraryProvider.future) == null) {
        throw StateError('Library unavailable');
      }
    },
    () async => container.refresh(adhkarCatalogProvider.future),
  ]),
);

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
  const MushafDownloads({this.framed = true, super.key});

  /// Off inside a section that already carries the Mushaf's title and card.
  final bool framed;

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
    final body = Padding(
      padding: const EdgeInsets.symmetric(vertical: AppSpacing.sm),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          ListTile(
            leading: widget.framed
                ? const MadarRowIcon(
                    Icons.menu_book_outlined,
                    category: MadarCategory.quran,
                  )
                : null,
            title: widget.framed
                ? Text(arabic ? 'المصحف بدون إنترنت' : 'Mushaf offline')
                : null,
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
    );
    return widget.framed
        ? MadarCard(
            key: const Key('mushaf-downloads'),
            padding: EdgeInsets.zero,
            child: body,
          )
        : KeyedSubtree(key: const Key('mushaf-downloads'), child: body);
  }
}
