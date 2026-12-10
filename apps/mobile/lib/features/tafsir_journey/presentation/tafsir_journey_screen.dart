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
import 'journey_download_panel.dart';
import 'journey_recitation_controls.dart';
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

  @override
  void initState() {
    super.initState();
    _progress = JourneyProgress.decode(
      ref.read(keyValueStoreProvider).getString(journeyProgressKey),
    );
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

  String _planName(JourneyPlan plan) => switch (plan) {
    JourneyPlan.thirty => _label(context, '٣٠ يومًا', '30 days'),
    JourneyPlan.sixty => _label(context, '٦٠ يومًا', '60 days'),
    JourneyPlan.oneTwenty => _label(context, '١٢٠ يومًا', '120 days'),
    JourneyPlan.flexible => _label(context, 'خطة مرنة', 'Flexible pace'),
  };

  ({int start, int end}) _bounds(MushafEdition edition, int order) {
    final quarter = (order - 1) * 2;
    return (
      start: edition.hizbQuarterStarts[quarter],
      end: quarter + 2 < edition.hizbQuarterStarts.length
          ? edition.hizbQuarterStarts[quarter + 2]
          : edition.verses.length,
    );
  }

  String _range(MushafEdition edition, int order) {
    final range = _bounds(edition, order);
    final start = edition.verses[range.start].ref;
    final end = edition.verses[range.end - 1].ref;
    return '${start.surah}:${start.ayah}–${end.surah}:${end.ayah}';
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
        selectAll: juz != null,
      );

  Future<void> _open(MushafEdition edition, int order) async {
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
          savedOffset: _progress.readingOffsets[order],
          onPosition: (offset) => _save(_progress.recordReading(order, offset)),
          onComplete: () => _save(_progress.completeUnit(order)),
          completed: _progress.completed.contains(order),
        ),
      ),
    );
  }

  @override
  Widget build(BuildContext context) {
    final source = ref.watch(mushafEditionProvider);
    final repository = ref.watch(journeyRepositoryProvider);
    final canDownload =
        repository.configured &&
        repository.mode == JourneyVisibility.published &&
        ref.watch(journeyOfflineProvider).available;
    final downloadEdition = source.asData?.value;
    final today = DateTime.now();
    final finish = _progress.estimatedFinish(today);
    final date = finish == null
        ? null
        : MaterialLocalizations.of(context).formatMediumDate(finish);
    return Scaffold(
      appBar: AppBar(
        title: Text(journeyTitle(context)),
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
            constraints: const BoxConstraints(maxWidth: 820),
            child: ListView(
              padding: const EdgeInsets.all(AppSpacing.lg),
              children: [
                Text(
                  _label(
                    context,
                    'اختر وتيرة القراءة والدراسة حسب وقتك.',
                    'Choose a pace for reading and study.',
                  ),
                ),
                const SizedBox(height: AppSpacing.md),
                Wrap(
                  spacing: AppSpacing.sm,
                  runSpacing: AppSpacing.sm,
                  children: [
                    for (final plan in JourneyPlan.values)
                      ChoiceChip(
                        label: Text(_planName(plan)),
                        selected:
                            _progress.started != null && _progress.plan == plan,
                        onSelected: (chosen) {
                          if (chosen) {
                            _save(_progress.select(plan, today));
                          }
                        },
                      ),
                  ],
                ),
                if (_progress.started != null) ...[
                  if (_progress.plan == JourneyPlan.flexible)
                    DropdownButton<int>(
                      value: _progress.flexibleTarget,
                      items: [
                        for (final count in {
                          1,
                          2,
                          3,
                          4,
                          _progress.flexibleTarget,
                        }.toList()..sort())
                          DropdownMenuItem(
                            value: count,
                            child: Text(
                              _label(
                                context,
                                '$count وحدة يوميًا',
                                '$count units per day',
                              ),
                            ),
                          ),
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
                  ListTile(
                    contentPadding: EdgeInsets.zero,
                    title: Text(
                      _label(
                        context,
                        'يوم الدراسة ${_progress.studyDay(today)}',
                        'Study day ${_progress.studyDay(today)}',
                      ),
                    ),
                    subtitle: date == null
                        ? null
                        : Text(
                            _label(
                              context,
                              'الانتهاء المتوقع $date',
                              'Estimated finish $date',
                            ),
                          ),
                    trailing: TextButton(
                      onPressed: () => _save(
                        _progress.paused == null
                            ? _progress.pause(today)
                            : _progress.resume(today),
                      ),
                      child: Text(
                        _progress.paused == null
                            ? _label(context, 'إيقاف مؤقت', 'Pause')
                            : _label(context, 'استئناف الخطة', 'Resume plan'),
                      ),
                    ),
                  ),
                  if (_progress.todaysUnits.isNotEmpty)
                    Text(
                      _label(context, 'وحدات اليوم', 'Today’s units'),
                      style: Theme.of(context).textTheme.titleMedium,
                    ),
                  for (final unit in _progress.todaysUnits)
                    _unitTile(edition, unit),
                ],
                if (_progress.currentUnit case final int current)
                  Align(
                    alignment: AlignmentDirectional.centerStart,
                    child: FilledButton.tonal(
                      onPressed: () => _open(edition, current),
                      child: Text(
                        _label(
                          context,
                          'متابعة آخر وحدة',
                          'Continue last unit',
                        ),
                      ),
                    ),
                  ),
                const SizedBox(height: AppSpacing.md),
                Text(
                  _label(context, 'فهرس الأجزاء', 'Index by juz'),
                  style: Theme.of(context).textTheme.titleLarge,
                ),
                for (var juz = 1; juz <= 30; juz++)
                  ExpansionTile(
                    title: Text(_label(context, 'الجزء $juz', 'Juz $juz')),
                    children: [
                      if (canDownload)
                        TextButton.icon(
                          onPressed: () => _downloads(edition, juz: juz),
                          icon: const Icon(Icons.download_outlined),
                          label: Text(
                            _label(
                              context,
                              'تنزيل الجزء $juz',
                              'Download juz $juz',
                            ),
                          ),
                        ),
                      for (var offset = 1; offset <= 4; offset++)
                        _unitTile(edition, (juz - 1) * 4 + offset),
                    ],
                  ),
              ],
            ),
          ),
        ),
      ),
    );
  }

  Widget _unitTile(MushafEdition edition, int order) => ListTile(
    title: Text(journeyUnitId(order), textDirection: TextDirection.ltr),
    subtitle: Text(_range(edition, order), textDirection: TextDirection.ltr),
    onTap: () => _open(edition, order),
  );
}

