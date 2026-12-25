import 'package:flutter_riverpod/flutter_riverpod.dart';
import 'package:go_router/go_router.dart';
import 'package:material_ui/material_ui.dart';

import '../../../core/localization/l10n_extension.dart';
import '../../../core/localization/numbers.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/storage/storage_providers.dart';
import '../../../core/theme/app_look.dart';
import '../../../core/theme/app_tokens.dart';
import '../../../core/widgets/madar_surfaces.dart';
import '../../../core/widgets/responsive_content.dart';
import '../../quran/data/mushaf_edition.dart';
import '../application/journeys_catalog.dart';
import '../data/journey_calendar_store.dart';
import '../data/journey_reading.dart';
import '../data/journey_text_scale.dart';
import '../data/journeys_store.dart';
import '../data/remote_journeys.dart';
import '../domain/journey_calendar.dart';
import '../domain/journey_definition.dart';
import '../domain/journey_enrollment.dart';
import '../domain/journey_pacing.dart';
import '../domain/journey_schedule.dart';
import 'journey_blocks.dart';
import 'journey_calendar_labels.dart';
import 'journey_download_card.dart';
import 'journey_lesson_view.dart';
import 'journey_sections.dart';
import 'journeys_screens.dart';

String _language(BuildContext context) =>
    Localizations.localeOf(context).languageCode;

/// The journey's entry and this device's progress in it, read on each build
/// so a session marked done shows at once.
({JourneyEntry entry, JourneyEnrollment enrollment})? _read(
  WidgetRef ref,
  String journeyId,
) {
  ref.watch(journeyProgressVersionProvider);
  final entry = ref
      .watch(journeyCatalogProvider)
      .where((entry) => entry.id == journeyId)
      .firstOrNull;
  if (entry == null) return null;
  final enrollment =
      entry.enrollment(
        ref.read(keyValueStoreProvider),
        ref.read(journeysStoreProvider),
      ) ??
      JourneyEnrollment(journeyId: journeyId);
  return (entry: entry, enrollment: enrollment);
}

JourneySchedule _schedule(
  WidgetRef ref,
  JourneyDefinition definition,
  JourneyEnrollment enrollment,
) => JourneySchedule.build(
  definition,
  enrollment,
  now: DateTime.now(),
  calendar: ref.watch(journeyCalendarProvider),
  maghribOn: ref.watch(journeyMaghribProvider),
);

/// Where a month's first day came from, under the date.
String _datesNote(BuildContext context, JourneyDateSource s) => switch (s) {
  JourneyDateSource.expected => journeyCopy(
    context,
    'هذا التاريخ بالحساب، وقد يتقدم أو يتأخر يومًا حسب رؤية الهلال في بلدك.',
    'This date is calculated and may move by a day with the moon sighting '
        'where you live.',
  ),
  JourneyDateSource.announced => journeyCopy(
    context,
    'هذا التاريخ كما أعلنه مدار الهدى.',
    'This is the date Madar Al-Huda announced.',
  ),
  _ => journeyCopy(
    context,
    'عدّلته ليوافق بلدك.',
    'You adjusted it to match where you live.',
  ),
};

Widget _missing(BuildContext context) => Scaffold(
  appBar: AppBar(title: Text(journeysTitle(context))),
  body: Center(
    child: Text(
      journeyCopy(
        context,
        'هذه الرحلة غير متاحة.',
        'This journey is not available.',
      ),
      key: const ValueKey('journey-missing'),
    ),
  ),
);

/// Every session of a journey the owner released from the dashboard, by
/// phase, with where each stands today. A calendar journey such as Ramadan
/// shows each session's day, a countdown before the first one, today's
/// session on top and the earlier days that can still be caught up.
class JourneyPlanScreen extends ConsumerWidget {
  const JourneyPlanScreen({required this.journeyId, super.key});

