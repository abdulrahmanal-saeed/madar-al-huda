import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/routing/app_routes.dart';
import '../../../core/storage/storage_providers.dart';
import '../../../core/theme/app_tokens.dart';
import '../../quran/application/reading_preferences.dart';
import '../../quran/data/mushaf_edition.dart';
import '../../quran/presentation/basmala_line.dart';
import '../../quran/presentation/reading_settings_sheet.dart';
import '../../tafsir/presentation/tafsir_reader.dart';
import '../data/journey_offline.dart';
import '../data/journey_repository.dart';
import '../domain/journey_content.dart';
import '../domain/journey_progress.dart';
import 'journey_design.dart';
import 'journey_download_panel.dart';
import 'journey_recitation_controls.dart';
import 'journey_unit_label.dart';
import 'journey_unit_panel.dart';

String journeyTitle(BuildContext context) =>
    _label(context, 'رحلة مع القرآن — ختمة التفسير', 'Quran Tafsir Journey');

String _label(BuildContext context, String ar, String en) =>
    Localizations.localeOf(context).languageCode == 'ar' ? ar : en;

JourneyQuery _journeyQuery(
  MushafEdition edition,
  int order,
  int start,
  int end,
) => (
  order: order,
  verses: [
    for (final verse in edition.verses.getRange(start, end))
      '${verse.ref.surah}:${verse.ref.ayah}',
  ],
);

class TafsirJourneyScreen extends ConsumerStatefulWidget {
  const TafsirJourneyScreen({super.key});

  @override
  ConsumerState<TafsirJourneyScreen> createState() =>
      _TafsirJourneyScreenState();
}

class _TafsirJourneyScreenState extends ConsumerState<TafsirJourneyScreen> {
  late JourneyProgress _progress;
  Future<void> _pendingWrite = Future.value();
  final _scroll = ScrollController();
  bool _showIndex = false;

  @override
  void initState() {
    super.initState();
    _progress = JourneyProgress.decode(
      ref.read(keyValueStoreProvider).getString(journeyProgressKey),
    );
  }

  @override
  void dispose() {
    _scroll.dispose();
    super.dispose();
  }

  Future<void> _save(JourneyProgress updated) async {
    setState(() => _progress = updated);
    final store = ref.read(keyValueStoreProvider);
    final write = _pendingWrite.then(
      (_) => store.setString(journeyProgressKey, updated.encode()),
    );
    _pendingWrite = write.then<void>(
      (_) {},
      onError: (Object _, StackTrace _) {},
    );
    try {
      await write;
    } on Exception {
      if (mounted) {
        ScaffoldMessenger.of(context).showSnackBar(
          SnackBar(
            content: Text(
              _label(context, 'تعذّر حفظ التقدّم.', 'Could not save progress.'),
            ),
          ),
        );
      }
    }
  }

  String _planName(JourneyPlan plan) {
    final days = switch (plan) {
      JourneyPlan.thirty => 30,
      JourneyPlan.sixty => 60,
      JourneyPlan.oneTwenty => 120,
      JourneyPlan.flexible => null,
    };
    if (days == null) return _label(context, 'خطة مرنة', 'Flexible pace');
    final number = journeyNumber(context, days);
    return _label(context, '$number يومًا', '$number days');
  }

  String _pace(int count) {
    final number = journeyNumber(context, count);
    final ar = switch (count) {
      1 => 'وحدة واحدة يوميًا',
      2 => 'وحدتان يوميًا',
      <= 10 => '$number وحدات يوميًا',
      _ => '$number وحدة يوميًا',
    };
    return _label(
      context,
      ar,
      count == 1 ? '1 unit per day' : '$number units per day',
    );
  }