class _JourneyReading extends ConsumerStatefulWidget {
  const _JourneyReading({
    required this.edition,
    required this.order,
    required this.start,
    required this.end,
    required this.savedOffset,
    required this.onPosition,
    required this.onComplete,
    required this.completed,
  });

  final MushafEdition edition;
  final int order;
  final int start;
  final int end;
  final int? savedOffset;
  final ValueChanged<int> onPosition;
  final VoidCallback onComplete;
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
    final paper = paperColors(preferences.paper, Theme.of(context));
    final language = Localizations.localeOf(context).languageCode;
    final surah = widget.edition.surahs[verse.ref.surah - 1];
    final basmala = widget.edition.openingBasmala(
      verse.ref.surah,
      verse.ref.ayah,
    );
    final text = MushafEdition.withoutOpeningBasmala(verse.text, basmala);
    return Scaffold(
      appBar: AppBar(
        title: Text(journeyUnitId(widget.order)),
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
            padding: const EdgeInsets.all(AppSpacing.lg),
            children: [
              Text(
                '${surah.name(language)} · ${verse.ref.ayah}',
                style: Theme.of(context).textTheme.titleLarge,
              ),
              const SizedBox(height: AppSpacing.md),
              ColoredBox(
                color: paper.paper,
                child: Padding(
                  padding: const EdgeInsets.all(AppSpacing.md),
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
                        style: Theme.of(context).textTheme.headlineMedium
                            ?.copyWith(
                              fontFamily: 'AmiriQuran',
                              color: paper.ink,
                              fontSize: preferences.fontSize,
                            ),
                      ),
                    ],
                  ),
                ),
              ),
              const SizedBox(height: AppSpacing.md),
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
                  OutlinedButton(
                    onPressed: _offset + 1 < widget.end
                        ? () => _move(_offset + 1)
                        : null,
                    child: Text(_label(context, 'الآية التالية', 'Next verse')),
                  ),
                  FilledButton.tonal(
                    onPressed: () => _showTafsir(verse, language),
                    child: Text(_label(context, 'عرض التفسير', 'Read tafsir')),
                  ),
                  TextButton(
                    onPressed: () => GoRouter.of(context)
                        .go(AppRoutes.verse(verse.ref.surah, verse.ref.ayah)),
                    child: Text(
                      _label(context, 'فتح في المصحف', 'Open in Quran reader'),
                    ),
                  ),
                ],
              ),
              const SizedBox(height: AppSpacing.lg),
              JourneyRecitationControls(
                edition: widget.edition,
                start: widget.start,
                end: widget.end,
                unitId: journeyUnitId(widget.order),
              ),
              JourneyUnitPanel(
                query: _query,
                ayah: '${verse.ref.surah}:${verse.ref.ayah}',
                completed: _completed,
                onComplete: () {
                  setState(() => _completed = true);
                  widget.onComplete();
                },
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
