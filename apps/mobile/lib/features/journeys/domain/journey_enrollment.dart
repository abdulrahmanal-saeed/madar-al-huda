/// A learner's place in one journey, kept on the device only.
///
/// Progress is keyed by session id, so it survives a new version of the
/// journey's definition as long as session ids stay the same. It records
/// study steps and quiz answers (right or wrong) only: no reflections,
/// worship details or anything personal.
library;

import 'journey_definition.dart';
import 'journey_pacing.dart';

final _answerId = RegExp(r'^[A-Za-z0-9._:-]{1,64}$');

enum JourneyEnrollmentState { notStarted, active, paused, completed, archived }

/// Progress on one session.
class JourneySessionProgress {
  const JourneySessionProgress({
    this.completed = false,
    this.completedOn,
    this.steps = const {},
    this.answers = const {},
    this.position,
  });

  final bool completed;

  /// The day the session was first completed, when known.
  final DateTime? completedOn;

  /// Study steps done, by id (for example `read` or `listened`).
  final Set<String> steps;

  /// The latest answer to each question: true when it matched the key.
  final Map<String, bool> answers;

  /// Where the learner stopped inside the session, in the session's own
  /// units (a verse offset for a Quran passage).
  final int? position;

  bool get isEmpty =>
      !completed && steps.isEmpty && answers.isEmpty && position == null;

  JourneySessionProgress copyWith({
    bool? completed,
    DateTime? completedOn,
    Set<String>? steps,
    Map<String, bool>? answers,
    int? position,
  }) => JourneySessionProgress(
    completed: completed ?? this.completed,
    completedOn: completedOn ?? this.completedOn,
    steps: Set.unmodifiable(steps ?? this.steps),
    answers: Map.unmodifiable(answers ?? this.answers),
    position: position ?? this.position,
  );

  static JourneySessionProgress? parse(Object? raw) {
    if (raw is! Map<String, dynamic>) return null;
    final completed = raw['completed'] == true;
    final steps = raw['steps'];
    final answers = raw['answers'];
    final position = raw['position'];
    return JourneySessionProgress(
      completed: completed,
      completedOn: completed ? _parseDay(raw['completedOn']) : null,
      steps: Set.unmodifiable(
        steps is List ? steps.where(isJourneyId).cast<String>() : <String>[],
      ),
      answers: Map.unmodifiable({
        if (answers is Map<String, dynamic>)
          for (final entry in answers.entries)
            if (_answerId.hasMatch(entry.key) && entry.value is bool)
              entry.key: entry.value as bool,
      }),
      position: position is int && position >= 0 ? position : null,
    );
  }

  Map<String, Object?> toJson() => {
    if (completed) 'completed': true,
    if (completedOn case final day?) 'completedOn': _formatDay(day),
    if (steps.isNotEmpty) 'steps': steps.toList()..sort(),
    if (answers.isNotEmpty)
      'answers': Map.fromEntries(
        answers.entries.toList()..sort((a, b) => a.key.compareTo(b.key)),
      ),
    if (position != null) 'position': position,
  };
}

/// One finished or abandoned run through a journey, kept when the learner
/// starts again.
class JourneyRun {
  const JourneyRun({
    required this.started,
    required this.ended,
    required this.completed,
  });

  final DateTime started;
  final DateTime ended;
  final Set<String> completed;

  static JourneyRun? parse(Object? raw) {
    if (raw is! Map<String, dynamic>) return null;
    final started = _parseDay(raw['started']);
    final ended = _parseDay(raw['ended']);
    final completed = raw['completed'];
    if (started == null || ended == null || ended.isBefore(started)) {
      return null;
    }
    return JourneyRun(
      started: started,
      ended: ended,
      completed: Set.unmodifiable(
        completed is List
            ? completed.where(isJourneyId).cast<String>()
            : <String>[],
      ),
    );
  }

  Map<String, Object> toJson() => {
    'started': _formatDay(started),
    'ended': _formatDay(ended),
    'completed': completed.toList()..sort(),
  };
}

class JourneyEnrollment {
  const JourneyEnrollment({
    required this.journeyId,
    this.definitionVersion = 1,
    this.planId,
    this.perDay = 1,
    this.started,
    this.paused,
    this.pausedDays = 0,
    this.archived = false,
    this.sessions = const {},
    this.currentSession,
    this.history = const [],
    this.extra = const {},
  });

  final String journeyId;

