import 'dart:convert';

import 'package:crypto/crypto.dart';

import '../../../core/storage/key_value_store.dart';
import '../../journeys/data/journeys_store.dart';
import '../../journeys/domain/journey_definition.dart';
import '../../journeys/domain/journey_enrollment.dart';
import 'journey_progress.dart';

/// The Quran Tafsir Journey on the shared journey engine.
///
/// The Tafsir rules (hizb-quarter units, juz grouping, the 30/60/120-day and
/// flexible plans, steps and knowledge checks) stay in [JourneyProgress].
/// This adapter maps that model to and from the engine's shared enrollment,
/// which is what the device now stores.
const tafsirJourneyId = 'quran-tafsir';

/// Records the legacy copy this enrollment was last saved with, so a copy
/// written later by an older app version is noticed and read again.
const _legacyDigestKey = 'legacyDigest';

final JourneyDefinition tafsirJourneyDefinition = JourneyDefinition(
  id: tafsirJourneyId,
  version: 1,
  title: const JourneyText(ar: 'رحلة مع القرآن', en: 'Quran Tafsir Journey'),
  description: const JourneyText(
    ar: 'ختمة التفسير في ١٢٠ وحدة',
    en: 'The Quran with tafsir in 120 units',
  ),
  category: JourneyCategory.quran,
  icon: 'menu_book',
  plans: [
    for (final plan in JourneyPlan.values)
      JourneyPlanOption(
        id: plan.id,
        strategy: plan.fixedTarget == null
            ? JourneyScheduleStrategy.flexible
            : JourneyScheduleStrategy.fixedDuration,
        perDay: plan.fixedTarget,
      ),
  ],
  phases: [
    for (var juz = 1; juz <= journeyJuzCount; juz++)
      JourneyPhase(
        id: 'juz-${juz.toString().padLeft(2, '0')}',
        sessions: [
          for (var i = 1; i <= 4; i++)
            JourneySession(
              id: journeyUnitId((juz - 1) * 4 + i),
              blocks: [
                JourneyContentBlock(
                  id: 'unit',
                  type: 'tafsir-journey-unit',
                  reference: JourneyContentReference(
                    kind: 'tafsir-journey-unit',
                    id: journeyUnitId((juz - 1) * 4 + i),
                  ),
                ),
              ],
            ),
        ],
      ),
  ],
);

final _unitId = RegExp(r'^QTJ-(\d{3})$');

int? tafsirUnitOrder(String id) {
  final match = _unitId.firstMatch(id);
  final order = match == null ? null : int.parse(match.group(1)!);
  return order != null && order >= 1 && order <= journeyUnitCount
      ? order
      : null;
}

/// The engine's copy of [progress]. Fields the Tafsir model does not have
/// (archived, extra settings) are carried over from [previous].
JourneyEnrollment tafsirEnrollment(
  JourneyProgress progress, {
  JourneyEnrollment? previous,
}) {
  final orders = {
    ...progress.completed,
    ...progress.steps.keys,
    ...progress.answers.keys,
    ...progress.readingOffsets.keys,
  };
  return JourneyEnrollment(
    journeyId: tafsirJourneyId,
    definitionVersion: tafsirJourneyDefinition.version,
    planId: progress.plan.id,
    perDay: progress.flexibleTarget,
    started: progress.started,
    paused: progress.paused,
    pausedDays: progress.pausedDays,
    archived: previous?.archived ?? false,
    currentSession: progress.currentUnit == null
        ? null
        : journeyUnitId(progress.currentUnit!),
    sessions: {
      for (final order in orders.toList()..sort())
        journeyUnitId(order): JourneySessionProgress(
          completed: progress.completed.contains(order),
          completedOn: progress.completedOn[order],
          steps: {
            for (final step in progress.steps[order] ?? const <JourneyStep>{})
              step.id,
          },
          answers: progress.answers[order] ?? const {},
          position: progress.readingOffsets[order],
        ),
    },
    history: [
      for (final cycle in progress.history)
        JourneyRun(
          started: cycle.started,
          ended: cycle.ended,
          completed: {
            for (final order in cycle.completed) journeyUnitId(order),
          },
        ),
    ],
    extra: {...?previous?.extra}..remove(_legacyDigestKey),
  );
}

/// The Tafsir model for an enrollment read from the engine's store.
JourneyProgress tafsirProgress(JourneyEnrollment enrollment) {
  final sessions = <int, JourneySessionProgress>{
    for (final entry in enrollment.sessions.entries)
      ?tafsirUnitOrder(entry.key): entry.value,
  };
  final completed = {
    for (final entry in sessions.entries)
      if (entry.value.completed) entry.key,
  };
  final current = enrollment.currentSession == null
      ? null
      : tafsirUnitOrder(enrollment.currentSession!);
  // Re-reading through the Tafsir decoder applies its own validation (plan
  // ids, unit ranges, verse offsets and question ids).
  return JourneyProgress.decode(
    jsonEncode({
      'version': 2,
      'plan': enrollment.planId,
      'flexibleTarget': enrollment.perDay,
      'started': enrollment.started?.toIso8601String(),
      'paused': enrollment.paused?.toIso8601String(),
      'pausedDays': enrollment.pausedDays,
      'completed': completed.toList()..sort(),
      'completedOn': {
        for (final entry in sessions.entries)
          if (entry.value.completed && entry.value.completedOn != null)
            '${entry.key}': entry.value.completedOn!.toIso8601String(),
      },
      'currentUnit': current,
      'readingOffsets': {
        for (final entry in sessions.entries)
          if (entry.value.position != null)
            '${entry.key}': entry.value.position,
      },
      'steps': {
        for (final entry in sessions.entries)
          if (entry.value.steps.isNotEmpty)
            '${entry.key}': entry.value.steps.toList()..sort(),
      },
      'answers': {
        for (final entry in sessions.entries)
          if (entry.value.answers.isNotEmpty)
            '${entry.key}': entry.value.answers,
      },
      'history': [
        for (final run in enrollment.history)
          {
            'started': run.started.toIso8601String(),
            'ended': run.ended.toIso8601String(),
            'completed': [for (final id in run.completed) ?tafsirUnitOrder(id)]
              ..sort(),
          },
      ],
    }),
  );
}

String _digest(String? legacy) =>
    legacy == null ? '' : sha256.convert(utf8.encode(legacy)).toString();

/// Reads Tafsir progress from the engine's store. The first time, or when
/// an older app version has saved to the original key since, it is read
/// from the original key instead.
JourneyProgress loadTafsirProgress(
  KeyValueStore store,
  JourneysStore journeys,
) {
  final legacy = store.getString(journeyProgressKey);
  final enrollment = journeys.read(tafsirJourneyId);
  if (enrollment == null ||
      (legacy != null &&
          enrollment.extra[_legacyDigestKey] != _digest(legacy))) {
    return JourneyProgress.decode(legacy);
  }
  return tafsirProgress(enrollment);
}

/// Saves Tafsir progress to the engine's store, and keeps the original key
/// up to date so an older app version still finds the learner's progress.
Future<void> saveTafsirProgress(
  KeyValueStore store,
  JourneysStore journeys,
  JourneyProgress progress,
) async {
  final legacy = progress.encode();
  final previous = journeys.read(tafsirJourneyId);
  final enrollment = tafsirEnrollment(progress, previous: previous);
  await journeys.write(
    enrollment.copyWith(
      extra: {...enrollment.extra, _legacyDigestKey: _digest(legacy)},
    ),
  );
  await store.setString(journeyProgressKey, legacy);
}