  Future<void> _choosePlan() async {
    final plan = await showModalBottomSheet<JourneyPlan>(
      context: context,
      showDragHandle: true,
      useSafeArea: true,
      isScrollControlled: true,
      builder: (sheetContext) => SingleChildScrollView(
        padding: const EdgeInsets.fromLTRB(20, 0, 20, 26),
        child: Column(
          crossAxisAlignment: CrossAxisAlignment.stretch,
          children: [
            JourneySectionHeading(
              title: _label(sheetContext, 'اختر خطة رحلتك', 'Choose your plan'),
            ),
            const SizedBox(height: 16),
            for (final plan in JourneyPlan.values) ...[
              Builder(
                builder: (context) {
                  final active =
                      _progress.started != null && plan == _progress.plan;
                  final accent = journeyAccent(context);
                  return Material(
                    color: active
                        ? accent.withValues(alpha: .1)
                        : Theme.of(context).colorScheme.surfaceContainerLow,
                    shape: RoundedRectangleBorder(
                      borderRadius: BorderRadius.circular(16),
                      side: BorderSide(
                        color: active
                            ? accent
                            : Theme.of(context).colorScheme.outlineVariant,
                      ),
                    ),
                    clipBehavior: Clip.antiAlias,
                    child: ListTile(
                      leading: Icon(
                        plan.fixedTarget == null
                            ? Icons.tune_rounded
                            : Icons.calendar_month_rounded,
                        color: accent,
                      ),
                      title: Text(_planName(plan)),
                      subtitle: Text(
                        plan.fixedTarget == null
                            ? _label(
                                context,
                                'حدّد مقدار قراءتك اليومية حسب وقتك',
                                'Set your own daily target',
                              )
                            : _pace(plan.fixedTarget!),
                      ),
                      trailing: Icon(
                        active
                            ? Icons.check_circle_rounded
                            : Icons.chevron_right_rounded,
                        color: accent,
                      ),
                      onTap: () => Navigator.pop(sheetContext, plan),
                    ),
                  );
                },
              ),
              const SizedBox(height: 8),
            ],
          ],
        ),
      ),
    );
    if (plan != null && mounted) {
      await _save(_progress.select(plan, DateTime.now()));
    }
  }

  ({int start, int end}) _bounds(MushafEdition edition, int order) {
    final quarter = (order - 1) * 2;
    return (
      start: edition.hizbQuarterStarts[quarter],
      end: quarter + 2 < edition.hizbQuarterStarts.length
          ? edition.hizbQuarterStarts[quarter + 2]
          : edition.verses.length,
    );
  }

  ({String title, String range}) _unitLabel(
    BuildContext context,
    MushafEdition edition,
    int order,
    Map<int, JourneyTitle> titles,
  ) {
    final bounds = _bounds(edition, order);
    return journeyUnitLabel(
      context,
      edition,
      bounds.start,
      bounds.end,
      topic: titles[order],
    );
  }

  Future<void> _downloads(MushafEdition edition, {int? juz}) =>
      showJourneyDownloads(
        context,
        orders: juz == null
            ? List.generate(journeyUnitCount, (index) => index + 1)
            : List.generate(4, (index) => (juz - 1) * 4 + index + 1),
        query: (order) {
          final range = _bounds(edition, order);
          return _journeyQuery(edition, order, range.start, range.end);
        },
        label: (context, order) {
          final titles =
              ref.read(journeyPreviewTitlesProvider).asData?.value ?? const {};
          return _unitLabel(context, edition, order, titles);
        },
        selectAll: juz != null,
      );

  Future<void> _open(
    MushafEdition edition,
    int order,
    JourneyTitle? topic,
  ) async {
    await _save(_progress.openUnit(order));
    if (!mounted) return;
    final range = _bounds(edition, order);
    await Navigator.of(context).push(
      MaterialPageRoute<void>(
        builder: (_) => _JourneyReading(
          edition: edition,
          order: order,
          start: range.start,
          end: range.end,
          topic: topic,
          savedOffset: _progress.readingOffsets[order],
          onPosition: (offset) => _save(
            _progress.recordReading(
              order,
              offset,
              reachedEnd: offset >= range.end - 1,
            ),
          ),
          onComplete: () =>
              _save(_progress.completeUnit(order, DateTime.now())),
          onAnswer: (id, correct, count) => _save(
            _progress.recordAnswer(order, id, correct, questionCount: count),
          ),
          completed: _progress.completed.contains(order),
        ),
      ),
    );
  }