  /// The definition version this progress was last saved against.
  final int definitionVersion;
  final String? planId;

  /// Sessions a day the learner chose, for plans where they choose.
  final int perDay;
  final DateTime? started;
  final DateTime? paused;
  final int pausedDays;

  /// Hidden from the learner's active journeys, with progress kept.
  final bool archived;
  final Map<String, JourneySessionProgress> sessions;
  final String? currentSession;
  final List<JourneyRun> history;

  /// Journey-specific settings owned by the journey's policy adapter,
  /// stored as given. The engine does not read them.
  final Map<String, Object?> extra;

  Set<String> get completedSessions => {
    for (final entry in sessions.entries)
      if (entry.value.completed) entry.key,
  };

  JourneyEnrollmentState stateFor(JourneyDefinition definition) {
    if (archived) return JourneyEnrollmentState.archived;
    if (started == null) return JourneyEnrollmentState.notStarted;
    if (isComplete(definition)) return JourneyEnrollmentState.completed;
    if (paused != null) return JourneyEnrollmentState.paused;
    return JourneyEnrollmentState.active;
  }

  bool isComplete(JourneyDefinition definition) =>
      definition.requiredSessionIds.every(completedSessions.contains);

  /// The next required session not yet completed, in order.
  String? nextSession(JourneyDefinition definition) => definition
      .requiredSessionIds
      .where((id) => !completedSessions.contains(id))
      .firstOrNull;

  /// The shared pacing for this enrollment's plan in [definition].
  JourneyPacing pacing(JourneyDefinition definition, DateTime today) {
    final plan = definition.plan(planId);
    final required = definition.requiredSessionIds.toSet();
    final done = completedSessions.where(required.contains);
    return JourneyPacing(
      total: required.length,
      perDay: plan?.perDay ?? perDay,
      fixed: plan?.strategy == JourneyScheduleStrategy.fixedDuration,
      completed: done.length,
      completedToday: done
          .where((id) => sessions[id]?.completedOn == journeyDay(today))
          .length,
      started: started,
      paused: paused,
      pausedDays: pausedDays,
    );
  }

  JourneyEnrollment start(DateTime today, {String? planId, int? perDay}) =>
      copyWith(
        started: started ?? journeyDay(today),
        planId: planId ?? this.planId,
        perDay: perDay ?? this.perDay,
        archived: false,
      );

  JourneyEnrollment pause(DateTime today) => started == null || paused != null
      ? this
      : copyWith(paused: journeyDay(today));

  JourneyEnrollment resume(DateTime today) {
    final since = paused;
    if (since == null) return this;
    final elapsed = journeyDay(today).difference(since).inDays;
    return copyWith(
      clearPause: true,
      pausedDays: pausedDays + (elapsed < 0 ? 0 : elapsed),
    );
  }

  JourneyEnrollment archive() => copyWith(archived: true);
  JourneyEnrollment unarchive() => copyWith(archived: false);

  JourneyEnrollment completeSession(String id, DateTime today) {
    if (!isJourneyId(id) || (sessions[id]?.completed ?? false)) return this;
    final current = sessions[id] ?? const JourneySessionProgress();
    return copyWith(
      sessions: {
        ...sessions,
        id: current.copyWith(completed: true, completedOn: journeyDay(today)),
      },
    );
  }

  JourneyEnrollment markStep(String id, String step) {
    if (!isJourneyId(id) || !isJourneyId(step)) return this;
    final current = sessions[id] ?? const JourneySessionProgress();
    if (current.steps.contains(step)) return this;
    return copyWith(
      sessions: {
        ...sessions,
        id: current.copyWith(steps: {...current.steps, step}),
      },
    );
  }

  JourneyEnrollment recordAnswer(String id, String question, bool correct) {
    if (!isJourneyId(id) || !_answerId.hasMatch(question)) return this;
    final current = sessions[id] ?? const JourneySessionProgress();
    return copyWith(
      sessions: {
        ...sessions,
        id: current.copyWith(answers: {...current.answers, question: correct}),
      },
    );
  }

  /// Starts the journey again. The finished run is kept in [history] and
  /// the plan choice stays.
  JourneyEnrollment restart(DateTime today) => JourneyEnrollment(
    journeyId: journeyId,
    definitionVersion: definitionVersion,
    planId: planId,
    perDay: perDay,
    started: journeyDay(today),
    extra: extra,
    history: List.unmodifiable([
      ...history,
      if (started case final date?)
        JourneyRun(
          started: date,
          ended: journeyDay(today),
          completed: completedSessions,
        ),
    ]),
  );

