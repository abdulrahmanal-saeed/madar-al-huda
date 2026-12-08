import 'dart:async';

import 'package:flutter/services.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';
import 'package:scrollable_positioned_list/scrollable_positioned_list.dart';

import '../../../app/deep_links.dart';
import '../../../core/audio/audio_playback.dart';
import '../../../core/content/app_settings.dart';
import '../../../core/content/feature_preview.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/platform/web_app.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/routing/app_sections.dart';
import '../../../core/theme/app_theme.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/section_detail_scaffold.dart';
import '../../worship/data/daily_reading_plan.dart';
import '../application/reading_preferences.dart';
import '../data/chapter_reciters.dart';
import '../data/local_quran_bookmarks.dart';
import '../data/mushaf_edition.dart';
import '../data/quran_services.dart';
import '../data/verse_timings.dart';
import '../domain/quran_storage_contracts.dart';
import 'mushaf_index.dart';
import 'mushaf_page_view.dart';
import 'page_flip_view.dart';
import 'quran_meaning_view.dart';
import 'reading_settings_sheet.dart';
import 'recitation_player.dart';
import 'verse_image.dart';

class MushafScreen extends ConsumerWidget {
  const MushafScreen({super.key, this.initialVerse});

  final AyahRef? initialVerse;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    if (AppSection.mushaf.status.isGated && !managedReleaseEnabled) {
      return const SectionDetailScaffold(section: AppSection.mushaf);
    }
    final source = ref.watch(_readingProvider);
    final l10n = context.l10n;
    return source.when(
      data: (reading) => _Reader(
        key: ValueKey(initialVerse),
        edition: reading.edition,
        position: initialVerse ?? reading.position?.ref,
      ),
      loading: () => Scaffold(
        appBar: AppBar(title: Text(l10n.navQuran)),
        body: const Center(child: MadarLoader()),
      ),
      error: (_, _) => Scaffold(
        appBar: AppBar(title: Text(l10n.navQuran)),
        body: Center(
          child: Column(
            mainAxisSize: MainAxisSize.min,
            children: [
              Text(l10n.readerLoadFailed),
              TextButton(
                onPressed: () {
                  ref.invalidate(mushafEditionProvider);
                  ref.invalidate(_readingProvider);
                },
                child: Text(l10n.readerRetry),
              ),
            ],
          ),
        ),
      ),
    );
  }
}

final _readingProvider =
    FutureProvider.autoDispose<
      ({MushafEdition edition, ReadingPosition? position})
    >((ref) async {
      final position = ref.watch(quranPositionProvider).lastRead();
      return (
        edition: await ref.watch(mushafEditionProvider.future),
        position: await position,
      );
    });

class _Reader extends ConsumerStatefulWidget {
  const _Reader({super.key, required this.edition, required this.position});
  final MushafEdition edition;
  final AyahRef? position;

  @override
  ConsumerState<_Reader> createState() => _ReaderState();
}

class _ReaderState extends ConsumerState<_Reader> {
  late AyahRef _current;
  AyahRef? _selected;
  AyahRef? _playbackHighlight;
  final _scroll = ItemScrollController();
  final _positions = ItemPositionsListener.create();

  /// Page by page reading (swipe and flip modes), one item per spread.
  PageController? _swipe;
  PageFlipController? _flip;
  int? _pagedSpread;
  final _pageKeys = <int, GlobalKey<MushafPageViewState>>{};
  Timer? _settle;
  var _jump = 0;
  var _navigating = false;

  /// Pages per list item: two side by side on tablets, one on phones.
  var _spread = 1;

