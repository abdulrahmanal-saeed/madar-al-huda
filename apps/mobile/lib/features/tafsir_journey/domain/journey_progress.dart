import 'dart:convert';

import '../../journeys/domain/journey_pacing.dart';

export '../../journeys/domain/journey_pacing.dart'
    show JourneyPace, JourneyPaceState;

const journeyUnitCount = 120;
const journeyJuzCount = 30;
const journeyVerseCount = 6236;

/// The storage key keeps its original name so existing progress is read in
/// place. Version 1 documents are upgraded on read and saved as version 2.
const journeyProgressKey = 'tafsir_journey.progress.v1';
const journeyPreviewEnabled = bool.fromEnvironment(
  'MADAR_TAFSIR_JOURNEY_PREVIEW',
);

enum JourneyPlan {
  thirty('QTJ-30-DAY', 4),
  sixty('QTJ-60-DAY', 2),
  oneTwenty('QTJ-120-DAY', 1),
  flexible('QTJ-FLEX', null);

  const JourneyPlan(this.id, this.fixedTarget);
  final String id;
  final int? fixedTarget;

  /// Study days in the schedule, or null for the flexible plan.
  int? get days => switch (fixedTarget) {
    final target? => (journeyUnitCount + target - 1) ~/ target,
    null => null,
  };
}

/// The parts of a unit that are tracked separately. Reading to the unit's
/// last verse, or answering every knowledge check, counts the unit as
/// studied (see [JourneyProgress.completeIfStudied]); listening and the
/// explanation alone do not.
enum JourneyStep {
  read('read'),
  explanation('explanation'),
  listened('listened'),
  questions('questions');

  const JourneyStep(this.id);
  final String id;
}

String journeyUnitId(int order) => 'QTJ-${order.toString().padLeft(3, '0')}';
bool _validOrder(int value) => value >= 1 && value <= journeyUnitCount;
DateTime _day(DateTime date) => journeyDay(date);
final _questionId = RegExp(r'^[A-Za-z0-9._:-]{1,64}$');

class JourneyProgress {
  const JourneyProgress({
    this.plan = JourneyPlan.flexible,
    this.flexibleTarget = 1,
    this.started,
    this.paused,
    this.pausedDays = 0,
    this.completed = const {},
    this.completedOn = const {},
    this.readingOffsets = const {},
    this.steps = const {},
    this.answers = const {},
    this.currentUnit,
    this.history = const [],
  });

  final JourneyPlan plan;
  final int flexibleTarget;
  final DateTime? started;
  final DateTime? paused;
  final int pausedDays;
  final Set<int> completed;

  /// The day each unit was first completed. Units completed before version 2
  /// have no date and count as completed before any later day.
  final Map<int, DateTime> completedOn;
  final Map<int, int> readingOffsets;
  final Map<int, Set<JourneyStep>> steps;

  /// The latest answer to each knowledge check, by unit and question id:
  /// true when it matched the source key.
  final Map<int, Map<String, bool>> answers;
  final int? currentUnit;
  final List<JourneyCycle> history;

  int get dailyTarget => plan.fixedTarget ?? flexibleTarget;
  bool get isComplete => completed.length == journeyUnitCount;

  List<int> get remaining => [
    for (var i = 1; i <= journeyUnitCount; i++)
      if (!completed.contains(i)) i,
  ];

  /// The shared day-by-day pacing for this journey's plan.
  JourneyPacing pacing(DateTime today) => JourneyPacing(
    total: journeyUnitCount,
    perDay: dailyTarget,
    fixed: plan.fixedTarget != null,
    completed: completed.length,
    completedToday: completedToday(today).length,
    started: started,
    paused: paused,
    pausedDays: pausedDays,
  );

  int studyDay(DateTime today) => pacing(today).studyDay(today);

  Set<int> completedToday(DateTime today) => {
    for (final entry in completedOn.entries)
      if (entry.value == _day(today)) entry.key,
  };

  int _completedBefore(DateTime today) =>
      completed.length - completedToday(today).length;

  /// How many units today asks for. A fixed plan spreads units missed on
  /// earlier days over its remaining days, never more than double the usual
  /// pace. Past the planned end it keeps the usual pace and the finish moves.
  int dailyQuota(DateTime today) => pacing(today).dailyQuota(today);