  final String journeyId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final read = _read(ref, journeyId);
    if (read == null) return _missing(context);
    final definition = read.entry.definition;
    final enrollment = read.enrollment;
    final schedule = _schedule(ref, definition, enrollment);
    final summary = summarizeJourney(
      read.entry,
      enrollment.started == null ? null : enrollment,
      today: DateTime.now(),
      calendar: ref.watch(journeyCalendarProvider),
      maghribOn: ref.watch(journeyMaghribProvider),
    );
    final language = _language(context);
    final today = schedule.due;
    final catchUp = schedule.catchUp(DateTime.now());
    // What is listed under «Earlier days» is not listed again in its phase.
    final earlier = {for (final slot in catchUp) slot.id};
    final calendar = schedule.hijriYear != null;
    // A long journey through the Qur'an folds every surah, short ones too.
    final bySurah =
        schedule.slots.length > 30 &&
        schedule.slots.every((slot) => _surahOf(slot.id) != null);
    final current = schedule.slots
        .where(
          (slot) =>
              !earlier.contains(slot.id) &&
              (slot.state == JourneySlotState.due ||
                  slot.state == JourneySlotState.open),
        )
        .firstOrNull;
    final phases = [
      for (final (index, phase) in definition.phases.indexed)
        (
          index: index,
          phase: phase,
          slots: [
            for (final slot in schedule.slots)
              if (slot.phaseId == phase.id && !earlier.contains(slot.id)) slot,
          ],
        ),
    ];
    return Scaffold(
      appBar: AppBar(title: Text(definition.title.of(language))),
      body: ListView(
        key: ValueKey('journey-plan-${definition.id}'),
        padding: const EdgeInsets.symmetric(vertical: AppSpacing.lg),
        children: [
          ResponsiveContent(
            child: Column(
              crossAxisAlignment: CrossAxisAlignment.stretch,
              children: [
                _StatusCard(summary: summary),
                Padding(
                  padding: const EdgeInsets.only(top: AppSpacing.sm),
                  child: JourneyDownloadCard(journeyId: definition.id),
                ),
                if (today.isNotEmpty) ...[
                  const SizedBox(height: AppSpacing.lg),
                  _Heading(
                    journeyCopy(context, 'جلسة اليوم', 'Today’s session'),
                  ),
                  for (final slot in today)
                    _SlotTile(journeyId: definition.id, slot: slot),
                ],
                if (catchUp.isNotEmpty) ...[
                  const SizedBox(height: AppSpacing.lg),
                  _Heading(
                    journeyCopy(context, 'جلسات أيام سابقة', 'Earlier days'),
                    note: journeyCopy(
                      context,
                      'اقرأها متى تيسّر لك، لا شيء يفوتك.',
                      'Read them whenever you like; nothing is lost.',
                    ),
                  ),
                  for (final slot in catchUp)
                    _SlotTile(journeyId: definition.id, slot: slot),
                ],
                for (final (:index, :phase, :slots) in phases)
                  if (slots.isNotEmpty) ...[
                    // A phase that is one surah is named by its fold; a
                    // heading above it would say the name twice.
                    if (bySurah && _isOneSurah(slots)) ...[
                      if (phase == phases.first.phase)
                        const SizedBox(height: AppSpacing.lg),
                    ] else ...[
                      const SizedBox(height: AppSpacing.lg),
                      _Heading(journeyPhaseTitle(context, phase, index)),
                    ],
                    if (bySurah)
                      _SurahFolds(
                        journeyId: definition.id,
                        slots: slots,
                        current: current,
                      )
                    else
                      for (final slot in slots)
                        _SlotTile(journeyId: definition.id, slot: slot),
                  ],
                if (calendar) ...[
                  const SizedBox(height: AppSpacing.lg),
                  _DatesCard(schedule: schedule),
                ],
              ],
            ),
          ),
        ],
      ),
    );
  }
}

/// A session of a journey through the Qur'an carries its surah in its id,
/// as in «S002-05».
final _surahSession = RegExp(r'^S(\d{3})-');

int? _surahOf(String session) {
  final match = _surahSession.firstMatch(session);
  final number = match == null ? 0 : int.parse(match[1]!);
  return number < 1 || number > 114 ? null : number;
}

bool _isOneSurah(List<JourneySlot> slots) =>
    slots.map((slot) => _surahOf(slot.id)).toSet().length == 1;

