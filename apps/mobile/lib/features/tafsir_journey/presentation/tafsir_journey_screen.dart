import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/routing/app_routes.dart';
import '../../../core/storage/storage_providers.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_loader.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../journeys/data/journeys_store.dart';
import '../../quran/application/reading_preferences.dart';
import '../../quran/data/mushaf_edition.dart';
import '../../quran/presentation/basmala_line.dart';
import '../../quran/presentation/reading_settings_sheet.dart';
import '../../tafsir/presentation/tafsir_reader.dart';
import '../data/journey_offline.dart';
import '../data/journey_repository.dart';
import '../domain/journey_content.dart';
import '../domain/journey_progress.dart';
import '../domain/tafsir_journey_policy.dart';
import 'journey_catch_up.dart';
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
  const TafsirJourneyScreen({this.initialUnit, super.key});

  /// A unit to open at once, such as the one a link names.
  final int? initialUnit;

  @override
  ConsumerState<TafsirJourneyScreen> createState() =>
      _TafsirJourneyScreenState();
}

class _TafsirJourneyScreenState extends ConsumerState<TafsirJourneyScreen> {
  late JourneyProgress _progress;
  Future<void> _pendingWrite = Future.value();
  final _scroll = ScrollController();
  bool _showIndex = false;
  bool _openedInitial = false;

