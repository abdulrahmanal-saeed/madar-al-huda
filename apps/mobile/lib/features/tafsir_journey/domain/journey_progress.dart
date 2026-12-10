import 'dart:convert';

const journeyUnitCount = 120;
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
}

String journeyUnitId(int order) => 'QTJ-${order.toString().padLeft(3, '0')}';
bool _validOrder(int value) => value >= 1 && value <= journeyUnitCount;
DateTime _day(DateTime date) => DateTime.utc(date.year, date.month, date.day);

class JourneyProgress {
  const JourneyProgress({
    this.plan = JourneyPlan.flexible,
    this.flexibleTarget = 1,
    this.started,
    this.paused,
    this.pausedDays = 0,
    this.completed = const {},
    this.readingOffsets = const {},
    this.currentUnit,
    this.history = const [],
  });

  final JourneyPlan plan;
  final int flexibleTarget;
  final DateTime? started;
  final DateTime? paused;
  final int pausedDays;
  final Set<int> completed;
  final Map<int, int> readingOffsets;
  final int? currentUnit;
  final List<JourneyCycle> history;

  int get dailyTarget => plan.fixedTarget ?? flexibleTarget;
  bool get isComplete => completed.length == journeyUnitCount;

  List<int> get remaining => [
    for (var i = 1; i <= journeyUnitCount; i++)
      if (!completed.contains(i)) i,
  ];

  List<int> get todaysUnits => paused != null || started == null
      ? const []
      : remaining.take(dailyTarget).toList();

  int studyDay(DateTime today) => started == null
      ? 0
      : (_day(paused ?? today).difference(started!).inDays + 1 - pausedDays)
            .clamp(1, journeyUnitCount);

  DateTime? estimatedFinish(DateTime today) {
    if (started == null || paused != null || isComplete) return null;
    final remainingDays =
        (journeyUnitCount - completed.length + dailyTarget - 1) ~/ dailyTarget;
    return _day(today).add(Duration(days: remainingDays - 1));
  }

  JourneyProgress select(JourneyPlan updated, DateTime today, {int? target}) {
    if (target != null && !_validOrder(target)) {
      throw ArgumentError.value(
        target,
        'target',
        'Expected 1–120 units per day',
      );
    }
    return _copy(
      plan: updated,
      flexibleTarget: target ?? flexibleTarget,
      started: started ?? _day(today),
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

  JourneyProgress recordReading(int order, int verseOffset) =>
      !_validOrder(order) || verseOffset < 0 || verseOffset >= 6236
      ? this
      : _copy(
          currentUnit: order,
          readingOffsets: {...readingOffsets, order: verseOffset},
        );

  JourneyProgress completeUnit(int order) =>
      _validOrder(order) ? _copy(completed: {...completed, order}) : this;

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
    Map<int, int>? readingOffsets,
    int? currentUnit,
  }) => JourneyProgress(
    plan: plan ?? this.plan,
    flexibleTarget: flexibleTarget ?? this.flexibleTarget,
    started: started ?? this.started,
    paused: clearPause ? null : paused ?? this.paused,
    pausedDays: pausedDays ?? this.pausedDays,
    completed: Set.unmodifiable(completed ?? this.completed),
    readingOffsets: Map.unmodifiable(readingOffsets ?? this.readingOffsets),
    currentUnit: currentUnit ?? this.currentUnit,
    history: List.unmodifiable(history),
  );

  String encode() => jsonEncode({
    'version': 1,
    'plan': plan.id,
    'flexibleTarget': flexibleTarget,
    'started': started?.toIso8601String(),
    'paused': paused?.toIso8601String(),
    'pausedDays': pausedDays,
    'completed': completed.toList()..sort(),
    'currentUnit': currentUnit,
    'readingOffsets': readingOffsets.map(
      (key, value) => MapEntry('$key', value),
    ),
    'history': history.map((cycle) => cycle.toJson()).toList(),
  });

  static JourneyProgress decode(String? raw) {
    if (raw == null) return const JourneyProgress();
    try {
      final data = jsonDecode(raw);
      if (data is! Map<String, dynamic> || data['version'] != 1) {
        return const JourneyProgress();
      }
      final plan = JourneyPlan.values.where((plan) => plan.id == data['plan']);
      final target = data['flexibleTarget'];
      final current = data['currentUnit'];
      final started = _parseDay(data['started']);
      final pausedDays = data['pausedDays'];
      return JourneyProgress(
        plan: plan.firstOrNull ?? JourneyPlan.flexible,
        flexibleTarget: target is int && _validOrder(target) ? target : 1,
        started: started,
        paused: started == null ? null : _parseDay(data['paused']),
        pausedDays: pausedDays is int && pausedDays >= 0 ? pausedDays : 0,
        completed: _parseOrders(data['completed']),
        currentUnit: current is int && _validOrder(current) ? current : null,
        readingOffsets: _parseOffsets(data['readingOffsets']),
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

Map<int, int> _parseOffsets(Object? raw) {
  final offsets = <int, int>{};
  if (raw is Map<String, dynamic>) {
    for (final entry in raw.entries) {
      final order = int.tryParse(entry.key);
      final offset = entry.value;
      if (order != null &&
          _validOrder(order) &&
          offset is int &&
          offset >= 0 &&
          offset < 6236) {
        offsets[order] = offset;
      }
    }
  }
  return Map.unmodifiable(offsets);
}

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
