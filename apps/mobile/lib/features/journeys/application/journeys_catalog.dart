import 'package:flutter/foundation.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/content/app_settings.dart';
import '../../../core/localization/civil_hijri_date.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/storage/key_value_store.dart';
import '../../../core/storage/storage_providers.dart';
import '../../tafsir_journey/data/journey_repository.dart';
import '../../tafsir_journey/domain/journey_progress.dart';
import '../../tafsir_journey/domain/tafsir_journey_policy.dart';
import '../data/journey_calendar_store.dart';
import '../data/journeys_store.dart';
import '../data/remote_journeys.dart';
import '../domain/journey_calendar.dart';
import '../domain/journey_definition.dart';
import '../domain/journey_enrollment.dart';
import '../domain/journey_pacing.dart';
import '../domain/journey_schedule.dart';

/// Shows the Home "Faith journeys" section and its pages. Off in release
/// builds until the owner turns it on with a dart-define; debug builds show
/// it so the screens can be reviewed. The section still hides itself when
/// no journey is available.
const journeysHomeEnabled = bool.fromEnvironment(
  'MADAR_JOURNEYS_HOME',
  defaultValue: kDebugMode,
);

/// A journey the app can open, with where it opens and how its progress is
/// read on this device.
class JourneyEntry {
  const JourneyEntry({
    required this.definition,
    required this.route,
    this.readEnrollment,
    this.forgetProgress,
    this.homeVisible = true,
    this.cover,
  });

  final JourneyDefinition definition;

  /// Whether the journey may show on Home; it is always in the journeys
  /// list.
  final bool homeVisible;

  /// The picture the owner chose for the journey's card. Null keeps the
  /// picture built into the app, or the plain card.
  final Uri? cover;

  /// The journey's own screen.
  final String route;

  /// Reads this journey's progress. Journeys that keep progress only in the
  /// shared journeys store leave this out.
  final JourneyEnrollment? Function(
    KeyValueStore store,
    JourneysStore journeys,
  )?
  readEnrollment;

  /// Removes this journey's progress from the device. Journeys that keep
  /// progress only in the shared journeys store leave this out.
  final Future<void> Function(KeyValueStore store, JourneysStore journeys)?
  forgetProgress;

  String get id => definition.id;

  Future<void> forget(KeyValueStore store, JourneysStore journeys) =>
      forgetProgress == null
      ? journeys.forget(id)
      : forgetProgress!(store, journeys);

  JourneyEnrollment? enrollment(KeyValueStore store, JourneysStore journeys) =>
      readEnrollment == null
      ? journeys.read(id)
      : readEnrollment!(store, journeys);
}

/// The Tafsir Journey keeps its original storage key as well, so its
/// progress is read the way its own screen reads it.
JourneyEnrollment? _tafsirEnrollment(
  KeyValueStore store,
  JourneysStore journeys,
) {
  final progress = loadTafsirProgress(store, journeys);
  if (progress.started == null && progress.completed.isEmpty) {
    return journeys.read(tafsirJourneyId);
  }
  return tafsirEnrollment(progress, previous: journeys.read(tafsirJourneyId));
}

/// The Tafsir Journey's progress is in the shared store and mirrored to its
/// original key, so both are removed; otherwise the original key would
/// bring it back.
Future<void> _forgetTafsir(KeyValueStore store, JourneysStore journeys) async {
  await store.remove(journeyProgressKey);
  await journeys.forget(tafsirJourneyId);
}

final tafsirJourneyEntry = JourneyEntry(
  definition: tafsirJourneyDefinition,
  route: AppRoutes.tafsirJourney,
  readEnrollment: _tafsirEnrollment,
  forgetProgress: _forgetTafsir,
);

/// Where a journey's address leads: the journey itself, when it is
/// available in this build.
String? journeyEntryRoute(List<JourneyEntry> catalog, String? id) {
  for (final entry in catalog) {
    if (entry.id == id) return entry.route;
  }
  return null;
}

/// The Quran tafsir journey told in lessons, released from the dashboard. It
/// is the same journey as the built-in 120 units, so it takes their place.
const quranJourneyId = 'quran-journey';

/// Whether [id] is the journey with the Quran, built in or released.
bool isQuranJourney(String id) => id == tafsirJourneyId || id == quranJourneyId;