  /// Today's units: those finished today, then the next ones still open.
  /// Finishing today's units does not pull tomorrow's forward.
  List<int> todaysUnits(DateTime today) {
    if (paused != null || started == null) return const [];
    final done = completedToday(today).toList()..sort();
    final open = remaining.take(
      (dailyQuota(today) - done.length).clamp(0, journeyUnitCount),
    );
    return [...done, ...open];
  }

  bool isDayDone(DateTime today) => pacing(today).isDayDone(today);

  JourneyPace pace(DateTime today) => pacing(today).pace(today);

  DateTime? estimatedFinish(DateTime today) =>
      pacing(today).estimatedFinish(today);

  /// The day a fixed plan is set to finish, counting the days spent paused
  /// or postponed. Null for a flexible plan or before starting.
  DateTime? get plannedFinish {
    final days = plan.days;
    final start = started;
    if (days == null || start == null) return null;
    return start.add(Duration(days: days - 1 + pausedDays));
  }

  /// Moves a fixed plan's finish later by the days the missed units need,
  /// so the plan is no longer behind and each day keeps its usual amount.
  /// Progress is kept. Does nothing when the plan is not behind.
  JourneyProgress postponeFinish(DateTime today) {
    final pace = this.pace(today);
    if (pace.state != JourneyPaceState.behind) return this;
    final days = (pace.units + dailyTarget - 1) ~/ dailyTarget;
    return _copy(pausedDays: pausedDays + days);
  }

  /// Chooses a plan. Moving to a different scheduled plan re-anchors its
  /// start on the units already completed, so no progress is lost and the
  /// new plan does not open as behind.
  JourneyProgress select(JourneyPlan updated, DateTime today, {int? target}) {
    if (target != null && !_validOrder(target)) {
      throw ArgumentError.value(
        target,
        'target',
        'Expected 1–120 units per day',
      );
    }
    final fixed = updated.fixedTarget;
    if (started == null || updated == plan || fixed == null) {
      return _copy(
        plan: updated,
        flexibleTarget: target ?? flexibleTarget,
        started: started ?? _day(today),
      );
    }
    final anchor = paused ?? _day(today);
    return _copy(
      plan: updated,
      flexibleTarget: target ?? flexibleTarget,
      started: JourneyPacing.reanchor(
        anchor: anchor,
        completedBefore: _completedBefore(anchor),
        perDay: fixed,
      ),
      pausedDays: 0,
    );
  }

  JourneyProgress pause(DateTime today) =>
      started == null || paused != null ? this : _copy(paused: _day(today));

  JourneyProgress resume(DateTime today) {
    if (paused == null) return this;
    final elapsed = _day(today).difference(paused!).inDays;
    return _copy(
      clearPause: true,
      pausedDays: pausedDays + (elapsed < 0 ? 0 : elapsed),
    );
  }

  JourneyProgress openUnit(int order) =>
      _validOrder(order) ? _copy(currentUnit: order) : this;

  /// Saves the verse cursor. Reaching the unit's last verse also records the
  /// reading step.
  JourneyProgress recordReading(
    int order,
    int verseOffset, {
    bool reachedEnd = false,
  }) {
    if (!_validOrder(order) ||
        verseOffset < 0 ||
        verseOffset >= journeyVerseCount) {
      return this;
    }
    final updated = _copy(
      currentUnit: order,
      readingOffsets: {...readingOffsets, order: verseOffset},
    );
    return reachedEnd ? updated.markStep(order, JourneyStep.read) : updated;
  }

  JourneyProgress markStep(int order, JourneyStep step) {
    if (!_validOrder(order) || (steps[order]?.contains(step) ?? false)) {
      return this;
    }
    return _copy(
      steps: {
        ...steps,
        order: Set.unmodifiable({...?steps[order], step}),
      },
    );
  }

  /// Saves the latest answer to one knowledge check. Once every question the
  /// unit has is answered, the questions step is recorded.
  JourneyProgress recordAnswer(
    int order,
    String questionId,
    bool correct, {
    required int questionCount,
  }) {
    if (!_validOrder(order) || !_questionId.hasMatch(questionId)) return this;
    final unit = {...?answers[order], questionId: correct};
    final updated = _copy(answers: {...answers, order: Map.unmodifiable(unit)});
    return questionCount > 0 && unit.length >= questionCount
        ? updated.markStep(order, JourneyStep.questions)
        : updated;
  }