  @override
  void initState() {
    super.initState();
    final saved = widget.position;
    _current = saved != null && widget.edition.contains(saved)
        ? saved
        : widget.edition.verses.first.ref;
    _selected = saved == null ? null : _current;
    _positions.itemPositions.addListener(_trackPosition);
    if (_selected != null) _scheduleReveal(_current);
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted) return;
      if (ref.read(recitedVerseProvider) case final verse?) _follow(verse);
    });
    // Leaving the app right after a scroll would skip the delayed save;
    // keep the place the reader is looking at now.
    _lifecycle = AppLifecycleListener(onInactive: _saveNow, onHide: _saveNow);
  }

  late final AppLifecycleListener _lifecycle;

  void _saveNow() {
    if (_settle?.isActive ?? false) {
      _settle!.cancel();
      _settledPosition();
    }
  }

  late final ReadingFocus _focus = ref.read(readingFocusProvider.notifier);

  bool _focusOn = false;

  void _setFocus(bool on) {
    _focusOn = on;
    _focus.set(on);
    unawaited(
      SystemChrome.setEnabledSystemUIMode(
        on ? SystemUiMode.immersiveSticky : SystemUiMode.edgeToEdge,
      ),
    );
  }

  @override
  void dispose() {
    _lifecycle.dispose();
    _settle?.cancel();
    _positions.itemPositions.removeListener(_trackPosition);
    _swipe?.dispose();
    _flip?.dispose();
    // Leaving the reader always brings the bars back.
    if (_focusOn) {
      final focus = _focus;
      Future.microtask(() => focus.set(false));
      unawaited(SystemChrome.setEnabledSystemUIMode(SystemUiMode.edgeToEdge));
    }
    super.dispose();
  }

  void _trackPosition() {
    if (_navigating) return;
    _settle?.cancel();
    _settle = Timer(const Duration(milliseconds: 180), _settledPosition);
  }

  void _settledPosition() {
    {
      final visible =
          _positions.itemPositions.value
              .where(
                (item) => item.itemTrailingEdge > 0 && item.itemLeadingEdge < 1,
              )
              .expand(
                (item) => [
                  for (
                    var page = item.index * _spread;
                    page < (item.index + 1) * _spread &&
                        page < widget.edition.pageStarts.length;
                    page++
                  )
                    page,
                ],
              )
              .toList()
            ..sort();
      if (visible.isEmpty) return;
      var first = widget.edition.page(visible.first).first.ref;
      for (final index in visible) {
        final verse = _pageKeys[index]?.currentState?.firstVisibleVerse();
        if (verse != null) {
          first = verse;
          break;
        }
      }
      if (!mounted || first == _current) return;
      final previousPage = widget.edition.pageOf(_current);
      if (widget.edition.pageOf(first) == previousPage + 1) {
        unawaited(
          ref
              .read(dailyReadingPlanProvider.notifier)
              .completePage(previousPage + 1)
              .catchError((Object _) {}),
        );
      }
      if (mounted) {
        setState(() {
          _current = first;
          _selected = null;
        });
      }
      unawaited(_save(first));
    }
  }

  Future<void> _save(AyahRef verse) async {
    try {
      await ref.read(quranPositionProvider).saveLastRead(verse);
      if (mounted) ref.invalidate(lastReadingPositionProvider);
    } catch (_) {
      // A storage failure must leave the open reading session usable.
    }
  }

  void _scheduleReveal(AyahRef verse) {
    final jump = ++_jump;
    _navigating = true;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted || jump != _jump) return;
      final page = widget.edition.pageOf(verse);
      if (widget.edition.pageStarts[page] != widget.edition.indexOf(verse)) {
        _pageKeys[page]?.currentState?.reveal(verse);
      }
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (mounted && jump == _jump) _navigating = false;
      });
      WidgetsBinding.instance.ensureVisualUpdate();
    });
  }

  /// Follows the reciter: marks the verse being recited and brings it into
  /// view only when it is off screen, so reading along stays steady.
  void _follow(RecitedVerse recited) {
    if (!mounted || recited.surah > widget.edition.surahs.length) return;
    final verse = AyahRef(
      editionId: MushafEdition.id,
      surah: recited.surah,
      ayah: recited.ayah,
    );
    if (!widget.edition.contains(verse) || verse == _playbackHighlight) return;
    final previousPage = widget.edition.pageOf(_playbackHighlight ?? _current);
    _playbackHighlight = verse;
    _settle?.cancel();
    final page = widget.edition.pageOf(verse);
    if (previousPage ~/ _spread != page ~/ _spread ||
        _pageKeys[page]?.currentState == null) {
      _showPage(page);
    }
    setState(() {
      _current = verse;
      _selected = verse;
    });
    final jump = ++_jump;
    _navigating = true;
    WidgetsBinding.instance.addPostFrameCallback((_) {
      if (!mounted || jump != _jump) return;
      _pageKeys[page]?.currentState?.reveal(verse);
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (mounted && jump == _jump) _navigating = false;
      });
      WidgetsBinding.instance.ensureVisualUpdate();
    });
    unawaited(_save(verse));
  }

  PageController _swipeFor(int spread) {
    if (_swipe == null || _pagedSpread != spread) {
      _swipe?.dispose();
      _pagedSpread = spread;
      _swipe = PageController(
        initialPage: widget.edition.pageOf(_current) ~/ spread,
      );
    }
    return _swipe!;
  }

  PageFlipController _flipFor(int spread) {
    if (_flip == null || _pagedSpread != spread) {
      _flip?.dispose();
      _pagedSpread = spread;
      _flip = PageFlipController(
        initialPage: widget.edition.pageOf(_current) ~/ spread,
      );
    }
    return _flip!;
  }

  /// Brings a Mushaf page into view in whichever reading mode is on.
  void _showPage(int page) {
    final item = page ~/ _spread;
    if (_scroll.isAttached) _scroll.jumpTo(index: item);
    if (_swipe?.hasClients ?? false) _swipe!.jumpToPage(item);
    _flip?.jumpToPage(item);
  }

  /// A page turned in the swipe or flip mode becomes the reading position.
  void _pageTurned(int item) {
    if (_navigating) return;
    final page = (item * _spread).clamp(
      0,
      widget.edition.pageStarts.length - 1,
    );
    final first = widget.edition.page(page).first.ref;
    final previousPage = widget.edition.pageOf(_current);
    if (page == previousPage + 1) {
      unawaited(
        ref
            .read(dailyReadingPlanProvider.notifier)
            .completePage(previousPage + 1)
            .catchError((Object _) {}),
      );
    }
    setState(() {
      _current = first;
      _selected = null;
    });
    unawaited(_save(first));
  }

  void _navigate(AyahRef verse, {bool highlight = true}) {
    _settle?.cancel();
    final page = widget.edition.pageOf(verse);
    _scheduleReveal(verse);
    _showPage(page);
    setState(() {
      _current = verse;
      _selected = highlight ? verse : null;
    });
    unawaited(_save(verse));
  }

  Future<void> _chooseIndex() async {
    final bookmarks =
        ref.read(quranBookmarkListProvider).asData?.value ??
        const <QuranBookmark>[];
    final selected = await showModalBottomSheet<AyahRef>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      showDragHandle: true,
      builder: (context) => FractionallySizedBox(
        heightFactor: .95,
        child: Scaffold(
          resizeToAvoidBottomInset: true,
          appBar: AppBar(
            automaticallyImplyLeading: false,
            title: Text(context.l10n.navQuran),
            actions: [const CloseButton()],
          ),
          body: MushafIndex(
            edition: widget.edition,
            bookmarks: bookmarks,
            current: _current,
          ),
        ),
      ),
    );
    if (mounted && selected != null) _navigate(selected);
  }

  Future<void> _chooseAyah() async {
    final surah = widget.edition.surahs[_current.surah - 1];
    final ayah = await showDialog<int>(
      context: context,
      builder: (_) => _VerseDialog(count: surah.verses.length),
    );
    if (mounted && ayah != null) {
      _navigate(
        widget
            .edition
            .verses[widget.edition.surahStarts[surah.id - 1] + ayah - 1]
            .ref,
      );
    }
  }

  Future<void> _choosePageVerse(int index, QuranCatalog? catalog) async {
    final verses = widget.edition.page(index);
    final language = Localizations.localeOf(context).languageCode;
    final numbers = decimalFormat(language);
    final selected = await showModalBottomSheet<AyahRef>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      builder: (context) => FractionallySizedBox(
        heightFactor: .7,
        child: ListView(
          children: [
            for (final verse in verses)
              ListTile(
                title: Text(
                  '${widget.edition.surahs[verse.ref.surah - 1].name(language)} · ${numbers.format(verse.ref.ayah)}',
                ),
                subtitle: Text(
                  verse.text,
                  textDirection: TextDirection.rtl,
                  maxLines: 2,
                  overflow: TextOverflow.ellipsis,
                ),
                onTap: () => Navigator.pop(context, verse.ref),
              ),
          ],
        ),
      ),
    );
    if (mounted && selected != null) _openTafsir(selected, catalog);
  }

  bool _matches(QuranCatalog? catalog, int surah) =>
      catalog?.ayatBySurah[surah] ==
      widget.edition.surahs[surah - 1].verses.length;

  void _openTafsir(AyahRef verse, QuranCatalog? catalog) {
    _settle?.cancel();
    setState(() {
      _current = verse;
      _selected = verse;
    });
    unawaited(_save(verse));
    final resources = _matches(catalog, verse.surah)
        ? catalog!.tafsirs
        : const <QuranResource>[];
    final selection = ref.read(reciterSelectionProvider);
    showModalBottomSheet<void>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      showDragHandle: true,
      builder: (_) => FractionallySizedBox(
        heightFactor: .72,
        child: _TafsirSheet(
          edition: widget.edition,
          verse: verse,
          verseText: widget.edition.verses[widget.edition.indexOf(verse)].text,
          surahName: widget.edition.surahs[verse.surah - 1].name(
            Localizations.localeOf(context).languageCode,
          ),
          resources: resources,
          surah: widget.edition.surahs[verse.surah - 1],
          reciters: chapterRecitersFor(
            verse.surah,
            _matches(catalog, verse.surah) ? catalog!.reciters : const [],
            published: selection.active,
            configured: selection.configured,
          ),
          chapterCount: widget.edition.surahs[verse.surah - 1].verses.length,
          language: Localizations.localeOf(context).languageCode,
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final language = Localizations.localeOf(context).languageCode;
    // Tablets and wide windows read a two-page spread.
    final spread = MediaQuery.sizeOf(context).width >= 840 ? 2 : 1;
    _spread = spread;
    ref.listen(
      audioPlaybackProvider.select(
        (playback) => playback.track?.extras?[recitationSurahExtra],
      ),
      (previous, current) {
        if (previous is! int ||
            current is! int ||
            current < 1 ||
            current > widget.edition.surahs.length ||
            _current.surah == current) {
          return;
        }
        _navigate(
          AyahRef(editionId: MushafEdition.id, surah: current, ayah: 1),
          highlight: false,
        );
      },
    );
    ref.listen<RecitedVerse?>(recitedVerseProvider, (_, recited) {
      if (recited != null) {
        _follow(recited);
      } else if (_playbackHighlight != null) {
        if (_selected == _playbackHighlight) setState(() => _selected = null);
        _playbackHighlight = null;
      }
    });
    // Keeps the bookmark list loaded for the index sheet without rebuilding
    // the whole reader on every bookmark change; the page header that shows
    // the bookmark state watches it itself.
    ref.listen(quranBookmarkListProvider, (_, _) {});
    final catalog = ref.watch(quranCatalogProvider(language));
    final data = catalog.asData?.value;
    final surah = widget.edition.surahs[_current.surah - 1];
    final matched = _matches(data, surah.id);
    final verifiedReciters = matched ? data!.reciters : const <QuranResource>[];
    final selection = ref.watch(reciterSelectionProvider);
    final reciters = chapterRecitersFor(
      surah.id,
      verifiedReciters,
      published: selection.active,
      configured: selection.configured,
    );
    final numbers = decimalFormat(language);
    final edition = widget.edition;
    final reading = ref.watch(readingPreferencesProvider);
    final focused = ref.watch(readingFocusProvider);
    final playing = ref.watch(
      audioPlaybackProvider.select((value) => value.track?.id),
    );
    final timingUnavailable =
        playing != null &&
        ref.watch(unavailableRecitationTimingProvider) == playing;

    final items = (widget.edition.pageStarts.length + spread - 1) ~/ spread;
    Widget item(BuildContext context, int index) {
      Widget page(int number) => MushafPageView(
        key: _pageKeys.putIfAbsent(number, GlobalKey<MushafPageViewState>.new),
        edition: widget.edition,
        index: number,
        selected: _selected,
        onVerse: (verse) => _openTafsir(verse, data),
        onChooseVerse: () => _choosePageVerse(number, data),
        preferences: reading,
      );
      if (spread == 1) return page(index);
      final first = index * 2;
      final pages = widget.edition.pageStarts.length;
      // A printed Mushaf spread: the earlier page on the right.
      return IntrinsicHeight(
        child: Row(
          key: ValueKey('mushaf-spread-$index'),
          textDirection: TextDirection.rtl,
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            Expanded(child: page(first)),
            VerticalDivider(
              width: 1,
              color: Theme.of(context).colorScheme.outlineVariant,
            ),
            Expanded(
              child: first + 1 < pages
                  ? page(first + 1)
                  : const SizedBox.shrink(),
            ),
          ],
        ),
      );
    }

    return PopScope(
      canPop: !focused,
      onPopInvokedWithResult: (didPop, _) {
        if (!didPop && focused) _setFocus(false);
      },
      child: Scaffold(
        appBar: focused
            ? null
            : AppBar(
                automaticallyImplyLeading: false,
                centerTitle: true,
                titleSpacing: AppSpacing.lg,
                // Only the surah and the page in the bar; everything else is
                // in the menu, so the page itself has the room.
                title: Tooltip(
                  message: l10n.readerIndex,
                  child: InkWell(
                    key: const ValueKey('reader-index'),
                    borderRadius: AppRadii.mdAll,
                    onTap: _chooseIndex,
                    child: Padding(
                      padding: const EdgeInsets.symmetric(vertical: 4),
                      child: Column(
                        children: [
                          Row(
                            mainAxisSize: MainAxisSize.min,
                            children: [
                              Flexible(
                                child: Text(
                                  surah.name(language),
                                  maxLines: 1,
                                  overflow: TextOverflow.ellipsis,
                                  style: Theme.of(context).textTheme.titleLarge
                                      ?.merge(
                                        AppTheme.headingStyle(FontWeight.w700),
                                      ),
                                ),
                              ),
                              const Icon(Icons.expand_more, size: 22),
                            ],
                          ),
                          Text(
                            l10n.readerPageMeta(
                              l10n.readerJuzLabel(
                                numbers.format(edition.juzOf(_current) + 1),
                              ),
                              l10n.readerHizbLabel(
                                numbers.format(edition.hizbOf(_current) + 1),
                              ),
                              l10n.readerPageLabel(
                                numbers.format(edition.pageOf(_current) + 1),
                              ),
                              numbers.format(edition.pageStarts.length),
                            ),
                            style: Theme.of(context).textTheme.labelSmall
                                ?.copyWith(
                                  color: Theme.of(context)
                                      .colorScheme
                                      .onSurfaceVariant,
                                ),
                            maxLines: 1,
                            overflow: TextOverflow.ellipsis,
                          ),
                        ],
                      ),
                    ),
                  ),
                ),
                leading: IconButton(
                  key: const ValueKey('reader-appearance-quick'),
                  tooltip: l10n.readerAppearance,
                  onPressed: () => showReadingSettings(context),
                  icon: const Icon(Icons.text_fields),
                ),
                actions: [
                  PopupMenuButton<String>(
                    key: const ValueKey('reader-menu'),
                    tooltip: l10n.readerSources,
                    icon: const Icon(Icons.more_vert),
                    onSelected: (action) {
                      switch (action) {
                        case 'index':
                          _chooseIndex();
                        case 'search':
                          context.push(AppRoutes.search);
                        case 'verse':
                          _chooseAyah();
                        case 'appearance':
                          showReadingSettings(context);
                        case 'fullscreen':
                          _setFocus(true);
                        case 'downloads':
                          showRecitationDownloads(context, edition);
                        case 'memorize':
                          context.push(AppRoutes.memorize);
                      }
                    },
                    itemBuilder: (_) {
                      PopupMenuItem<String> item(
                        String value,
                        IconData icon,
                        String label, {
                        Key? key,
                      }) => PopupMenuItem(
                        key: key,
                        value: value,
                        child: ListTile(
                          contentPadding: EdgeInsets.zero,
                          leading: Icon(icon),
                          title: Text(label),
                        ),
                      );
                      return [
                        item('index', Icons.list_alt, l10n.readerIndex),
                        item('search', Icons.search, l10n.searchTitle),
                        item('verse', Icons.tag, l10n.readerGoToVerse),
                        const PopupMenuDivider(),
                        item(
                          'appearance',
                          Icons.text_fields,
                          l10n.readerAppearance,
                          key: const ValueKey('reader-appearance'),
                        ),
                        item(
                          'fullscreen',
                          Icons.fullscreen,
                          l10n.readerFullscreen,
                          key: const ValueKey('reader-fullscreen'),
                        ),
                        if (ref
                                .watch(appSettingsProvider)
                                .shows(AppFeature.memorize) ||
                            phoneOnlyFeatures)
                          const PopupMenuDivider(),
                        if (ref
                            .watch(appSettingsProvider)
                            .shows(AppFeature.memorize))
                          item(
                            'memorize',
                            Icons.psychology_outlined,
                            l10n.memorizeTitle,
                          ),
                        if (phoneOnlyFeatures)
                          item(
                            'downloads',
                            Icons.file_download_outlined,
                            l10n.recitationDownloads,
                          ),
                        if (timingUnavailable)
                          PopupMenuItem(
                            enabled: false,
                            child: ListTile(
                              contentPadding: EdgeInsets.zero,
                              leading: const Icon(Icons.sync_disabled),
                              title: Text(
                                language == 'ar'
                                    ? 'توقيت الآيات غير متاح لهذا التسجيل'
                                    : 'Verse timing is unavailable for this recording',
                              ),
                            ),
                          ),
                      ];
                    },
                  ),
                ],
              ),
        floatingActionButtonLocation: FloatingActionButtonLocation.startTop,
        floatingActionButton: focused
            ? Padding(
                padding: const EdgeInsets.only(top: 8),
                child: IconButton.filledTonal(
                  key: const ValueKey('reader-exit-fullscreen'),
                  tooltip: l10n.readerExitFullscreen,
                  onPressed: () => _setFocus(false),
                  icon: const Icon(Icons.fullscreen_exit),
                ),
              )
            : null,
        body: SafeArea(
          child: Column(
            children: [
              Expanded(
                child: switch (reading.mode) {
                  ReadingMode.scroll => ScrollablePositionedList.builder(
                    // A new list when the spread changes (rotation), opened
                    // where the reader is.
                    key: ValueKey(spread),
                    initialScrollIndex:
                        widget.edition.pageOf(_current) ~/ spread,
                    itemScrollController: _scroll,
                    itemPositionsListener: _positions,
                    itemCount: items,
                    itemBuilder: item,
                  ),
                  // The Mushaf reads right to left in every app language.
                  ReadingMode.swipe => Directionality(
                    textDirection: TextDirection.rtl,
                    child: PageView.builder(
                      key: ValueKey('swipe-$spread'),
                      controller: _swipeFor(spread),
                      itemCount: items,
                      onPageChanged: _pageTurned,
                      itemBuilder: (context, index) =>
                          SingleChildScrollView(child: item(context, index)),
                    ),
                  ),
                  ReadingMode.flip => PageFlipView(
                    key: ValueKey('flip-$spread'),
                    controller: _flipFor(spread),
                    itemCount: items,
                    onPageChanged: _pageTurned,
                    itemBuilder: (context, index) => ColoredBox(
                      color: Theme.of(context).scaffoldBackgroundColor,
                      child: SingleChildScrollView(child: item(context, index)),
                    ),
                  ),
                },
              ),
              if (!focused &&
                  !catalog.isLoading &&
                  verifiedReciters.isEmpty &&
                  (!matched || data!.tafsirs.isEmpty))
                Material(
                  color: Theme.of(context).colorScheme.surfaceContainerHigh,
                  child: Padding(
                    padding: const EdgeInsetsDirectional.only(start: 16),
                    child: Row(
                      children: [
                        Icon(
                          Icons.cloud_off_outlined,
                          size: 16,
                          color: Theme.of(context).colorScheme.onSurfaceVariant,
                        ),
                        const SizedBox(width: 8),
                        Expanded(
                          child: Text(
                            data?.isPreview == true && !matched
                                ? l10n.readerPreliveCoverage
                                : l10n.readerTafsirUnavailable,
                            style: Theme.of(context).textTheme.bodySmall,
                          ),
                        ),
                        TextButton(
                          onPressed: () =>
                              ref.invalidate(quranCatalogProvider(language)),
                          child: Text(l10n.readerRetry),
                        ),
                      ],
                    ),
                  ),
                ),
              if (!focused)
                RecitationPlayer(
                  edition: edition,
                  surah: surah,
                  reciters: reciters,
                ),
            ],
          ),
        ),
      ),
    );
  }
}