/// The built-in journey, unless [remote] has the lessons that replace it.
List<JourneyEntry> builtInJourneys(
  Iterable<RemoteJourney> remote, {
  bool enabled = journeyPreviewEnabled || journeyReleaseEnabled,
}) => [
  if (enabled && !remote.any((journey) => journey.id == quranJourneyId))
    tafsirJourneyEntry,
];

/// A journey released from the dashboard, opened with the shared journey
/// screens. Its progress is kept in the shared journeys store.
JourneyEntry remoteJourneyEntry(RemoteJourney journey) => JourneyEntry(
  definition: journey.definition,
  route: AppRoutes.journeyPlan(journey.id),
  homeVisible: journey.homeVisible,
  cover: journey.cover,
);

/// Journeys that are available in this build, in the order they are shown:
/// the Tafsir Journey when its own screen is switched on and its lessons are
/// not released yet, then the journeys the owner released from the dashboard.
/// Nothing unpublished appears here: the server lists only released journeys
/// whose every session is approved, and the app checks each definition again. The owner's switch in the
/// dashboard («الرحلات الإيمانية» in app settings) hides them all: Home, the
/// journeys pages and the reminder then list nothing.
final journeyCatalogProvider = Provider<List<JourneyEntry>>((ref) {
  if (!journeysShown(ref)) return const [];
  final remote = journeysHomeEnabled
      ? ref.watch(remoteJourneysProvider).value ?? const <RemoteJourney>[]
      : const <RemoteJourney>[];
  // The calendar is read only when a Ramadan journey is released.
  var inSeason = false;
  if (remote.any((journey) => ramadanJourney(journey.definition))) {
    inSeason = ramadanSeasonShown(
      DateTime.now(),
      ref.watch(appSettingsProvider).ramadan,
      ref.watch(journeyCalendarProvider),
    );
  }
  return [
    ...builtInJourneys(remote),
    for (final journey in remote)
      if (inSeason || !ramadanJourney(journey.definition))
        remoteJourneyEntry(journey),
  ];
});

/// Whether [definition] is dated by Ramadan: one of its sessions sits on
/// the start of Ramadan or on Eid al-Fitr.
bool ramadanJourney(JourneyDefinition definition) => definition.sessions.any(
  (session) => switch (session.anchor?.event) {
    JourneyCalendarEvent.ramadanStart || JourneyCalendarEvent.eidAlFitr => true,
    _ => false,
  },
);

/// Whether a Ramadan journey shows on [now]: between the owner's dates when
/// set in the dashboard, otherwise from 1 Rajab, when the preparation
/// begins, to a week after Eid al-Fitr.
bool ramadanSeasonShown(
  DateTime now,
  RamadanDates dates,
  JourneyCalendar calendar,
) {
  final today = journeyDay(now);
  final year = civilHijri(today)?.year;
  final from =
      dates.showFrom ?? (year == null ? null : calendar.month(year, 7)?.start);
  final eid = year == null
      ? null
      : calendar.eventDay(JourneyCalendarEvent.eidAlFitr, year);
  final until = dates.showUntil ?? eid?.add(const Duration(days: 6));
  if (from == null || until == null) return true;
  return !today.isBefore(from) && !today.isAfter(until);
}

/// Whether the owner's dashboard switch lets the journeys show. On until the
/// published library says `false`, so an old or missing feed hides nothing.
bool journeysShown(Ref ref) =>
    ref.watch(appSettingsProvider).shows(AppFeature.journeys);

/// Where a calendar journey stands today, for Home and the journey pages.
class JourneyCalendarStatus {
  const JourneyCalendarStatus({
    this.daysUntil,
    this.phase,
    this.event,
    this.dayOffset,
    this.dateExpected = false,
  });

  /// Whole days until the first session's day, while it is still ahead.
  final int? daysUntil;

  /// The phase of the latest session whose day has come.
  final JourneyPhase? phase;

  /// The event today is counted from, with [dayOffset] days from its day:
  /// day 0 is the first of Ramadan, -3 is three days before it.
  final JourneyCalendarEvent? event;
  final int? dayOffset;

  /// The dates come from the civil calendar and moon sighting may move them.
  final bool dateExpected;
}