  /// Knowledge checks whose latest answer did not match, by unit.
  Map<int, List<String>> get missedQuestions => {
    for (final entry in answers.entries)
      if ([
            for (final answer in entry.value.entries)
              if (!answer.value) answer.key,
          ]
          case final missed when missed.isNotEmpty)
        entry.key: missed..sort(),
  };

  /// Counts a unit as studied once the learner has read to its last verse or
  /// answered every knowledge check, so no "mark as studied" press is needed.
  JourneyProgress completeIfStudied(int order, DateTime today) {
    final done = steps[order] ?? const <JourneyStep>{};
    return done.contains(JourneyStep.read) ||
            done.contains(JourneyStep.questions)
        ? completeUnit(order, today)
        : this;
  }

  JourneyProgress completeUnit(int order, DateTime today) {
    if (!_validOrder(order) || completed.contains(order)) return this;
    return _copy(
      completed: {...completed, order},
      completedOn: {...completedOn, order: _day(today)},
    );
  }

  /// Juz numbers whose four units are all completed.
  Set<int> get completedJuz => {
    for (var juz = 1; juz <= journeyJuzCount; juz++)
      if ([for (var i = 1; i <= 4; i++) (juz - 1) * 4 + i]
          .every(completed.contains))
        juz,
  };

  /// Primary verses covered by completed units. [verseCount] gives each
  /// unit's count from the mounted Mushaf edition.
  int versesCovered(int Function(int order) verseCount) =>
      completed.fold(0, (sum, order) => sum + verseCount(order));

  JourneyProgress restart(DateTime today) => JourneyProgress(
    plan: plan,
    flexibleTarget: flexibleTarget,
    started: _day(today),
    history: [
      ...history,
      if (started case final date?)
        JourneyCycle(started: date, ended: _day(today), completed: completed),
    ],
  );

  JourneyProgress _copy({
    JourneyPlan? plan,
    int? flexibleTarget,
    DateTime? started,
    DateTime? paused,
    bool clearPause = false,
    int? pausedDays,
    Set<int>? completed,
    Map<int, DateTime>? completedOn,
    Map<int, int>? readingOffsets,
    Map<int, Set<JourneyStep>>? steps,
    Map<int, Map<String, bool>>? answers,
    int? currentUnit,
  }) => JourneyProgress(
    plan: plan ?? this.plan,
    flexibleTarget: flexibleTarget ?? this.flexibleTarget,
    started: started ?? this.started,
    paused: clearPause ? null : paused ?? this.paused,
    pausedDays: pausedDays ?? this.pausedDays,
    completed: Set.unmodifiable(completed ?? this.completed),
    completedOn: Map.unmodifiable(completedOn ?? this.completedOn),
    readingOffsets: Map.unmodifiable(readingOffsets ?? this.readingOffsets),
    steps: Map.unmodifiable(steps ?? this.steps),
    answers: Map.unmodifiable(answers ?? this.answers),
    currentUnit: currentUnit ?? this.currentUnit,
    history: List.unmodifiable(history),
  );

  String encode() => jsonEncode({
    'version': 2,
    'plan': plan.id,
    'flexibleTarget': flexibleTarget,
    'started': started?.toIso8601String(),
    'paused': paused?.toIso8601String(),
    'pausedDays': pausedDays,
    'completed': completed.toList()..sort(),
    'completedOn': {
      for (final entry in completedOn.entries)
        '${entry.key}': entry.value.toIso8601String(),
    },
    'currentUnit': currentUnit,
    'readingOffsets': readingOffsets.map(
      (key, value) => MapEntry('$key', value),
    ),
    'steps': {
      for (final entry in steps.entries)
        '${entry.key}': [for (final step in entry.value) step.id]..sort(),
    },
    'answers': {
      for (final entry in answers.entries) '${entry.key}': entry.value,
    },
    'history': history.map((cycle) => cycle.toJson()).toList(),
  });

