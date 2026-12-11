import 'package:flutter/foundation.dart';
import 'package:flutter_riverpod/flutter_riverpod.dart';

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

  String get id => definition.id;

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

final tafsirJourneyEntry = JourneyEntry(
  definition: tafsirJourneyDefinition,
  route: AppRoutes.tafsirJourney,
  readEnrollment: _tafsirEnrollment,
);

/// Journeys that are available in this build, in the order they are shown.
/// Only journeys whose own screen is switched on are listed, so nothing
/// unpublished (such as the Ramadan V2 draft) appears here.
final journeyCatalogProvider = Provider<List<JourneyEntry>>(
  (ref) => [
    if (journeyPreviewEnabled || journeyReleaseEnabled) tafsirJourneyEntry,
  ],
);

/// What the journey list and pages show for one journey.
class JourneySummary {
  const JourneySummary({
    required this.entry,
    required this.state,
    required this.completed,
    required this.total,
  });

  final JourneyEntry entry;
  final JourneyEnrollmentState state;
  final int completed;
  final int total;

  JourneyDefinition get definition => entry.definition;
  double get fraction => total == 0 ? 0 : (completed / total).clamp(0, 1);
}

JourneySummary summarizeJourney(
  JourneyEntry entry,
  JourneyEnrollment? enrollment,
) {
  final definition = entry.definition;
  final required = definition.requiredSessionIds;
  final done = enrollment == null
      ? 0
      : required.where(enrollment.completedSessions.contains).length;
  return JourneySummary(
    entry: entry,
    state:
        enrollment?.stateFor(definition) ?? JourneyEnrollmentState.notStarted,
    completed: done,
    total: required.length,
  );
}

/// Reads the summaries now. Progress lives in local storage, so this is
/// read on each build rather than cached.
List<JourneySummary> readJourneySummaries(WidgetRef ref) {
  final store = ref.read(keyValueStoreProvider);
  final journeys = ref.read(journeysStoreProvider);
  return [
    for (final entry in ref.watch(journeyCatalogProvider))
      summarizeJourney(entry, entry.enrollment(store, journeys)),
  ];
}