/// Where [schedule] stands on [now]: the countdown before its first day,
/// then the phase and the day counted from its event.
JourneyCalendarStatus? journeyCalendarStatus(
  JourneySchedule schedule,
  DateTime now,
  JourneyCalendar calendar,
) {
  final year = schedule.hijriYear;
  final dated = [
    for (final slot in schedule.slots)
      if (slot.day != null && slot.state != JourneySlotState.skipped) slot,
  ];
  if (year == null || dated.isEmpty) return null;
  final today = journeyDay(now);
  final first = dated
      .map((slot) => slot.day!)
      .reduce((a, b) => a.isBefore(b) ? a : b);
  if (today.isBefore(first)) {
    final anchor = dated.first.session.anchor;
    return JourneyCalendarStatus(
      daysUntil: first.difference(today).inDays,
      dateExpected: dated.first.dateExpected,
      event: anchor?.event,
    );
  }
  JourneySlot? current;
  for (final slot in dated) {
    if (slot.day!.isAfter(today)) continue;
    if (current == null || !slot.day!.isBefore(current.day!)) current = slot;
  }
  final anchor = current?.session.anchor;
  final eventDay = anchor == null
      ? null
      : calendar.eventDay(anchor.event, year);
  return JourneyCalendarStatus(
    phase: current == null
        ? null
        : schedule.definition.phases
              .where((phase) => phase.id == current!.phaseId)
              .firstOrNull,
    event: anchor?.event,
    dayOffset: eventDay == null ? null : today.difference(eventDay).inDays,
    dateExpected: current?.dateExpected ?? false,
  );
}

/// What the journey list and pages show for one journey.
class JourneySummary {
  const JourneySummary({
    required this.entry,
    required this.state,
    required this.completed,
    required this.total,
    this.dueToday = 0,
    this.doneToday = false,
    this.behind = 0,
    this.calendar,
  });

  final JourneyEntry entry;
  final JourneyEnrollmentState state;
  final int completed;
  final int total;

  /// Sessions still asked for today; zero unless the journey is active, or
  /// for a calendar journey, until today has a dated session.
  final int dueToday;

  /// Whether today's sessions are done.
  final bool doneToday;

  /// Sessions missed on earlier days of a fixed plan, or dated sessions
  /// from earlier days still open in a calendar journey.
  final int behind;

  /// Countdown and phase of a calendar journey; null for a self-paced one.
  final JourneyCalendarStatus? calendar;

  JourneyDefinition get definition => entry.definition;
  double get fraction => total == 0 ? 0 : (completed / total).clamp(0, 1);
}

/// Sums up a journey. With [today], an active journey also says what today
/// asks for and whether earlier days were missed. A calendar journey is
/// placed on the Hijri calendar with [calendar] and [maghribOn], so its
/// count follows this year's dates and Home can show its countdown.
JourneySummary summarizeJourney(
  JourneyEntry entry,
  JourneyEnrollment? enrollment, {
  DateTime? today,
  JourneyCalendar calendar = const JourneyCalendar(),
  DateTime? Function(DateTime day)? maghribOn,
}) {
  final definition = entry.definition;
  final plan = definition.plan(enrollment?.planId) ?? definition.plans.first;
  if (today != null && plan.strategy.usesCalendar) {
    final schedule = JourneySchedule.build(
      definition,
      enrollment ?? JourneyEnrollment(journeyId: definition.id),
      now: today,
      calendar: calendar,
      maghribOn: maghribOn,
    );
    final required = schedule.requiredIds.toSet();
    final done = schedule.slots
        .where(
          (slot) =>
              slot.state == JourneySlotState.done && required.contains(slot.id),
        )
        .length;
    final state =
        enrollment?.stateFor(definition) ?? JourneyEnrollmentState.notStarted;
    final day = journeyDay(today);
    final todays = [
      for (final slot in schedule.slots)
        if (slot.day == day &&
            !slot.session.optional &&
            slot.state != JourneySlotState.skipped)
          slot,
    ];
    final active =
        state == JourneyEnrollmentState.active ||
        state == JourneyEnrollmentState.notStarted;
    return JourneySummary(
      entry: entry,
      state:
          required.isNotEmpty && done == required.length && enrollment != null
          ? JourneyEnrollmentState.completed
          : state,
      completed: done,
      total: required.length,
      dueToday: active ? schedule.due.length : 0,
      doneToday:
          todays.isNotEmpty &&
          todays.every((slot) => slot.state == JourneySlotState.done),
      behind: state == JourneyEnrollmentState.active
          ? schedule
                .catchUp(today)
                .where((slot) => !slot.session.optional)
                .length
          : 0,
      calendar: journeyCalendarStatus(schedule, today, calendar),
    );
  }
  final required = definition.requiredSessionIds;
  final done = enrollment == null
      ? 0
      : required.where(enrollment.completedSessions.contains).length;
  final state =
      enrollment?.stateFor(definition) ?? JourneyEnrollmentState.notStarted;
  var dueToday = 0;
  var doneToday = false;
  var behind = 0;
  if (enrollment != null &&
      today != null &&
      state == JourneyEnrollmentState.active) {
    final pacing = enrollment.pacing(definition, today);
    doneToday = pacing.isDayDone(today);
    final left = pacing.total - pacing.completed;
    dueToday = doneToday
        ? 0
        : (pacing.dailyQuota(today) - pacing.completedToday).clamp(0, left);
    final pace = pacing.pace(today);
    if (pace.state == JourneyPaceState.behind) behind = pace.units;
  }
  return JourneySummary(
    entry: entry,
    state: state,
    completed: done,
    total: required.length,
    dueToday: dueToday,
    doneToday: doneToday,
    behind: behind,
  );
}