  /// Reads version 1 and version 2 documents. Anything unreadable starts a
  /// fresh journey rather than failing.
  static JourneyProgress decode(String? raw) {
    if (raw == null) return const JourneyProgress();
    try {
      final data = jsonDecode(raw);
      if (data is! Map<String, dynamic> ||
          (data['version'] != 1 && data['version'] != 2)) {
        return const JourneyProgress();
      }
      final plan = JourneyPlan.values.where((plan) => plan.id == data['plan']);
      final target = data['flexibleTarget'];
      final current = data['currentUnit'];
      final started = _parseDay(data['started']);
      final pausedDays = data['pausedDays'];
      final completed = _parseOrders(data['completed']);
      return JourneyProgress(
        plan: plan.firstOrNull ?? JourneyPlan.flexible,
        flexibleTarget: target is int && _validOrder(target) ? target : 1,
        started: started,
        paused: started == null ? null : _parseDay(data['paused']),
        pausedDays: pausedDays is int && pausedDays >= 0 ? pausedDays : 0,
        completed: completed,
        completedOn: _parseDates(data['completedOn'], completed),
        currentUnit: current is int && _validOrder(current) ? current : null,
        readingOffsets: _parseOffsets(data['readingOffsets']),
        steps: _parseSteps(data['steps']),
        answers: _parseAnswers(data['answers']),
        history: List.unmodifiable(
          data['history'] is List
              ? (data['history'] as List)
                    .map(JourneyCycle.parse)
                    .whereType<JourneyCycle>()
              : const <JourneyCycle>[],
        ),
      );
    } on FormatException {
      return const JourneyProgress();
    }
  }
}

Iterable<(int, Object?)> _orderEntries(Object? raw) sync* {
  if (raw is! Map<String, dynamic>) return;
  for (final entry in raw.entries) {
    final order = int.tryParse(entry.key);
    if (order != null && _validOrder(order)) yield (order, entry.value);
  }
}

Map<int, int> _parseOffsets(Object? raw) => Map.unmodifiable({
  for (final (order, offset) in _orderEntries(raw))
    if (offset is int && offset >= 0 && offset < journeyVerseCount)
      order: offset,
});

Map<int, DateTime> _parseDates(Object? raw, Set<int> completed) =>
    Map.unmodifiable({
      for (final (order, value) in _orderEntries(raw))
        if (completed.contains(order)) order: ?_parseDay(value),
    });

Map<int, Set<JourneyStep>> _parseSteps(Object? raw) => Map.unmodifiable({
  for (final (order, value) in _orderEntries(raw))
    if (value is List)
      if ({
            for (final step in JourneyStep.values)
              if (value.contains(step.id)) step,
          }
          case final parsed when parsed.isNotEmpty)
        order: Set<JourneyStep>.unmodifiable(parsed),
});

Map<int, Map<String, bool>> _parseAnswers(Object? raw) => Map.unmodifiable({
  for (final (order, value) in _orderEntries(raw))
    if (value is Map<String, dynamic>)
      if ({
            for (final answer in value.entries)
              if (_questionId.hasMatch(answer.key) && answer.value is bool)
                answer.key: answer.value as bool,
          }
          case final parsed when parsed.isNotEmpty)
        order: Map<String, bool>.unmodifiable(parsed),
});

Set<int> _parseOrders(Object? value) => Set.unmodifiable(
  value is List ? value.whereType<int>().where(_validOrder) : const <int>[],
);

DateTime? _parseDay(Object? value) {
  if (value is! String) return null;
  final parsed = DateTime.tryParse(value);
  return parsed != null ? _day(parsed) : null;
}

class JourneyCycle {
  const JourneyCycle({
    required this.started,
    required this.ended,
    required this.completed,
  });

  final DateTime started;
  final DateTime ended;
  final Set<int> completed;

  static JourneyCycle? parse(Object? raw) {
    if (raw is! Map<String, dynamic>) return null;
    final started = _parseDay(raw['started']);
    final ended = _parseDay(raw['ended']);
    if (started == null || ended == null || ended.isBefore(started)) {
      return null;
    }
    return JourneyCycle(
      started: started,
      ended: ended,
      completed: _parseOrders(raw['completed']),
    );
  }

  Map<String, Object> toJson() => {
    'started': started.toIso8601String(),
    'ended': ended.toIso8601String(),
    'completed': completed.toList()..sort(),
  };
}
