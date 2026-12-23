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
import '../../../core/widgets/app_style.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/section_detail_scaffold.dart';
import '../../tafsir/domain/tafsir_models.dart';
import '../../tafsir/domain/tafsir_text.dart';
import '../../tafsir/presentation/tafsir_reader.dart';
import '../../tafsir_journey/data/journey_repository.dart';
import '../../tafsir_journey/domain/journey_progress.dart';
import '../../tafsir_journey/presentation/tafsir_journey_screen.dart';
import '../../worship/data/daily_reading_plan.dart';
import '../application/reading_preferences.dart';
import '../data/chapter_reciters.dart';
import '../data/local_quran_bookmarks.dart';
import '../data/mushaf_edition.dart';
import '../data/mushaf_source.dart';
import '../data/quran_enc.dart';
import '../data/quran_services.dart';
import '../data/verse_timings.dart';
import '../domain/quran_storage_contracts.dart';
import 'mushaf_index.dart';
import 'mushaf_page_view.dart';
import 'page_flip_view.dart';
import 'page_turn_input.dart';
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
      // Changing the edition keeps the open reader, and so its place.
      skipLoadingOnReload: true,
      data: (reading) => _Reader(
        key: ValueKey(initialVerse),
        edition: reading.mushaf.edition,
        source: reading.mushaf.source,
        editionUnavailable: reading.mushaf.unavailable,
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
                  ref.invalidate(mushafReadingProvider);
                  ref.invalidate(_readingProvider);
                },
                child: Text(context.word(AppWord.retry, l10n.readerRetry)),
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
      ({MushafReading mushaf, ReadingPosition? position})
    >((ref) async {
      final position = ref.watch(quranPositionProvider).lastRead();
      return (
        mushaf: await ref.watch(mushafReadingProvider.future),
        position: await position,
      );
    });

class _Reader extends ConsumerStatefulWidget {
  const _Reader({
    super.key,
    required this.edition,
    required this.source,
    required this.editionUnavailable,
    required this.position,
  });

  /// The text, divided into the pages of [source].
  final MushafEdition edition;
  final MushafSource source;

  /// The chosen edition could not be opened, so [source] is the default.
  final bool editionUnavailable;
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

  /// What the page numbers mean: installed editions share one division.
  String _division(_Reader reader) =>
      reader.source.hosted == null ? '' : '-${reader.source.folder}';

  @override
  void didUpdateWidget(_Reader old) {
    super.didUpdateWidget(old);
    if (_division(old) == _division(widget)) return;
    // Another edition has other pages: reopen at the same verse.
    _settle?.cancel();
    _pagedSpread = null;
    _pageKeys.clear();
    _pagesHeld = false;
    _scheduleReveal(_current);
  }

  /// Fingers are on an enlarged page: turning waits.
  bool _pagesHeld = false;

  void _holdPages(bool held) {
    if (mounted && held != _pagesHeld) setState(() => _pagesHeld = held);
  }

  /// Counts a page just read in the daily plan, which is kept in the pages
  /// of the bundled division whatever edition is open.
  void _countPage(int page) {
    final plan = ref.read(dailyReadingPlanProvider.notifier);
    for (final standard in widget.edition.standardPagesEndingIn(page)) {
      unawaited(plan.completePage(standard).catchError((Object _) {}));
    }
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
        _countPage(previousPage);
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
    _pagesHeld = false;
    if (_scroll.isAttached) _scroll.jumpTo(index: item);
    if (_swipe?.hasClients ?? false) _swipe!.jumpToPage(item);
    _flip?.jumpToPage(item);
  }