  /// Carries progress over to a new version of the definition. Sessions are
  /// matched by id; progress on sessions the new version no longer has is
  /// kept, so a later version that brings them back finds it again.
  JourneyEnrollment upgradeTo(JourneyDefinition definition) =>
      definition.version <= definitionVersion
      ? this
      : copyWith(
          definitionVersion: definition.version,
          planId: definition.plan(planId) == null
              ? definition.plans.firstOrNull?.id
              : planId,
        );

  JourneyEnrollment copyWith({
    int? definitionVersion,
    String? planId,
    int? perDay,
    DateTime? started,
    DateTime? paused,
    bool clearPause = false,
    int? pausedDays,
    bool? archived,
    Map<String, JourneySessionProgress>? sessions,
    String? currentSession,
    List<JourneyRun>? history,
    Map<String, Object?>? extra,
  }) => JourneyEnrollment(
    journeyId: journeyId,
    definitionVersion: definitionVersion ?? this.definitionVersion,
    planId: planId ?? this.planId,
    perDay: perDay ?? this.perDay,
    started: started ?? this.started,
    paused: clearPause ? null : paused ?? this.paused,
    pausedDays: pausedDays ?? this.pausedDays,
    archived: archived ?? this.archived,
    sessions: Map.unmodifiable(sessions ?? this.sessions),
    currentSession: currentSession ?? this.currentSession,
    history: List.unmodifiable(history ?? this.history),
    extra: Map.unmodifiable(extra ?? this.extra),
  );

  Map<String, Object?> toJson() => {
    'journeyId': journeyId,
    'definitionVersion': definitionVersion,
    if (planId != null) 'planId': planId,
    'perDay': perDay,
    if (started case final day?) 'started': _formatDay(day),
    if (paused case final day?) 'paused': _formatDay(day),
    if (pausedDays > 0) 'pausedDays': pausedDays,
    if (archived) 'archived': true,
    if (currentSession != null) 'currentSession': currentSession,
    'sessions': {
      for (final id in sessions.keys.toList()..sort())
        if (!sessions[id]!.isEmpty) id: sessions[id]!.toJson(),
    },
    if (history.isNotEmpty)
      'history': [for (final run in history) run.toJson()],
    if (extra.isNotEmpty) 'extra': extra,
  };

  /// Reads one enrollment. Malformed parts are dropped rather than failing,
  /// so one bad field never costs the learner the rest of their progress.
  static JourneyEnrollment? parse(Object? raw) {
    if (raw is! Map<String, dynamic>) return null;
    final id = raw['journeyId'];
    if (!isJourneyId(id)) return null;
    final version = raw['definitionVersion'];
    final planId = raw['planId'];
    final perDay = raw['perDay'];
    final started = _parseDay(raw['started']);
    final pausedDays = raw['pausedDays'];
    final current = raw['currentSession'];
    final sessions = raw['sessions'];
    final history = raw['history'];
    final extra = raw['extra'];
    return JourneyEnrollment(
      journeyId: id as String,
      definitionVersion: version is int && version >= 1 ? version : 1,
      planId: isJourneyId(planId) ? planId as String : null,
      perDay: perDay is int && perDay >= 1 ? perDay : 1,
      started: started,
      paused: started == null ? null : _parseDay(raw['paused']),
      pausedDays: pausedDays is int && pausedDays >= 0 ? pausedDays : 0,
      archived: raw['archived'] == true,
      currentSession: isJourneyId(current) ? current as String : null,
      sessions: Map.unmodifiable({
        if (sessions is Map<String, dynamic>)
          for (final entry in sessions.entries)
            if (isJourneyId(entry.key))
              entry.key: ?JourneySessionProgress.parse(entry.value),
      }),
      history: List.unmodifiable(
        history is List
            ? history.map(JourneyRun.parse).whereType<JourneyRun>()
            : const <JourneyRun>[],
      ),
      extra: Map.unmodifiable(
        extra is Map<String, dynamic> ? extra : const <String, Object?>{},
      ),
    );
  }
}

String _formatDay(DateTime day) => journeyDay(day).toIso8601String();

DateTime? _parseDay(Object? value) {
  if (value is! String) return null;
  final parsed = DateTime.tryParse(value);
  return parsed == null ? null : journeyDay(parsed);
}