  void _setIndex(bool value) {
    if (value == _showIndex) return;
    if (_scroll.hasClients) _scroll.jumpTo(0);
    setState(() => _showIndex = value);
  }

  Widget _unitCard(
    MushafEdition edition,
    int order,
    Map<int, JourneyTitle> titles,
  ) {
    final label = _unitLabel(context, edition, order, titles);
    return JourneyUnitCard(
      order: order,
      title: label.title,
      range: label.range,
      completed: _progress.completed.contains(order),
      current: _progress.currentUnit == order,
      onOpen: () => _open(edition, order, titles[order]),
    );
  }

  String? _paceText(DateTime today) {
    if (_progress.isDayDone(today) && !_progress.isComplete) {
      return _label(context, 'أتممت وحدات اليوم', 'Today’s units are done');
    }
    final pace = _progress.pace(today);
    final units = journeyNumber(context, pace.units);
    return switch (pace.state) {
      JourneyPaceState.onTrack => _label(
        context,
        'أنت على الخطة',
        'You are on track',
      ),
      JourneyPaceState.behind => _label(
        context,
        'فاتتك $units من الوحدات، وستتوزع على الأيام القادمة',
        '$units units to catch up, spread over the coming days',
      ),
      JourneyPaceState.ahead => _label(
        context,
        'أنت متقدم على الخطة بـ$units من الوحدات',
        '$units units ahead of the plan',
      ),
      _ => null,
    };
  }