/// The sessions of a phase folded under their surahs, with the surah being
/// read left open.
class _SurahFolds extends ConsumerWidget {
  const _SurahFolds({
    required this.journeyId,
    required this.slots,
    required this.current,
  });

  final String journeyId;
  final List<JourneySlot> slots;
  final JourneySlot? current;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final surahs = <int, List<JourneySlot>>{};
    for (final slot in slots) {
      (surahs[_surahOf(slot.id)!] ??= []).add(slot);
    }
    final language = _language(context);
    final number = decimalFormat(language).format;
    final edition = ref.watch(mushafEditionProvider).value;
    return Column(
      crossAxisAlignment: CrossAxisAlignment.stretch,
      children: [
        for (final MapEntry(key: surah, value: list) in surahs.entries)
          Card(
            margin: const EdgeInsets.symmetric(vertical: 3),
            elevation: 0,
            color: Theme.of(context).colorScheme.surfaceContainerLow,
            clipBehavior: Clip.antiAlias,
            shape: RoundedRectangleBorder(borderRadius: context.corners(16)),
            child: ExpansionTile(
              key: PageStorageKey('journey-surah-$surah'),
              shape: const Border(),
              collapsedShape: const Border(),
              initiallyExpanded: list.contains(current),
              childrenPadding: const EdgeInsets.symmetric(horizontal: 6),
              title: Text(
                journeyCopy(context, 'سورة ', 'Surah ') +
                    (edition != null && surah <= edition.surahs.length
                        ? edition.surahs[surah - 1].name(language)
                        : number(surah)),
              ),
              subtitle: Text(
                journeyCopy(
                  context,
                  '${number(list.where((s) => s.state == JourneySlotState.done).length)} من ${number(list.length)}',
                  '${number(list.where((s) => s.state == JourneySlotState.done).length)} of ${number(list.length)}',
                ),
              ),
              children: [
                for (final slot in list)
                  _SlotTile(journeyId: journeyId, slot: slot),
              ],
            ),
          ),
      ],
    );
  }
}

class _Heading extends StatelessWidget {
  const _Heading(this.text, {this.note});
  final String text;
  final String? note;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    return Padding(
      padding: const EdgeInsets.only(bottom: AppSpacing.xs),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Text(
            text,
            style: theme.textTheme.titleMedium?.copyWith(
              fontWeight: FontWeight.w800,
            ),
          ),
          if (note != null)
            Text(
              note!,
              style: theme.textTheme.bodySmall?.copyWith(
                color: theme.colorScheme.onSurfaceVariant,
              ),
            ),
        ],
      ),
    );
  }
}

/// Where the learner stands: the countdown or today's place on the
/// calendar, and how many sessions are done.
class _StatusCard extends StatelessWidget {
  const _StatusCard({required this.summary});
  final JourneySummary summary;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final definition = summary.definition;
    final tint = journeyTint(context, definition.category);
    final line = journeyCalendarLine(context, summary);
    return MadarCard(
      key: const ValueKey('journey-plan-status'),
      color: Color.alphaBlend(
        tint.withValues(alpha: .08),
        theme.colorScheme.surface,
      ),
      padding: const EdgeInsets.all(AppSpacing.lg),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.start,
        children: [
          Row(
            children: [
              Icon(journeyIcon(definition), color: tint, size: 28),
              const SizedBox(width: AppSpacing.sm),
              Expanded(
                child: Text(
                  line ?? journeyStateLabel(context, summary.state),
                  key: const ValueKey('journey-plan-line'),
                  style: theme.textTheme.titleMedium?.copyWith(
                    fontWeight: FontWeight.w800,
                    color: tint,
                  ),
                ),
              ),
            ],
          ),
          const SizedBox(height: AppSpacing.sm),
          Text(
            journeyProgressLabel(context, summary),
            style: theme.textTheme.headlineSmall,
          ),
          const SizedBox(height: AppSpacing.xs),
          MadarBar(value: summary.fraction, color: tint),
        ],
      ),
    );
  }
}

