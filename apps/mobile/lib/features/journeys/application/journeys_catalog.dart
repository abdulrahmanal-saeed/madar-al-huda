import 'package:flutter/foundation.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

import '../../../core/content/app_settings.dart';
import '../../../core/routing/app_routes.dart';
import '../../../core/storage/key_value_store.dart';
import '../../../core/storage/storage_providers.dart';
import '../../tafsir_journey/data/journey_repository.dart';
import '../../tafsir_journey/domain/journey_progress.dart';
import '../../tafsir_journey/domain/tafsir_journey_policy.dart';
import '../data/journeys_store.dart';
import '../domain/journey_definition.dart';
import '../domain/journey_enrollment.dart';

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
  });

  final JourneyDefinition definition;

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

/// Journeys that are available in this build, in the order they are shown.
/// Only journeys whose own screen is switched on are listed, so nothing
/// unpublished (such as the Ramadan V2 draft) appears here. The owner's
/// switch in the dashboard («الرحلات الإيمانية» in app settings) hides them
/// all: Home, the journeys pages and the reminder then list nothing.
final journeyCatalogProvider = Provider<List<JourneyEntry>>(
  (ref) => [
    if (journeysShown(ref) && (journeyPreviewEnabled || journeyReleaseEnabled))
      tafsirJourneyEntry,
  ],
);

/// Whether the owner's dashboard switch lets the journeys show. On until the
/// published library says `false`, so an old or missing feed hides nothing.
bool journeysShown(Ref ref) =>
    ref.watch(appSettingsProvider).shows(AppFeature.journeys);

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
  });

  final JourneyEntry entry;
  final JourneyEnrollmentState state;
  final int completed;
  final int total;

  /// Sessions still asked for today; zero unless the journey is active.
  final int dueToday;

  /// Whether today's sessions are done.
  final bool doneToday;

  /// Sessions missed on earlier days of a fixed plan.
  final int behind;

  JourneyDefinition get definition => entry.definition;
  double get fraction => total == 0 ? 0 : (completed / total).clamp(0, 1);
}

/// Sums up a journey. With [today], an active journey also says what today
/// asks for and whether earlier days were missed.
JourneySummary summarizeJourney(
  JourneyEntry entry,
  JourneyEnrollment? enrollment, {
  DateTime? today,
}) {
  final definition = entry.definition;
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
}) {
  final due = List.filled(days, 0);
  for (final entry in catalog) {
    final enrollment = entry.enrollment(store, journeys);
    if (enrollment == null ||
        enrollment.stateFor(entry.definition) !=
            JourneyEnrollmentState.active) {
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