/// Reads the summaries now. Progress lives in local storage, so this is
/// read on each build rather than cached.
/// Bumped when journey progress changes outside a journey's own screen,
/// such as when the learner removes it, so pages and reminders read it
/// again.
final journeyProgressVersionProvider =
    NotifierProvider<JourneyProgressVersion, int>(JourneyProgressVersion.new);

class JourneyProgressVersion extends Notifier<int> {
  @override
  int build() => 0;
  void bump() => state++;
}

List<JourneySummary> readJourneySummaries(WidgetRef ref) {
  ref.watch(journeyProgressVersionProvider);
  final store = ref.read(keyValueStoreProvider);
  final journeys = ref.read(journeysStoreProvider);
  return [
    for (final entry in ref.watch(journeyCatalogProvider))
      summarizeJourney(
        entry,
        entry.enrollment(store, journeys),
        today: DateTime.now(),
        calendar: ref.watch(journeyCalendarProvider),
        maghribOn: ref.watch(journeyMaghribProvider),
      ),
  ];
}

/// How many journey sessions are due on each of the next [days] days,
/// summed over the learner's active journeys. Paused, archived, finished
/// and unstarted journeys count nothing. Later days assume today's
/// sessions get done, so the count stays a gentle estimate.
List<int> journeySessionsDue(
  List<JourneyEntry> catalog,
  KeyValueStore store,
  JourneysStore journeys,
  DateTime today, {
  int days = 7,
  JourneyCalendar calendar = const JourneyCalendar(),
}) {
  final due = List.filled(days, 0);
  for (final entry in catalog) {
    final enrollment = entry.enrollment(store, journeys);
    if (enrollment == null ||
        enrollment.stateFor(entry.definition) !=
            JourneyEnrollmentState.active) {
      continue;
    }
    final plan =
        entry.definition.plan(enrollment.planId) ??
        entry.definition.plans.first;
    if (plan.strategy.usesCalendar) {
      // Dated sessions count on their own day, as this year's calendar
      // places them; done and skipped ones count nothing.
      final schedule = JourneySchedule.build(
        entry.definition,
        enrollment,
        now: today,
        calendar: calendar,
      );
      final first = journeyDay(today);
      for (final slot in schedule.slots) {
        final day = slot.day;
        if (day == null ||
            slot.session.optional ||
            slot.state == JourneySlotState.done ||
            slot.state == JourneySlotState.skipped) {
          continue;
        }
        final index = day.difference(first).inDays;
        if (index >= 0 && index < days) due[index]++;
      }
      continue;
    }
    final pacing = enrollment.pacing(entry.definition, today);
    var left = pacing.total - pacing.completed;
    final quota = pacing.dailyQuota(today) - pacing.completedToday;
    final now = pacing.isDayDone(today) ? 0 : quota.clamp(0, left);
    if (days > 0) due[0] += now;
    left -= now;
    for (var day = 1; day < days && left > 0; day++) {
      final next = pacing.perDay.clamp(1, left);
      due[day] += next;
      left -= next;
    }
  }
  return due;
}
