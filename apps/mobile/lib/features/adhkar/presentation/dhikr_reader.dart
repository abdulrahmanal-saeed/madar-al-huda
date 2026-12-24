import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/audio/devotional_audio_button.dart';
import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../data/adhkar_catalog.dart';
import '../data/adhkar_layout.dart';
import '../data/adhkar_progress.dart';
import 'adhkar_widgets.dart';
import 'dhikr_content.dart';

class DhikrReader extends ConsumerStatefulWidget {
  const DhikrReader({required this.group, this.day, this.header, super.key});

  final DhikrGroup group;

  /// The local day the count belongs to; today when null. The remembrance
  /// after Isha keeps its evening's day past midnight.
  final DateTime? day;

  /// Shown above the remembrance, such as the choice of prayer.
  final Widget? header;

  @override
  ConsumerState<DhikrReader> createState() => _DhikrReaderState();
}

class _DhikrReaderState extends ConsumerState<DhikrReader> {
  final _scroll = ScrollController();
  late int _index;
  bool _saving = false;
  bool _groupFinished = false;

  String get _day => adhkarDayKey(widget.day ?? DateTime.now());

  @override
  void initState() {
    super.initState();
    final progress = ref.read(adhkarProgressProvider);
    final group = widget.group;
    final day = _day;
    final first = group.entries.indexWhere(
      (entry) => !progress.complete(day, group, entry),
    );
    _index = first < 0 ? 0 : first;
  }

  @override
  void dispose() {
    _scroll.dispose();
    super.dispose();
  }

  void _go(int index) {
    setState(() {
      _index = index;
      _groupFinished = false;
    });
    if (_scroll.hasClients) _scroll.jumpTo(0);
  }

  Future<void> _advance(String day, DhikrGroup group, DhikrEntry entry) async {
    if (_saving) return;
    final index = _index;
    final progress = ref.read(adhkarProgressProvider);
    if (progress.complete(day, group, entry)) return;
    setState(() => _saving = true);
    await adhkarSave(context, () async {
      await ref
          .read(adhkarProgressProvider.notifier)
          .advance(day, group, entry);
      if (!mounted ||
          index != _index ||
          !ref.read(adhkarProgressProvider).complete(day, group, entry)) {
        return;
      }
      if (index + 1 < group.entries.length) {
        _go(index + 1);
      } else {
        final result = ref.read(adhkarProgressProvider);
        setState(
          () => _groupFinished =
              result.completedInGroup(day, group) == result.groupGoal(group),
        );
      }
    }());
    if (mounted) setState(() => _saving = false);
  }

  Future<void> _advanceInList(String day, DhikrEntry entry) async {
    final group = widget.group;
    if (ref.read(adhkarProgressProvider).complete(day, group, entry)) return;
    await adhkarSave(
      context,
      ref.read(adhkarProgressProvider.notifier).advance(day, group, entry),
    );
  }

  /// Swiping a card turns to the next or previous remembrance, in the
  /// reading direction of the language.
  void _swipe(DragEndDetails details) {
    final velocity = details.primaryVelocity ?? 0;
    if (velocity.abs() < 300) return;
    final rtl = Directionality.of(context) == TextDirection.rtl;
    final forward = rtl ? velocity > 0 : velocity < 0;
    final next = _index + (forward ? 1 : -1);
    if (next >= 0 && next < widget.group.entries.length) _go(next);
  }

  /// How many of this set are done, as a bar with the numbers beside it.
  Widget _groupBar(String day, AdhkarProgress progress) {
    final group = widget.group;
    final done = progress.completedInGroup(day, group);
    final goal = progress.groupGoal(group);
    final number = decimalFormat(context.adhkarLanguage).format;
    final label = context.l10n.adhkarPosition(number(done), number(goal));
    return Row(
      key: const Key('adhkar-group-bar'),
      children: [
        Expanded(
          child: LinearProgressIndicator(
            value: goal == 0 ? 0 : done / goal,
            minHeight: 6,
            borderRadius: BorderRadius.circular(3),
            semanticsLabel: group.title.inLanguage(context.adhkarLanguage),
          ),
        ),
        const SizedBox(width: 10),
        Text(label, style: Theme.of(context).textTheme.labelMedium),
      ],
    );
  }