class _VerseDialog extends StatefulWidget {
  const _VerseDialog({required this.count});
  final int count;

  @override
  State<_VerseDialog> createState() => _VerseDialogState();
}

class _VerseDialogState extends State<_VerseDialog> {
  final _form = GlobalKey<FormState>();
  var _value = '';

  static int? _parse(String text) => int.tryParse(
    text.trim().replaceAllMapped(RegExp('[٠-٩۰-۹]'), (match) {
      final digit = match[0]!.codeUnitAt(0);
      return (digit >= 0x6f0 ? digit - 0x6f0 : digit - 0x660).toString();
    }),
  );

  void _submit() {
    if (_form.currentState!.validate()) Navigator.pop(context, _parse(_value));
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    return AlertDialog(
      title: Text(l10n.readerGoToVerse),
      content: Form(
        key: _form,
        child: TextFormField(
          autofocus: true,
          keyboardType: TextInputType.number,
          decoration: InputDecoration(labelText: l10n.readerVerseNumber),
          onChanged: (value) => _value = value,
          onFieldSubmitted: (_) => _submit(),
          validator: (value) {
            final verse = _parse(value ?? '');
            return verse != null && verse >= 1 && verse <= widget.count
                ? null
                : l10n.readerVerseInvalid(
                    decimalFormat(Localizations.localeOf(context).languageCode)
                        .format(widget.count),
                  );
          },
        ),
      ),
      actions: [
        TextButton(
          onPressed: () => Navigator.pop(context),
          child: Text(l10n.readerCancel),
        ),
        FilledButton(onPressed: _submit, child: Text(l10n.readerGo)),
      ],
    );
  }
}