  Widget _progressCard(MushafEdition edition, Map<int, JourneyTitle> titles) {
    final theme = Theme.of(context);
    final accent = journeyAccent(context);
    final today = DateTime.now();
    final paused = _progress.paused != null;
    final completed = _progress.completed.length;
    final totalNumber = journeyNumber(context, journeyUnitCount);
    final completedNumber = journeyNumber(context, completed);
    final fraction = completed / journeyUnitCount;
    final percent = journeyNumber(context, (fraction * 100).floor());
    final last = _progress.currentUnit;
    final finish = _progress.estimatedFinish(today);
    final verses = _progress.versesCovered((order) {
      final range = _bounds(edition, order);
      return range.end - range.start;
    });
    final juz = _progress.completedJuz.length;
    final remaining = _progress
        .todaysUnits(today)
        .where((order) => !_progress.completed.contains(order))
        .toList();
    final resume = last != null && !_progress.completed.contains(last)
        ? last
        : remaining.firstOrNull;
    final foreground = theme.brightness == Brightness.dark
        ? const Color(0xff14392e)
        : Colors.white;
    return JourneySurface(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              SizedBox.square(
                dimension: 80,
                child: Stack(
                  fit: StackFit.expand,
                  children: [
                    CircularProgressIndicator(
                      value: fraction,
                      color: accent,
                      backgroundColor: accent.withValues(alpha: .12),
                      strokeWidth: 6,
                      strokeCap: StrokeCap.round,
                      semanticsLabel: _label(
                        context,
                        'تقدّم الرحلة',
                        'Journey progress',
                      ),
                    ),
                    Center(
                      child: Text(
                        _label(context, '$percent٪', '$percent%'),
                        style: theme.textTheme.titleMedium?.copyWith(
                          color: accent,
                          fontWeight: FontWeight.w800,
                        ),
                      ),
                    ),
                  ],
                ),
              ),
              const SizedBox(width: 18),
              Expanded(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.start,
                  children: [
                    Text(
                      _label(context, 'تقدّم رحلتك', 'Your progress'),
                      style: theme.textTheme.titleLarge?.copyWith(
                        fontWeight: FontWeight.w800,
                      ),
                    ),
                    const SizedBox(height: 3),
                    Text(
                      _label(
                        context,
                        '$completedNumber من $totalNumber وحدة مكتملة',
                        '$completedNumber of $totalNumber units completed',
                      ),
                    ),
                    const SizedBox(height: 5),
                    Text(
                      '${_planName(_progress.plan)} · ${_pace(_progress.dailyTarget)}',
                      style: theme.textTheme.labelMedium?.copyWith(
                        color: accent,
                      ),
                    ),
                  ],
                ),
              ),
            ],
          ),
          const SizedBox(height: 14),
          Text(
            _label(
              context,
              '${journeyNumber(context, verses)} آية من ${journeyNumber(context, journeyVerseCount)} · ${journeyNumber(context, juz)} جزء من ${journeyNumber(context, journeyJuzCount)}',
              '${journeyNumber(context, verses)} of ${journeyNumber(context, journeyVerseCount)} verses · ${journeyNumber(context, juz)} of ${journeyNumber(context, journeyJuzCount)} juz',
            ),
            style: theme.textTheme.bodySmall,
          ),
          if (_paceText(today) case final pace?) ...[
            const SizedBox(height: 4),
            Text(pace, style: theme.textTheme.bodySmall),
          ],
          if (finish != null) ...[
            const SizedBox(height: 4),
            Text(
              _label(
                context,
                'الانتهاء المتوقع ${MaterialLocalizations.of(context).formatMediumDate(finish)}',
                'Estimated finish ${MaterialLocalizations.of(context).formatMediumDate(finish)}',
              ),
              style: theme.textTheme.bodySmall,
            ),
          ],
          const SizedBox(height: 12),
          Wrap(
            spacing: 8,
            runSpacing: 8,
            crossAxisAlignment: WrapCrossAlignment.center,
            children: [
              if (resume != null)
                FilledButton(
                  style: FilledButton.styleFrom(
                    backgroundColor: accent,
                    foregroundColor: foreground,
                  ),
                  onPressed: () => _open(edition, resume, titles[resume]),
                  child: Text(
                    resume == last
                        ? _label(context, 'تابع آخر وحدة', 'Continue last unit')
                        : _label(context, 'واصل الرحلة', 'Continue journey'),
                  ),
                ),
              OutlinedButton(
                onPressed: _choosePlan,
                child: Text(_label(context, 'تغيير الخطة', 'Change plan')),
              ),
              if (!_progress.isComplete)
                TextButton(
                  onPressed: () => _save(
                    paused ? _progress.resume(today) : _progress.pause(today),
                  ),
                  child: Text(
                    paused
                        ? _label(context, 'استئناف الخطة', 'Resume plan')
                        : _label(context, 'إيقاف الخطة مؤقتًا', 'Pause plan'),
                  ),
                ),
            ],
          ),
          if (_progress.plan == JourneyPlan.flexible)
            DropdownButton<int>(
              value: _progress.flexibleTarget,
              isExpanded: true,
              items: [
                for (final count in {
                  1,
                  2,
                  3,
                  4,
                  _progress.flexibleTarget,
                }.toList()..sort())
                  DropdownMenuItem(value: count, child: Text(_pace(count))),
              ],
              onChanged: (count) {
                if (count != null) {
                  _save(
                    _progress.select(
                      JourneyPlan.flexible,
                      today,
                      target: count,
                    ),
                  );
                }
              },
            ),
        ],
      ),
    );
  }

  List<Widget> _overview(MushafEdition edition, Map<int, JourneyTitle> titles) {
    final started = _progress.started != null;
    final today = _progress.todaysUnits(DateTime.now());
    return [
      JourneyHero(onStart: started ? null : _choosePlan),
      const SizedBox(height: 18),
      if (started) ...[
        _progressCard(edition, titles),
        const SizedBox(height: 24),
      ],
      if (today.isNotEmpty || !started) ...[
        JourneySectionHeading(
          title: started
              ? _label(
                  context,
                  today.length == 1 ? 'وحدة اليوم' : 'وحدات اليوم',
                  today.length == 1 ? 'Today’s unit' : 'Today’s units',
                )
              : _label(context, 'تعرّف على أول وحدة', 'Explore the first unit'),
        ),
        const SizedBox(height: 10),
        for (final order in started ? today : const [1]) ...[
          _unitCard(edition, order, titles),
          const SizedBox(height: 10),
        ],
      ],
    ];
  }

  List<Widget> _index(
    MushafEdition edition,
    Map<int, JourneyTitle> titles,
    bool canDownload,
  ) => [
    JourneySectionHeading(
      title: _label(context, 'فهرس الأجزاء', 'Index by juz'),
    ),
    const SizedBox(height: 10),
    for (var juz = 1; juz <= 30; juz++) ...[
      Material(
        color: Theme.of(context).colorScheme.surfaceContainerLow,
        shape: RoundedRectangleBorder(borderRadius: BorderRadius.circular(18)),
        clipBehavior: Clip.antiAlias,
        child: ExpansionTile(
          key: PageStorageKey('journey-juz-$juz'),
          shape: const Border(),
          collapsedShape: const Border(),
          leading: Icon(
            Icons.auto_stories_outlined,
            color: journeyAccent(context),
          ),
          title: Text(
            _label(context, 'الجزء ${journeyNumber(context, juz)}', 'Juz $juz'),
            style: Theme.of(context).textTheme.titleMedium
                ?.copyWith(fontWeight: FontWeight.w700),
          ),
          childrenPadding: const EdgeInsets.fromLTRB(12, 0, 12, 12),
          children: [
            if (canDownload)
              TextButton.icon(
                onPressed: () => _downloads(edition, juz: juz),
                icon: const Icon(Icons.download_outlined),
                label: Text(_label(context, 'تنزيل الجزء', 'Download juz')),
              ),
            for (var offset = 1; offset <= 4; offset++) ...[
              _unitCard(edition, (juz - 1) * 4 + offset, titles),
              if (offset < 4) const SizedBox(height: 7),
            ],
          ],
        ),
      ),
      const SizedBox(height: 9),
    ],
  ];

  @override
  Widget build(BuildContext context) {
    final source = ref.watch(mushafEditionProvider);
    final repository = ref.watch(journeyRepositoryProvider);
    final titles =
        ref.watch(journeyPreviewTitlesProvider).asData?.value ??
        const <int, JourneyTitle>{};
    final canDownload =
        repository.configured &&
        repository.mode == JourneyVisibility.published &&
        ref.watch(journeyOfflineProvider).available;
    final downloadEdition = source.asData?.value;
    return Scaffold(
      appBar: AppBar(
        title: Text(_label(context, 'ختمة التفسير', 'Quran Tafsir Journey')),
        actions: [
          if (canDownload && downloadEdition != null)
            IconButton(
              tooltip: _label(
                context,
                'إدارة تنزيلات الرحلة',
                'Manage Journey downloads',
              ),
              onPressed: () => _downloads(downloadEdition),
              icon: const Icon(Icons.download_outlined),
            ),
        ],
      ),
      body: source.when(
        loading: () => const Center(child: CircularProgressIndicator()),
        error: (_, _) => Center(
          child: TextButton(
            onPressed: () => ref.invalidate(mushafEditionProvider),
            child: Text(
              _label(context, 'أعد تحميل المصحف', 'Reload the Mushaf'),
            ),
          ),
        ),
        data: (edition) => Center(
          child: ConstrainedBox(
            constraints: const BoxConstraints(maxWidth: 900),
            child: ListView(
              controller: _scroll,
              padding: const EdgeInsets.fromLTRB(16, 10, 16, 28),
              children: [
                Align(
                  alignment: AlignmentDirectional.centerStart,
                  child: SegmentedButton<bool>(
                    showSelectedIcon: false,
                    segments: [
                      ButtonSegment(
                        value: false,
                        label: Text(_label(context, 'رحلتي', 'My journey')),
                        icon: const Icon(Icons.route_outlined),
                      ),
                      ButtonSegment(
                        value: true,
                        label: Text(_label(context, 'كل الوحدات', 'All units')),
                        icon: const Icon(Icons.view_list_outlined),
                      ),
                    ],
                    selected: {_showIndex},
                    onSelectionChanged: (selection) =>
                        _setIndex(selection.single),
                  ),
                ),
                const SizedBox(height: 14),
                if (_showIndex)
                  ..._index(edition, titles, canDownload)
                else
                  ..._overview(edition, titles),
              ],
            ),
          ),
        ),
      ),
    );
  }
}