  /// Turns one item forward or back, for a mouse wheel or a key.
  void _turnPage(ReadingMode mode, int by, int items) {
    if (_pagesHeld) return;
    if (mode == ReadingMode.flip) return _flip?.turn(by);
    final swipe = _swipe;
    if (swipe == null || !swipe.hasClients) return;
    final item = (swipe.page!.round() + by).clamp(0, items - 1);
    if (MediaQuery.of(context).disableAnimations) {
      swipe.jumpToPage(item);
    } else {
      unawaited(
        swipe.animateToPage(
          item,
          duration: const Duration(milliseconds: 250),
          curve: Curves.easeOutCubic,
        ),
      );
    }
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
    if (page == previousPage + 1) _countPage(previousPage);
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
                  '${widget.edition.surahs[verse.ref.surah - 1].name(language)}${context.labelSeparator}${numbers.format(verse.ref.ayah)}',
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
            sources: ref.read(audioSourcesProvider),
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
      sources: ref.watch(audioSourcesProvider),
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

    final division = _division(widget);
    final items = (widget.edition.pageStarts.length + spread - 1) ~/ spread;
    // One whole page under the bar that already names it: nothing is said
    // twice, and the page is as wide as it is in full screen.
    final bare = reading.mode == ReadingMode.page && !focused && spread == 1;
    Widget item(BuildContext context, int index) {
      Widget page(int number) => MushafPageView(
        key: _pageKeys.putIfAbsent(number, GlobalKey<MushafPageViewState>.new),
        edition: widget.edition,
        index: number,
        selected: _selected,
        onVerse: (verse) => _openTafsir(verse, data),
        onChooseVerse: () => _choosePageVerse(number, data),
        preferences: reading,
        source: widget.source,
        fixed: reading.mode == ReadingMode.page,
        bare: bare,
        // The surah's name stands beside the button that leaves full screen.
        cornerRoom: focused ? 52 : 0,
        onZoom: _holdPages,
      );
      if (spread == 1) return page(index);
      final first = index * 2;
      final pages = widget.edition.pageStarts.length;
      // A printed Mushaf spread: the earlier page on the right.
      final row = Row(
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
      );
      // Fitted pages take the height of the screen; flowing ones their own.
      return reading.mode == ReadingMode.page
          ? row
          : IntrinsicHeight(child: row);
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
                  if (bare)
                    IconButton(
                      key: const ValueKey('reader-page-actions'),
                      tooltip: l10n.readerPageActions,
                      onPressed: () =>
                          _choosePageVerse(edition.pageOf(_current), data),
                      icon: const Icon(Icons.bookmark_add_outlined),
                    ),
                  PopupMenuButton<String>(
                    key: const ValueKey('reader-menu'),
                    tooltip: l10n.readerSources,
                    icon: const Icon(Icons.more_vert),
                    onSelected: (action) {
                      switch (action) {
                        case 'tafsirJourney':
                          context.push(AppRoutes.tafsirJourney);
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
                        if ((journeyPreviewEnabled || journeyReleaseEnabled) &&
                            ref
                                .read(appSettingsProvider)
                                .shows(AppFeature.journeys))
                          item(
                            'tafsirJourney',
                            Icons.menu_book_outlined,
                            journeyTitle(context),
                          ),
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
        // Where the page's first row starts, away from the actions at its end.
        // The whole page runs right to left in every language.
        floatingActionButtonLocation:
            reading.mode == ReadingMode.page &&
                Directionality.of(context) == TextDirection.ltr
            ? FloatingActionButtonLocation.endTop
            : FloatingActionButtonLocation.startTop,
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
                child: PageTurnInput(
                  onTurn: reading.mode == ReadingMode.scroll
                      ? null
                      : (by) => _turnPage(reading.mode, by, items),
                  wholePages: reading.mode == ReadingMode.page,
                  child: switch (reading.mode) {
                    ReadingMode.page => Directionality(
                      textDirection: TextDirection.rtl,
                      child: PageView.builder(
                        key: ValueKey('page-$spread$division'),
                        controller: _swipeFor(spread),
                        physics: _pagesHeld
                            ? const NeverScrollableScrollPhysics()
                            : null,
                        // The next and previous pages are ready before the turn.
                        allowImplicitScrolling: true,
                        itemCount: items,
                        onPageChanged: _pageTurned,
                        itemBuilder: item,
                      ),
                    ),
                    ReadingMode.scroll => ScrollablePositionedList.builder(
                      // A new list when the spread changes (rotation), opened
                      // where the reader is.
                      key: ValueKey('scroll-$spread$division'),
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
                        key: ValueKey('swipe-$spread$division'),
                        controller: _swipeFor(spread),
                        itemCount: items,
                        onPageChanged: _pageTurned,
                        itemBuilder: (context, index) =>
                            SingleChildScrollView(child: item(context, index)),
                      ),
                    ),
                    ReadingMode.flip => PageFlipView(
                      key: ValueKey('flip-$spread$division'),
                      controller: _flipFor(spread),
                      itemCount: items,
                      onPageChanged: _pageTurned,
                      itemBuilder: (context, index) => ColoredBox(
                        color: Theme.of(context).scaffoldBackgroundColor,
                        child: SingleChildScrollView(
                          child: item(context, index),
                        ),
                      ),
                    ),
                  },
                ),
              ),
              if (!focused && widget.editionUnavailable)
                _NoticeStrip(
                  icon: Icons.menu_book_outlined,
                  text: language == 'ar'
                      ? 'تعذر فتح المصحف الذي اخترته الآن، واختيارك محفوظ.'
                      : 'The Mushaf you chose could not be opened now. Your choice is kept.',
                  onRetry: () => ref.invalidate(mushafReadingProvider),
                ),
              if (!focused &&
                  !catalog.isLoading &&
                  verifiedReciters.isEmpty &&
                  !matched)
                _NoticeStrip(
                  icon: Icons.cloud_off_outlined,
                  text: data?.isPreview == true && !matched
                      ? l10n.readerPreliveCoverage
                      : l10n.readerTafsirUnavailable,
                  onRetry: () => ref.invalidate(quranCatalogProvider(language)),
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

/// A thin line above the player: something is missing, with a way to retry.
class _NoticeStrip extends StatelessWidget {
  const _NoticeStrip({
    required this.icon,
    required this.text,
    required this.onRetry,
  });

  final IconData icon;
  final String text;
  final VoidCallback onRetry;

  @override
  Widget build(BuildContext context) {
    final colors = Theme.of(context).colorScheme;
    return Material(
      color: colors.surfaceContainerHigh,
      child: Padding(
        padding: const EdgeInsetsDirectional.only(start: 16),
        child: Row(
          children: [
            Icon(icon, size: 16, color: colors.onSurfaceVariant),
            const SizedBox(width: 8),
            Expanded(
              child: Text(text, style: Theme.of(context).textTheme.bodySmall),
            ),
            // Large text needs the line for the message itself.
            if (MediaQuery.textScalerOf(context).scale(1) > 1.3)
              IconButton(
                tooltip: context.l10n.readerRetry,
                onPressed: onRetry,
                icon: const Icon(Icons.refresh),
              )
            else
              TextButton(
                onPressed: onRetry,
                child: Text(
                  context.word(AppWord.retry, context.l10n.readerRetry),
                ),
              ),
          ],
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
  late int _ayah = widget.verse.ayah;
  bool _showMeaning = false;
  TafsirEntry? _entry;

  Future<void> _copy() async {
    await Clipboard.setData(ClipboardData(text: widget.verseText));
    if (mounted) {
      ScaffoldMessenger.of(context)
          .showSnackBar(SnackBar(content: Text(context.l10n.readerCopied)));
    }
  }

  Future<void> _share() async {
    final tafsir = _entry;
    final passage = tafsir == null
        ? ''
        : tafsirPlainText(tafsir.text).replaceAll(RegExp(r'\s+'), ' ').trim();
    final excerpt = passage.length > 4000
        ? '${passage.substring(0, 4000)}…'
        : passage;
    final source = tafsir == null
        ? ''
        : [
            tafsir.name(Localizations.localeOf(context).languageCode),
            tafsir.author(Localizations.localeOf(context).languageCode),
            tafsir.source.isEmpty ? '' : '(${tafsir.source})',
          ].where((part) => part.isNotEmpty).join(context.labelSeparator);
    try {
      await const MethodChannel('madar/share').invokeMethod<void>(
        'shareText',
        [
          widget.verseText,
          '${widget.surahName} ${widget.verse.surah}:${widget.verse.ayah}',
          if (excerpt.isNotEmpty) excerpt,
          if (source.isNotEmpty) source,
          appLinkFor(AppRoutes.verse(widget.verse.surah, widget.verse.ayah)),
        ].join('\n\n'),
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
    final offered =
        Localizations.localeOf(context).languageCode == 'en' &&
        ref.watch(quranTranslationOfferProvider).on;
    final showMeaning = _showMeaning && offered;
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
                  '${widget.surahName}${context.labelSeparator}${l10n.readerTafsirFor(decimalFormat(Localizations.localeOf(context).languageCode).format(_ayah))}',
                  style: Theme.of(context).textTheme.titleLarge,
                ),
              ),
              if (offered)
                IconButton(
                  tooltip: showMeaning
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
          if (!showMeaning) ...[
            Card(
              child: Padding(
                padding: const EdgeInsets.all(12),
                child: Text(
                  _ayah == widget.verse.ayah
                      ? widget.verseText
                      : widget.surah.verses[_ayah - 1],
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
          ],
          Expanded(
            child: showMeaning
                ? ListView(
                    children: [
                      QuranMeaningView(
                        surah: verse.surah,
                        first: _ayah,
                        last: _ayah,
                        count: widget.chapterCount,
                      ),
                    ],
                  )
                : TafsirReader(
                    surah: verse.surah,
                    ayah: _ayah,
                    language: widget.language,
                    onAyahChanged: (value) => setState(() => _ayah = value),
                    onEntryChanged: (entry) => _entry = entry,
                  ),
          ),
          // The board's verse actions: tinted tiles with their names.
          Padding(
            padding: const EdgeInsets.only(top: 8),
            child: Row(
              crossAxisAlignment: CrossAxisAlignment.start,
              children: [
                if (reciter != null)
                  _VerseAction(
                    label: reciter.foundationId != null
                        ? l10n.readerListenFromVerse
                        : l10n.readerListenChapter,
                    icon: Icons.play_arrow_rounded,
                    onPressed: () => playRecitation(
                      context,
                      ref,
                      edition: widget.edition,
                      surah: widget.surah,
                      reader: reciter,
                      verse: reciter.foundationId == null ? null : verse,
                    ),
                  ),
                _VerseAction(
                  label: bookmark == null
                      ? l10n.readerAddBookmark
                      : l10n.readerRemoveBookmark,
                  icon: bookmark == null
                      ? Icons.bookmark_border
                      : Icons.bookmark,
                  onPressed: () => _toggleBookmark(bookmark),
                ),
                _VerseAction(
                  label: l10n.readerCopy,
                  icon: Icons.copy_outlined,
                  onPressed: _copy,
                ),
                _VerseAction(
                  label: l10n.readerShare,
                  icon: Icons.share_outlined,
                  onPressed: _share,
                ),
                _VerseAction(
                  key: const ValueKey('verse-share-image'),
                  label: l10n.readerShareImage,
                  icon: Icons.image_outlined,
                  onPressed: () => shareVerseImage(
                    context,
                    verseText: widget.verseText,
                    surahName: widget.surahName,
                    surah: widget.verse.surah,
                    ayah: widget.verse.ayah,
                  ),
                ),
              ],
            ),
          ),
        ],
      ),
    );
  }
}

/// One verse action: a tinted tile with its name under it.
class _VerseAction extends StatelessWidget {
  const _VerseAction({
    required this.label,
    required this.icon,
    required this.onPressed,
    super.key,
  });

  final String label;
  final IconData icon;
  final VoidCallback onPressed;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final tint = MadarCategory.quran.colors(theme.brightness);
    return Expanded(
      child: Column(
        children: [
          IconButton(
            tooltip: label,
            onPressed: onPressed,
            style: IconButton.styleFrom(
              fixedSize: const Size.square(44),
              backgroundColor: tint.background,
              foregroundColor: tint.foreground,
              shape: RoundedRectangleBorder(
                borderRadius: BorderRadius.circular(12),
              ),
            ),
            icon: Icon(icon),
          ),
          const SizedBox(height: 4),
          ExcludeSemantics(
            child: Text(
              label,
              maxLines: 2,
              overflow: TextOverflow.ellipsis,
              textAlign: TextAlign.center,
              style: theme.textTheme.labelSmall?.copyWith(
                color: theme.colorScheme.onSurfaceVariant,
                fontSize: 11.5,
              ),
            ),
          ),
        ],
      ),
    );
  }
}