class _TafsirSheet extends ConsumerStatefulWidget {
  const _TafsirSheet({
    required this.edition,
    required this.verse,
    required this.verseText,
    required this.surahName,
    required this.surah,
    required this.reciters,
    required this.resources,
    required this.chapterCount,
    required this.language,
  });
  final MushafEdition edition;
  final AyahRef verse;
  final String verseText;
  final String surahName;
  final MushafSurah surah;
  final List<ChapterReciter> reciters;
  final List<QuranResource> resources;
  final int chapterCount;

  /// The interface language, which decides what opens first.
  final String language;

  @override
  ConsumerState<_TafsirSheet> createState() => _TafsirSheetState();
}

class _TafsirSheetState extends ConsumerState<_TafsirSheet> {
  QuranResource? _resource;
  Future<String>? _text;
  bool _showMeaning = false;

  @override
  void initState() {
    super.initState();
    // Open a tafsir in the interface language when one is offered. In
    // English with only Arabic tafsir, open the verified English meaning
    // instead; the Arabic tafsir stays one tap away.
    final own = tafsirInLanguage(widget.resources, widget.language);
    final source = own ?? widget.resources.firstOrNull;
    if (source != null) _load(source);
    _showMeaning = widget.language == 'en' && own == null;
  }

  void _load(QuranResource resource) {
    _resource = resource;
    _text = ref.read(quranApiProvider).tafsir(widget.verse, resource.id);
  }