class _JourneyReading extends ConsumerStatefulWidget {
  const _JourneyReading({
    required this.edition,
    required this.order,
    required this.start,
    required this.end,
    required this.savedOffset,
    required this.topic,
    required this.onPosition,
    required this.onComplete,
    required this.onAnswer,
    required this.completed,
  });

  final MushafEdition edition;
  final int order;
  final int start;
  final int end;
  final int? savedOffset;
  final JourneyTitle? topic;
  final ValueChanged<int> onPosition;
  final VoidCallback onComplete;
  final void Function(String id, bool correct, int count) onAnswer;
  final bool completed;

  @override
  ConsumerState<_JourneyReading> createState() => _JourneyReadingState();
}

class _JourneyReadingState extends ConsumerState<_JourneyReading> {
  late int _offset;
  late bool _completed = widget.completed;
  late final JourneyQuery _query;

  @override
  void initState() {
    super.initState();
    _query = _journeyQuery(
      widget.edition,
      widget.order,
      widget.start,
      widget.end,
    );
    _offset = (widget.savedOffset ?? widget.start).clamp(
      widget.start,
      widget.end - 1,
    );
  }

  void _move(int offset) {
    setState(() => _offset = offset);
    widget.onPosition(offset);
  }

  @override
  Widget build(BuildContext context) {
    final verse = widget.edition.verses[_offset];
    final preferences = ref.watch(readingPreferencesProvider);
    final theme = Theme.of(context);
    final paper = paperColors(preferences.paper, theme);
    final language = Localizations.localeOf(context).languageCode;
    final surah = widget.edition.surahs[verse.ref.surah - 1];
    final unit = ref
        .watch(journeyContentProvider(_query))
        .asData
        ?.value
        ?.content;
    final label = journeyUnitLabel(
      context,
      widget.edition,
      widget.start,
      widget.end,
      topic: unit?.title ?? widget.topic,
    );
    final basmala = widget.edition.openingBasmala(
      verse.ref.surah,
      verse.ref.ayah,
    );
    final text = MushafEdition.withoutOpeningBasmala(verse.text, basmala);
    final ayah = journeyNumber(context, verse.ref.ayah);
    final position = journeyNumber(context, _offset - widget.start + 1);
    final total = journeyNumber(context, widget.end - widget.start);
    final accent = journeyAccent(context);
    return Scaffold(
      appBar: AppBar(
        title: Text(journeyUnitNumber(context, widget.order)),
        actions: [
          IconButton(
            tooltip: _label(context, 'إعدادات القراءة', 'Reading settings'),
            onPressed: () => showReadingSettings(context),
            icon: const Icon(Icons.text_fields),
          ),
        ],
      ),
      body: Center(
        child: ConstrainedBox(
          constraints: const BoxConstraints(maxWidth: 760),
          child: ListView(
            padding: const EdgeInsets.fromLTRB(16, 8, 16, 28),
            children: [
              JourneySurface(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Text(
                      _label(context, 'وحدة تفسيرية', 'Tafsir unit'),
                      style: theme.textTheme.labelLarge?.copyWith(
                        color: accent,
                        fontWeight: FontWeight.w700,
                      ),
                    ),
                    const SizedBox(height: 6),
                    Text(
                      label.title,
                      style: theme.textTheme.headlineSmall?.copyWith(
                        fontWeight: FontWeight.w800,
                      ),
                    ),
                    const SizedBox(height: 6),
                    Text(label.range, style: theme.textTheme.bodyMedium),
                  ],
                ),
              ),
              const SizedBox(height: 14),
              JourneySurface(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Row(
                      children: [
                        Icon(Icons.headphones_rounded, color: accent, size: 20),
                        const SizedBox(width: 8),
                        Expanded(
                          child: Text(
                            _label(
                              context,
                              'تلاوة آيات الوحدة',
                              'Unit recitation',
                            ),
                            style: theme.textTheme.titleMedium?.copyWith(
                              fontWeight: FontWeight.w800,
                            ),
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: 8),
                    JourneyRecitationControls(
                      edition: widget.edition,
                      start: widget.start,
                      end: widget.end,
                      unitId: journeyUnitId(widget.order),
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 14),
              JourneySurface(
                child: Column(
                  crossAxisAlignment: CrossAxisAlignment.stretch,
                  children: [
                    Row(
                      crossAxisAlignment: CrossAxisAlignment.start,
                      children: [
                        Expanded(
                          child: Text(
                            _label(
                              context,
                              '${surah.name(language)}، الآية $ayah',
                              '${surah.name(language)} · verse $ayah',
                            ),
                            style: theme.textTheme.titleMedium?.copyWith(
                              fontWeight: FontWeight.w800,
                            ),
                          ),
                        ),
                        const SizedBox(width: 8),
                        Text(
                          _label(
                            context,
                            '$position من $total',
                            '$position of $total',
                          ),
                          style: theme.textTheme.labelMedium?.copyWith(
                            color: accent,
                          ),
                        ),
                      ],
                    ),
                    const SizedBox(height: 12),
                    Container(
                      padding: const EdgeInsets.all(AppSpacing.md),
                      decoration: BoxDecoration(
                        color: paper.paper,
                        borderRadius: BorderRadius.circular(16),
                      ),
                      child: Column(
                        crossAxisAlignment: CrossAxisAlignment.stretch,
                        children: [
                          if (basmala != null)
                            DefaultTextStyle.merge(
                              style: TextStyle(color: paper.ink),
                              child: BasmalaLine(basmala),
                            ),
                          Text(
                            text,
                            textDirection: TextDirection.rtl,
                            style: theme.textTheme.headlineMedium?.copyWith(
                              fontFamily: 'AmiriQuran',
                              color: paper.ink,
                              fontSize: preferences.fontSize,
                              height: 1.85,
                            ),
                          ),
                        ],
                      ),
                    ),
                    const SizedBox(height: 12),
                    Wrap(
                      spacing: AppSpacing.sm,
                      runSpacing: AppSpacing.sm,
                      children: [
                        OutlinedButton(
                          onPressed: _offset > widget.start
                              ? () => _move(_offset - 1)
                              : null,
                          child: Text(
                            _label(context, 'الآية السابقة', 'Previous verse'),
                          ),
                        ),
                        FilledButton.tonal(
                          onPressed: _offset + 1 < widget.end
                              ? () => _move(_offset + 1)
                              : null,
                          child: Text(
                            _label(context, 'الآية التالية', 'Next verse'),
                          ),
                        ),
                      ],
                    ),
                    Wrap(
                      spacing: AppSpacing.sm,
                      children: [
                        TextButton(
                          onPressed: () => _showTafsir(verse, language),
                          child: Text(
                            _label(context, 'عرض تفسير الآية', 'Read tafsir'),
                          ),
                        ),
                        TextButton(
                          onPressed: () => GoRouter.of(context).go(
                            AppRoutes.verse(verse.ref.surah, verse.ref.ayah),
                          ),
                          child: Text(
                            _label(
                              context,
                              'فتح في المصحف',
                              'Open in Quran reader',
                            ),
                          ),
                        ),
                      ],
                    ),
                  ],
                ),
              ),
              const SizedBox(height: 24),
              JourneySectionHeading(
                title: _label(context, 'دراسة الوحدة', 'Study this unit'),
              ),
              const SizedBox(height: 10),
              JourneySurface(
                child: JourneyUnitPanel(
                  query: _query,
                  ayah: '${verse.ref.surah}:${verse.ref.ayah}',
                  completed: _completed,
                  showTitle: false,
                  onAnswer: widget.onAnswer,
                  onComplete: () {
                    setState(() => _completed = true);
                    widget.onComplete();
                  },
                ),
              ),
            ],
          ),
        ),
      ),
    );
  }

  void _showTafsir(MushafVerse verse, String language) {
    showModalBottomSheet<void>(
      context: context,
      isScrollControlled: true,
      useSafeArea: true,
      showDragHandle: true,
      builder: (context) => FractionallySizedBox(
        heightFactor: 0.8,
        child: TafsirReader(
          surah: verse.ref.surah,
          ayah: verse.ref.ayah,
          language: language,
          showManage: false,
        ),
      ),
    );
  }
}