IconData _stateIcon(JourneySlotState state) => switch (state) {
  JourneySlotState.done => Icons.check_circle_rounded,
  JourneySlotState.due => Icons.play_circle_fill_rounded,
  JourneySlotState.open => Icons.play_circle_outline_rounded,
  JourneySlotState.upcoming => Icons.schedule_rounded,
  JourneySlotState.locked => Icons.lock_outline_rounded,
  JourneySlotState.skipped => Icons.remove_circle_outline_rounded,
};

/// One session in the list: its title, its day on a calendar journey and
/// where it stands. Sessions whose time has not come, locked ones and ones
/// that do not apply this year do not open.
class _SlotTile extends StatelessWidget {
  const _SlotTile({required this.journeyId, required this.slot});
  final String journeyId;
  final JourneySlot slot;

  @override
  Widget build(BuildContext context) {
    final theme = Theme.of(context);
    final scheme = theme.colorScheme;
    final language = _language(context);
    final opens = switch (slot.state) {
      JourneySlotState.done ||
      JourneySlotState.due ||
      JourneySlotState.open => true,
      _ => false,
    };
    final title =
        slot.session.title?.of(language) ??
        journeyCopy(context, 'جلسة', 'Session');
    final details = [
      if (slot.day case final day?) journeyDayLabel(context, day),
      if (slot.session.minutes case final minutes?)
        journeyCopy(
          context,
          '${decimalFormat(language).format(minutes)} دقيقة',
          '${decimalFormat(language).format(minutes)} min',
        ),
      if (slot.state == JourneySlotState.skipped && !slot.mayNotApply)
        journeyCopy(context, 'لا تنطبق هذا العام', 'Not this year')
      else if (slot.mayNotApply)
        journeyCopy(
          context,
          'إن كان الشهر ثلاثين يومًا',
          'If the month has thirty days',
        ),
      if (slot.state == JourneySlotState.locked)
        journeyCopy(context, 'بعد الجلسة السابقة', 'After the earlier session'),
    ];
    final color = switch (slot.state) {
      JourneySlotState.done => scheme.primary,
      JourneySlotState.due => scheme.secondary,
      _ => scheme.onSurfaceVariant,
    };
    return Card(
      key: ValueKey('journey-slot-${slot.id}'),
      margin: const EdgeInsets.symmetric(vertical: 3),
      elevation: 0,
      color: slot.state == JourneySlotState.due
          ? scheme.secondaryContainer.withValues(alpha: .45)
          : scheme.surfaceContainerLow,
      shape: RoundedRectangleBorder(borderRadius: context.corners(16)),
      child: Theme(
        // A session that cannot open yet is still there to be read.
        data: Theme.of(context)
            .copyWith(disabledColor: scheme.onSurfaceVariant),
        child: ListTile(
          enabled: opens,
          leading: Icon(_stateIcon(slot.state), color: color),
          title: Text(title, maxLines: 2, overflow: TextOverflow.ellipsis),
          subtitle: details.isEmpty
              ? null
              : Text(joinLabels(language, details), maxLines: 2),
          trailing: opens
              ? const Icon(Icons.chevron_right_rounded, semanticLabel: '')
              : null,
          onTap: opens
              ? () => context.push(AppRoutes.journeySession(journeyId, slot.id))
              : null,
        ),
      ),
    );
  }
}