  @override
  void initState() {
    super.initState();
    _progress = loadTafsirProgress(
      ref.read(keyValueStoreProvider),
      ref.read(journeysStoreProvider),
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
    final journeys = ref.read(journeysStoreProvider);
    final write = _pendingWrite.then(
      (_) => saveTafsirProgress(store, journeys, updated),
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
                  final tint = MadarCategory.quran.colors(
                    Theme.of(context).brightness,
                  );
                  return MadarCard(
                    padding: EdgeInsets.zero,
                    color: active ? tint.background : null,
                    borderColor: active ? tint.foreground : null,
                    child: ListTile(
                      contentPadding: const EdgeInsets.symmetric(
                        horizontal: 14,
                        vertical: 4,
                      ),
                      leading: MadarRowIcon(
                        plan.fixedTarget == null
                            ? Icons.tune_rounded
                            : Icons.calendar_month_rounded,
                        category: MadarCategory.quran,
                      ),
                      title: Text(
                        _planName(plan),
                        style: const TextStyle(
                          fontSize: 15,
                          fontWeight: FontWeight.w600,
                        ),
                      ),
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
                        color: tint.foreground,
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

  JourneyUnitLabel _unitLabel(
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

  /// The unit to offer after [order] is finished: the next open unit of
  /// today, or none once today's units are done.
  int? _nextUnit(int order) {
    final today = DateTime.now();
    if (_progress.isDayDone(today)) return null;
    return _progress
        .todaysUnits(today)
        .where((unit) => unit != order && !_progress.completed.contains(unit))
        .firstOrNull;
  }

  Future<void> _open(MushafEdition edition, int order) async {
    await _save(_progress.openUnit(order));
    if (!mounted) return;
    final range = _bounds(edition, order);
    final topic = ref.read(journeyPreviewTitlesProvider).asData?.value[order];
    final next = await Navigator.of(context).push<int>(
      MaterialPageRoute<int>(
        builder: (_) => _JourneyReading(
          edition: edition,
          order: order,
          start: range.start,
          end: range.end,
          topic: topic,
          savedOffset: _progress.readingOffsets[order],
          steps: () => _progress.steps[order] ?? const {},
          onStep: (step) => _save(_progress.markStep(order, step)),
          nextUnit: () => _nextUnit(order),
          // Reaching the last verse, or answering every knowledge check,
          // completes the unit: the learner presses nothing for it.
          onPosition: (offset) => _save(
            _progress
                .recordReading(
                  order,
                  offset,
                  reachedEnd: offset >= range.end - 1,
                )
                .completeIfStudied(order, DateTime.now()),
          ),
          onPassageEnd: () => _save(
            _progress
                .recordReading(order, range.end - 1, reachedEnd: true)
                .completeIfStudied(order, DateTime.now()),
          ),
          onAnswer: (id, correct, count) => _save(
            _progress
                .recordAnswer(order, id, correct, questionCount: count)
                .completeIfStudied(order, DateTime.now()),
          ),
          completed: () => _progress.completed.contains(order),
        ),
      ),
    );
    // "Next unit" closes this unit and opens the next one of today.
    if (next != null && mounted) await _open(edition, next);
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
      opening: label.opening,
      completed: _progress.completed.contains(order),
      current: _progress.currentUnit == order,
      onOpen: () => _open(edition, order),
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

  Widget _flexibleTargets(DateTime today) => Wrap(
    spacing: 8,
    runSpacing: 8,
    children: [
      for (final count in {
        1,
        2,
        3,
        4,
        6,
        8,
        _progress.flexibleTarget,
      }.toList()..sort())
        ChoiceChip(
          label: Text(_pace(count)),
          selected: count == _progress.flexibleTarget,
          onSelected: (_) => _save(
            _progress.select(JourneyPlan.flexible, today, target: count),
          ),
        ),
    ],
  );

  Future<void> _confirmRestart() async {
    final restart = await showDialog<bool>(
      context: context,
      builder: (context) => AlertDialog(
        title: Text(_label(context, 'بدء ختمة جديدة؟', 'Start a new journey?')),
        content: Text(
          _label(
            context,
            'ستبدأ من الوحدة الأولى، وتبقى ختمتك السابقة محفوظة في سجلك على هذا الجهاز.',
            'You start again from unit 1. Your finished journey stays in your history on this device.',
          ),
        ),
        actions: [
          TextButton(
            onPressed: () => Navigator.pop(context, false),
            child: Text(_label(context, 'إلغاء', 'Cancel')),
          ),
          FilledButton(
            onPressed: () => Navigator.pop(context, true),
            child: Text(_label(context, 'ابدأ من جديد', 'Start again')),
          ),
        ],
      ),
    );
    if (restart == true && mounted) {
      await _save(_progress.restart(DateTime.now()));
    }
  }

  /// Offers the ways to catch up on missed units, without blame.
  Future<void> _catchUp(MushafEdition edition) async {
    final today = DateTime.now();
    final missed = _progress.pace(today).units;
    final usual =
        (_progress.dailyTarget - _progress.completedToday(today).length).clamp(
          0,
          journeyUnitCount,
        );
    final choice = await showJourneyCatchUp(
      context,
      missed: missed,
      today: missed + usual,
      postponedFinish: _progress.postponeFinish(today).plannedFinish,
    );
    if (!mounted || choice == null) return;
    switch (choice) {
      case JourneyCatchUp.spread:
        break;
      case JourneyCatchUp.today:
        final next = _progress.remaining.firstOrNull;
        if (next != null) await _open(edition, next);
      case JourneyCatchUp.postpone:
        await _save(_progress.postponeFinish(today));
    }
  }

  Widget _stat(String value, String label) => Expanded(
    child: Column(
      children: [
        Text(
          value,
          style: const TextStyle(
            color: Colors.white,
            fontSize: 22,
            fontWeight: FontWeight.w700,
          ),
        ),
        Text(
          label,
          style: const TextStyle(color: Color(0xDBFFFFFF), fontSize: 12.5),
        ),
      ],
    ),
  );

  Widget _finishedCard() {
    const glow = Color(0xFFEFD2A2);
    final finishedBefore = _progress.history
        .where((cycle) => cycle.completed.length == journeyUnitCount)
        .length;
    final rounds = journeyNumber(context, finishedBefore + 1);
    final started = _progress.started;
    final last = _progress.completedOn.values.fold<DateTime?>(
      null,
      (latest, day) => latest == null || day.isAfter(latest) ? day : latest,
    );
    final days = started != null && last != null
        ? last.difference(started).inDays + 1
        : null;
    final daysNumber = days == null ? '' : journeyNumber(context, days);
    final units = journeyUnitsLabel(context, journeyUnitCount);
    final answers = [
      for (final unit in _progress.answers.values) ...unit.values,
    ];
    final right = answers.where((answer) => answer).length;
    return MadarHero(
      color: const Color(0xFF2E2170),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            _label(context, 'الختمة رقم $rounds', 'Journey number $rounds'),
            textAlign: TextAlign.center,
            style: const TextStyle(
              color: glow,
              fontSize: 13,
              fontWeight: FontWeight.w700,
            ),
          ),
          const SizedBox(height: 6),
          const Icon(Icons.auto_awesome_rounded, color: glow, size: 36),
          const SizedBox(height: 8),
          Text(
            _label(
              context,
              'أتممت ختمة التفسير',
              'You finished the tafsir journey',
            ),
            textAlign: TextAlign.center,
            style: const TextStyle(
              color: Colors.white,
              fontSize: 20,
              fontWeight: FontWeight.w700,
            ),
          ),
          if (days != null) ...[
            const SizedBox(height: 4),
            Text(
              _label(
                context,
                days >= 3 && days <= 10
                    ? '$units في $daysNumber أيام'
                    : '$units في $daysNumber يومًا',
                '$units in $daysNumber ${days == 1 ? 'day' : 'days'}',
              ),
              key: const ValueKey('journey-finished-days'),
              textAlign: TextAlign.center,
              style: const TextStyle(color: Color(0xDBFFFFFF)),
            ),
          ],
          const SizedBox(height: 16),
          Row(
            children: [
              _stat(
                journeyNumber(context, journeyVerseCount),
                _label(context, 'آية', 'verses'),
              ),
              _stat(
                journeyNumber(context, journeyJuzCount),
                _label(context, 'جزءًا', 'juz'),
              ),
              if (answers.isNotEmpty)
                _stat(
                  _label(
                    context,
                    '${journeyNumber(context, right * 100 ~/ answers.length)}٪',
                    '${right * 100 ~/ answers.length}%',
                  ),
                  _label(context, 'الأسئلة', 'questions'),
                ),
            ],
          ),
          const SizedBox(height: 16),
          FilledButton(
            style: FilledButton.styleFrom(
              backgroundColor: glow,
              foregroundColor: const Color(0xff1f1650),
              minimumSize: const Size.fromHeight(50),
            ),
            onPressed: _confirmRestart,
            child: Text(
              _label(context, 'ابدأ ختمة جديدة', 'Start a new journey'),
            ),
          ),
        ],
      ),
    );
  }

  Widget _progressCard(MushafEdition edition, Map<int, JourneyTitle> titles) {
    final theme = Theme.of(context);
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
    const glow = Color(0xFFEFD2A2);
    const soft = TextStyle(color: Color(0xDBFFFFFF), fontSize: 12.5);
    final hero = MadarHero(
      color: const Color(0xFF2E2170),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Row(
            children: [
              Expanded(
                child: Text(
                  _label(context, 'تقدّم رحلتك', 'Your progress'),
                  style: const TextStyle(
                    color: glow,
                    fontSize: 13,
                    fontWeight: FontWeight.w700,
                  ),
                ),
              ),
              MadarPill(
                _pace(_progress.dailyTarget),
                background: const Color(0x33FFFFFF),
                foreground: Colors.white,
              ),
            ],
          ),
          const SizedBox(height: 8),
          Semantics(
            label: _label(context, 'تقدّم الرحلة', 'Journey progress'),
            value: _label(context, '$percent٪', '$percent%'),
            child: ExcludeSemantics(
              child: Text(
                _label(
                  context,
                  '$percent٪ من الختمة',
                  '$percent% of the journey',
                ),
                style: const TextStyle(
                  color: Colors.white,
                  fontSize: 28,
                  fontWeight: FontWeight.w700,
                  fontFeatures: [FontFeature.tabularFigures()],
                ),
              ),
            ),
          ),
          const SizedBox(height: 10),
          MadarBar(
            value: fraction,
            color: glow,
            background: const Color(0x33FFFFFF),
            height: 8,
          ),
          const SizedBox(height: 10),
          Text(
            _label(
              context,
              '$completedNumber من $totalNumber وحدة مكتملة',
              '$completedNumber of $totalNumber units completed',
            ),
            style: const TextStyle(
              color: Colors.white,
              fontSize: 14,
              fontWeight: FontWeight.w600,
            ),
          ),
          const SizedBox(height: 3),
          Text(
            journeyJoin(context, [
              _planName(_progress.plan),
              _label(
                context,
                '${journeyNumber(context, verses)} آية من ${journeyNumber(context, journeyVerseCount)}، ${journeyNumber(context, juz)} جزء من ${journeyNumber(context, journeyJuzCount)}',
                '${journeyNumber(context, verses)} of ${journeyNumber(context, journeyVerseCount)} verses · ${journeyNumber(context, juz)} of ${journeyNumber(context, journeyJuzCount)} juz',
              ),
            ]),
            style: soft,
          ),
          if (_paceText(today) case final pace?) ...[
            const SizedBox(height: 3),
            Text(pace, style: soft),
          ],
          if (finish != null) ...[
            const SizedBox(height: 3),
            Text(
              _label(
                context,
                'الانتهاء المتوقع ${MaterialLocalizations.of(context).formatMediumDate(finish)}',
                'Estimated finish ${MaterialLocalizations.of(context).formatMediumDate(finish)}',
              ),
              style: soft,
            ),
          ],
          if (_progress.pace(today).state == JourneyPaceState.behind) ...[
            const SizedBox(height: 10),
            OutlinedButton.icon(
              key: const ValueKey('journey-catch-up'),
              style: OutlinedButton.styleFrom(
                foregroundColor: Colors.white,
                side: const BorderSide(color: Color(0x66FFFFFF)),
              ),
              onPressed: () => _catchUp(edition),
              icon: const Icon(Icons.explore_outlined),
              label: Text(_label(context, 'ارجع للخطة', 'Back to the plan')),
            ),
          ],
          // One main action; changing or pausing the plan is in the menu
          // at the top.
          if (resume != null) ...[
            const SizedBox(height: 14),
            FilledButton.icon(
              style: FilledButton.styleFrom(
                backgroundColor: glow,
                foregroundColor: const Color(0xff1f1650),
                minimumSize: const Size.fromHeight(50),
              ),
              onPressed: () => _open(edition, resume),
              icon: const Icon(Icons.play_arrow_rounded),
              label: Text(
                resume == last
                    ? _label(context, 'تابع آخر وحدة', 'Continue last unit')
                    : _label(
                        context,
                        'ابدأ جلسة اليوم',
                        'Start today’s session',
                      ),
              ),
            ),
          ],
          if (paused) ...[
            const SizedBox(height: 8),
            TextButton(
              style: TextButton.styleFrom(foregroundColor: Colors.white),
              onPressed: () => _save(_progress.resume(today)),
              child: Text(_label(context, 'استئناف الخطة', 'Resume plan')),
            ),
          ],
        ],
      ),
    );
    if (_progress.plan != JourneyPlan.flexible || _progress.isComplete) {
      return hero;
    }
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        hero,
        const SizedBox(height: 12),
        MadarCard(
          child: Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              Text(
                _label(context, 'مقدارك اليومي', 'Your daily amount'),
                style: theme.textTheme.titleSmall?.copyWith(
                  fontWeight: FontWeight.w600,
                ),
              ),
              const SizedBox(height: 8),
              _flexibleTargets(today),
            ],
          ),
        ),
      ],
    );
  }

  List<Widget> _overview(MushafEdition edition, Map<int, JourneyTitle> titles) {
    final started = _progress.started != null;
    final today = _progress.todaysUnits(DateTime.now());
    return [
      // The large hero introduces the journey; once started, the progress
      // card takes its place at the top.
      if (!started) ...[
        JourneyHero(onStart: _choosePlan),
        const SizedBox(height: 18),
      ],
      if (_progress.isComplete) ...[
        _finishedCard(),
        const SizedBox(height: 18),
      ],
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

  /// The juz the learner is in: that of the unit being read, or else of the
  /// first unit not yet completed.
  int get _currentJuz {
    final current = _progress.currentUnit;
    final order = current != null && !_progress.completed.contains(current)
        ? current
        : List.generate(journeyUnitCount, (index) => index + 1).firstWhere(
            (unit) => !_progress.completed.contains(unit),
            orElse: () => 1,
          );
    return (order - 1) ~/ 4 + 1;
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
      _juzTile(edition, titles, canDownload, juz),
      const SizedBox(height: 9),
    ],
  ];

  Widget _juzTile(
    MushafEdition edition,
    Map<int, JourneyTitle> titles,
    bool canDownload,
    int juz,
  ) {
    final done = [
      for (var offset = 1; offset <= 4; offset++)
        if (_progress.completed.contains((juz - 1) * 4 + offset)) offset,
    ].length;
    final tint = MadarCategory.quran.colors(Theme.of(context).brightness);
    final doneNumber = journeyNumber(context, done);
    final four = journeyNumber(context, 4);
    return MadarCard(
      padding: EdgeInsets.zero,
      child: ExpansionTile(
        key: PageStorageKey('journey-juz-$juz'),
        shape: const Border(),
        collapsedShape: const Border(),
        tilePadding: const EdgeInsets.symmetric(horizontal: 14, vertical: 2),
        initiallyExpanded: juz == _currentJuz,
        leading: MadarRowIcon(
          done == 4 ? Icons.check_rounded : Icons.auto_stories_outlined,
          category: done > 0 ? MadarCategory.quran : null,
        ),
        title: Text(
          _label(context, 'الجزء ${journeyNumber(context, juz)}', 'Juz $juz'),
          style: const TextStyle(fontSize: 15, fontWeight: FontWeight.w600),
        ),
        subtitle: Column(
          crossAxisAlignment: CrossAxisAlignment.start,
          children: [
            Text(
              _label(
                context,
                '$doneNumber من $four وحدات مكتملة',
                '$doneNumber of $four units completed',
              ),
            ),
            const SizedBox(height: 6),
            MadarBar(
              value: done / 4,
              color: tint.foreground,
              background: tint.background,
              height: 4,
            ),
          ],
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
    );
  }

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
    if (widget.initialUnit case final unit?
        when !_openedInitial && downloadEdition != null) {
      _openedInitial = true;
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (mounted) _open(downloadEdition, unit);
      });
    }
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
          if (_progress.started != null)
            PopupMenuButton<_PlanAction>(
              tooltip: _label(context, 'خيارات الخطة', 'Plan options'),
              onSelected: (action) => switch (action) {
                _PlanAction.change => _choosePlan(),
                _PlanAction.pause => _save(_progress.pause(DateTime.now())),
                _PlanAction.resume => _save(_progress.resume(DateTime.now())),
              },
              itemBuilder: (context) => [
                PopupMenuItem(
                  value: _PlanAction.change,
                  child: Text(_label(context, 'تغيير الخطة', 'Change plan')),
                ),
                if (!_progress.isComplete)
                  _progress.paused == null
                      ? PopupMenuItem(
                          value: _PlanAction.pause,
                          child: Text(
                            _label(context, 'إيقاف الخطة مؤقتًا', 'Pause plan'),
                          ),
                        )
                      : PopupMenuItem(
                          value: _PlanAction.resume,
                          child: Text(
                            _label(context, 'استئناف الخطة', 'Resume plan'),
                          ),
                        ),
              ],
            ),
        ],
      ),
      body: source.when(
        loading: () => const Center(child: MadarLoader()),
        error: (_, _) => Center(
          child: Padding(
            padding: const EdgeInsets.all(24),
            child: Column(
              mainAxisSize: MainAxisSize.min,
              children: [
                Icon(
                  Icons.menu_book_outlined,
                  size: 40,
                  color: journeyAccent(context),
                ),
                const SizedBox(height: 12),
                Text(
                  _label(
                    context,
                    'تعذّر فتح نص المصحف على هذا الجهاز.',
                    'Could not open the Mushaf text on this device.',
                  ),
                  textAlign: TextAlign.center,
                ),
                const SizedBox(height: 12),
                FilledButton.tonalIcon(
                  onPressed: () => ref.invalidate(mushafEditionProvider),
                  icon: const Icon(Icons.refresh_rounded),
                  label: Text(
                    _label(context, 'أعد تحميل المصحف', 'Reload the Mushaf'),
                  ),
                ),
              ],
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

enum _PlanAction { change, pause, resume }

class _JourneyReading extends ConsumerStatefulWidget {
  const _JourneyReading({
    required this.edition,
    required this.order,
    required this.start,
    required this.end,
    required this.savedOffset,
    required this.topic,
    required this.steps,
    required this.onStep,
    required this.nextUnit,
    required this.onPosition,
    required this.onPassageEnd,
    required this.onAnswer,
    required this.completed,
  });

  final MushafEdition edition;
  final int order;
  final int start;
  final int end;
  final int? savedOffset;
  final JourneyTitle? topic;

  /// The unit's steps as they stand now.
  final Set<JourneyStep> Function() steps;
  final ValueChanged<JourneyStep> onStep;

  /// The unit to offer once this one is finished, if any.
  final int? Function() nextUnit;
  final ValueChanged<int> onPosition;

  /// The end of the whole passage came into view.
  final VoidCallback onPassageEnd;
  final void Function(String id, bool correct, int count) onAnswer;

  /// Whether the unit counts as studied, as it stands now.
  final bool Function() completed;

  @override
  ConsumerState<_JourneyReading> createState() => _JourneyReadingState();
}

class _JourneyReadingState extends ConsumerState<_JourneyReading> {
  late int _offset;
  late bool _completed = widget.completed();
  late final JourneyQuery _query;
  bool _passage = false;
  final _list = GlobalKey();
  final _passageEnd = GlobalKey();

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
    if (offset < widget.start || offset >= widget.end || offset == _offset) {
      return;
    }
    widget.onPosition(offset);
    setState(() {
      _offset = offset;
      _completed = widget.completed();
    });
  }

  /// Counts the passage as read once its last verse has scrolled into view.
  void _checkPassageEnd() {
    if (!_passage || widget.steps().contains(JourneyStep.read)) return;
    final end = _passageEnd.currentContext?.findRenderObject();
    final list = _list.currentContext?.findRenderObject();
    if (end is! RenderBox || list is! RenderBox || !end.attached) return;
    final bottom = list.localToGlobal(Offset(0, list.size.height)).dy;
    if (end.localToGlobal(Offset.zero).dy > bottom) return;
    widget.onPassageEnd();
    setState(() => _completed = widget.completed());
  }

  void _showPassage(bool passage) {
    setState(() => _passage = passage);
    if (passage) {
      WidgetsBinding.instance.addPostFrameCallback((_) {
        if (mounted) _checkPassageEnd();
      });
    }
  }

  void _step(JourneyStep step) {
    if (widget.steps().contains(step)) return;
    widget.onStep(step);
    setState(() {});
  }

  /// A horizontal swipe turns verses the way pages turn: towards the end of
  /// the line of reading, so right in Arabic and left in English.
  void _swipe(DragEndDetails details) {
    final velocity = details.primaryVelocity ?? 0;
    if (velocity.abs() < 250) return;
    final rtl = Directionality.of(context) == TextDirection.rtl;
    final forward = rtl ? velocity > 0 : velocity < 0;
    _move(_offset + (forward ? 1 : -1));
  }

  Widget _verseText(
    MushafVerse verse,
    ReadingPreferences preferences,
    Color ink, {
    bool showNumber = false,
  }) {
    final basmala = widget.edition.openingBasmala(
      verse.ref.surah,
      verse.ref.ayah,
    );
    final style = Theme.of(context).textTheme.headlineMedium?.copyWith(
      fontFamily: 'AmiriQuran',
      color: ink,
      fontSize: preferences.fontSize,
      height: 1.85,
    );
    final text = MushafEdition.withoutOpeningBasmala(verse.text, basmala);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        if (basmala != null)
          DefaultTextStyle.merge(
            style: TextStyle(color: ink),
            child: BasmalaLine(basmala),
          ),
        Text(
          showNumber
              ? '$text ﴿${journeyNumber(context, verse.ref.ayah)}﴾'
              : text,
          textDirection: TextDirection.rtl,
          style: style,
        ),
      ],
    );
  }

  Widget _passageView(ReadingPreferences preferences, PaperColors paper) {
    final accent = journeyAccent(context);
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        for (var index = widget.start; index < widget.end; index++)
          Material(
            color: index == _offset
                ? accent.withValues(alpha: .1)
                : Colors.transparent,
            borderRadius: BorderRadius.circular(12),
            child: InkWell(
              borderRadius: BorderRadius.circular(12),
              onTap: () => _move(index),
              child: Padding(
                padding: const EdgeInsets.symmetric(
                  horizontal: AppSpacing.sm,
                  vertical: 2,
                ),
                child: _verseText(
                  widget.edition.verses[index],
                  preferences,
                  paper.ink,
                  showNumber: true,
                ),
              ),
            ),
          ),
        SizedBox(key: _passageEnd, height: 1),
      ],
    );
  }

  Widget _nextStep(ThemeData theme) {
    final next = widget.nextUnit();
    final accent = journeyAccent(context);
    return JourneySurface(
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            next == null
                ? _label(context, 'أتممت وحدات اليوم', 'Today’s units are done')
                : _label(context, 'أحسنت، تابع رحلتك', 'Well done, keep going'),
            style: theme.textTheme.titleMedium?.copyWith(
              fontWeight: FontWeight.w800,
            ),
          ),
          const SizedBox(height: 10),
          if (next != null)
            FilledButton.icon(
              style: FilledButton.styleFrom(backgroundColor: accent),
              onPressed: () => Navigator.of(context).pop(next),
              icon: const Icon(Icons.arrow_forward_rounded),
              label: Text(
                _label(
                  context,
                  'ابدأ ${journeyUnitNumber(context, next)}',
                  'Start ${journeyUnitNumber(context, next)}',
                ),
              ),
            )
          else
            OutlinedButton(
              onPressed: () => Navigator.of(context).pop(),
              child: Text(
                _label(context, 'العودة إلى الرحلة', 'Back to the journey'),
              ),
            ),
        ],
      ),
    );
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
    final ayah = journeyNumber(context, verse.ref.ayah);
    final position = journeyNumber(context, _offset - widget.start + 1);
    final total = journeyNumber(context, widget.end - widget.start);
    final accent = journeyAccent(context);
    final last = _offset + 1 >= widget.end;
    final read = widget.steps().contains(JourneyStep.read);
    final progress = _passage
        ? (read ? 1.0 : 0.0)
        : (_offset - widget.start + 1) / (widget.end - widget.start);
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
          child: NotificationListener<ScrollUpdateNotification>(
            onNotification: (_) {
              _checkPassageEnd();
              return false;
            },
            child: ListView(
              key: _list,
              padding: const EdgeInsets.fromLTRB(16, 8, 16, 28),
              children: [
                // The session opens straight on the verses: no list of steps
                // and nothing to press to finish.
                Text(
                  label.title,
                  style: const TextStyle(
                    fontSize: 20,
                    fontWeight: FontWeight.w700,
                  ),
                ),
                const SizedBox(height: 4),
                Text(
                  label.range,
                  style: TextStyle(
                    fontSize: 13,
                    color: theme.colorScheme.onSurfaceVariant,
                  ),
                ),
                const SizedBox(height: 10),
                MadarBar(
                  value: _completed ? 1.0 : progress,
                  color: accent,
                  background: accent.withValues(alpha: .12),
                ),
                const SizedBox(height: 14),
                JourneySurface(
                  child: Column(
                    crossAxisAlignment: CrossAxisAlignment.stretch,
                    children: [
                      Align(
                        alignment: AlignmentDirectional.centerStart,
                        child: SegmentedButton<bool>(
                          showSelectedIcon: false,
                          segments: [
                            ButtonSegment(
                              value: false,
                              label: Text(
                                _label(context, 'آية آية', 'By verse'),
                              ),
                            ),
                            ButtonSegment(
                              value: true,
                              label: Text(
                                _label(
                                  context,
                                  'المقطع كاملًا',
                                  'Whole passage',
                                ),
                              ),
                            ),
                          ],
                          selected: {_passage},
                          onSelectionChanged: (selection) =>
                              _showPassage(selection.single),
                        ),
                      ),
                      const SizedBox(height: 12),
                      Row(
                        children: [
                          Expanded(
                            child: Column(
                              crossAxisAlignment: CrossAxisAlignment.start,
                              children: [
                                Text(
                                  _label(
                                    context,
                                    '${surah.name(language)}، الآية $ayah',
                                    '${surah.name(language)} · verse $ayah',
                                  ),
                                  style: theme.textTheme.titleMedium?.copyWith(
                                    fontWeight: FontWeight.w800,
                                  ),
                                ),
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
                          ),
                          const SizedBox(width: 8),
                          // One play button for the unit's recitation.
                          JourneyRecitationControls(
                            edition: widget.edition,
                            start: widget.start,
                            end: widget.end,
                            unitId: journeyUnitId(widget.order),
                            onStarted: () => _step(JourneyStep.listened),
                          ),
                        ],
                      ),
                      const SizedBox(height: 12),
                      GestureDetector(
                        key: const ValueKey('journey-verse-swipe'),
                        behavior: HitTestBehavior.opaque,
                        onHorizontalDragEnd: _passage ? null : _swipe,
                        child: Container(
                          padding: const EdgeInsets.all(AppSpacing.md),
                          decoration: BoxDecoration(
                            color: paper.paper,
                            borderRadius: BorderRadius.circular(16),
                          ),
                          child: _passage
                              ? _passageView(preferences, paper)
                              : _verseText(verse, preferences, paper.ink),
                        ),
                      ),
                      const SizedBox(height: 12),
                      if (!_passage)
                        Row(
                          children: [
                            IconButton.outlined(
                              tooltip: _label(
                                context,
                                'الآية السابقة',
                                'Previous verse',
                              ),
                              onPressed: _offset > widget.start
                                  ? () => _move(_offset - 1)
                                  : null,
                              icon: const Icon(Icons.arrow_back_rounded),
                            ),
                            const SizedBox(width: AppSpacing.sm),
                            Expanded(
                              child: FilledButton.tonal(
                                onPressed: last
                                    ? null
                                    : () => _move(_offset + 1),
                                child: Text(
                                  _label(
                                    context,
                                    'الآية التالية',
                                    'Next verse',
                                  ),
                                ),
                              ),
                            ),
                          ],
                        ),
                      if (!_completed) ...[
                        const SizedBox(height: 8),
                        Text(
                          _passage
                              ? _label(
                                  context,
                                  'تكتمل الوحدة حين تصل إلى آخر المقطع.',
                                  'The unit completes when you reach the end of the passage.',
                                )
                              : _label(
                                  context,
                                  'تكتمل الوحدة حين تصل إلى آخر آية فيها.',
                                  'The unit completes when you reach its last verse.',
                                ),
                          style: theme.textTheme.bodySmall,
                        ),
                      ],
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
                if (_completed) ...[
                  const SizedBox(height: 14),
                  _nextStep(theme),
                ],
                const SizedBox(height: 24),
                JourneySectionHeading(
                  title: _label(context, 'دراسة الوحدة', 'Study this unit'),
                ),
                const SizedBox(height: 10),
                JourneyUnitPanel(
                  query: _query,
                  ayah: '${verse.ref.surah}:${verse.ref.ayah}',
                  completed: _completed,
                  showTitle: false,
                  onAnswer: (id, correct, count) {
                    widget.onAnswer(id, correct, count);
                    setState(() => _completed = widget.completed());
                  },
                  onExplanation: () => _step(JourneyStep.explanation),
                ),
              ],
            ),
          ),
        ),
      ),
    );
  }

  void _showTafsir(MushafVerse verse, String language) {
    _step(JourneyStep.explanation);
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