  Future<void> _copy() async {
    await Clipboard.setData(ClipboardData(text: widget.verseText));
    if (mounted) {
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(context.l10n.readerCopied)));
    }
  }

  Future<void> _share() async {
    try {
      await const MethodChannel('madar/share').invokeMethod<void>(
        'shareText',
        '${widget.verseText}\n${widget.surahName} ${widget.verse.surah}:${widget.verse.ayah}\n'
            '${appLinkFor(AppRoutes.verse(widget.verse.surah, widget.verse.ayah))}',
      );
    } on Exception {
      if (mounted) {
        ScaffoldMessenger.of(
          context,
        ).showSnackBar(SnackBar(content: Text(context.l10n.readerShareFailed)));
      }
    }
  }

  Future<void> _toggleBookmark(QuranBookmark? bookmark) async {
    try {
      final repository = ref.read(quranBookmarksProvider);
      if (bookmark == null) {
        await repository.add(widget.verse);
      } else {
        await repository.remove(bookmark.id);
      }
    } catch (_) {
      if (mounted) {
        ScaffoldMessenger.of(
          context,
        ).showSnackBar(SnackBar(content: Text(context.l10n.localSaveFailed)));
      }
    }
  }

  @override
  Widget build(BuildContext context) {
    final l10n = context.l10n;
    final bookmarks = ref.watch(quranBookmarkListProvider).asData?.value;
    final bookmark = bookmarks
        ?.where((item) => item.ref == widget.verse)
        .firstOrNull;
    final verse = widget.verse;
    final reciter = selectedReciter(ref, widget.reciters);
    return Padding(
      padding: const EdgeInsets.all(16),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              Expanded(
                child: Text(
                  '${widget.surahName} · ${l10n.readerTafsirFor(decimalFormat(Localizations.localeOf(context).languageCode).format(verse.ayah))}',
                  style: Theme.of(context).textTheme.titleLarge,
                ),
              ),
              if (Localizations.localeOf(context).languageCode == 'en')
                IconButton(
                  tooltip: _showMeaning
                      ? l10n.readerTafsirFor(
                          decimalFormat(
                            Localizations.localeOf(context).languageCode,
                          ).format(verse.ayah),
                        )
                      : l10n.readerEnglishMeaning,
                  onPressed: () => setState(() => _showMeaning = !_showMeaning),
                  icon: const Icon(Icons.translate),
                ),
              const CloseButton(),
            ],
          ),
          if (!_showMeaning && _resource != null)
            SingleChildScrollView(
              scrollDirection: Axis.horizontal,
              child: Row(
                children: [
                  for (final resource in widget.resources)
                    Padding(
                      padding: const EdgeInsetsDirectional.only(end: 8),
                      child: ChoiceChip(
                        label: Text(resource.name),
                        selected: _resource == resource,
                        onSelected: (_) => setState(() => _load(resource)),
                      ),
                    ),
                ],
              ),
            ),
          Expanded(
            child: ListView(
              children: [
                Card(
                  child: Padding(
                    padding: const EdgeInsets.all(12),
                    child: Text(
                      widget.verseText,
                      maxLines: 3,
                      overflow: TextOverflow.ellipsis,
                      textDirection: TextDirection.rtl,
                      style: const TextStyle(
                        fontFamily: AppTheme.quranFontFamily,
                        fontSize: 22,
                        height: 1.75,
                      ),
                    ),
                  ),
                ),
                if (_showMeaning)
                  QuranMeaningView(
                    surah: verse.surah,
                    first: verse.ayah,
                    last: verse.ayah,
                    count: widget.chapterCount,
                  )
                else if (_text == null)
                  Text(l10n.readerTafsirUnavailable)
                else
                  FutureBuilder<String>(
                    future: _text,
                    builder: (context, state) {
                      if (state.connectionState != ConnectionState.done) {
                        return Text(l10n.readerTafsirLoading);
                      }
                      if (!state.hasData) {
                        return Column(
                          crossAxisAlignment: CrossAxisAlignment.start,
                          children: [
                            Text(l10n.readerTafsirUnavailable),
                            TextButton(
                              onPressed: () =>
                                  setState(() => _load(_resource!)),
                              child: Text(l10n.readerRetry),
                            ),
                          ],
                        );
                      }
                      return Text(
                        state.data!,
                        textDirection: _resource?.language == 'english'
                            ? TextDirection.ltr
                            : TextDirection.rtl,
                      );
                    },
                  ),
              ],
            ),
          ),
          Wrap(
            spacing: 4,
            children: [
              IconButton(
                tooltip: bookmark == null
                    ? l10n.readerAddBookmark
                    : l10n.readerRemoveBookmark,
                onPressed: () => _toggleBookmark(bookmark),
                icon: Icon(
                  bookmark == null ? Icons.bookmark_border : Icons.bookmark,
                ),
              ),
              if (reciter != null)
                IconButton(
                  tooltip: reciter.foundationId != null
                      ? l10n.readerListenFromVerse
                      : l10n.readerListenChapter,
                  icon: const Icon(Icons.play_circle_outline),
                  onPressed: () => playRecitation(
                    context,
                    ref,
                    edition: widget.edition,
                    surah: widget.surah,
                    reader: reciter,
                    verse: reciter.foundationId == null ? null : verse,
                  ),
                ),
              IconButton(
                tooltip: l10n.readerCopy,
                onPressed: _copy,
                icon: const Icon(Icons.copy_outlined),
              ),
              IconButton(
                tooltip: l10n.readerShare,
                onPressed: _share,
                icon: const Icon(Icons.share_outlined),
              ),
              IconButton(
                key: const ValueKey('verse-share-image'),
                tooltip: l10n.readerShareImage,
                onPressed: () => shareVerseImage(
                  context,
                  verseText: widget.verseText,
                  surahName: widget.surahName,
                  surah: widget.verse.surah,
                  ayah: widget.verse.ayah,
                ),
                icon: const Icon(Icons.image_outlined),
              ),
            ],
          ),
        ],
      ),
    );
  }
}

/// The first tafsir written in [languageCode] (`ar` or `en`), if any.
/// Resources name their language in full ("arabic", "english").
QuranResource? tafsirInLanguage(
  List<QuranResource> resources,
  String languageCode,
) {
  final name = languageCode == 'ar' ? 'arabic' : 'english';
  for (final resource in resources) {
    if (resource.language?.toLowerCase() == name) return resource;
  }
  return null;
}