/// The month's dates as the app expects them, with the learner's way to
/// move them a day to match where they live. The correction is kept for
/// this Hijri year only.
class _DatesCard extends ConsumerWidget {
  const _DatesCard({required this.schedule});
  final JourneySchedule schedule;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final theme = Theme.of(context);
    final year = schedule.hijriYear!;
    final event = schedule.slots
        .map((slot) => slot.session.anchor?.event)
        .whereType<JourneyCalendarEvent>()
        .firstOrNull;
    if (event == null) return const SizedBox.shrink();
    final calendar = ref.watch(journeyCalendarProvider);
    final dates = calendar.month(year, event.month);
    if (dates == null) return const SizedBox.shrink();
    final correction =
        calendar.corrections[JourneyCalendar.key(year, event.month)] ??
        const JourneyMonthCorrection();
    final name = journeyEventName(
      context,
      event == JourneyCalendarEvent.eidAlFitr
          ? JourneyCalendarEvent.ramadanStart
          : event,
    );
    final number = decimalFormat(_language(context)).format;
    Future<void> save(JourneyMonthCorrection next) => ref
        .read(journeyCalendarProvider.notifier)
        .correct(year, event.month, next);
    return MadarCard(
      key: const ValueKey('journey-dates'),
      padding: const EdgeInsets.all(AppSpacing.lg),
      child: Column(
        crossAxisAlignment: CrossAxisAlignment.stretch,
        children: [
          Text(
            journeyCopy(context, 'التواريخ', 'Dates'),
            style: theme.textTheme.titleMedium?.copyWith(
              fontWeight: FontWeight.w800,
            ),
          ),
          const SizedBox(height: AppSpacing.xs),
          Text(
            journeyCopy(
              context,
              'أول $name: ${journeyDayLabel(context, dates.start)}. '
                  '${_datesNote(context, dates.source)}',
              'First day of $name: ${journeyDayLabel(context, dates.start)}. '
                  '${_datesNote(context, dates.source)}',
            ),
            style: theme.textTheme.bodyMedium,
          ),
          const SizedBox(height: AppSpacing.md),
          SegmentedButton<int>(
            key: const ValueKey('journey-dates-shift'),
            showSelectedIcon: false,
            segments: [
              ButtonSegment(
                value: -1,
                label: Text(journeyCopy(context, 'قبله بيوم', 'A day early')),
              ),
              ButtonSegment(
                value: 0,
                label: Text(journeyCopy(context, 'كما هو', 'As calculated')),
              ),
              ButtonSegment(
                value: 1,
                label: Text(journeyCopy(context, 'بعده بيوم', 'A day later')),
              ),
            ],
            selected: {correction.shiftDays},
            onSelectionChanged: (value) => save(
              JourneyMonthCorrection(
                shiftDays: value.single,
                length: correction.length,
              ),
            ),
          ),
          const SizedBox(height: AppSpacing.sm),
          SegmentedButton<int>(
            key: const ValueKey('journey-dates-length'),
            showSelectedIcon: false,
            segments: [
              ButtonSegment(
                value: 0,
                label: Text(journeyCopy(context, 'لم يُعلن', 'Not known')),
              ),
              ButtonSegment(
                value: 29,
                label: Text(
                  journeyCopy(
                    context,
                    '${number(29)} يومًا',
                    '${number(29)} days',
                  ),
                ),
              ),
              ButtonSegment(
                value: 30,
                label: Text(
                  journeyCopy(
                    context,
                    '${number(30)} يومًا',
                    '${number(30)} days',
                  ),
                ),
              ),
            ],
            selected: {correction.length ?? 0},
            onSelectionChanged: (value) => save(
              JourneyMonthCorrection(
                shiftDays: correction.shiftDays,
                length: value.single == 0 ? null : value.single,
              ),
            ),
          ),
        ],
      ),
    );
  }
}

/// One session on a single page: its day, its reviewed words and the
/// records it points to, then the way to mark it done. A session whose time
/// has not come, or that waits for an earlier one, says so and shows
/// nothing else.
class JourneySessionScreen extends ConsumerWidget {
  const JourneySessionScreen({
    required this.journeyId,
    required this.sessionId,
    super.key,
  });