  Widget _list(String day) {
    final group = widget.group;
    final language = context.adhkarLanguage;
    final progress = ref.watch(adhkarProgressProvider);
    final number = decimalFormat(language).format;
    final l10n = context.l10n;
    final scheme = Theme.of(context).colorScheme;
    return ListView.builder(
      key: const Key('adhkar-list'),
      padding: const EdgeInsets.fromLTRB(12, 8, 12, 20),
      itemCount: group.entries.length + 1,
      itemBuilder: (context, row) {
        if (row == 0) {
          return Column(
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              ?widget.header,
              Padding(
                padding: const EdgeInsets.only(bottom: 12),
                child: _groupBar(day, progress),
              ),
            ],
          );
        }
        final index = row - 1;
        final entry = group.entries[index];
        final variant =
            entry.variants[progress.variantIndex(day, group, entry)];
        final count = progress.count(day, group, entry);
        final complete = count == variant.goal;
        return Card(
          key: ValueKey('adhkar-list-${entry.id}'),
          margin: const EdgeInsets.only(bottom: 12),
          color: complete ? scheme.surfaceContainerLow : null,
          child: Padding(
            padding: const EdgeInsets.all(12),
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                Text(
                  '${number(index + 1)}${context.labelSeparator}${entry.title.inLanguage(language)}',
                  style: Theme.of(context).textTheme.titleMedium,
                ),
                const SizedBox(height: 8),
                DhikrContent(
                  key: ValueKey('list:${entry.id}:${variant.hadith}'),
                  hadith: variant.hadith,
                  entry: entry,
                  period: group.id,
                ),
                const SizedBox(height: 8),
                FilledButton.tonalIcon(
                  key: ValueKey('adhkar-count-${entry.id}'),
                  onPressed: complete ? null : () => _advanceInList(day, entry),
                  icon: Icon(complete ? Icons.check : Icons.touch_app_outlined),
                  label: Text(
                    complete
                        ? l10n.adhkarCompleted
                        : l10n.adhkarPosition(
                            number(count),
                            number(variant.goal),
                          ),
                  ),
                ),
              ],
            ),
          ),
        );
      },
    );
  }

  @override
  Widget build(BuildContext context) {
    final group = widget.group;
    if (ref.watch(adhkarLayoutProvider(AdhkarLayoutScope.adhkar)) ==
        AdhkarLayout.list) {
      return AdhkarPage(
        title: group.title.inLanguage(context.adhkarLanguage),
        actions: const [AdhkarLayoutButton(scope: AdhkarLayoutScope.adhkar)],
        body: _list(_day),
      );
    }
    final entry = group.entries[_index];
    final day = _day;
    final language = context.adhkarLanguage;
    final progress = ref.watch(adhkarProgressProvider);
    final controller = ref.read(adhkarProgressProvider.notifier);
    final option = progress.variantIndex(day, group, entry);
    final variant = entry.variants[option];
    final savedKey = entry.savedKey(variant);
    final saved = progress.saved.contains(savedKey);
    final shownCount = progress.count(day, group, entry);
    final complete = shownCount == variant.goal;
    final step = variant.steps.isEmpty ? null : variant.stepAt(shownCount);
    final number = decimalFormat(language).format;
    final l10n = context.l10n;
    return AdhkarPage(
      title: entry.title.inLanguage(language),
      actions: [
        const AdhkarLayoutButton(scope: AdhkarLayoutScope.adhkar),
        if (variant.recording case final recording?)
          DevotionalAudioButton(
            recording: recording,
            title: entry.title.inLanguage(language),
          ),
        IconButton(
          tooltip: saved ? l10n.adhkarRemoveFavorite : l10n.adhkarAddFavorite,
          icon: Icon(saved ? Icons.favorite : Icons.favorite_border),
          onPressed: () => adhkarSave(
            context,
            controller.setSaved(savedKey, selected: !saved),
          ),
        ),
      ],
      body: GestureDetector(
        onHorizontalDragEnd: _swipe,
        child: ListView(
          controller: _scroll,
          padding: const EdgeInsets.fromLTRB(16, 8, 16, 16),
          children: [
            ?widget.header,
            Text(
              '${group.title.inLanguage(language)}${context.labelSeparator}${l10n.adhkarPosition(number(_index + 1), number(group.entries.length))}',
              style: Theme.of(context).textTheme.bodyMedium,
            ),
            const SizedBox(height: 8),
            _groupBar(day, progress),
            const SizedBox(height: 14),
            if (entry.variants.length > 1)
              DropdownButton<int>(
                isExpanded: true,
                value: option,
                items: [
                  for (var i = 0; i < entry.variants.length; i++)
                    DropdownMenuItem(
                      value: i,
                      child: Text(
                        l10n.adhkarVariant(
                          entry.variants[i].steps
                              .map((step) => number(step.count))
                              .join(context.labelSeparator),
                        ),
                      ),
                    ),
                ],
                onChanged: (value) {
                  if (value != null) {
                    adhkarSave(
                      context,
                      controller.chooseVariant(day, group, entry, value),
                    );
                  }
                },
              ),
            const SizedBox(height: 10),
            DhikrContent(
              key: ValueKey('${entry.id}:${variant.hadith}'),
              hadith: variant.hadith,
              entry: entry,
              period: group.id,
            ),
            const SizedBox(height: 14),
            if (_groupFinished)
              Semantics(
                liveRegion: true,
                child: Text(
                  language == 'ar'
                      ? 'تمت مجموعة الأذكار'
                      : 'Remembrance group complete',
                  textAlign: TextAlign.center,
                ),
              ),
          ],
        ),
      ),
      bottomNavigationBar: SafeArea(
        child: Padding(
          padding: const EdgeInsets.symmetric(horizontal: 14, vertical: 4),
          child: Column(
            mainAxisSize: MainAxisSize.min,
            crossAxisAlignment: CrossAxisAlignment.stretch,
            children: [
              if (step != null)
                Padding(
                  padding: const EdgeInsets.only(bottom: 6),
                  child: Text(
                    l10n.adhkarRepetitionTarget(
                      _stepPhrase(context, step.unit, entry),
                      step.count,
                      number(step.count),
                    ),
                    textAlign: TextAlign.start,
                    style: Theme.of(context).textTheme.titleSmall,
                  ),
                ),
              Row(
                children: [
                  if (step != null) ...[
                    Semantics(
                      liveRegion: true,
                      label: l10n.adhkarPosition(
                        number(shownCount),
                        number(variant.goal),
                      ),
                      child: SizedBox.square(
                        dimension: 68,
                        child: InkWell(
                          borderRadius: BorderRadius.circular(42),
                          onTap: complete || _saving
                              ? null
                              : () => _advance(day, group, entry),
                          child: CircleAvatar(
                            backgroundColor: Theme.of(context)
                                .colorScheme
                                .surfaceContainerHighest,
                            child: Text(
                              number(shownCount),
                              style: Theme.of(context).textTheme.headlineMedium
                                  ?.copyWith(
                                    color: Theme.of(context)
                                        .colorScheme
                                        .primary,
                                  ),
                            ),
                          ),
                        ),
                      ),
                    ),
                    const SizedBox(width: 12),
                  ],
                  Expanded(
                    child: FilledButton(
                      style: FilledButton.styleFrom(
                        minimumSize: const Size(0, 62),
                      ),
                      onPressed: complete || _saving
                          ? null
                          : () => _advance(day, group, entry),
                      child: Text(
                        complete
                            ? l10n.adhkarCompleted
                            : step == null
                            ? l10n.adhkarMarkRead
                            : _counterLabel(context, step.unit),
                      ),
                    ),
                  ),
                ],
              ),
              OverflowBar(
                alignment: MainAxisAlignment.spaceBetween,
                overflowAlignment: OverflowBarAlignment.center,
                children: [
                  TextButton.icon(
                    onPressed: _index > 0 ? () => _go(_index - 1) : null,
                    icon: const Icon(Icons.arrow_back),
                    label: Text(l10n.adhkarPrevious),
                  ),
                  if (shownCount > 0)
                    TextButton(
                      onPressed: () => adhkarSave(
                        context,
                        controller.reset(day, group, entry),
                      ),
                      child: Text(l10n.adhkarReset),
                    ),
                  if (_index + 1 < group.entries.length)
                    TextButton.icon(
                      onPressed: () => _go(_index + 1),
                      label: Text(l10n.adhkarNext),
                      icon: const Icon(Icons.arrow_forward),
                    )
                  else
                    TextButton(
                      onPressed: () => Navigator.of(context).pop(),
                      child: Text(l10n.adhkarReturnToToday),
                    ),
                ],
              ),
            ],
          ),
        ),
      ),
    );
  }

  String _stepPhrase(BuildContext context, String unit, DhikrEntry entry) {
    final language = context.adhkarLanguage;
    final wording = (language == 'ar' ? entry.wording : entry.meaning)
        ?.trim()
        .replaceFirst(RegExp(r'[.۔]+$'), '');
    final entryPhrase =
        wording != null &&
            wording.isNotEmpty &&
            wording.length <= 48 &&
            !wording.contains('\n')
        ? wording
        : entry.title.inLanguage(language);
    final l10n = context.l10n;
    return switch (unit) {
      'seeking_forgiveness' => l10n.adhkarIstighfarPhrase,
      'tasbih' => l10n.adhkarTasbihPhrase,
      'tahmid' => l10n.adhkarTahmidPhrase,
      'takbir' => l10n.adhkarTakbirPhrase,
      'closing_tahlil' => l10n.adhkarTahlilPhrase,
      'each_surah' => l10n.adhkarEachSurahPhrase,
      'full_recitation_and_wiping_cycle' => l10n.adhkarWipingPhrase,
      _ => entryPhrase,
    };
  }

  String _counterLabel(BuildContext context, String unit) {
    final l10n = context.l10n;
    return switch (unit) {
      'tasbih' => l10n.adhkarTasbih,
      'tahmid' => l10n.adhkarTahmid,
      'takbir' => l10n.adhkarTakbir,
      'closing_tahlil' => l10n.adhkarTahlil,
      'seeking_forgiveness' => l10n.adhkarIstighfar,
      'each_surah' => l10n.adhkarThreeSurahCycle,
      'full_recitation_and_wiping_cycle' => l10n.adhkarBedtimeCycle,
      _ => l10n.adhkarCountOnce,
    };
  }
}