  final String journeyId;
  final String sessionId;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final read = _read(ref, journeyId);
    if (read == null) return _missing(context);
    final definition = read.entry.definition;
    final schedule = _schedule(ref, definition, read.enrollment);
    final slot = schedule.slot(sessionId);
    if (slot == null) return _missing(context);
    final theme = Theme.of(context);
    final language = _language(context);
    final title =
        slot.session.title?.of(language) ??
        journeyCopy(context, 'جلسة', 'Session');
    final waiting = switch (slot.state) {
      JourneySlotState.upcoming => journeyCopy(
        context,
        slot.day == null
            ? 'تفتح هذه الجلسة لاحقًا.'
            : 'تفتح هذه الجلسة ${journeyDayLabel(context, slot.day!)}.',
        slot.day == null
            ? 'This session opens later.'
            : 'This session opens on ${journeyDayLabel(context, slot.day!)}.',
      ),
      JourneySlotState.locked => journeyCopy(
        context,
        'تفتح هذه الجلسة بعد إتمام الجلسة التي قبلها.',
        'This session opens after the one before it.',
      ),
      JourneySlotState.skipped => journeyCopy(
        context,
        'هذه الجلسة لا تنطبق هذا العام.',
        'This session does not apply this year.',
      ),
      _ => null,
    };
    final content = waiting == null
        ? ref.watch(
            journeySessionContentProvider((
              journeyId: journeyId,
              sessionId: sessionId,
            )),
          )
        : null;
    // With a finished lesson the lesson's own title is the page's one
    // title: the bar names the journey and the lesson adds the session's
    // place in it, so nothing is said twice.
    final hasLesson = content?.asData?.value?.lesson(language) != null;
    final journeyName = definition.title.of(language);
    final number = definition.sessions.indexWhere((s) => s.id == sessionId) + 1;
    final placement = context.l10n.lessonSessionContext(
      journeyName,
      localizedDigits('$number', language),
    );
    final savedPictures =
        ref.watch(journeySavedPicturesProvider(journeyId)).asData?.value ??
        const <String, Uri>{};
    final scale = ref.watch(journeyTextScaleProvider);
    final media = MediaQuery.of(context);
    return Scaffold(
      appBar: AppBar(
        title: Text(hasLesson ? journeyName : title),
        actions: const [_TextSizeButton()],
      ),
      body: _Scaled(
        scale: scale,
        media: media,
        child: ListView(
          key: ValueKey('journey-session-$sessionId'),
          padding: const EdgeInsets.symmetric(vertical: AppSpacing.lg),
          children: [
            ResponsiveContent(
              child: Column(
                crossAxisAlignment: CrossAxisAlignment.stretch,
                children: [
                  if (!hasLesson)
                    Text(
                      title,
                      style: theme.textTheme.headlineSmall?.copyWith(
                        fontWeight: FontWeight.w800,
                      ),
                    ),
                  if (slot.day case final day?)
                    Text(
                      journeyDayLabel(context, day),
                      style: theme.textTheme.bodyMedium?.copyWith(
                        color: theme.colorScheme.onSurfaceVariant,
                      ),
                    ),
                  const SizedBox(height: AppSpacing.md),
                  if (waiting != null)
                    Text(
                      waiting,
                      key: const ValueKey('journey-session-waiting'),
                      style: theme.textTheme.bodyLarge,
                    )
                  else
                    ...?content?.when(
                      loading: () => const [
                        Padding(
                          padding: EdgeInsets.all(AppSpacing.lg),
                          child: Center(child: CircularProgressIndicator()),
                        ),
                      ],
                      error: (_, _) => const [JourneyPartUnavailable()],
                      data: (words) => [
                        if (words?.lesson(language) case final lesson?) ...[
                          // A finished lesson replaces the session's short
                          // texts; what the session points to follows it,
                          // marked optional, and never sits inside it.
                          JourneyLessonView(
                            lesson: lesson,
                            language: words!.lessonLanguage(language),
                            placement: placement,
                            picture: (file) =>
                                savedPictures[file] ??
                                journeyPicture(journeyId, file),
                          ),
                          if (_related(slot.session.blocks).isNotEmpty)
                            const JourneyLessonRelatedHeading(),
                          for (final block in _related(slot.session.blocks))
                            JourneyBlockView(
                              block: block,
                              definition: definition,
                            ),
                        ] else
                          for (final block in slot.session.blocks)
                            if (_shows(block, words, language))
                              JourneyBlockView(
                                block: block,
                                definition: definition,
                                text: words?.text(block.type, language),
                                vocabulary:
                                    words?.vocabulary(language) ?? const [],
                              ),
                      ],
                    ),
                  if (waiting == null) ...[
                    const SizedBox(height: AppSpacing.lg),
                    _DoneButton(
                      entry: read.entry,
                      enrollment: read.enrollment,
                      slot: slot,
                      story:
                          content?.asData?.value?.lesson(language)?.story ??
                          false,
                    ),
                  ],
                ],
              ),
            ),
          ],
        ),
      ),
    );
  }

  /// The blocks that point to other records, shown after a lesson.
  static List<JourneyContentBlock> _related(List<JourneyContentBlock> blocks) =>
      [
        for (final block in blocks)
          if (block.reference != null) block,
      ];

  /// A text block that is not required and has no words this time (such as
  /// an activity note left empty) is left out rather than shown as missing.
  static bool _shows(
    JourneyContentBlock block,
    JourneySessionContent? words,
    String language,
  ) {
    if (block.reference != null || block.required) return true;
    if (block.type == 'vocabulary') {
      return words?.vocabulary(language).isNotEmpty ?? false;
    }
    if (!journeyTextBlockTypes.contains(block.type)) return true;
    return words?.text(block.type, language)?.trim().isNotEmpty ?? false;
  }
}

/// The page's words at the reader's size. The phone's own font size still
/// counts underneath it.
class _Scaled extends StatelessWidget {
  const _Scaled({
    required this.scale,
    required this.media,
    required this.child,
  });

  final double scale;
  final MediaQueryData media;
  final Widget child;

  @override
  Widget build(BuildContext context) => MediaQuery(
    data: scale == 1
        ? media
        : media.copyWith(
            textScaler: TextScaler.linear(media.textScaler.scale(1) * scale),
          ),
    child: child,
  );
}

class _TextSizeButton extends StatelessWidget {
  const _TextSizeButton();

  @override
  Widget build(BuildContext context) => PopupMenuButton<void>(
    key: const ValueKey('journey-text-size'),
    tooltip: context.l10n.academyTextSize,
    icon: const Icon(Icons.text_fields),
    itemBuilder: (_) => [
      PopupMenuItem<void>(
        enabled: false,
        child: Consumer(
          builder: (context, ref, _) => SizedBox(
            width: 220,
            child: Slider(
              min: JourneyTextScale.min,
              max: JourneyTextScale.max,
              value: ref.watch(journeyTextScaleProvider),
              onChanged: (value) =>
                  ref.read(journeyTextScaleProvider.notifier).set(value),
            ),
          ),
        ),
      ),
    ],
  );
}

class _DoneButton extends ConsumerWidget {
  const _DoneButton({
    required this.entry,
    required this.enrollment,
    required this.slot,
    this.story = false,
  });

  final JourneyEntry entry;
  final JourneyEnrollment enrollment;
  final JourneySlot slot;
  final bool story;

  @override
  Widget build(BuildContext context, WidgetRef ref) {
    final done = slot.state == JourneySlotState.done;
    if (done) {
      return FilledButton.tonalIcon(
        key: const ValueKey('journey-session-done'),
        onPressed: null,
        icon: const Icon(Icons.check_rounded),
        label: Text(
          story
              ? context.l10n.storyRead
              : journeyCopy(context, 'أتممت هذه الجلسة', 'Session done'),
        ),
      );
    }
    return FilledButton.icon(
      key: const ValueKey('journey-session-complete'),
      icon: const Icon(Icons.check_rounded),
      label: Text(
        story
            ? context.l10n.storyMarkRead
            : journeyCopy(context, 'أتممت الجلسة', 'Mark as done'),
      ),
      onPressed: () async {
        final now = DateTime.now();
        final definition = entry.definition;
        final plan = definition.plans.first;
        final next = enrollment
            .start(now, planId: enrollment.planId ?? plan.id)
            .completeSession(slot.id, now);
        await ref.read(journeysStoreProvider).write(next);
        ref.read(journeyProgressVersionProvider.notifier).bump();
        if (context.mounted && journeyDay(now) == slot.day) {
          ScaffoldMessenger.of(context).showSnackBar(
            SnackBar(
              content: Text(
                journeyCopy(
                  context,
                  'تقبّل الله منك.',
                  'May Allah accept it from you.',
                ),
              ),
            ),
          );
        }
      },
    );
  }
}
